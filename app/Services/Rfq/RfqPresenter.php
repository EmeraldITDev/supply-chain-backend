<?php

namespace App\Services\Rfq;

use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\RFQ;
use App\Models\RFQItem;
use App\Models\RfqAward;
use App\Models\RfqRevision;
use App\Models\User;
use App\Models\Vendor;
use App\Services\QuotationAttachmentService;
use App\Services\RfqAttachmentService;
use App\Support\RfqRoles;

/**
 * API payloads for the multi-line RFQ module (camelCase).
 */
class RfqPresenter
{
    public function __construct(
        private readonly RfqAttachmentService $rfqAttachments,
        private readonly QuotationAttachmentService $quotationAttachments,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(RFQ $rfq): array
    {
        $rfq->loadMissing(['creator:id,name,email,department', 'items:id,rfq_id,currency']);

        return [
            'id' => $rfq->rfq_id,
            'formattedId' => $rfq->formatted_id ?: $rfq->rfq_id,
            'title' => $rfq->title,
            'department' => $rfq->department,
            'contractType' => $rfq->contract_type,
            'state' => $rfq->workflow_state,
            'version' => (int) $rfq->version,
            'quotationDeadline' => $rfq->quotation_deadline_at?->toIso8601String(),
            'deadlinePassed' => $rfq->deadlinePassed(),
            'lineCount' => $rfq->items->count(),
            'currencies' => $rfq->items->pluck('currency')->filter()->unique()->values()->all(),
            'vendorCount' => (int) ($rfq->vendors_count ?? $rfq->vendors()->count()),
            'quotationCount' => (int) ($rfq->quotations_count ?? $rfq->quotations()->count()),
            'createdBy' => $rfq->creator ? ['id' => $rfq->creator->id, 'name' => $rfq->creator->name] : null,
            'createdAt' => $rfq->created_at?->toIso8601String(),
            'submittedAt' => $rfq->submitted_at?->toIso8601String(),
            'approvedAt' => $rfq->approved_at?->toIso8601String(),
            'issuedAt' => $rfq->issued_at?->toIso8601String(),
            'updatedAt' => $rfq->updated_at?->toIso8601String(),
        ];
    }

    /**
     * RFQ document fields from the Emerald template (shared by workspace and vendor views).
     *
     * @return array<string, mixed>
     */
    public function documentFields(RFQ $rfq): array
    {
        $rfq->loadMissing('creator:id,name,email,department');

        return [
            'incoterm' => $rfq->incoterm,
            'quoteValidityDays' => $rfq->quote_validity_days,
            'requester' => [
                'name' => $rfq->creator?->name,
                'email' => $rfq->creator?->email,
                'phone' => $rfq->requester_phone,
            ],
            'requesterPhone' => $rfq->requester_phone,
            'customFields' => array_values($rfq->custom_fields ?? []),
            'lineCustomColumns' => array_values($rfq->line_custom_columns ?? []),
        ];
    }

    /**
     * Full consolidated-workspace payload.
     *
     * @return array<string, mixed>
     */
    public function detail(RFQ $rfq, User $viewer): array
    {
        $rfq->load([
            'creator:id,name,email,department',
            'items.assignedVendors.users:id,vendor_id',
            'vendors.users:id,vendor_id',
            'quotations.items',
            'quotations.vendor.users:id,vendor_id',
            'quotations.recorder:id,name',
            'awards.vendor:id,vendor_id,name',
            'awards.purchaseOrder:id,mrf_id,formatted_id,po_number,workflow_state,currency,po_type,selected_vendor_id',
            'revisions.actor:id,name',
            'generatedPurchaseOrders:id,mrf_id,formatted_id,po_number,workflow_state,currency,po_type,selected_vendor_id,source_rfq_id,title',
            'generatedPurchaseOrders.selectedVendor:id,vendor_id,name',
        ]);

        $quotations = $rfq->quotations;
        $cheapest = $this->cheapestByLine($quotations);

        return [
            ...$this->summary($rfq),
            ...$this->documentFields($rfq),
            'description' => $rfq->description,
            'paymentTerms' => $rfq->payment_terms,
            'deliveryTerms' => $rfq->delivery_terms,
            'termsAndConditions' => $rfq->terms_and_conditions,
            'notes' => $rfq->notes,
            'attachments' => $this->rfqAttachments->hydrateSupportingDocuments($rfq->supporting_documents),
            'rejectionReason' => $rfq->rejection_reason,
            'awardRejectionReason' => $rfq->award_rejection_reason,
            'cancellationReason' => $rfq->cancellation_reason,
            'cancelledAt' => $rfq->cancelled_at?->toIso8601String(),
            'awardSubmittedAt' => $rfq->award_submitted_at?->toIso8601String(),
            'awardApprovedAt' => $rfq->award_approved_at?->toIso8601String(),
            'lines' => $rfq->items->map(fn (RFQItem $item) => $this->line($item))->values()->all(),
            'dispatches' => $this->dispatches($rfq),
            'quotations' => $quotations->map(fn (Quotation $q) => $this->quotation($q, $cheapest))->values()->all(),
            'awards' => $rfq->awards
                ->where('status', '!=', RfqAward::STATUS_REJECTED)
                ->map(fn (RfqAward $a) => $this->award($a))->values()->all(),
            'purchaseOrders' => $rfq->generatedPurchaseOrders->map(fn ($mrf) => [
                'id' => $mrf->mrf_id,
                'formattedId' => $mrf->formatted_id ?: $mrf->mrf_id,
                'poNumber' => $mrf->po_number,
                'title' => $mrf->title,
                'state' => $mrf->workflow_state,
                'currency' => $mrf->currency,
                'poType' => $mrf->po_type,
                'vendor' => $mrf->selectedVendor ? [
                    'vendorId' => $mrf->selectedVendor->vendor_id,
                    'name' => $mrf->selectedVendor->name,
                ] : null,
            ])->values()->all(),
            'revisions' => $rfq->revisions->map(fn (RfqRevision $r) => [
                'id' => $r->id,
                'version' => $r->version,
                'action' => $r->action,
                'reason' => $r->reason,
                'snapshot' => $r->snapshot,
                'actor' => $r->actor ? ['id' => $r->actor->id, 'name' => $r->actor->name] : null,
                'createdAt' => $r->created_at?->toIso8601String(),
            ])->values()->all(),
            'permissions' => $this->permissions($rfq, $viewer),
        ];
    }

    /**
     * What a vendor sees in the portal: only their assigned lines and their own quotation.
     *
     * @return array<string, mixed>
     */
    public function vendorView(RFQ $rfq, Vendor $vendor): array
    {
        $rfq->loadMissing(['items.vendorAssignments']);
        $pivot = $rfq->vendors()->whereKey($vendor->id)->first()?->pivot;
        $quotation = $rfq->quotations()->where('vendor_id', $vendor->id)->with(['items', 'vendor'])->first();

        $lines = $rfq->items
            ->filter(fn (RFQItem $item) => $item->vendorAssignments->contains('vendor_id', $vendor->id))
            ->map(fn (RFQItem $item) => [
                'id' => $item->id,
                'lineNo' => $item->line_no,
                'lineType' => $item->line_type,
                'category' => $item->category,
                'itemName' => $item->item_name,
                'description' => $item->description,
                'quantity' => (int) $item->quantity,
                'unit' => $item->unit,
                'specifications' => $item->specifications,
                'currency' => $item->currency,
                'partNumber' => $item->part_number,
                'customValues' => (object) ($item->custom_values ?? []),
            ])->values()->all();

        $open = $rfq->workflow_state === RFQ::STATE_ISSUED && ! $rfq->deadlinePassed();

        return [
            'id' => $rfq->rfq_id,
            'rfqType' => RFQ::TYPE_MULTI_LINE,
            'formattedId' => $rfq->formatted_id ?: $rfq->rfq_id,
            'title' => $rfq->title,
            'description' => $rfq->description,
            'department' => $rfq->department,
            'state' => $rfq->workflow_state,
            'quotationDeadline' => $rfq->quotation_deadline_at?->toIso8601String(),
            'deadline' => $rfq->deadline?->format('Y-m-d'),
            'deadlinePassed' => $rfq->deadlinePassed(),
            'canQuote' => $open,
            'canDecline' => $open && $quotation === null && empty($pivot?->declined_at),
            ...$this->documentFields($rfq),
            'issuedAt' => $rfq->issued_at?->toIso8601String(),
            'paymentTerms' => $rfq->payment_terms,
            'deliveryTerms' => $rfq->delivery_terms,
            'termsAndConditions' => $rfq->terms_and_conditions,
            'notes' => $rfq->notes,
            'attachments' => $this->rfqAttachments->hydrateSupportingDocuments($rfq->supporting_documents),
            'lines' => $lines,
            'sentAt' => $this->iso($pivot?->sent_at),
            'viewedAt' => $this->iso($pivot?->viewed_at),
            'declinedAt' => $this->iso($pivot?->declined_at),
            'declineReason' => $pivot?->decline_reason,
            'hasSubmittedQuote' => $quotation !== null,
            // Vendor-facing: no internal staff identity, no cross-vendor comparison flags.
            'myQuotation' => $quotation ? $this->vendorQuotation($quotation) : null,
            'createdAt' => $rfq->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function vendor(Vendor $vendor): array
    {
        return [
            'id' => $vendor->id,
            'vendorId' => $vendor->vendor_id,
            'name' => $vendor->name,
            'email' => $vendor->email,
            'phone' => $vendor->phone,
            'isUnregistered' => $vendor->isUnregistered(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function line(RFQItem $item): array
    {
        return [
            'id' => $item->id,
            'lineNo' => $item->line_no,
            'lineType' => $item->line_type,
            'category' => $item->category,
            'itemName' => $item->item_name,
            'description' => $item->description,
            'quantity' => (int) $item->quantity,
            'unit' => $item->unit,
            'specifications' => $item->specifications,
            'currency' => $item->currency,
            'partNumber' => $item->part_number,
            'customValues' => (object) ($item->custom_values ?? []),
            'awardStatus' => $item->award_status,
            'noAwardReason' => $item->no_award_reason,
            'vendors' => $item->relationLoaded('assignedVendors')
                ? $item->assignedVendors->map(fn (Vendor $v) => [
                    ...$this->vendor($v),
                    'addedAfterIssue' => (bool) $v->pivot->added_after_issue,
                ])->values()->all()
                : [],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function dispatches(RFQ $rfq): array
    {
        $linesByVendor = [];
        foreach ($rfq->items as $item) {
            foreach ($item->assignedVendors as $vendor) {
                $linesByVendor[$vendor->id][] = $item->id;
            }
        }

        $quotedVendorIds = $rfq->quotations->pluck('vendor_id')->map(fn ($id) => (int) $id)->all();

        return $rfq->vendors->map(fn (Vendor $vendor) => [
            ...$this->vendor($vendor),
            'lineIds' => $linesByVendor[$vendor->id] ?? [],
            'emailStatus' => $vendor->pivot->email_status,
            'emailError' => $vendor->pivot->email_error,
            'sendCount' => (int) $vendor->pivot->send_count,
            'sentAt' => $this->iso($vendor->pivot->sent_at),
            'lastSentAt' => $this->iso($vendor->pivot->last_sent_at),
            'viewedAt' => $this->iso($vendor->pivot->viewed_at),
            'quoted' => in_array((int) $vendor->id, $quotedVendorIds, true),
            'respondedAt' => $this->iso($vendor->pivot->responded_at),
            'declinedAt' => $this->iso($vendor->pivot->declined_at),
            'declineReason' => $vendor->pivot->decline_reason,
        ])->values()->all();
    }

    /**
     * @param  array<int, int>  $cheapest  rfq_item_id => quotation_item id
     * @return array<string, mixed>
     */
    private function vendorQuotation(Quotation $q): array
    {
        $data = $this->quotation($q);
        unset($data['recordedBy']);
        $data['items'] = array_map(function (array $item) {
            unset($item['isCheapest']);

            return $item;
        }, $data['items']);

        return $data;
    }

    public function quotation(Quotation $q, array $cheapest = []): array
    {
        return [
            'id' => $q->quotation_id,
            'vendor' => $q->vendor ? $this->vendor($q->vendor) : ['name' => $q->vendor_name],
            'source' => $q->source ?? Quotation::SOURCE_PORTAL,
            'isLate' => (bool) $q->is_late,
            'lateReason' => $q->late_reason,
            'validUntil' => $q->valid_until?->toDateString(),
            'notes' => $q->notes,
            'document' => $q->document
                ? ($this->quotationAttachments->hydrateAttachments([$q->document])[0] ?? null)
                : null,
            'submittedAt' => $q->submitted_at?->toIso8601String(),
            'recordedBy' => $q->recorder ? ['id' => $q->recorder->id, 'name' => $q->recorder->name] : null,
            'items' => $q->items->map(fn (QuotationItem $i) => [
                'id' => $i->id,
                'rfqItemId' => $i->rfq_item_id,
                'unitPrice' => (float) $i->unit_price,
                'quantity' => (int) $i->quantity,
                'subtotal' => (float) $i->total_price,
                'vatRate' => (float) $i->vat_rate,
                'vatAmount' => (float) $i->vat_amount,
                'total' => round((float) $i->total_price + (float) $i->vat_amount, 2),
                'currency' => $i->currency,
                'leadTimeDays' => $i->lead_time_days,
                'remarks' => $i->remarks,
                'isCheapest' => isset($cheapest[$i->rfq_item_id]) && $cheapest[$i->rfq_item_id] === $i->id,
            ])->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function award(RfqAward $a): array
    {
        return [
            'id' => $a->id,
            'rfqItemId' => $a->rfq_item_id,
            'quotationItemId' => $a->quotation_item_id,
            'vendor' => $a->vendor ? ['vendorId' => $a->vendor->vendor_id, 'name' => $a->vendor->name] : null,
            'unitPrice' => (float) $a->unit_price,
            'vatRate' => (float) $a->vat_rate,
            'total' => (float) $a->total,
            'currency' => $a->currency,
            'isCheapest' => (bool) $a->is_cheapest,
            'reason' => $a->reason,
            'status' => $a->status,
            'awardedAt' => $a->awarded_at?->toIso8601String(),
            'approvedAt' => $a->approved_at?->toIso8601String(),
            'purchaseOrder' => $a->purchaseOrder ? [
                'id' => $a->purchaseOrder->mrf_id,
                'formattedId' => $a->purchaseOrder->formatted_id ?: $a->purchaseOrder->mrf_id,
                'poNumber' => $a->purchaseOrder->po_number,
            ] : null,
        ];
    }

    /**
     * Cheapest VAT-inclusive quote per line.
     *
     * @param  iterable<Quotation>  $quotations
     * @return array<int, int> rfq_item_id => quotation_items.id
     */
    public function cheapestByLine(iterable $quotations): array
    {
        $best = [];
        foreach ($quotations as $quotation) {
            foreach ($quotation->items as $item) {
                if ($item->rfq_item_id === null) {
                    continue;
                }
                $total = (float) $item->total_price + (float) $item->vat_amount;
                $key = (int) $item->rfq_item_id;
                if (! isset($best[$key]) || $total < $best[$key]['total']) {
                    $best[$key] = ['total' => $total, 'id' => (int) $item->id];
                }
            }
        }

        return array_map(fn ($b) => $b['id'], $best);
    }

    /**
     * @return array<string, bool>
     */
    public function permissions(RFQ $rfq, User $user): array
    {
        $state = $rfq->workflow_state;
        $isCreator = RfqRoles::isCreatorOf($user, $rfq);
        $isReviewer = RfqRoles::isReviewer($user);
        $editable = in_array($state, [RFQ::STATE_DRAFT, RFQ::STATE_REJECTED], true);

        return [
            'canEdit' => $isCreator && $editable,
            'canSubmit' => $isCreator && $editable,
            'canCancel' => ($isCreator && in_array($state, [RFQ::STATE_DRAFT, RFQ::STATE_REJECTED, RFQ::STATE_PENDING_REVIEW], true))
                || ($isReviewer && in_array($state, [RFQ::STATE_PENDING_REVIEW, RFQ::STATE_APPROVED, RFQ::STATE_ISSUED, RFQ::STATE_AWARD_PENDING_APPROVAL], true)),
            'canReview' => $isReviewer && $state === RFQ::STATE_PENDING_REVIEW,
            'canAssignVendors' => $isReviewer && in_array($state, [RFQ::STATE_PENDING_REVIEW, RFQ::STATE_APPROVED], true),
            // A reviewer's own RFQ is approved on submit (no separate review).
            'submitApproves' => $isCreator && $isReviewer,
            'canIssue' => $isReviewer && $state === RFQ::STATE_APPROVED,
            'canManageDispatch' => $isReviewer && $state === RFQ::STATE_ISSUED,
            'canRecordOffline' => $isReviewer && $state === RFQ::STATE_ISSUED,
            'canAward' => $isReviewer && $state === RFQ::STATE_ISSUED,
            'canApproveAward' => RfqRoles::isScd($user) && $state === RFQ::STATE_AWARD_PENDING_APPROVAL,
            'isReviewer' => $isReviewer,
            'isScd' => RfqRoles::isScd($user),
            'isCreator' => $isCreator,
        ];
    }

    private function iso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return \Illuminate\Support\Carbon::parse($value)->toIso8601String();
    }
}
