<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesPaginatedLists;
use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\MRF;
use App\Models\RFQ;
use App\Models\RFQItem;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Vendor;
use App\Services\NotificationService;
use App\Services\EmailService;
use App\Services\PaymentScheduleService;
use App\Services\QuotationAttachmentService;
use App\Services\WorkflowNotificationService;
use App\Support\ProcurementOperationalRoles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;

class RFQWorkflowController extends Controller
{
    use ResolvesPaginatedLists;

    protected NotificationService $notificationService;
    protected EmailService $emailService;
    protected WorkflowNotificationService $workflowNotificationService;

    public function __construct(
        NotificationService $notificationService,
        EmailService $emailService,
        WorkflowNotificationService $workflowNotificationService
    )
    {
        $this->notificationService = $notificationService;
        $this->emailService = $emailService;
        $this->workflowNotificationService = $workflowNotificationService;
    }

    /**
     * Get RFQs for vendor portal (vendor-specific view)
     * Returns only RFQs where the logged-in vendor is associated via the RFQ-vendor relationship
     */
    public function getVendorRFQs(Request $request)
    {
        $user = $request->user();

        // Verify user is a vendor - check both direct role field and Spatie roles
        $isVendor = $this->vendorUserActsAsVendor($user);

        if (!$isVendor) {
            return response()->json([
                'success' => false,
                'error' => 'Only vendors can access this endpoint',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        $vendor = Vendor::forPortalUser($user);

        if (!$vendor) {
            return response()->json([
                'success' => false,
                'error' => 'Vendor profile not found. Please ensure your account is linked to a vendor.',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        // Get RFQs assigned to this vendor via the many-to-many relationship
        $query = RFQ::whereHas('vendors', function ($query) use ($vendor) {
            $query->where('vendors.id', $vendor->id);
        })
        ->where(function ($q) {
            $q->where('rfq_type', '!=', RFQ::TYPE_MULTI_LINE)
                ->orWhereNull('rfq_type')
                ->orWhereNotIn('workflow_state', [RFQ::STATE_DRAFT, RFQ::STATE_PENDING_REVIEW, RFQ::STATE_REJECTED, RFQ::STATE_APPROVED, RFQ::STATE_CANCELLED]);
        })
        ->with([
            'items',
            'mrf:id,mrf_id,title,category,estimated_cost',
            'mrf.paymentSchedule.milestones',
            'vendors' => function ($query) use ($vendor) {
                $query->where('vendors.id', $vendor->id);
            },
        ])
        ->orderBy('created_at', 'desc');

        $perPage = $this->resolvePerPage($request);
        $paginator = $query->paginate($perPage);

        $submittedRfqIds = Quotation::query()
            ->where('vendor_id', $vendor->id)
            ->whereIn('rfq_id', collect($paginator->items())->pluck('id'))
            ->pluck('rfq_id')
            ->flip();

        $items = collect($paginator->items())->map(function ($rfq) use ($vendor, $submittedRfqIds) {
            if ($rfq->isMultiLine()) {
                return app(\App\Services\Rfq\RfqPresenter::class)->vendorView($rfq, $vendor);
            }

            // Get pivot data for this vendor (should be loaded from the relationship)
            $vendorPivot = $rfq->vendors->firstWhere('id', $vendor->id);
            $pivot = $vendorPivot ? $vendorPivot->pivot : null;

            $hasSubmitted = $submittedRfqIds->has($rfq->id);

            // Get estimated cost with fallback to MRF's estimated_cost
            // Cast to float to ensure proper numeric handling
            $estimatedCost = $rfq->estimated_cost ? (float) $rfq->estimated_cost : null;

            // If RFQ's estimated_cost is null, 0, or not set, use MRF's estimated_cost
            if (!$estimatedCost || $estimatedCost == 0) {
                $estimatedCost = $rfq->mrf && $rfq->mrf->estimated_cost
                    ? (float) $rfq->mrf->estimated_cost
                    : 0;
            }

            return [
                'id' => $rfq->rfq_id,
                'mrf_id' => $rfq->mrf_id ? ($rfq->mrf ? $rfq->mrf->mrf_id : null) : null,
                'title' => $rfq->title ?? $rfq->mrf_title ?? $rfq->description,
                'category' => $rfq->category ?? ($rfq->mrf ? $rfq->mrf->category : null),
                'description' => $rfq->description,
                'quantity' => $rfq->quantity,
                'estimatedCost' => (float) $estimatedCost,
                'budget' => (float) $estimatedCost, // Alias for estimatedCost for frontend compatibility
                ...$rfq->extendedDetailApiFields(),
                'paymentSchedule' => $this->vendorPaymentSchedulePayload($rfq),
                'payment_schedule' => $this->vendorPaymentSchedulePayload($rfq),
                'supportingDocuments' => app(\App\Services\RfqAttachmentService::class)->hydrateSupportingDocuments($rfq->supporting_documents),
                'supporting_documents' => app(\App\Services\RfqAttachmentService::class)->hydrateSupportingDocuments($rfq->supporting_documents),
                'deadline' => $rfq->deadline ? $rfq->deadline->format('Y-m-d') : null,
                'status' => $rfq->status,
                'workflowState' => $rfq->workflow_state,
                'items' => $rfq->items->map(function ($item) {
                    return [
                        'id' => $item->id,
                        'item_name' => $item->item_name,
                        'description' => $item->description,
                        'quantity' => $item->quantity,
                        'unit' => $item->unit,
                        'specifications' => $item->specifications,
                    ];
                }),
                'sent_at' => $pivot?->sent_at ? \Illuminate\Support\Carbon::parse($pivot->sent_at)->toIso8601String() : null,
                'viewed_at' => $pivot?->viewed_at ? \Illuminate\Support\Carbon::parse($pivot->viewed_at)->toIso8601String() : null,
                'responded' => $pivot?->responded ?? false,
                'responded_at' => $pivot?->responded_at ? \Illuminate\Support\Carbon::parse($pivot->responded_at)->toIso8601String() : null,
                'has_submitted_quote' => $hasSubmitted,
                'created_at' => $rfq->created_at->toIso8601String(),
            ];
        })->values()->all();

        return response()->json(array_merge(
            $this->paginatedJsonResponse($paginator, $items),
            ['count' => $paginator->total()],
        ));
    }

    /**
     * Mark RFQ as viewed by vendor
     */
    public function markAsViewed(Request $request, $id)
    {
        $user = $request->user();

        // Verify user is a vendor
        if (!$this->vendorUserActsAsVendor($user)) {
            return response()->json([
                'success' => false,
                'error' => 'Only vendors can access this endpoint',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        $vendor = Vendor::forPortalUser($user);

        if (!$vendor) {
            return response()->json([
                'success' => false,
                'error' => 'Vendor profile not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        $rfq = $this->findRfqByRouteId((string) $id);

        if (!$rfq) {
            return response()->json([
                'success' => false,
                'error' => 'RFQ not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        // Update viewed_at in pivot table
        $rfq->vendors()->updateExistingPivot($vendor->id, [
            'viewed_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'RFQ marked as viewed',
        ]);
    }

    /**
     * Get quotations for an RFQ (procurement: all bids; invited vendor: own bids only).
     */
    public function getQuotationsForRFQ(Request $request, $id)
    {
        $user = $request->user();
        $routeId = (string) $id;

        $isProcurement = $this->userCanViewQuotationComparison($user);
        $quotationScopeVendorId = null;

        if ($isProcurement) {
            // Full quotation list
        } elseif ($this->vendorUserActsAsVendor($user) && ($portalVendor = Vendor::forPortalUser($user))) {
            $quotationScopeVendorId = $portalVendor->id;
        } else {
            return response()->json([
                'success' => false,
                'error' => 'You do not have permission to view these quotations',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        $rfq = $this->findRfqByRouteId($routeId);

        if (!$rfq) {
            return response()->json([
                'success' => false,
                'error' => 'RFQ not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        if ($quotationScopeVendorId !== null) {
            if (!$rfq->vendors()->where('vendors.id', $quotationScopeVendorId)->exists()) {
                return response()->json([
                    'success' => false,
                    'error' => 'You are not invited to this RFQ',
                    'code' => 'FORBIDDEN'
                ], 403);
            }
        }

        $rfq->loadMissing(['mrf.paymentSchedule.milestones', 'mrf.executiveApprover', 'mrf.chairmanApprover', 'items']);
        $schedulePayload = $this->vendorPaymentSchedulePayload($rfq);
        $paymentMilestones = $rfq->mrf
            ? app(PaymentScheduleService::class)->paymentMilestonesForMrf($rfq->mrf)
            : [];

        // Get all quotations with items and vendor details
        // Exclude rejected quotations from active view (they remain accessible for historical tracking via RFQ Management)
        // Rejected quotations should not be selectable or forwarded for approval
        $quotations = Quotation::where('rfq_id', $rfq->id)
            ->when($quotationScopeVendorId !== null, function ($q) use ($quotationScopeVendorId) {
                $q->where('vendor_id', $quotationScopeVendorId);
            })
            ->where(function($query) {
                $query->where('status', '!=', 'Rejected')
                    ->where(function($q) {
                        $q->where('review_status', '!=', 'rejected')
                            ->orWhereNull('review_status');
                    })
                    ->orWhereNull('status');
            })
            ->with(['vendor', 'items.rfqItem'])
            ->get()
            ->map(function ($quotation) use ($schedulePayload, $paymentMilestones) {
                // Handle missing vendor gracefully
                $vendor = $quotation->vendor;

                // Calculate delivery_days from delivery_date if not provided
                // Calculate delivery_days from delivery_date if not provided
                $deliveryDays = $quotation->delivery_days;

                if ($deliveryDays === null && $quotation->delivery_date) {
                    $deliveryDays = now()->startOfDay()->diffInDays(
                        \Carbon\Carbon::parse($quotation->delivery_date)->startOfDay(),
                        false
                    );

                    if ($deliveryDays < 0) {
                        $deliveryDays = 0; // If delivery date is in the past, set to 0
                    }
                }

                $deliveryDays = (int) $deliveryDays;

                // Get submitted date (prefer submitted_at, fallback to created_at)
                $submittedDate = $quotation->submitted_at ?? $quotation->created_at;
                $createdAt = $quotation->created_at;

                return [
                    'quotation' => [
                        // ID fields
                        'id' => $quotation->quotation_id,
                        'rfq_id' => $quotation->rfq_id,
                        'vendor_id' => $quotation->vendor_id,
                        'quoteNumber' => $quotation->quote_number,

                        // Amount fields (both formats)
                        'total_amount' => (float) $quotation->total_amount,
                        'totalAmount' => (float) $quotation->total_amount,
                        'total_order_value' => (float) $quotation->total_amount,
                        'totalOrderValue' => (float) $quotation->total_amount,
                        'price' => (string) ($quotation->price ?? $quotation->total_amount),
                        'currency' => $quotation->currency ?? 'NGN',

                        // Delivery fields (both formats)
                        'delivery_days' => $deliveryDays,
                        'deliveryDays' => $deliveryDays,
                        'delivery_date' => $quotation->delivery_date?->format('Y-m-d'),
                        'deliveryDate' => $quotation->delivery_date?->format('Y-m-d'),

                        // Payment terms (both formats)
                        'payment_terms' => $quotation->payment_terms ?? null,
                        'paymentTerms' => $quotation->payment_terms ?? null,
                        'payment_terms_text' => $quotation->payment_terms ?? null,
                        'paymentSchedule' => $schedulePayload,
                        'payment_schedule' => $schedulePayload,
                        'payment_milestones' => $paymentMilestones,
                        'paymentMilestones' => $paymentMilestones,

                        // Validity and warranty
                        'validity_days' => $quotation->validity_days ?? null,
                        'validityDays' => $quotation->validity_days ?? null,
                        'warranty_period' => $quotation->warranty_period ?? null,
                        'warrantyPeriod' => $quotation->warranty_period ?? null,

                        // Status fields
                        'status' => $quotation->status ?? 'submitted',
                        'reviewStatus' => $quotation->review_status ?? 'pending',

                        // Date fields (all formats)
                        'submitted_date' => $submittedDate?->toIso8601String(),
                        'submittedDate' => $submittedDate?->toIso8601String(),
                        'submitted_at' => $submittedDate?->toIso8601String(),
                        'created_at' => $createdAt?->toIso8601String(),
                        'createdAt' => $createdAt?->toIso8601String(),

                        // Notes and remarks
                        'notes' => $quotation->notes ?? null,
                        'remarks' => $quotation->approval_remarks ?? $quotation->notes ?? null,

                        ...$quotation->evaluationApiFields(),

                        // Attachments - normalize to flat array
                        'attachments' => (function($attachments) {
                            if ($attachments === null || $attachments === '' || $attachments === []) {
                                return [];
                            }

                            if (is_string($attachments)) {
                                return [$attachments];
                            }

                            if (!is_array($attachments)) {
                                return [];
                            }

                            $isAssoc = array_keys($attachments) !== range(0, count($attachments) - 1);
                            if ($isAssoc) {
                                return [$attachments];
                            }

                            $out = [];
                            foreach ($attachments as $a) {
                                if ($a === null || $a === '') {
                                    continue;
                                }

                                if (is_string($a)) {
                                    $out[] = $a;
                                    continue;
                                }

                                if (!is_array($a)) {
                                    continue;
                                }

                                $aIsAssoc = array_keys($a) !== range(0, count($a) - 1);
                                if ($aIsAssoc) {
                                    $out[] = $a;
                                    continue;
                                }

                                foreach ($a as $inner) {
                                    if ($inner !== null && $inner !== '') {
                                        $out[] = $inner;
                                    }
                                }
                            }

                            return array_values($out);
                        })($quotation->attachments),
                    ],
                    'vendor' => $vendor ? [
                        'id' => $vendor->vendor_id,
                        'name' => $vendor->name,
                        'company_name' => $vendor->name,
                        'email' => $vendor->email,
                        'phone' => $vendor->phone,
                        'rating' => (float) ($vendor->rating ?? 0),
                        'total_orders' => (int) ($vendor->total_orders ?? 0),
                        'orders' => (int) ($vendor->total_orders ?? 0),
                    ] : [
                        'id' => null,
                        'name' => $quotation->vendor_name ?? 'Unknown Vendor',
                        'company_name' => $quotation->vendor_name ?? 'Unknown Vendor',
                        'email' => null,
                        'phone' => null,
                        'rating' => 0,
                        'total_orders' => 0,
                        'orders' => 0,
                    ],
                    'items' => $this->serializeQuotationItemsForComparison($quotation),
                ];
            })
            ->values();

        // Get MRF with all relationships
        $mrf = $rfq->mrf;
        $mrfEstimatedCost = $mrf ? (float) $mrf->estimated_cost : null;
        $rfqEstimatedCost = $rfq->estimated_cost !== null ? (float) $rfq->estimated_cost : null;
        $estimatedBudget = ($mrfEstimatedCost !== null && $mrfEstimatedCost > 0)
            ? $mrfEstimatedCost
            : $rfqEstimatedCost;

        return response()->json([
            'success' => true,
            'data' => [
                'rfq' => [
                    'id' => $rfq->rfq_id,
                    'title' => $rfq->getDisplayTitle(),
                    'description' => $rfq->description,
                    'category' => $rfq->category,
                    'deadline' => $rfq->deadline?->format('Y-m-d'),
                    'status' => $rfq->status,
                    'workflowState' => $rfq->workflow_state,
                    'estimatedCost' => (float) $rfq->estimated_cost,
                    'estimated_budget' => $estimatedBudget,
                    'estimatedBudget' => $estimatedBudget,
                    ...$rfq->extendedDetailApiFields(),
                    'supportingDocuments' => app(\App\Services\RfqAttachmentService::class)->hydrateSupportingDocuments($rfq->supporting_documents),
                    'supporting_documents' => app(\App\Services\RfqAttachmentService::class)->hydrateSupportingDocuments($rfq->supporting_documents),
                    'items' => $rfq->items->map(function ($item) {
                        return [
                            'id' => $item->id,
                            'item_name' => $item->item_name,
                            'description' => $item->description,
                            'quantity' => $item->quantity,
                            'unit' => $item->unit,
                            'specifications' => $item->specifications,
                        ];
                    }),
                ],
                'mrf' => $mrf ? [
                    'id' => $mrf->mrf_id,
                    'title' => $mrf->title,
                    'category' => $mrf->category,
                    'contractType' => $mrf->contract_type,
                    'description' => $mrf->description,
                    'estimatedCost' => (float) $mrf->estimated_cost,
                    'executiveApproved' => (bool) $mrf->executive_approved,
                    'executiveApprovedAt' => $mrf->executive_approved_at ? $mrf->executive_approved_at->toIso8601String() : null,
                    'executiveApprovedBy' => $mrf->executiveApprover ? [
                        'id' => $mrf->executiveApprover->id,
                        'name' => $mrf->executiveApprover->name,
                        'email' => $mrf->executiveApprover->email,
                    ] : null,
                    'chairmanApproved' => (bool) $mrf->chairman_approved,
                    'chairmanApprovedAt' => $mrf->chairman_approved_at ? $mrf->chairman_approved_at->toIso8601String() : null,
                    'workflowState' => $mrf->workflow_state,
                    'status' => $mrf->status,
                ] : null,
                'paymentSchedule' => $schedulePayload,
                'payment_schedule' => $schedulePayload,
                'payment_milestones' => $paymentMilestones,
                'paymentMilestones' => $paymentMilestones,
                'quotations' => $quotations,
                'statistics' => $this->quotationComparisonStatistics($quotations),
            ],
        ]);
    }

    /**
     * Select winning vendor/quotation (award RFQ)
     */
    public function selectVendor(Request $request, $id)
    {
        $user = $request->user();

        if (! ProcurementOperationalRoles::allows($user)) {
            return response()->json([
                'success' => false,
                'error' => 'Only procurement managers or supply chain directors can select vendors',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        $rfq = RFQ::where('rfq_id', $id)->first();
        if ($legacyGuard = \App\Support\LegacyRfqGuard::forRfq($rfq)) {
            return $legacyGuard;
        }

        if (!$rfq) {
            return response()->json([
                'success' => false,
                'error' => 'RFQ not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'quotation_id' => 'required|exists:quotations,quotation_id',
            'remarks' => 'nullable|string|max:2000',
            'selection_reason' => 'required_without_all:selectionReason,remarks|nullable|string|max:2000',
            'selectionReason' => 'nullable|string|max:2000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR'
            ], 422);
        }

        $selectionReasonText = trim((string) ($request->input('selection_reason')
            ?? $request->input('selectionReason')
            ?? $request->input('remarks')
            ?? ''));
        $selectionReasonText = $selectionReasonText === '' ? null : $selectionReasonText;

        if ($selectionReasonText === null) {
            return response()->json([
                'success' => false,
                'error' => 'A selection reason is required for auditability',
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        // Get the selected quotation
        $selectedQuotation = Quotation::where('quotation_id', $request->quotation_id)
            ->where('rfq_id', $rfq->id)
            ->first();

        if (!$selectedQuotation) {
            return response()->json([
                'success' => false,
                'error' => 'Quotation not found for this RFQ',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        // Use transaction to ensure data consistency
        DB::beginTransaction();
        try {
            // Update RFQ — persist auditable selection metadata on the RFQ itself
            $rfq->update([
                'status' => 'Awarded',
                'workflow_state' => 'supply_chain_review', // Move to Supply Chain Director for approval
                'selected_vendor_id' => $selectedQuotation->vendor_id,
                'selected_quotation_id' => $selectedQuotation->id,
                'selection_reason' => $selectionReasonText,
                'selected_at' => now(),
                'selected_by' => $user->id,
            ]);

            // Update selected quotation
            $selectedQuotation->update([
                'status' => 'Approved',
                'approved_by' => $user->id,
                'approved_at' => now(),
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
            ]);

            // Update other quotations
            Quotation::where('rfq_id', $rfq->id)
                ->where('id', '!=', $selectedQuotation->id)
                ->update([
                    'status' => 'Rejected',
                    'reviewed_by' => $user->id,
                    'reviewed_at' => now(),
                    'rejection_reason' => 'Another vendor was selected',
                ]);

            if ($rfq->mrf_id) {
                $mrf = MRF::query()->find($rfq->mrf_id);
                if ($mrf) {
                    $mrf->update([
                        'selected_vendor_id' => $selectedQuotation->vendor_id,
                    ]);
                    $mrf->load('items');
                    app(\App\Services\LineItemBudgetService::class)->hydrateMrfQuotedAmounts($mrf, $selectedQuotation);

                    if ($mrf->priceComparisons()->count() === 0) {
                        $mrf->syncPriceComparisonsFromQuotations();
                    }
                    if ($mrf->priceComparisons()->exists()) {
                        $mrf->priceComparisons()->update(['is_selected' => false, 'selection_reason' => null]);
                        $mrf->priceComparisons()->where('vendor_id', $selectedQuotation->vendor_id)->update([
                            'is_selected' => true,
                            'selection_reason' => $selectionReasonText,
                        ]);
                    }
                }
            }

            DB::commit();

            try {
                app(\App\Services\ScmAuditService::class)->record(
                    'quotation_selected',
                    'RFQ',
                    $rfq->rfq_id,
                    $user,
                    'Procurement Manager selected quotation',
                    [
                        'selected_vendor_id' => $selectedQuotation->vendor_id,
                        'selected_quotation_id' => $selectedQuotation->quotation_id,
                        'selection_reason' => $selectionReasonText,
                        'selected_at' => now()->toIso8601String(),
                        'mrf_id' => $rfq->mrf_id,
                    ],
                    $request
                );
            } catch (\Throwable $e) {
                \Log::warning('Failed to write RFQ selection audit', ['error' => $e->getMessage()]);
            }

            // Send notifications
            $this->notificationService->notifyQuotationAwarded($selectedQuotation);
            try {
                $this->workflowNotificationService->notifyVendorSelected($selectedQuotation);
            } catch (\Exception $e) {
                \Log::error('Failed to send vendor selected email notifications', [
                    'event' => 'vendor_selected',
                    'recipient' => null,
                    'model_id' => $selectedQuotation->quotation_id,
                    'error' => $e->getMessage(),
                ]);
            }

            // Notify rejected vendors
            $rejectedQuotations = Quotation::where('rfq_id', $rfq->id)
                ->where('id', '!=', $selectedQuotation->id)
                ->with('vendor')
                ->get();

            foreach ($rejectedQuotations as $rejectedQuotation) {
                $this->notificationService->notifyQuotationRejected($rejectedQuotation);
            }

            // Get vendor info safely
            $selectedVendor = $selectedQuotation->vendor;

            return response()->json([
                'success' => true,
                'message' => 'Vendor selected successfully',
                'data' => [
                    'rfq_id' => $rfq->rfq_id,
                    'status' => $rfq->status,
                    'selected_vendor' => $selectedVendor ? [
                        'id' => $selectedVendor->vendor_id,
                        'name' => $selectedVendor->name,
                    ] : [
                        'id' => null,
                        'name' => $selectedQuotation->vendor_name ?? 'Unknown Vendor',
                    ],
                    'selected_quotation' => [
                        'id' => $selectedQuotation->quotation_id,
                        'total_amount' => (float) $selectedQuotation->total_amount,
                    ],
                    'selection_reason' => $selectionReasonText,
                    'selectionReason' => $selectionReasonText,
                    'selected_at' => optional($rfq->selected_at)?->toIso8601String(),
                    'selected_by' => $rfq->selected_by,
                ],
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'error' => 'Failed to select vendor',
                'message' => $e->getMessage(),
                'code' => 'SERVER_ERROR'
            ], 500);
        }
    }

    /**
     * Submit quotation for a specific RFQ (vendor endpoint)
     * Route: POST /api/rfqs/{rfq-id}/submit-quotation
     */
    public function submitQuotation(Request $request, $id)
    {
        $user = $request->user();
        \Log::info('=== QUOTATION SUBMISSION DEBUG ===', [
        'has_file_attachments' => $request->hasFile('attachments'),
        'file_attachments' => $request->hasFile('attachments') ? 'YES - files present' : 'NO files',
        'input_attachments' => $request->input('attachments'),
        'all_files' => array_keys($request->allFiles()),
        'all_input_keys' => array_keys($request->all()),
        'content_type' => $request->header('Content-Type'),
    ]);

        // Verify user is a vendor - check both direct role field and Spatie roles
        $isVendor = $this->vendorUserActsAsVendor($user);

        if (!$isVendor) {
            $response = [
                'success' => false,
                'error' => 'Only vendors can submit quotations',
                'code' => 'FORBIDDEN',
            ];

            // Include debug info only in debug mode
            if (config('app.debug')) {
                $response['debug'] = [
                    'user_role' => $user->scmRole(),
                    'has_vendor_role' => method_exists($user, 'hasRole') ? $user->hasRole('vendor') : 'method_not_available',
                    'user_id' => $user->id,
                    'user_email' => $user->email,
                ];
            }

            return response()->json($response, 403);
        }

        // Get vendor from authenticated user
        $vendor = Vendor::forPortalUser($user);

        if (!$vendor) {
            return response()->json([
                'success' => false,
                'error' => 'Vendor profile not found. Please ensure your account is linked to a vendor.',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        // Find RFQ by RFQ ID (the $id parameter from URL)
        $rfq = $this->findRfqByRouteId((string) $id);
        if ($legacyGuard = \App\Support\LegacyRfqGuard::forRfq($rfq)) {
            return $legacyGuard;
        }

        if (!$rfq) {
            return response()->json([
                'success' => false,
                'error' => 'RFQ not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        // Pre-process FormData requests: decode JSON strings for arrays
        // When arrays are sent via multipart/form-data, they arrive as JSON strings
        if (!$request->isJson()) {
            // Handle items array that may arrive as JSON string from FormData
            if (is_string($request->input('items'))) {
                $items = json_decode($request->input('items'), true);
                if (is_array($items)) {
                    $request->merge(['items' => array_is_list($items) ? $items : array_values($items)]);
                }
            } elseif (is_array($request->input('items')) && ! array_is_list($request->input('items'))) {
                $request->merge(['items' => array_values($request->input('items'))]);
            }

            // Handle attachments that may arrive as JSON string from FormData
            if (is_string($request->input('attachments'))) {
                $attachments = json_decode($request->input('attachments'), true);
                if (is_array($attachments)) {
                    $request->merge(['attachments' => $attachments]);
                }
            }
        }

        // Handle file uploads:
        // - Store on configured disk (S3 in production)
        // - Persist metadata + storage key (file_path) in DB
        // - Generate signed URLs on-demand in API responses
        $uploadedAttachments = [];

        if ($request->hasFile('attachments')) {
            $files = $request->file('attachments');
            if (!is_array($files)) {
                $files = [$files];
            }

            $attachmentService = app(QuotationAttachmentService::class);
            $uploadedAttachments = $attachmentService->storeUploadedAttachments($files, [
                'rfq_id' => $rfq->rfq_id,
                'vendor_name' => $vendor->name ?? $vendor->vendor_id,
                'vendor_id' => $vendor->vendor_id,
            ]);
        } elseif ($request->has('attachments') && is_array($request->attachments)) {
            // Backward compatibility: pre-uploaded URLs passed as JSON
            $uploadedAttachments = $request->attachments;
        }

        $request->merge(['attachments' => $uploadedAttachments]);

        // Validate request
        $validator = Validator::make($request->all(), [
            'vendorName' => 'nullable|string|max:255',
            'price' => 'required|numeric|min:0',
            'totalAmount' => 'nullable|numeric|min:0',
            'deliveryDate' => 'required|date',
            'deliveryDays' => 'nullable|integer|min:0',
            'paymentTerms' => 'nullable|string|max:100',
            'payment_terms' => 'nullable|string|max:100',
            'validityDays' => 'nullable|integer|min:0',
            'warrantyPeriod' => 'nullable|string',
            'notes' => 'nullable|string',
            'attachments' => 'nullable|array',
            'currency' => 'nullable|string|max:10',
            'items' => 'nullable|array',
            'items.*.rfqItemId' => 'nullable|exists:rfq_items,id',
            'items.*.itemName' => 'nullable|string|min:2|max:1000|not_in:Item,item,ITEM,Product,product,Unnamed,unnamed',
            'items.*.name' => 'nullable|string|min:2|max:1000|not_in:Item,item,ITEM,Product,product,Unnamed,unnamed',
            'items.*.description' => 'nullable|string',
            'items.*.quantity' => 'nullable|integer|min:1',
            'items.*.unit' => 'nullable|string|max:50',
            'items.*.unitPrice' => 'nullable|numeric|min:0',
            'items.*.totalPrice' => 'nullable|numeric|min:0',
            'items.*.specifications' => 'nullable|string',
        ], [], [
            'items.*.itemName' => 'Item name',
            'items.*.name' => 'Item name (name field)',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR'
            ], 422);
        }

        // Check if RFQ is still open
        if ($rfq->status !== 'Open' && $rfq->workflow_state !== 'open') {
            return response()->json([
                'success' => false,
                'error' => 'RFQ is not open for quotations',
                'code' => 'VALIDATION_ERROR'
            ], 422);
        }

        // Check if vendor is associated with this RFQ
        if (!$rfq->vendors->contains($vendor->id)) {
            return response()->json([
                'success' => false,
                'error' => 'Vendor is not associated with this RFQ',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        // Calculate total amount from items if provided
        $calculatedTotal = $request->totalAmount ?? $request->price;
        if ($request->has('items') && is_array($request->items) && count($request->items) > 0) {
            $itemsTotal = 0;
            foreach ($request->items as $item) {
                $unitPrice = $item['unitPrice'] ?? $item['unit_price'] ?? 0;
                $quantity = $item['quantity'] ?? 1;
                $itemTotal = $item['totalPrice'] ?? $item['total_price'] ?? ($unitPrice * $quantity);
                $itemsTotal += $itemTotal;
            }
            // Use calculated total from items if it's greater than 0, otherwise use provided totalAmount/price
            if ($itemsTotal > 0) {
                $calculatedTotal = $itemsTotal;
            }
        }

        // Check if quotation already exists
        $existing = Quotation::where('rfq_id', $rfq->id)
            ->where('vendor_id', $vendor->id)
            ->first();

        // If existing and revision was requested, allow resubmission
        if ($existing) {
            if ($existing->review_status === 'revision_requested') {
                // Update existing quotation (resubmission)
                // Provide default value for validity_days if not provided (default is 30 days)
                $validityDays = $request->validityDays ?? $existing->validity_days ?? 30;

                $existing->update([
                    'vendor_name' => $request->vendorName ?? $vendor->name,
                    'price' => $request->price,
                    'total_amount' => $calculatedTotal,
                    'currency' => $request->currency ?? 'NGN',
                    'delivery_date' => $request->deliveryDate,
                    'delivery_days' => $request->deliveryDays,
                    'payment_terms' => $request->paymentTerms ?? $request->payment_terms,
                    'validity_days' => $validityDays,
                    'warranty_period' => $request->warrantyPeriod,
                    'notes' => $request->notes,
                    'attachments' => $uploadedAttachments,
                    'status' => 'Pending',
                    'review_status' => 'pending', // Reset to pending
                    'revision_notes' => null, // Clear revision notes
                    'submitted_at' => now(),
                ]);
                $quotation = $existing;

                // Delete existing quotation items before creating new ones
                QuotationItem::where('quotation_id', $quotation->id)->delete();
            } else {
                return response()->json([
                    'success' => false,
                    'error' => 'Quotation already submitted for this RFQ',
                    'code' => 'VALIDATION_ERROR'
                ], 422);
            }
        } else {
            // Create new quotation
            // Provide default value for validity_days if not provided (default is 30 days)
            $validityDays = $request->validityDays ?? 30;

            $quotation = Quotation::create([
                'quotation_id' => Quotation::generateQuotationId(),
                'rfq_id' => $rfq->id,
                'vendor_id' => $vendor->id,
                'vendor_name' => $request->vendorName ?? $vendor->name,
                'price' => $request->price,
                'total_amount' => $calculatedTotal,
                'currency' => $request->currency ?? 'NGN',
                'delivery_date' => $request->deliveryDate,
                'delivery_days' => $request->deliveryDays,
                'payment_terms' => $request->paymentTerms ?? $request->payment_terms,
                'validity_days' => $validityDays,
                'warranty_period' => $request->warrantyPeriod ?? $request->warranty_period,
                'notes' => $request->notes,
                'attachments' => $uploadedAttachments,
                'status' => 'Pending',
                'review_status' => 'pending',
                'submitted_at' => now(),
            ]);
        }

        // Stamp first quotation received time on the parent MRF (procurement cycle metrics)
        $mrfForTimestamp = $rfq->mrf_id
            ? ($rfq->relationLoaded('mrf') ? $rfq->mrf : MRF::find($rfq->mrf_id))
            : null;
        if ($mrfForTimestamp && empty($mrfForTimestamp->quotation_received_at)) {
            $mrfForTimestamp->forceFill(['quotation_received_at' => now()])->save();
        }

        // Handle quotation items if provided
        if ($request->has('items') && is_array($request->items) && count($request->items) > 0) {
            foreach ($request->items as $itemData) {
                // Try to get item name from request first
                $itemName = $itemData['itemName'] ?? $itemData['item_name'] ?? $itemData['name'] ?? null;

                // If item name not provided, try to get it from the linked RFQ item
                $rfqItemId = $itemData['rfqItemId'] ?? $itemData['rfq_item_id'] ?? null;
                if (!$itemName && $rfqItemId) {
                    $rfqItem = RFQItem::find($rfqItemId);
                    if ($rfqItem) {
                        $itemName = $rfqItem->item_name;
                    }
                }

                // Only use 'Item' as absolute fallback
                if (!$itemName) {
                    $itemName = 'Item';
                }

                $description = $itemData['description'] ?? '';
                $quantity = $itemData['quantity'] ?? 1;
                $unit = $itemData['unit'] ?? 'unit';
                $unitPrice = $itemData['unitPrice'] ?? $itemData['unit_price'] ?? 0;
                $totalPrice = $itemData['totalPrice'] ?? $itemData['total_price'] ?? ($unitPrice * $quantity);
                $specifications = $itemData['specifications'] ?? '';

                QuotationItem::create([
                    'quotation_id' => $quotation->id,
                    'rfq_item_id' => $rfqItemId,
                    'item_name' => $itemName,
                    'description' => $description,
                    'quantity' => $quantity,
                    'unit' => $unit,
                    'unit_price' => $unitPrice,
                    'total_price' => $totalPrice,
                    'specifications' => $specifications,
                ]);
            }

            // Recalculate total from items and update quotation
            $itemsTotal = QuotationItem::where('quotation_id', $quotation->id)->sum('total_price');
            if ($itemsTotal > 0) {
                $quotation->update([
                    'total_amount' => $itemsTotal,
                    'price' => $itemsTotal, // Also update price field for backward compatibility
                ]);
            }
        }

        // Log activity
        try {
            Activity::create([
                'type' => 'quotation_submitted',
                'title' => 'Quotation Submitted',
                'description' => "Vendor {$quotation->vendor_name} submitted quotation {$quotation->quotation_id} for RFQ {$rfq->rfq_id}",
                'user_id' => $user->id,
                'user_name' => $quotation->vendor_name,
                'entity_type' => 'quotation',
                'entity_id' => $quotation->quotation_id,
                'status' => 'submitted',
            ]);
        } catch (\Exception $e) {
            \Log::warning('Failed to log quotation submission activity', ['error' => $e->getMessage()]);
        }

        // Notify procurement managers
        $this->notificationService->notifyQuotationSubmitted($quotation, $quotation->vendor_name);
        try {
            $this->workflowNotificationService->notifyQuotationSubmitted($quotation);
        } catch (\Exception $e) {
            \Log::error('Failed to send quotation submitted email notifications', [
                'event' => 'quotation_submitted',
                'recipient' => null,
                'model_id' => $quotation->quotation_id,
                'error' => $e->getMessage(),
            ]);
        }

        // Load items for response
        $quotation->load('items');

        return response()->json([
            'success' => true,
            'message' => 'Quotation submitted successfully',
            'data' => [
                'id' => $quotation->quotation_id,
                'rfqId' => $rfq->rfq_id,
                'vendorId' => $vendor->vendor_id,
                'vendorName' => $quotation->vendor_name,
                'price' => (float) $quotation->price,
                'totalAmount' => (float) $quotation->total_amount,
                'deliveryDate' => $quotation->delivery_date ? $quotation->delivery_date->format('Y-m-d') : null,
                'status' => $quotation->status,
                'reviewStatus' => $quotation->review_status,
                'items' => $quotation->items->map(function($item) {
                    return [
                        'id' => $item->id,
                        'itemName' => $item->item_name,
                        'description' => $item->description,
                        'quantity' => $item->quantity,
                        'unit' => $item->unit,
                        'unitPrice' => (float) $item->unit_price,
                        'totalPrice' => (float) $item->total_price,
                        'specifications' => $item->specifications,
                    ];
                }),
                'attachments' => app(QuotationAttachmentService::class)->hydrateAttachments($quotation->attachments ?? []),
            ]
        ], 201);
    }

    /**
     * Close RFQ without selecting a vendor
     */
    public function closeRFQ(Request $request, $id)
    {
        $user = $request->user();

        if (! ProcurementOperationalRoles::allows($user)) {
            return response()->json([
                'success' => false,
                'error' => 'Only procurement managers or supply chain directors can close RFQs',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        $rfq = RFQ::where('rfq_id', $id)->first();
        if ($legacyGuard = \App\Support\LegacyRfqGuard::forRfq($rfq)) {
            return $legacyGuard;
        }

        if (!$rfq) {
            return response()->json([
                'success' => false,
                'error' => 'RFQ not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'reason' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR'
            ], 422);
        }

        // Update RFQ
        $rfq->update([
            'status' => 'Closed',
        ]);

        // Update all quotations
        Quotation::where('rfq_id', $rfq->id)
            ->update([
                'status' => 'Rejected',
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
                'rejection_reason' => $request->reason ?? 'RFQ closed without selection',
            ]);

        // Notify all participating vendors
        $quotations = Quotation::where('rfq_id', $rfq->id)->with('vendor')->get();
        foreach ($quotations as $quotation) {
            $this->notificationService->notifyRFQClosed($rfq, $quotation->vendor);
        }

        return response()->json([
            'success' => true,
            'message' => 'RFQ closed successfully',
            'data' => [
                'rfq_id' => $rfq->rfq_id,
                'status' => $rfq->status,
            ],
        ]);
    }

    private function vendorUserActsAsVendor(\App\Models\User $user): bool
    {
        if ($user->scmRole() !== null && strcasecmp((string) $user->scmRole(), 'vendor') === 0) {
            return true;
        }
        if (method_exists($user, 'hasRole')) {
            try {
                return $user->hasRole('vendor');
            } catch (\Throwable $e) {
                return false;
            }
        }

        return false;
    }

    private function userCanViewQuotationComparison(\App\Models\User $user): bool
    {
        $roles = [
            'procurement_manager', 'procurement', 'admin',
            'supply_chain_director', 'supply_chain',
            'finance', 'finance_officer',
            'executive', 'chairman',
        ];
        $r = strtolower((string) ($user->scmRole() ?? ''));
        if (in_array($r, $roles, true)) {
            return true;
        }
        if (method_exists($user, 'hasAnyRole')) {
            try {
                return $user->hasAnyRole(['procurement_manager', 'procurement', 'admin', 'supply_chain_director']);
            } catch (\Throwable $e) {
                return false;
            }
        }

        return false;
    }

    private function findRfqByRouteId(string $id): ?RFQ
    {
        return RFQ::query()
            ->where(function ($q) use ($id) {
                $q->where('rfq_id', $id)->orWhere('formatted_id', $id);
                if ($id !== '' && ctype_digit($id)) {
                    $q->orWhere('id', (int) $id);
                }
            })
            ->with(['items', 'mrf.executiveApprover', 'mrf.chairmanApprover', 'mrf.paymentSchedule.milestones'])
            ->first();
    }

    private function vendorPaymentSchedulePayload(RFQ $rfq): ?array
    {
        $mrf = $rfq->mrf;

        if (! $mrf) {
            return null;
        }

        if ($mrf->relationLoaded('paymentSchedule') && $mrf->paymentSchedule) {
            return app(PaymentScheduleService::class)->toApiArray($mrf->paymentSchedule);
        }

        $schedule = app(PaymentScheduleService::class)->findForMrf($mrf);

        return $schedule ? app(PaymentScheduleService::class)->toApiArray($schedule) : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function serializeQuotationItemsForComparison(Quotation $quotation): array
    {
        $rawItems = $quotation->relationLoaded('items')
            ? $quotation->items
            : $quotation->items()->get();

        if (! $rawItems instanceof \Illuminate\Support\Collection) {
            return [];
        }

        return $rawItems->map(function ($item) {
            return [
                'id' => $item->id,
                'rfq_item_id' => $item->rfq_item_id,
                'item_name' => $item->item_name ?? 'Item',
                'name' => $item->item_name ?? 'Item',
                'description' => $item->description ?? '',
                'quantity' => $item->quantity ?? 1,
                'unit' => $item->unit ?? 'unit',
                'unit_price' => (float) ($item->unit_price ?? 0),
                'unitPrice' => (float) ($item->unit_price ?? 0),
                'total_price' => (float) ($item->total_price ?? 0),
                'totalPrice' => (float) ($item->total_price ?? 0),
                'specifications' => $item->specifications ?? '',
            ];
        })->values()->all();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, array<string, mixed>>  $quotations
     * @return array{total_quotations: int, lowest_bid: ?float, highest_bid: ?float, average_bid: ?float}
     */
    private function quotationComparisonStatistics(\Illuminate\Support\Collection $quotations): array
    {
        $amounts = $quotations
            ->map(fn (array $entry) => (float) ($entry['quotation']['total_amount'] ?? 0))
            ->filter(fn (float $amount) => $amount > 0)
            ->values();

        return [
            'total_quotations' => $quotations->count(),
            'lowest_bid' => $amounts->isEmpty() ? null : $amounts->min(),
            'highest_bid' => $amounts->isEmpty() ? null : $amounts->max(),
            'average_bid' => $amounts->isEmpty() ? null : round((float) $amounts->avg(), 2),
        ];
    }
}
