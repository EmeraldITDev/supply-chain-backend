<?php

namespace App\Services\Rfq;

use App\Models\MRF;
use App\Models\RFQ;
use App\Models\RfqAward;
use App\Models\User;
use App\Models\Vendor;
use App\Services\PurchaseOrderService;
use App\Support\PoTaxCalculator;
use Illuminate\Support\Collection;

/**
 * Turns approved per-line awards into PO-backed MRF drafts: one per
 * vendor × currency × line type (Material → goods PO, Service → services PO).
 * Drafts continue on the existing PO draft screen (generate, sign, GRN, payment).
 */
class RfqPoDraftService
{
    public function __construct(private readonly PurchaseOrderService $purchaseOrders)
    {
    }

    /**
     * @param  Collection<int, RfqAward>  $awards  approved awards (with item + quotationItem loaded)
     * @return list<MRF>
     */
    public function createDrafts(RFQ $rfq, Collection $awards, User $approver): array
    {
        $rfq->loadMissing('creator');
        $rfqNumber = $rfq->formatted_id ?: $rfq->rfq_id;
        $created = [];

        $groups = $awards->groupBy(fn (RfqAward $a) => implode('|', [
            $a->vendor_id,
            strtoupper((string) $a->currency),
            $a->item->line_type ?: 'material',
        ]));

        foreach ($groups as $group) {
            /** @var RfqAward $first */
            $first = $group->first();
            /** @var Vendor $vendor */
            $vendor = Vendor::query()->findOrFail($first->vendor_id);
            $lineType = $first->item->line_type ?: 'material';
            $typeLabel = $lineType === 'service' ? 'Services' : 'Goods';

            $items = $group->map(fn (RfqAward $a) => [
                'itemName' => $a->item->item_name,
                'description' => $a->item->description,
                'quantity' => (int) $a->item->quantity,
                'unit' => $a->item->unit,
                'unit_price' => (float) $a->unit_price,
                'specifications' => $a->item->specifications,
                'tax_rate' => (float) $a->vat_rate,
            ])->values()->all();

            $subtotal = (float) $group->sum(fn (RfqAward $a) => (float) $a->unit_price * (int) $a->item->quantity);
            $total = (float) $group->sum(fn (RfqAward $a) => (float) $a->total);
            $maxLead = (int) $group->max(fn (RfqAward $a) => (int) ($a->quotationItem?->lead_time_days ?? 0));

            $mrf = $this->purchaseOrders->createDraft($approver, [
                'title' => mb_substr("{$rfq->title} — {$vendor->name} ({$typeLabel})", 0, 255),
                'category' => $first->item->category ?: ($rfq->category ?: 'Others'),
                'contractType' => $rfq->contract_type ?: 'emerald',
                'department' => $rfq->department,
                'currency' => $first->currency,
                'description' => "Generated from RFQ {$rfqNumber} ({$rfq->title}).",
                'justification' => "Awarded on RFQ {$rfqNumber}. Approved by {$approver->name}.",
                'quantity' => (string) count($items),
                'estimatedCost' => $total,
                'taxMode' => PoTaxCalculator::MODE_PER_LINE,
                'items' => $items,
            ]);

            $mrf->update([
                'selected_vendor_id' => $vendor->id,
                'source_rfq_id' => $rfq->id,
                'po_type' => $lineType === 'service' ? 'services' : 'goods',
                'po_payment_terms' => $rfq->payment_terms,
                'estimated_cost' => $total,
                'po_value' => $total > 0 ? $total : $subtotal,
                'expected_delivery_date' => $maxLead > 0 ? now()->addDays($maxLead)->toDateString() : null,
                'requester_id' => $rfq->creator?->id ?? $mrf->requester_id,
                'requester_name' => $rfq->creator?->name ?? $mrf->requester_name,
                'rfq_issued_at' => $rfq->issued_at,
                'quotation_received_at' => $first->quotation?->submitted_at,
            ]);

            RfqAward::query()->whereIn('id', $group->pluck('id'))->update(['mrf_id' => $mrf->id]);
            $created[] = $mrf->fresh();
        }

        return $created;
    }
}
