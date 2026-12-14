<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\RFQ;
use App\Models\Vendor;
use App\Services\PaymentScheduleService;
use App\Services\QuotationAttachmentService;
use App\Support\ProcurementOperationalRoles;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class QuotationController extends Controller
{
    /**
     * Get all quotations
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $query = Quotation::with(['rfq.mrf.paymentSchedule.milestones', 'vendor', 'approver']);

        // If user is a vendor, only show their quotations
        $isVendor = false;
        $vendor = null;
        if ($user && ($user->scmRole() === 'vendor' || (method_exists($user, 'hasRole') && $user->hasRole('vendor')))) {
            $isVendor = true;
            // Get vendor from user
            if ($user->vendor_id) {
                $vendor = Vendor::find($user->vendor_id);
            }
            if (!$vendor) {
                $vendor = Vendor::where('email', $user->email)->first();
            }
            if ($vendor) {
                $query->where('vendor_id', $vendor->id);
            } else {
                // Vendor user but no vendor record - return empty
                return response()->json([
                    'success' => true,
                    'data' => []
                ]);
            }
        }

        // Filter by vendor (for non-vendor users)
        if (!$isVendor && $request->has('vendorId')) {
            $vendor = Vendor::where('vendor_id', $request->vendorId)->first();
            if ($vendor) {
                $query->where('vendor_id', $vendor->id);
            }
        }

        // Filter by RFQ
        if ($request->has('rfqId')) {
            $rfq = RFQ::where('rfq_id', $request->rfqId)->first();
            if ($rfq) {
                $query->where('rfq_id', $rfq->id);
            }
        }

        // Filter by status
        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        $perPage = (int) $request->get('per_page', 50);
        $perPage = min($perPage, 200); // Cap at 200 to prevent abuse
        $quotations = $query->with('items')->orderBy('created_at', 'desc')->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $quotations->map(fn ($quotation) => $this->serializeQuotationForApi($quotation)),
        ]);
    }

    /**
     * GET /api/quotations/rfq/{rfqId} — flat quotation list for an RFQ (PM fallback).
     */
    public function byRfq(string $rfqId)
    {
        $rfq = RFQ::query()
            ->where('rfq_id', $rfqId)
            ->orWhere('id', is_numeric($rfqId) ? (int) $rfqId : -1)
            ->first();

        if (! $rfq) {
            return response()->json([
                'success' => false,
                'error' => 'RFQ not found',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $quotations = Quotation::query()
            ->where('rfq_id', $rfq->id)
            ->with(['rfq.mrf.paymentSchedule.milestones', 'vendor', 'items'])
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $quotations->map(fn (Quotation $quotation) => $this->serializeQuotationForApi($quotation))->values(),
            'rfq' => [
                'id' => $rfq->rfq_id,
                'deadline' => $rfq->deadline?->format('Y-m-d'),
            ],
        ]);
    }

    /**
     * GET /api/quotations/{id}
     */
    public function show(string $id)
    {
        $quotation = Quotation::query()
            ->where('quotation_id', $id)
            ->with(['rfq.mrf.paymentSchedule.milestones', 'vendor', 'items', 'approver'])
            ->first();

        if (! $quotation) {
            return response()->json([
                'success' => false,
                'error' => 'Quotation not found',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $this->serializeQuotationForApi($quotation),
        ]);
    }

    /**
     * PUT /api/quotations/{id}/evaluation — PM internal notes + score.
     */
    public function saveEvaluation(Request $request, string $id)
    {
        $user = $request->user();

        if (! ProcurementOperationalRoles::allows($user)) {
            return response()->json([
                'success' => false,
                'error' => 'Only procurement managers or supply chain directors can save quotation evaluations',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        $quotation = Quotation::query()
            ->where('quotation_id', $id)
            ->with(['rfq.mrf', 'vendor'])
            ->first();

        if (! $quotation) {
            return response()->json([
                'success' => false,
                'error' => 'Quotation not found',
                'code' => 'NOT_FOUND',
            ], 404);
        }
        if ($legacyGuard = \App\Support\LegacyRfqGuard::forQuotation($quotation)) {
            return $legacyGuard;
        }

        if ($request->has('evaluationNotes') && ! $request->has('evaluation_notes')) {
            $request->merge(['evaluation_notes' => $request->input('evaluationNotes')]);
        }
        if ($request->has('evaluationScore') && ! $request->has('evaluation_score')) {
            $request->merge(['evaluation_score' => $request->input('evaluationScore')]);
        }

        $validator = Validator::make($request->all(), [
            'evaluation_notes' => 'nullable|string|max:5000',
            'evaluation_score' => 'nullable|numeric|min:0|max:10',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        $updates = ['evaluation_updated_at' => now()];
        $score = $quotation->evaluation_score;

        if ($request->has('evaluation_notes') || $request->has('evaluationNotes')) {
            $updates['evaluation_notes'] = $request->input('evaluation_notes');
        }

        if ($request->has('evaluation_score') || $request->has('evaluationScore')) {
            $rawScore = $request->input('evaluation_score');
            if ($rawScore === null || $rawScore === '') {
                $score = null;
                $updates['evaluation_score'] = null;
            } else {
                $score = round((float) $rawScore, 1);
                $halfStep = abs(($score * 2) - round($score * 2)) < 0.001;
                if (! $halfStep) {
                    return response()->json([
                        'success' => false,
                        'error' => 'evaluation_score must be in 0.5 increments between 0 and 10',
                        'code' => 'VALIDATION_ERROR',
                    ], 422);
                }
                $updates['evaluation_score'] = $score;
            }
        }

        $quotation->update($updates);

        $quotation->refresh()->load(['rfq.mrf.paymentSchedule.milestones', 'vendor', 'items']);

        $mrf = $quotation->rfq?->mrf;
        $notesPreview = $quotation->evaluation_notes !== null && $quotation->evaluation_notes !== ''
            ? mb_substr((string) $quotation->evaluation_notes, 0, 120)
            : null;

        try {
            Activity::create([
                'type' => 'quotation.evaluation_saved',
                'title' => 'Quotation evaluation saved',
                'description' => sprintf(
                    'Evaluation saved for quotation %s%s',
                    $quotation->quotation_id,
                    $score !== null ? " (score {$score})" : ''
                ),
                'user_id' => $user->id,
                'user_name' => $user->name,
                'entity_type' => $mrf ? 'mrf' : 'quotation',
                'entity_id' => $mrf?->mrf_id ?? $quotation->quotation_id,
                'status' => 'saved',
                'metadata' => [
                    'actor_id' => $user->id,
                    'quotation_id' => $quotation->quotation_id,
                    'score' => $score,
                    'notes_preview' => $notesPreview,
                ],
            ]);
        } catch (\Throwable $e) {
            \Log::warning('Failed to log quotation evaluation activity', [
                'quotation_id' => $quotation->quotation_id,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Quotation evaluation saved',
            'data' => $this->serializeQuotationForApi($quotation),
            'quotation' => $this->serializeQuotationForApi($quotation),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeQuotationForApi(Quotation $quotation): array
    {
        $quotation->loadMissing(['rfq', 'vendor', 'items']);

        $deliveryDays = $quotation->delivery_days;

        if ($deliveryDays === null && $quotation->delivery_date) {
            $deliveryDays = now()->startOfDay()->diffInDays(
                \Carbon\Carbon::parse($quotation->delivery_date)->startOfDay(),
                false
            );

            if ($deliveryDays < 0) {
                $deliveryDays = 0;
            }
        }

        $deliveryDays = (int) $deliveryDays;

        $submittedDate = $quotation->submitted_at ?? $quotation->created_at;
        $createdAt = $quotation->created_at;

        return array_merge([
            'id' => $quotation->quotation_id,
            'rfqId' => $quotation->rfq ? $quotation->rfq->rfq_id : null,
            'rfq_id' => $quotation->rfq ? $quotation->rfq->rfq_id : null,
            'vendorId' => $quotation->vendor ? $quotation->vendor->vendor_id : null,
            'vendor_id' => $quotation->vendor ? $quotation->vendor->vendor_id : null,
            'vendorName' => $quotation->vendor_name,
            'vendor_name' => $quotation->vendor_name,
            'price' => (string) ($quotation->price ?? $quotation->total_amount),
            'totalAmount' => (float) $quotation->total_amount,
            'total_amount' => (float) $quotation->total_amount,
            'total_order_value' => (float) $quotation->total_amount,
            'totalOrderValue' => (float) $quotation->total_amount,
            'currency' => $quotation->currency ?? 'NGN',
            'delivery_days' => $deliveryDays,
            'deliveryDays' => $deliveryDays,
            'delivery_date' => $quotation->delivery_date ? $quotation->delivery_date->format('Y-m-d') : null,
            'deliveryDate' => $quotation->delivery_date ? $quotation->delivery_date->format('Y-m-d') : null,
            'payment_terms' => $quotation->payment_terms ?? null,
            'paymentTerms' => $quotation->payment_terms ?? null,
            'payment_terms_text' => $quotation->payment_terms ?? null,
            'paymentSchedule' => $this->paymentSchedulePayload($quotation),
            'payment_schedule' => $this->paymentSchedulePayload($quotation),
            'validity_days' => $quotation->validity_days ?? null,
            'validityDays' => $quotation->validity_days ?? null,
            'warranty_period' => $quotation->warranty_period ?? null,
            'warrantyPeriod' => $quotation->warranty_period ?? null,
            'submitted_date' => $submittedDate ? $submittedDate->toIso8601String() : null,
            'submittedDate' => $submittedDate ? $submittedDate->toIso8601String() : null,
            'submitted_at' => $submittedDate ? $submittedDate->toIso8601String() : null,
            'created_at' => $createdAt ? $createdAt->toIso8601String() : null,
            'createdAt' => $createdAt ? $createdAt->toIso8601String() : null,
            'status' => $quotation->status ?? 'Pending',
            'reviewStatus' => $quotation->review_status ?? 'pending',
            'review_status' => $quotation->review_status ?? 'pending',
            'notes' => $quotation->notes ?? null,
            'remarks' => $quotation->approval_remarks ?? $quotation->notes ?? null,
            'rejectionReason' => $quotation->rejection_reason ?? null,
            'rejection_reason' => $quotation->rejection_reason ?? null,
            'revisionNotes' => $quotation->revision_notes ?? null,
            'revision_notes' => $quotation->revision_notes ?? null,
            'approvalRemarks' => $quotation->approval_remarks ?? null,
            'approval_remarks' => $quotation->approval_remarks ?? null,
            'attachments' => app(QuotationAttachmentService::class)->hydrateAttachments($this->normalizeAttachments($quotation->attachments)),
            'items' => $quotation->items->map(function ($item) {
                return [
                    'id' => $item->id,
                    'item_name' => $item->item_name,
                    'name' => $item->item_name,
                    'description' => $item->description ?? '',
                    'quantity' => $item->quantity,
                    'unit' => $item->unit ?? 'unit',
                    'unit_price' => (float) $item->unit_price,
                    'unitPrice' => (float) $item->unit_price,
                    'total_price' => (float) $item->total_price,
                    'totalPrice' => (float) $item->total_price,
                    'specifications' => $item->specifications ?? '',
                ];
            }),
        ], $quotation->evaluationApiFields());
    }

    /**
     * @return list<mixed>
     */
    private function normalizeAttachments(mixed $attachments): array
    {
        if ($attachments === null || $attachments === '' || $attachments === []) {
            return [];
        }

        if (is_string($attachments)) {
            return [$attachments];
        }

        if (! is_array($attachments)) {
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

            if (! is_array($a)) {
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
    }

    /**
     * Submit quotation (vendor only)
     */
    public function store(Request $request)
    {
        // Normalize items field: if it's a single object instead of array, wrap it
        $data = $request->all();
        if (isset($data['items']) && !is_array($data['items'])) {
            $data['items'] = [$data['items']];
        }

        $validator = Validator::make($data, [
            'rfqId' => 'required|exists:r_f_q_s,rfq_id',
            'vendorId' => 'required|exists:vendors,vendor_id',
            'vendorName' => 'required|string|max:255',
            'price' => 'required|numeric|min:0',
            'deliveryDate' => 'required|date',
            'notes' => 'nullable|string',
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

        $rfq = RFQ::where('rfq_id', $request->rfqId)->first();
        $vendor = Vendor::where('vendor_id', $request->vendorId)->first();
        if ($legacyGuard = \App\Support\LegacyRfqGuard::forRfq($rfq)) {
            return $legacyGuard;
        }

        if (!$rfq || !$vendor) {
            return response()->json([
                'success' => false,
                'error' => 'RFQ or Vendor not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        // Check if RFQ is still open
        if ($rfq->status !== 'Open') {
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
        $calculatedTotal = $request->price;
        if ($request->has('items') && is_array($request->items) && count($request->items) > 0) {
            $itemsTotal = 0;
            foreach ($request->items as $item) {
                $unitPrice = $item['unitPrice'] ?? $item['unit_price'] ?? 0;
                $quantity = $item['quantity'] ?? 1;
                $itemTotal = $item['totalPrice'] ?? $item['total_price'] ?? ($unitPrice * $quantity);
                $itemsTotal += $itemTotal;
            }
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
                $existing->update([
                    'vendor_name' => $request->vendorName,
                    'price' => $request->price,
                    'total_amount' => $calculatedTotal,
                    'delivery_date' => $request->deliveryDate,
                    'notes' => $request->notes,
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
        $quotation = Quotation::create([
            'quotation_id' => Quotation::generateQuotationId(),
            'rfq_id' => $rfq->id,
            'vendor_id' => $vendor->id,
            'vendor_name' => $request->vendorName,
            'price' => $request->price,
            'total_amount' => $calculatedTotal,
            'currency' => 'NGN', // Default currency
            'delivery_date' => $request->deliveryDate,
            'delivery_days' => $request->deliveryDays,
            'payment_terms' => $request->paymentTerms ?? $request->payment_terms,
            'warranty_period' => $request->warrantyPeriod ?? $request->warranty_period,
            'validity_days' => 30, // Default validity period
            'notes' => $request->notes,
            'status' => 'Pending',
            'review_status' => 'pending',
            'submitted_at' => now(),
        ]);
        }

        // Stamp first quotation received time on the parent MRF (procurement cycle metrics)
        $mrfForTimestamp = $rfq->mrf_id
            ? ($rfq->relationLoaded('mrf') ? $rfq->mrf : \App\Models\MRF::find($rfq->mrf_id))
            : null;
        if ($mrfForTimestamp && empty($mrfForTimestamp->quotation_received_at)) {
            $mrfForTimestamp->forceFill(['quotation_received_at' => now()])->save();
        }

        // Handle quotation items if provided
        if ($request->has('items') && is_array($request->items) && count($request->items) > 0) {
            foreach ($request->items as $itemData) {
                // Try to get item name from request first
                $itemName = $itemData['itemName'] ?? $itemData['name'] ?? null;

                // If item name not provided, try to get it from the linked RFQ item
                $rfqItemId = $itemData['rfqItemId'] ?? $itemData['rfq_item_id'] ?? null;
                if (!$itemName && $rfqItemId) {
                    $rfqItem = \App\Models\RFQItem::find($rfqItemId);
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

        // Load items for response
        $quotation->load('items');

        return response()->json([
            'id' => $quotation->quotation_id,
            'rfqId' => $rfq->rfq_id,
            'vendorId' => $vendor->vendor_id,
            'vendorName' => $quotation->vendor_name,
            'price' => (float) $quotation->price,
            'totalAmount' => (float) $quotation->total_amount,
            'deliveryDate' => $quotation->delivery_date->format('Y-m-d'),
            'notes' => $quotation->notes,
            'status' => $quotation->status,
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
        ], 201);
    }

    /**
     * Approve quotation
     */
    public function approve(Request $request, $id)
    {
        $user = $request->user();

        if (! ProcurementOperationalRoles::allows($user)) {
            return response()->json([
                'success' => false,
                'error' => 'Insufficient permissions',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        $quotation = Quotation::where('quotation_id', $id)->first();
        if ($legacyGuard = \App\Support\LegacyRfqGuard::forQuotation($quotation)) {
            return $legacyGuard;
        }

        if (!$quotation) {
            return response()->json([
                'success' => false,
                'error' => 'Quotation not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'remarks' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR'
            ], 422);
        }

        $quotation->update([
            'status' => 'Approved',
            'approved_by' => $user->id,
            'approved_at' => now(),
            'approval_remarks' => $request->remarks,
        ]);

        // Log activity
        try {
            Activity::create([
                'type' => 'quotation_approved',
                'title' => 'Quotation Approved',
                'description' => "Quotation {$quotation->quotation_id} was approved by {$user->name}",
                'user_id' => $user->id,
                'user_name' => $user->name,
                'entity_type' => 'quotation',
                'entity_id' => $quotation->quotation_id,
                'status' => 'approved',
            ]);
        } catch (\Exception $e) {
            \Log::warning('Failed to log quotation approval activity', ['error' => $e->getMessage()]);
        }

        // Close the RFQ
        $quotation->rfq->update(['status' => 'Awarded']);

        return response()->json([
            'success' => true,
            'message' => 'Quotation approved successfully',
            'quotation' => [
                'id' => $quotation->quotation_id,
                'status' => $quotation->status,
                'approvalRemarks' => $quotation->approval_remarks,
            ]
        ]);
    }

    /**
     * Reject quotation (Procurement Manager)
     * Rejected quotations are removed from active/visible quotations but remain accessible for historical tracking
     */
    public function reject(Request $request, $id)
    {
        $user = $request->user();

        if (! ProcurementOperationalRoles::allows($user)) {
            return response()->json([
                'success' => false,
                'error' => 'Only procurement managers or supply chain directors can reject quotations',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        $quotation = Quotation::where('quotation_id', $id)
            ->with(['rfq.mrf', 'vendor'])
            ->first();
        if ($legacyGuard = \App\Support\LegacyRfqGuard::forQuotation($quotation)) {
            return $legacyGuard;
        }

        if (!$quotation) {
            return response()->json([
                'success' => false,
                'error' => 'Quotation not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        // Check if quotation can be rejected (not already approved or selected)
        if ($quotation->status === 'Approved' || $quotation->review_status === 'approved') {
            return response()->json([
                'success' => false,
                'error' => 'Cannot reject an approved quotation',
                'code' => 'VALIDATION_ERROR'
            ], 422);
        }

        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|min:10',
            'comments' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR'
            ], 422);
        }

        // Update quotation status
        $quotation->update([
            'status' => 'Rejected',
            'review_status' => 'rejected',
            'rejection_reason' => $request->reason,
            'revision_notes' => $request->comments ?? null,
            'reviewed_by' => $user->id,
            'reviewed_at' => now(),
        ]);

        // Log activity
        try {
            Activity::create([
                'type' => 'quotation_rejected',
                'title' => 'Quotation Rejected',
                'description' => "Quotation {$quotation->quotation_id} was rejected by {$user->name}. Reason: {$request->reason}",
                'user_id' => $user->id,
                'user_name' => $user->name,
                'entity_type' => 'quotation',
                'entity_id' => $quotation->quotation_id,
                'status' => 'rejected',
            ]);
        } catch (\Exception $e) {
            \Log::warning('Failed to log quotation rejection activity', ['error' => $e->getMessage()]);
        }

        // Log rejection for audit purposes
        \Log::info('Quotation rejected by procurement manager', [
            'quotation_id' => $quotation->quotation_id,
            'rfq_id' => $quotation->rfq ? $quotation->rfq->rfq_id : null,
            'mrf_id' => $quotation->rfq && $quotation->rfq->mrf ? $quotation->rfq->mrf->mrf_id : null,
            'vendor_id' => $quotation->vendor ? $quotation->vendor->vendor_id : null,
            'vendor_name' => $quotation->vendor_name,
            'rejected_by' => $user->id,
            'rejected_by_name' => $user->name,
            'rejection_reason' => $request->reason,
            'rejected_at' => now()->toIso8601String(),
        ]);

        // Send notification to vendor
        try {
            if ($quotation->vendor) {
                $quotation->vendor->notifyNow(new \App\Notifications\QuotationStatusUpdatedNotification(
                    $quotation,
                    'rejected',
                    "Your quotation has been rejected. Reason: {$request->reason}"
                ));
            }
        } catch (\Exception $e) {
            \Log::warning('Failed to send rejection notification to vendor', [
                'quotation_id' => $quotation->quotation_id,
                'error' => $e->getMessage()
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Quotation rejected successfully. It has been removed from active quotations but remains accessible for historical tracking.',
            'data' => [
                'id' => $quotation->quotation_id,
                'status' => $quotation->status,
                'reviewStatus' => $quotation->review_status,
                'rejectionReason' => $quotation->rejection_reason,
                'revisionNotes' => $quotation->revision_notes,
                'reviewedBy' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                ],
                'reviewedAt' => $quotation->reviewed_at->toIso8601String(),
            ]
        ]);
    }

    /**
     * Request revision of quotation
     */
    public function requestRevision(Request $request, $id)
    {
        $user = $request->user();

        if (! ProcurementOperationalRoles::allows($user)) {
            return response()->json([
                'success' => false,
                'error' => 'Unauthorized. Only Procurement Managers or Supply Chain Directors can request revisions.',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        $quotation = Quotation::where('quotation_id', $id)->first();
        if ($legacyGuard = \App\Support\LegacyRfqGuard::forQuotation($quotation)) {
            return $legacyGuard;
        }

        if (!$quotation) {
            return response()->json([
                'success' => false,
                'error' => 'Quotation not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'revisionNotes' => 'required|string',
            'deadline' => 'nullable|date',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR'
            ], 422);
        }

        $quotation->update([
            'review_status' => 'revision_requested',
            'revision_notes' => $request->revisionNotes,
            'reviewed_by' => $user->id,
            'reviewed_at' => now(),
        ]);

        // TODO: Send notification/email to vendor with revision request

        return response()->json([
            'success' => true,
            'message' => 'Revision requested from vendor',
            'data' => [
                'id' => $quotation->quotation_id,
                'reviewStatus' => $quotation->review_status,
                'revisionNotes' => $quotation->revision_notes,
                'reviewedAt' => $quotation->reviewed_at->toIso8601String(),
            ]
        ]);
    }

    /**
     * Delete/remove quotation (vendor only - can only delete their own quotations)
     */
    public function destroy(Request $request, $id)
    {
        $user = $request->user();

        // Verify user is a vendor - check both direct role field and Spatie roles
        $isVendor = false;
        if ($user->scmRole() === 'vendor') {
            $isVendor = true;
        } elseif (method_exists($user, 'hasRole') && $user->hasRole('vendor')) {
            $isVendor = true;
        }

        if (!$isVendor) {
            return response()->json([
                'success' => false,
                'error' => 'Only vendors can delete quotations',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        // Find quotation by quotation_id
        $quotation = Quotation::where('quotation_id', $id)->first();
        if ($legacyGuard = \App\Support\LegacyRfqGuard::forQuotation($quotation)) {
            return $legacyGuard;
        }

        if (!$quotation) {
            return response()->json([
                'success' => false,
                'error' => 'Quotation not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        // Get vendor from authenticated user
        $vendor = null;
        if ($user->vendor_id && method_exists($user, 'vendor')) {
            $vendor = $user->vendor;
        }
        if (!$vendor && $user->vendor_id) {
            $vendor = Vendor::find($user->vendor_id);
        }
        if (!$vendor) {
            $vendor = Vendor::where('email', $user->email)->first();
        }

        if (!$vendor) {
            return response()->json([
                'success' => false,
                'error' => 'Vendor profile not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        // Verify quotation belongs to this vendor
        if ($quotation->vendor_id !== $vendor->id) {
            return response()->json([
                'success' => false,
                'error' => 'You can only delete your own quotations',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        // Only allow deletion if quotation is still pending (not approved/rejected)
        // Vendors can't delete quotations that have been reviewed/approved by procurement
        if ($quotation->status === 'Approved') {
            return response()->json([
                'success' => false,
                'error' => 'Cannot delete an approved quotation. Please contact procurement to cancel it.',
                'code' => 'VALIDATION_ERROR'
            ], 422);
        }

        // Store quotation ID for response before deletion
        $quotationId = $quotation->quotation_id;
        $rfqId = $quotation->rfq ? $quotation->rfq->rfq_id : null;

        // Delete the quotation
        $quotation->delete();

        return response()->json([
            'success' => true,
            'message' => 'Quotation removed successfully',
            'data' => [
                'id' => $quotationId,
                'rfqId' => $rfqId,
            ]
        ]);
    }

    /**
     * Close quotation
     * Endpoint: POST /api/quotations/{id}/close
     */
    public function close(Request $request, $id)
    {
        $user = $request->user();

        if (! ProcurementOperationalRoles::allows($user)) {
            return response()->json([
                'success' => false,
                'error' => 'Unauthorized',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        $quotation = Quotation::where('quotation_id', $id)->first();
        if ($legacyGuard = \App\Support\LegacyRfqGuard::forQuotation($quotation)) {
            return $legacyGuard;
        }

        if (!$quotation) {
            return response()->json([
                'success' => false,
                'error' => 'Quotation not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        // Only allow closing submitted/pending quotations
        if (!in_array($quotation->status, ['submitted', 'Submitted', 'Pending', 'pending'])) {
            return response()->json([
                'success' => false,
                'error' => 'Only submitted quotations can be closed',
                'code' => 'VALIDATION_ERROR'
            ], 400);
        }

        $quotation->status = 'closed';
        $quotation->updated_at = now();
        $quotation->save();

        // Log activity
        Activity::create([
            'type' => 'quotation_closed',
            'title' => 'Quotation Closed',
            'description' => "Quotation {$quotation->quotation_id} was closed by {$user->name}",
            'user_id' => $user->id,
            'user_name' => $user->name,
            'entity_type' => 'quotation',
            'entity_id' => $quotation->quotation_id,
            'status' => 'closed'
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $quotation->quotation_id,
                'status' => $quotation->status,
                'updated_at' => $quotation->updated_at->toIso8601String(),
            ]
        ]);
    }

    /**
     * Reopen quotation
     * Endpoint: POST /api/quotations/{id}/reopen
     */
    public function reopen(Request $request, $id)
    {
        $user = $request->user();

        if (! ProcurementOperationalRoles::allows($user)) {
            return response()->json([
                'success' => false,
                'error' => 'Unauthorized',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        $quotation = Quotation::where('quotation_id', $id)->first();
        if ($legacyGuard = \App\Support\LegacyRfqGuard::forQuotation($quotation)) {
            return $legacyGuard;
        }

        if (!$quotation) {
            return response()->json([
                'success' => false,
                'error' => 'Quotation not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        // Only allow reopening closed quotations
        if ($quotation->status !== 'closed') {
            return response()->json([
                'success' => false,
                'error' => 'Only closed quotations can be reopened',
                'code' => 'VALIDATION_ERROR'
            ], 400);
        }

        $quotation->status = 'submitted';
        $quotation->updated_at = now();
        $quotation->save();

        // Log activity
        Activity::create([
            'type' => 'quotation_reopened',
            'title' => 'Quotation Reopened',
            'description' => "Quotation {$quotation->quotation_id} was reopened by {$user->name}",
            'user_id' => $user->id,
            'user_name' => $user->name,
            'entity_type' => 'quotation',
            'entity_id' => $quotation->quotation_id,
            'status' => 'submitted'
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $quotation->quotation_id,
                'status' => $quotation->status,
                'updated_at' => $quotation->updated_at->toIso8601String(),
            ]
        ]);
    }

    private function paymentSchedulePayload(Quotation $quotation): ?array
    {
        $mrf = $quotation->rfq?->mrf;

        if (! $mrf) {
            return null;
        }

        $schedule = app(PaymentScheduleService::class)->findForMrf($mrf);

        return $schedule ? app(PaymentScheduleService::class)->toApiArray($schedule) : null;
    }
}
