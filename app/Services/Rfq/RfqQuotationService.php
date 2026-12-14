<?php

namespace App\Services\Rfq;

use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\RFQ;
use App\Models\RFQItem;
use App\Models\User;
use App\Models\Vendor;
use App\Services\QuotationAttachmentService;
use App\Services\ScmAuditService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Quotations on multi-line RFQs: one quotation per vendor per RFQ, priced per
 * assigned line in that line's currency. Online (vendor portal) or offline
 * (recorded by PM/SCD). Partial quotes allowed; at least one line must be priced.
 */
class RfqQuotationService
{
    public function __construct(
        private readonly RfqLifecycleService $lifecycle,
        private readonly QuotationAttachmentService $attachments,
        private readonly RfqNotifier $notifier,
        private readonly ScmAuditService $audit,
    ) {
    }

    /**
     * Vendor submits / revises their own quotation in the portal.
     *
     * @param  array<string, mixed>  $input  lines[], validUntil, notes
     */
    public function submitFromPortal(RFQ $rfq, Vendor $vendor, User $portalUser, array $input, ?UploadedFile $document): Quotation
    {
        $this->lifecycle->assertMultiLine($rfq);
        $this->assertInvited($rfq, $vendor);

        if ($rfq->workflow_state !== RFQ::STATE_ISSUED) {
            throw RfqWorkflowException::invalidState('This RFQ is no longer accepting quotations.');
        }

        if ($rfq->deadlinePassed()) {
            throw RfqWorkflowException::invalidState('The quotation deadline has passed.');
        }

        $quotation = $this->save($rfq, $vendor, $input, $document, Quotation::SOURCE_PORTAL, null, false, null);

        $this->audit->record('rfq_quotation_submitted', 'RFQ', $rfq->rfq_id, $portalUser, "Quotation submitted by {$vendor->name}", [
            'quotation_id' => $quotation->quotation_id,
        ]);
        $this->notifier->quotationReceived($rfq, $vendor->name, false);

        return $quotation;
    }

    /**
     * PM / SCD records a quotation received offline (email, hard copy, etc.).
     *
     * @param  array<string, mixed>  $input  lines[], validUntil, notes, lateReason
     */
    public function recordOffline(RFQ $rfq, Vendor $vendor, User $recorder, array $input, ?UploadedFile $document): Quotation
    {
        $this->lifecycle->assertMultiLine($rfq);
        $this->lifecycle->assertReviewer($recorder);
        $this->assertInvited($rfq, $vendor);

        if ($rfq->workflow_state !== RFQ::STATE_ISSUED) {
            throw RfqWorkflowException::invalidState('Offline quotations can only be recorded while the RFQ is out with vendors.');
        }

        $isLate = $rfq->deadlinePassed();
        $lateReason = trim((string) ($input['lateReason'] ?? ''));
        if ($isLate && $lateReason === '') {
            throw RfqWorkflowException::validation(
                'This quotation is after the deadline. Give a reason for accepting it late.',
                ['lateReason' => ['A late reason is required after the deadline.']],
            );
        }

        $quotation = $this->save($rfq, $vendor, $input, $document, Quotation::SOURCE_OFFLINE, $recorder, $isLate, $isLate ? $lateReason : null);

        $this->audit->record('rfq_offline_quotation_recorded', 'RFQ', $rfq->rfq_id, $recorder, "Offline quotation recorded for {$vendor->name}", [
            'quotation_id' => $quotation->quotation_id,
            'is_late' => $isLate,
        ]);
        $this->notifier->quotationReceived($rfq, $vendor->name, true);

        return $quotation;
    }

