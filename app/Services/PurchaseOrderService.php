<?php

namespace App\Services;

use App\Models\MRF;
use App\Models\User;
use App\Models\Vendor;
use App\Services\FormattedIdGenerator;
use App\Support\PoTaxCalculator;
use App\Support\PurchaseOrderCurrency;
use App\Support\RequestLineItemParser;
use App\Support\SqlDialect;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class PurchaseOrderService
{
    /** Columns required for PO list table rows. */
    public const LIST_SELECT = [
        'id', 'mrf_id', 'formatted_id', 'po_number', 'title', 'status', 'workflow_state',
        'current_stage', 'estimated_cost', 'currency', 'selected_vendor_id', 'requester_name',
        'department',         'po_draft_saved_at', 'po_generated_at', 'po_signed_at', 'unsigned_po_url', 'signed_po_url',
        'expected_delivery_date', 'grn_completed_at', 'rfq_issued_at', 'quotation_received_at',
        'po_value', 'executive_approved_at', 'director_approved_at', 'scd_approved_at',
        'procurement_approved_at', 'finance_approved_at', 'payment_approved_at', 'procurement_review_started_at',
        'source', 'is_po_linked', 'linked_po_id', 'revision_number', 'revision_history',
        'created_at', 'updated_at',
    ];

    /** Columns required to populate the PO edit modal. */
    public const EDIT_SELECT = [
        'id', 'mrf_id', 'formatted_id', 'po_number', 'title', 'category', 'contract_type',
        'status', 'workflow_state', 'current_stage', 'estimated_cost', 'currency',
        'ship_to_address', 'tax_rate', 'tax_amount', 'tax_mode', 'discount_type', 'discount_value', 'discount_amount', 'custom_terms', 'po_terms_mode',
        'po_special_terms', 'invoice_submission_email', 'invoice_submission_cc',
        'selected_vendor_id', 'requester_id', 'requester_name', 'department',
        'po_draft_saved_at', 'po_generated_at', 'po_signed_at', 'unsigned_po_url', 'signed_po_url',
        'expected_delivery_date', 'grn_completed_at', 'rfq_issued_at', 'quotation_received_at',
        'po_value', 'executive_approved_at', 'director_approved_at', 'scd_approved_at',
        'procurement_approved_at', 'finance_approved_at', 'payment_approved_at', 'procurement_review_started_at',
        'source', 'is_po_linked', 'linked_po_id', 'justification', 'remarks', 'po_payment_terms',
        'revision_number', 'revision_history', 'unlocked_by', 'unlocked_at', 'unlock_reason',
        'created_at', 'updated_at',
    ];

    public function __construct(
        private FormattedIdGenerator $formattedIdGenerator,
        private LineItemBudgetService $lineItemBudgetService,
        private PaymentScheduleService $paymentScheduleService,
    ) {
    }

    public function listQuery(\Illuminate\Http\Request $request): Builder
    {
        $query = MRF::query()
            ->select(self::LIST_SELECT)
            ->forPoList();

        $status = $request->filled('status') ? strtolower((string) $request->status) : null;
        $includeCompleted = $request->boolean('include_completed') || $request->boolean('includeCompleted');
        $lifecycle = strtolower(trim((string) $request->input('lifecycle', '')));

        if ($status && $status !== 'all') {
            $query->withPoLifecycleStatus($status);
        } elseif ($lifecycle === 'historical' || $lifecycle === 'completed') {
            $query->withPoLifecycleStatus('completed');
        } elseif (! $includeCompleted && $lifecycle !== 'all') {
            // Active PO table: ongoing procurement only (exclude completed/closed by default).
            $query->where(function ($q) {
                $q->where(function ($active) {
                    $active->whereNull('grn_completed')
                        ->orWhere('grn_completed', false);
                })->where(function ($active) {
                    $active->whereNull('status')
                        ->orWhereRaw('LOWER(status) != ?', ['completed']);
                })->where(function ($active) {
                    $active->whereNull('workflow_state')
                        ->orWhereNotIn('workflow_state', MRF::poCompletedWorkflowStates());
                })->whereNull('force_closed_at');
            });
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            if ($search !== '') {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                $contains = '%'.$escaped.'%';
                $query->where(function ($q) use ($contains) {
                    $q->where('mrf_id', SqlDialect::like(), $contains)
                        ->orWhere('formatted_id', SqlDialect::like(), $contains)
                        ->orWhere('po_number', SqlDialect::like(), $contains)
                        ->orWhere('linked_po_id', SqlDialect::like(), $contains)
                        ->orWhere('title', SqlDialect::like(), $contains)
                        ->orWhere('requester_name', SqlDialect::like(), $contains)
                        ->orWhereHas('selectedVendor', function ($vq) use ($contains) {
                            $vq->where('name', SqlDialect::like(), $contains)
                                ->orWhere('vendor_id', SqlDialect::like(), $contains);
                        });
                });
            }
        }

        $vendorIdFilter = trim((string) ($request->input('vendor_id') ?? $request->input('vendorId') ?? ''));
        if ($vendorIdFilter !== '') {
            $query->whereHas('selectedVendor', function ($vq) use ($vendorIdFilter) {
                $vq->where('vendor_id', $vendorIdFilter)
                    ->orWhere('id', is_numeric($vendorIdFilter) ? (int) $vendorIdFilter : 0);
            });
        }

        $sortBy = (string) $request->input('sort_by', $request->input('sortBy', 'updated_at'));
        $allowedSort = ['updated_at', 'created_at', 'po_number', 'po_generated_at', 'po_draft_saved_at', 'title'];
        if (! in_array($sortBy, $allowedSort, true)) {
            $sortBy = 'updated_at';
        }

        $direction = strtolower((string) $request->input('sort_direction', $request->input('sortOrder', 'desc')));
        if (! in_array($direction, ['asc', 'desc'], true)) {
            $direction = 'desc';
        }

        return $query->orderBy($sortBy, $direction);
    }

    /**
     * @return array<string, mixed>
     */
    public function mapListRow(MRF $mrf): array
    {
        $vendor = $mrf->relationLoaded('selectedVendor') ? $mrf->selectedVendor : null;
        $poNumber = $mrf->effectivePoNumber();
        $presented = WorkflowStateService::presentedSignatureState(
            $mrf->status,
            $mrf->workflow_state,
            $mrf->signed_po_url,
            $mrf->po_signed_at,
        );

        return array_merge($mrf->poOriginApiFields(), $mrf->poDraftApiFields(), $mrf->poRevisionApiFields(), [
            'id' => $mrf->mrf_id,
            'numericId' => $mrf->id,
            'formattedId' => $mrf->formatted_id,
            'po_number' => $poNumber,
            'poNumber' => $poNumber,
            'title' => $mrf->title,
            'status' => $presented['status'],
            'workflowState' => $presented['workflow_state'],
            'workflow_state' => $presented['workflow_state'],
            'signedPoUrl' => $mrf->signed_po_url,
            'signed_po_url' => $mrf->signed_po_url,
            'poSignedAt' => $mrf->po_signed_at?->toIso8601String(),
            'po_signed_at' => $mrf->po_signed_at?->toIso8601String(),
            'currentStage' => $mrf->current_stage,
            'estimatedCost' => $mrf->estimated_cost !== null ? (float) $mrf->estimated_cost : null,
            'currency' => PurchaseOrderCurrency::normalize($mrf->currency),
            'requesterName' => $mrf->requester_name,
            'department' => $mrf->department,
            'vendor' => $vendor ? [
                'id' => $vendor->vendor_id,
                'name' => $vendor->name,
            ] : null,
            'poGeneratedAt' => $mrf->po_generated_at?->toIso8601String(),
            'createdAt' => $mrf->created_at?->toIso8601String(),
            'updatedAt' => $mrf->updated_at?->toIso8601String(),
        ], \App\Support\ExecutiveCommandCentreFields::apiFields($mrf));
    }

    public function findForEdit(string $id): ?MRF
    {
        return MRF::query()
            ->select(self::EDIT_SELECT)
            ->where(function ($query) use ($id) {
                $query->where('formatted_id', $id)
                    ->orWhere('mrf_id', $id)
                    ->orWhere('po_number', $id)
                    ->orWhere('linked_po_id', $id);

                if (is_numeric($id)) {
                    $query->orWhere('id', (int) $id);
                }
            })
            ->with([
                'items:id,mrf_id,item_name,description,specifications,quantity,unit,unit_price,total_price,budget_amount,quoted_amount,tax_rate',
                'priceComparisons:id,purchase_order_id,vendor_id,item_description,unit_price,quantity,total_price,is_selected,selection_reason,tax_rate',
                'priceComparisons.vendor:id,vendor_id,name,email,phone,address,contact_person',
                'selectedVendor:id,vendor_id,name,email,phone,address,contact_person,contact_person_email',
                'paymentSchedule.milestones',
            ])
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    public function mapEditPayload(MRF $mrf): array
    {
        $paymentMilestones = $this->paymentScheduleService->paymentMilestonesForMrf($mrf);

        $poNumber = $mrf->effectivePoNumber();
        $presented = WorkflowStateService::presentedSignatureState(
            $mrf->status,
            $mrf->workflow_state,
            $mrf->signed_po_url,
            $mrf->po_signed_at,
        );

        return array_merge($mrf->poOriginApiFields(), $mrf->poDraftApiFields(), $mrf->poRevisionApiFields(), $mrf->currencyApiFields(), [
            'id' => $mrf->mrf_id,
            'numericId' => $mrf->id,
            'formattedId' => $mrf->formatted_id,
            'po_number' => $poNumber,
            'poNumber' => $poNumber,
            'title' => $mrf->title,
            'category' => $mrf->category,
            'contractType' => $mrf->contract_type,
            'status' => $presented['status'],
            'workflowState' => $presented['workflow_state'],
            'workflow_state' => $presented['workflow_state'],
            'currentStage' => $mrf->current_stage,
            'estimatedCost' => $mrf->estimated_cost !== null ? (float) $mrf->estimated_cost : null,
            'shipToAddress' => $mrf->ship_to_address,
            'taxRate' => $mrf->tax_rate !== null ? (float) $mrf->tax_rate : 0,
            'taxAmount' => $mrf->tax_amount !== null ? (float) $mrf->tax_amount : 0,
            'taxMode' => $mrf->tax_mode,
            'discountType' => $mrf->discount_type,
            'discountValue' => $mrf->discount_value !== null ? (float) $mrf->discount_value : null,
            'discountAmount' => $mrf->discount_amount !== null ? (float) $mrf->discount_amount : null,
            'customTerms' => $mrf->custom_terms,
            'poTermsMode' => $mrf->po_terms_mode,
            'poSpecialTerms' => $mrf->po_special_terms,
            'invoiceSubmissionEmail' => $mrf->invoice_submission_email,
            'invoiceSubmissionCc' => $mrf->invoice_submission_cc,
            'requesterName' => $mrf->requester_name,
            'department' => $mrf->department,
            'selectedVendor' => $mrf->selectedVendor ? [
                'id' => $mrf->selectedVendor->vendor_id,
                'name' => $mrf->selectedVendor->name,
                'email' => $mrf->selectedVendor->email,
                'phone' => $mrf->selectedVendor->phone,
                'address' => $mrf->selectedVendor->address,
            ] : null,
            'items' => $mrf->items->map(fn ($item) => [
                'id' => $item->id,
                'itemName' => $item->item_name,
                'description' => $item->description,
                'specifications' => $item->specifications,
                'quantity' => (float) $item->quantity,
                'unit' => $item->unit,
                'unitPrice' => $item->unit_price !== null ? (float) $item->unit_price : null,
                'totalPrice' => $item->total_price !== null ? (float) $item->total_price : null,
                'budgetAmount' => $item->budget_amount !== null ? (float) $item->budget_amount : null,
                'quotedAmount' => $item->quoted_amount !== null ? (float) $item->quoted_amount : null,
                'taxRate' => $item->tax_rate !== null ? (float) $item->tax_rate : null,
            ])->values(),
            'suppliers' => $mrf->priceComparisons->map(fn ($row) => [
                'id' => $row->id,
                'vendorId' => $row->vendor?->vendor_id,
                'vendorName' => $row->vendor?->name,
                'itemDescription' => $row->item_description,
                'unitPrice' => (float) $row->unit_price,
                'quantity' => (float) $row->quantity,
                'totalPrice' => (float) $row->total_price,
                'isSelected' => (bool) $row->is_selected,
                'selectionReason' => $row->selection_reason,
                'taxRate' => $row->tax_rate !== null ? (float) $row->tax_rate : null,
            ])->values(),
            'paymentMilestones' => $paymentMilestones,
            'expectedDeliveryDate' => $mrf->expected_delivery_date?->format('Y-m-d'),
            'expected_delivery_date' => $mrf->expected_delivery_date?->format('Y-m-d'),
            'paymentTerms' => $mrf->po_payment_terms,
            'po_payment_terms' => $mrf->po_payment_terms,
            'remarks' => $mrf->remarks,
            'notes' => $mrf->remarks,
            'poGeneratedAt' => $mrf->po_generated_at?->toIso8601String(),
            'unsignedPoUrl' => $mrf->freshUnsignedPoStreamUrl() ?? $mrf->unsigned_po_url,
            'signedPoUrl' => $mrf->signed_po_url,
        ], \App\Support\ExecutiveCommandCentreFields::apiFields($mrf));
    }

    /**
     * Fast-create a PO-backed MRF shell (no PDF, no notifications).
     *
     * @param  array<string, mixed>  $validated
     */
    public function createDraft(User $user, array $validated): MRF
    {
        return DB::transaction(function () use ($user, $validated) {
            $mrfId = MRF::generateMRFId($validated['contractType'] ?? 'emerald');
            $formattedId = $this->formattedIdGenerator->generate('MRF', [
                'contract_type' => $validated['contractType'] ?? 'emerald',
                'department' => $validated['department'] ?? $user->department,
                'category' => $validated['category'] ?? null,
                'created_at' => now(),
            ]);

            $mrf = MRF::create([
                'mrf_id' => $mrfId,
                'formatted_id' => $formattedId,
                'title' => $validated['title'],
                'category' => $validated['category'],
                'contract_type' => $validated['contractType'] ?? 'emerald',
                'urgency' => $validated['urgency'] ?? 'Medium',
                'description' => $validated['description'] ?? $validated['title'],
                'quantity' => $validated['quantity'] ?? '1',
                'estimated_cost' => $validated['estimatedCost'] ?? null,
                'currency' => PurchaseOrderCurrency::normalize($validated['currency'] ?? null),
                'justification' => $validated['justification']
                    ?? 'Manual PO created without RFQ — vendor and pricing captured directly on the purchase order.',
                'requester_id' => $user->id,
                'requester_name' => $user->name,
                'department' => $validated['department'] ?? $user->department,
                'date' => now(),
                'status' => 'procurement',
                'current_stage' => 'procurement',
                'workflow_state' => WorkflowStateService::STATE_PROCUREMENT_REVIEW,
                'source' => 'po_generated',
                'is_po_linked' => true,
                'po_draft_saved_at' => now(),
                'tax_rate' => $validated['taxRate'] ?? 0,
                'tax_amount' => $validated['taxAmount'] ?? 0,
                'tax_mode' => PoTaxCalculator::normaliseMode($validated['taxMode'] ?? null),
                'discount_type' => PoTaxCalculator::discount($validated['discountType'] ?? null, $validated['discountValue'] ?? null)['type'] ?? null,
                'discount_value' => PoTaxCalculator::discount($validated['discountType'] ?? null, $validated['discountValue'] ?? null)['value'] ?? null,
                'ship_to_address' => $validated['shipToAddress'] ?? null,
                'procurement_manager_id' => $user->id,
            ]);

            $mrf->update(['linked_po_id' => $mrf->mrf_id]);

            if (! empty($validated['items'])) {
                $this->lineItemBudgetService->syncMrfItems($mrf, $validated['items']);
                if (PoTaxCalculator::isPerLine($mrf->tax_mode)) {
                    $mrf->load('items');
                    $calc = PoTaxCalculator::forLines(
                        $mrf->items->toArray(),
                        PoTaxCalculator::MODE_PER_LINE,
                        discount: PoTaxCalculator::discountFromModel($mrf),
                    );
                    $mrf->update([
                        'tax_amount' => $calc['tax'],
                        'discount_amount' => $calc['discount_type'] ? $calc['discount'] : null,
                    ]);
                }
            }

            return $mrf->fresh();
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function updateDraft(MRF $mrf, array $validated): MRF
    {
        return DB::transaction(function () use ($mrf, $validated): MRF {
            $update = [];

            foreach ([
                'title' => 'title',
                'category' => 'category',
                'description' => 'description',
                'quantity' => 'quantity',
                'department' => 'department',
                'shipToAddress' => 'ship_to_address',
                'customTerms' => 'custom_terms',
                'poTermsMode' => 'po_terms_mode',
                'poSpecialTerms' => 'po_special_terms',
                'invoiceSubmissionEmail' => 'invoice_submission_email',
                'invoiceSubmissionCc' => 'invoice_submission_cc',
                'poNumber' => 'po_number',
                'remarks' => 'remarks',
                'notes' => 'remarks',
                'paymentTerms' => 'po_payment_terms',
                'poPaymentTerms' => 'po_payment_terms',
            ] as $input => $column) {
                if (array_key_exists($input, $validated)) {
                    $update[$column] = $validated[$input];
                }
            }

            if (array_key_exists('estimatedCost', $validated)) {
                $update['estimated_cost'] = $validated['estimatedCost'];
            }

            if (array_key_exists('currency', $validated)) {
                $update['currency'] = PurchaseOrderCurrency::normalize($validated['currency']);
            }

            if (array_key_exists('taxRate', $validated)) {
                $update['tax_rate'] = $validated['taxRate'];
            }

            if (array_key_exists('taxAmount', $validated)) {
                $update['tax_amount'] = $validated['taxAmount'];
            }

            if (array_key_exists('taxMode', $validated)) {
                $update['tax_mode'] = PoTaxCalculator::normaliseMode($validated['taxMode']);
            }

            // PO discount (before VAT). An empty discountType clears it.
            if (array_key_exists('discountType', $validated)) {
                $discount = PoTaxCalculator::discount($validated['discountType'], $validated['discountValue'] ?? null);
                $update['discount_type'] = $discount['type'] ?? null;
                $update['discount_value'] = $discount['value'] ?? null;
                if ($discount === null) {
                    $update['discount_amount'] = null;
                }
            }

            if (array_key_exists('selectedVendorId', $validated) && filled($validated['selectedVendorId'])) {
                $vendorId = $validated['selectedVendorId'];
                $vendor = Vendor::query()
                    ->where('vendor_id', $vendorId)
                    ->when(is_numeric($vendorId), fn ($q) => $q->orWhere('id', (int) $vendorId))
                    ->first();
                if ($vendor) {
                    $update['selected_vendor_id'] = $vendor->id;
                }
            }

            if (array_key_exists('expectedDeliveryDate', $validated)) {
                $update['expected_delivery_date'] = $validated['expectedDeliveryDate'] ?: null;
            }

            $isRevision = strtolower((string) ($mrf->status ?? '')) === WorkflowStateService::STATE_PENDING_REVISION
                || ($mrf->workflow_state ?? null) === WorkflowStateService::STATE_PENDING_REVISION;

            if ($update !== []) {
                if (! $isRevision) {
                    $update['po_draft_saved_at'] = now();
                }
                $mrf->update($update);
            }

            if (! empty($validated['items'])) {
                $validated['items'] = $this->preserveExistingLineItemDetails($mrf, $validated['items']);
                $this->lineItemBudgetService->syncMrfItems($mrf, $validated['items']);
                $mrf->load('items');
                $itemTotal = (float) $mrf->items->sum(function ($item) {
                    if ($item->total_price !== null) {
                        return (float) $item->total_price;
                    }

                    return (float) ($item->unit_price ?? 0) * (float) ($item->quantity ?? 0);
                });
                $tax = (float) ($mrf->tax_amount ?? 0);
                $discount = PoTaxCalculator::discountFromModel($mrf);
                $discountAmount = PoTaxCalculator::discountAmount($itemTotal, $discount);
                $total = $itemTotal - $discountAmount + $tax;
                $taxUpdate = ['discount_amount' => $discount ? $discountAmount : null];
                if (PoTaxCalculator::isPerLine($mrf->tax_mode)) {
                    $calc = PoTaxCalculator::forLines($mrf->items->toArray(), PoTaxCalculator::MODE_PER_LINE, discount: $discount);
                    $total = $calc['total'];
                    $taxUpdate['tax_amount'] = $calc['tax'];
                    $taxUpdate['discount_amount'] = $discount ? $calc['discount'] : null;
                }
                if ($total > 0) {
                    $mrf->update(array_merge($taxUpdate, [
                        'estimated_cost' => $total,
                        'po_value' => $total,
                    ]));
                }
            }

            return $mrf->fresh();
        });
    }

    /**
     * Price-comparison rows historically carry a combined description. Keep the
     * authoritative concise name and existing technical details for an MRF update.
     *
     * @param  array<int, array<string, mixed>>  $lineItems
     * @return array<int, array<string, mixed>>
     */
    private function preserveExistingLineItemDetails(MRF $mrf, array $lineItems): array
    {
        $existingItems = $mrf->items()->orderBy('id')->get();

        return array_values(array_map(function (array $lineItem, int $index) use ($existingItems): array {
            $existing = $existingItems->get($index);
            if (! $existing) {
                return $lineItem;
            }

            $incomingName = trim((string) ($lineItem['item_name'] ?? $lineItem['itemName'] ?? ''));
            $lineItem['item_name'] = (string) $existing->item_name;
            $lineItem['itemName'] = (string) $existing->item_name;

            if (trim((string) ($lineItem['description'] ?? '')) === ''
                || trim((string) ($lineItem['description'] ?? '')) === $incomingName) {
                $lineItem['description'] = $existing->description;
            }
            if (trim((string) ($lineItem['specifications'] ?? '')) === '') {
                $lineItem['specifications'] = $existing->specifications;
            }

            return $lineItem;
        }, $lineItems, array_keys($lineItems)));
    }
}