    public function decline(RFQ $rfq, Vendor $vendor, User $portalUser, ?string $reason): void
    {
        $this->lifecycle->assertMultiLine($rfq);
        $this->assertInvited($rfq, $vendor);

        if ($rfq->workflow_state !== RFQ::STATE_ISSUED) {
            throw RfqWorkflowException::invalidState('This RFQ is no longer open.');
        }

        if ($rfq->quotations()->where('vendor_id', $vendor->id)->exists()) {
            throw RfqWorkflowException::invalidState('You have already submitted a quotation for this RFQ.');
        }

        $reason = $reason !== null ? trim($reason) : null;
        $rfq->vendors()->updateExistingPivot($vendor->id, [
            'declined_at' => now(),
            'decline_reason' => $reason ?: null,
            'responded' => true,
            'responded_at' => now(),
        ]);

        $this->audit->record('rfq_vendor_declined', 'RFQ', $rfq->rfq_id, $portalUser, "{$vendor->name} declined to quote", ['reason' => $reason]);
        $this->notifier->vendorDeclined($rfq, $vendor->name, $reason);
    }

    /**
     * Lines assigned to this vendor.
     *
     * @return \Illuminate\Support\Collection<int, RFQItem>
     */
    public function assignedLines(RFQ $rfq, Vendor $vendor)
    {
        $rfq->loadMissing('items.vendorAssignments');

        return $rfq->items
            ->filter(fn (RFQItem $item) => $item->vendorAssignments->contains('vendor_id', $vendor->id))
            ->values();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function save(
        RFQ $rfq,
        Vendor $vendor,
        array $input,
        ?UploadedFile $document,
        string $source,
        ?User $recorder,
        bool $isLate,
        ?string $lateReason,
    ): Quotation {
        $assigned = $this->assignedLines($rfq, $vendor)->keyBy('id');
        $priced = [];
        $seen = [];

        foreach ((array) ($input['lines'] ?? []) as $index => $line) {
            $itemId = (int) ($line['rfqItemId'] ?? 0);
            /** @var RFQItem|null $item */
            $item = $assigned->get($itemId);
            if (! $item) {
                throw RfqWorkflowException::validation("Line {$itemId} is not assigned to this vendor.", ["lines.{$index}.rfqItemId" => ['Not assigned to this vendor.']]);
            }
            if (isset($seen[$itemId])) {
                throw RfqWorkflowException::validation("{$item->item_name} appears more than once.", ["lines.{$index}.rfqItemId" => ['Duplicate line.']]);
            }
            $seen[$itemId] = true;

            if (! empty($line['notQuoting'])) {
                continue;
            }

            if (! isset($line['unitPrice']) || $line['unitPrice'] === '' || ! is_numeric($line['unitPrice']) || (float) $line['unitPrice'] < 0) {
                throw RfqWorkflowException::validation("Enter a unit price for {$item->item_name}, or mark it as not quoting.", ["lines.{$index}.unitPrice" => ['Unit price is required.']]);
            }

            if (isset($line['currency']) && strtoupper((string) $line['currency']) !== strtoupper((string) $item->currency)) {
                throw RfqWorkflowException::validation("{$item->item_name} must be quoted in {$item->currency}.", ["lines.{$index}.currency" => ["Must be {$item->currency}."]]);
            }

            $vatRate = (float) ($line['vatRate'] ?? 0);
            if ($vatRate < 0 || $vatRate > 100) {
                throw RfqWorkflowException::validation('VAT must be between 0 and 100%.', ["lines.{$index}.vatRate" => ['VAT must be between 0 and 100.']]);
            }

            $unitPrice = round((float) $line['unitPrice'], 2);
            $subtotal = round($unitPrice * (int) $item->quantity, 2);
            $vatAmount = round($subtotal * $vatRate / 100, 2);
            $leadTime = isset($line['leadTimeDays']) && $line['leadTimeDays'] !== '' ? max(0, (int) $line['leadTimeDays']) : null;

            $priced[] = [
                'item' => $item,
                'unit_price' => $unitPrice,
                'subtotal' => $subtotal,
                'vat_rate' => $vatRate,
                'vat_amount' => $vatAmount,
                'lead_time_days' => $leadTime,
                'remarks' => isset($line['remarks']) ? trim((string) $line['remarks']) ?: null : null,
            ];
        }

        if ($priced === []) {
            throw RfqWorkflowException::validation('Price at least one line item.', ['lines' => ['Price at least one line item.']]);
        }

        $validUntil = ! empty($input['validUntil']) ? Carbon::parse($input['validUntil'])->startOfDay() : null;
        if ($validUntil !== null && $validUntil->isPast() && ! $validUntil->isToday()) {
            throw RfqWorkflowException::validation('Quotation validity must be today or later.', ['validUntil' => ['Must be today or later.']]);
        }

        $storedDocument = null;
        if ($document) {
            $storedDocument = $this->attachments->storeUploadedAttachments([$document], [
                'rfq_id' => $rfq->rfq_id,
                'vendor_name' => $vendor->name,
                'vendor_id' => $vendor->vendor_id,
            ])[0] ?? null;
        }

        return DB::transaction(function () use ($rfq, $vendor, $input, $priced, $validUntil, $storedDocument, $source, $recorder, $isLate, $lateReason) {
            $total = array_sum(array_map(fn ($p) => $p['subtotal'] + $p['vat_amount'], $priced));
            $maxLead = max(array_map(fn ($p) => (int) ($p['lead_time_days'] ?? 0), $priced));
            $currency = $priced[0]['item']->currency ?: 'NGN';

            $existing = Quotation::query()->where('rfq_id', $rfq->id)->where('vendor_id', $vendor->id)->first();

            $attributes = [
                'vendor_name' => $vendor->name,
                'total_amount' => $total,
                'price' => $total,
                'currency' => $currency,
                'delivery_days' => $maxLead ?: null,
                'delivery_date' => now()->addDays($maxLead)->toDateString(),
                'validity_days' => $validUntil ? max(0, (int) now()->startOfDay()->diffInDays($validUntil)) : 30,
                'valid_until' => $validUntil?->toDateString(),
                'notes' => isset($input['notes']) ? trim((string) $input['notes']) ?: null : null,
                'payment_terms' => $input['paymentTerms'] ?? null,
                'status' => 'Pending',
                'review_status' => 'pending',
                'submitted_at' => now(),
                'source' => $source,
                'recorded_by' => $recorder?->id,
                'is_late' => $isLate,
                'late_reason' => $lateReason,
            ];

            if ($storedDocument !== null) {
                $attributes['document'] = $storedDocument;
            }

            if ($existing) {
                $existing->update($attributes);
                $existing->items()->delete();
                $quotation = $existing;
            } else {
                $quotation = Quotation::create([
                    'quotation_id' => Quotation::generateQuotationId(),
                    'rfq_id' => $rfq->id,
                    'vendor_id' => $vendor->id,
                    ...$attributes,
                ]);
            }

            foreach ($priced as $p) {
                /** @var RFQItem $item */
                $item = $p['item'];
                QuotationItem::create([
                    'quotation_id' => $quotation->id,
                    'rfq_item_id' => $item->id,
                    'item_name' => $item->item_name,
                    'description' => $item->description,
                    'quantity' => (int) $item->quantity,
                    'unit' => $item->unit,
                    'unit_price' => $p['unit_price'],
                    'total_price' => $p['subtotal'],
                    'specifications' => $item->specifications,
                    'currency' => $item->currency,
                    'vat_rate' => $p['vat_rate'],
                    'vat_amount' => $p['vat_amount'],
                    'lead_time_days' => $p['lead_time_days'],
                    'remarks' => $p['remarks'],
                ]);
            }

            $rfq->vendors()->updateExistingPivot($vendor->id, [
                'responded' => true,
                'responded_at' => now(),
                'declined_at' => null,
                'decline_reason' => null,
            ]);

            return $quotation->fresh(['items']);
        });
    }

    private function assertInvited(RFQ $rfq, Vendor $vendor): void
    {
        if (! $rfq->vendors()->whereKey($vendor->id)->exists()) {
            throw RfqWorkflowException::forbidden('This vendor was not invited to quote on this RFQ.');
        }
    }
}
