<?php

namespace App\Services\Rfq;

use App\Mail\RfqVendorMail;
use App\Models\Activity;
use App\Models\MRF;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\RFQ;
use App\Models\RFQItem;
use App\Models\RfqAward;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ScmAuditService;
use App\Support\RfqLinks;
use App\Support\RfqRoles;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Per-line award. A PM award goes to the SCD for approval; an SCD (or admin)
 * award is final. Final awards create PO drafts.
 */
class RfqAwardService
{
    private const PRICE_EPSILON = 0.005;

    public function __construct(
        private readonly RfqLifecycleService $lifecycle,
        private readonly RfqPoDraftService $poDrafts,
        private readonly RfqNotifier $notifier,
        private readonly ScmAuditService $audit,
    ) {
    }

    /**
     * @param  list<array{rfqItemId: int, quotationItemId?: int|null, noAward?: bool, reason?: string|null}>  $decisions
     * @return list<MRF> PO drafts created (empty when pending SCD approval)
     */
    public function submit(RFQ $rfq, User $user, array $decisions): array
    {
        $this->lifecycle->assertMultiLine($rfq);
        $this->lifecycle->assertReviewer($user);

        if ($rfq->workflow_state !== RFQ::STATE_ISSUED) {
            throw RfqWorkflowException::invalidState('Awards can only be made while the RFQ is out with vendors.');
        }

        $rfq->load(['items', 'quotations.items']);
        $items = $rfq->items->keyBy('id');
        $quoteItems = $rfq->quotations->flatMap(fn (Quotation $q) => $q->items)->keyBy('id');
        $minTotals = $this->minTotalsByLine($quoteItems);

        $seen = [];
        $rows = [];
        $noAward = [];
        $errors = [];

        foreach ($decisions as $index => $decision) {
            $itemId = (int) ($decision['rfqItemId'] ?? 0);
            /** @var RFQItem|null $item */
            $item = $items->get($itemId);
            if (! $item) {
                $errors["lines.{$index}.rfqItemId"] = ['Line item does not belong to this RFQ.'];

                continue;
            }
            if (isset($seen[$itemId])) {
                $errors["lines.{$index}.rfqItemId"] = ['Each line can only be decided once.'];

                continue;
            }
            $seen[$itemId] = true;
            $reason = trim((string) ($decision['reason'] ?? ''));

            if (! empty($decision['noAward'])) {
                if ($reason === '') {
                    $errors["lines.{$index}.reason"] = ["Give a reason for not awarding {$item->item_name}."];

                    continue;
                }
                $noAward[$itemId] = $reason;

                continue;
            }

            /** @var QuotationItem|null $qi */
            $qi = $quoteItems->get((int) ($decision['quotationItemId'] ?? 0));
            if (! $qi || (int) $qi->rfq_item_id !== $itemId) {
                $errors["lines.{$index}.quotationItemId"] = ["Choose a quotation for {$item->item_name}, or mark it as not awarded."];

                continue;
            }

            $total = round((float) $qi->total_price + (float) $qi->vat_amount, 2);
            $isCheapest = $total <= ($minTotals[$itemId] ?? $total) + self::PRICE_EPSILON;
            if (! $isCheapest && $reason === '') {
                $errors["lines.{$index}.reason"] = ["{$item->item_name}: give a reason for not choosing the lowest quote."];

                continue;
            }

            $quotation = $rfq->quotations->firstWhere('id', $qi->quotation_id);
            $rows[] = [
                'rfq_item_id' => $itemId,
                'quotation_id' => $qi->quotation_id,
                'quotation_item_id' => $qi->id,
                'vendor_id' => $quotation->vendor_id,
                'unit_price' => (float) $qi->unit_price,
                'vat_rate' => (float) $qi->vat_rate,
                'total' => $total,
                'currency' => $qi->currency ?: $item->currency,
                'is_cheapest' => $isCheapest,
                'reason' => $reason !== '' ? $reason : null,
            ];
        }

        $missing = $items->keys()->diff(array_keys($seen));
        if ($missing->isNotEmpty() && $errors === []) {
            $names = $items->only($missing->all())->pluck('item_name')->implode(', ');
            $errors['lines'] = ["Decide every line item (award or no award). Missing: {$names}"];
        }

        if ($errors !== []) {
            throw RfqWorkflowException::validation('Some award decisions need attention.', $errors);
        }

        $final = RfqRoles::isScd($user);

        DB::transaction(function () use ($rfq, $user, $rows, $noAward, $final) {
            // Replace any earlier, not-yet-approved decision.
            RfqAward::query()->where('rfq_id', $rfq->id)->where('status', RfqAward::STATUS_PENDING_APPROVAL)->delete();

            foreach ($rows as $row) {
                RfqAward::create([
                    'rfq_id' => $rfq->id,
                    ...$row,
                    'status' => RfqAward::STATUS_PENDING_APPROVAL,
                    'awarded_by' => $user->id,
                    'awarded_at' => now(),
                ]);
            }

            foreach ($rfq->items as $item) {
                $item->update([
                    'award_status' => RFQItem::AWARD_OPEN,
                    'no_award_reason' => $noAward[$item->id] ?? null,
                ]);
            }

            $rfq->update([
                'award_submitted_by' => $user->id,
                'award_submitted_at' => now(),
                'award_rejection_reason' => null,
                'workflow_state' => RFQ::STATE_AWARD_PENDING_APPROVAL,
            ]);

            $this->audit->record('rfq_award_submitted', 'RFQ', $rfq->rfq_id, $user, $final ? 'Award made (final)' : 'Award submitted for SCD approval', [
                'awards' => count($rows),
                'no_award' => count($noAward),
            ]);
        });

        if (! $final) {
            $this->activity($rfq, $user, 'rfq_award_submitted', 'RFQ award submitted for approval');
            $this->notifier->awardPendingApproval($rfq->fresh(), $user);

            return [];
        }

        return $this->approve($rfq->fresh(), $user);
    }

    /**
     * SCD approves the pending award → PO drafts are created.
     *
     * @return list<MRF>
     */
    public function approve(RFQ $rfq, User $user): array
    {
        $this->lifecycle->assertMultiLine($rfq);

        if (! RfqRoles::isScd($user)) {
            throw RfqWorkflowException::forbidden('Only the Supply Chain Director can approve RFQ awards.');
        }

        if ($rfq->workflow_state !== RFQ::STATE_AWARD_PENDING_APPROVAL) {
            throw RfqWorkflowException::invalidState('There is no award awaiting approval on this RFQ.');
        }

        $drafts = DB::transaction(function () use ($rfq, $user) {
            $awards = RfqAward::query()
                ->where('rfq_id', $rfq->id)
                ->where('status', RfqAward::STATUS_PENDING_APPROVAL)
                ->with(['item', 'quotationItem', 'quotation'])
                ->get();

            RfqAward::query()->whereIn('id', $awards->pluck('id'))->update([
                'status' => RfqAward::STATUS_APPROVED,
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]);

            $awardedItemIds = $awards->pluck('rfq_item_id')->all();
            RFQItem::query()->where('rfq_id', $rfq->id)->whereIn('id', $awardedItemIds ?: [0])
                ->update(['award_status' => RFQItem::AWARD_AWARDED, 'no_award_reason' => null]);
            RFQItem::query()->where('rfq_id', $rfq->id)->whereNotIn('id', $awardedItemIds ?: [0])
                ->update(['award_status' => RFQItem::AWARD_NONE]);

            $this->updateQuotationStatuses($rfq, $awards, $user);

            $drafts = $awards->isEmpty() ? [] : $this->poDrafts->createDrafts($rfq, $awards->fresh(['item', 'quotationItem', 'quotation']), $user);

            $rfq->update([
                'award_approved_by' => $user->id,
                'award_approved_at' => now(),
                'workflow_state' => $drafts === [] ? RFQ::STATE_AWARDED : RFQ::STATE_PO_CREATED,
                // Legacy status column: nothing awarded at all → Closed.
                'status' => $awards->isEmpty() ? 'Closed' : 'Awarded',
            ]);

            $this->audit->record('rfq_award_approved', 'RFQ', $rfq->rfq_id, $user, 'RFQ award approved', [
                'po_drafts' => collect($drafts)->pluck('mrf_id')->all(),
            ]);

            return $drafts;
        });

        $rfq->refresh();
        $this->activity($rfq, $user, 'rfq_awarded', 'RFQ awarded');
        $this->notifier->awardApproved($rfq, $user, count($drafts));
        $this->notifyWinningVendors($rfq);

        return $drafts;
    }

    public function reject(RFQ $rfq, User $user, string $reason): RFQ
    {
        $this->lifecycle->assertMultiLine($rfq);

        if (! RfqRoles::isScd($user)) {
            throw RfqWorkflowException::forbidden('Only the Supply Chain Director can reject RFQ awards.');
        }

        if ($rfq->workflow_state !== RFQ::STATE_AWARD_PENDING_APPROVAL) {
            throw RfqWorkflowException::invalidState('There is no award awaiting approval on this RFQ.');
        }

        $reason = trim($reason);
        if ($reason === '') {
            throw RfqWorkflowException::validation('A reason is required.', ['reason' => ['A reason is required.']]);
        }

        DB::transaction(function () use ($rfq, $user, $reason) {
            RfqAward::query()->where('rfq_id', $rfq->id)->where('status', RfqAward::STATUS_PENDING_APPROVAL)
                ->update(['status' => RfqAward::STATUS_REJECTED]);
            RFQItem::query()->where('rfq_id', $rfq->id)->update(['award_status' => RFQItem::AWARD_OPEN, 'no_award_reason' => null]);

            $rfq->update([
                'workflow_state' => RFQ::STATE_ISSUED,
                'award_rejection_reason' => $reason,
            ]);

            $this->audit->record('rfq_award_rejected', 'RFQ', $rfq->rfq_id, $user, 'RFQ award rejected', ['reason' => $reason]);
        });

        $rfq->refresh();
        $this->notifier->awardRejected($rfq, $user, $reason);

        return $rfq;
    }

    /**
     * @param  Collection<int, QuotationItem>  $quoteItems
     * @return array<int, float>
     */
    private function minTotalsByLine(Collection $quoteItems): array
    {
        $min = [];
        foreach ($quoteItems as $qi) {
            if ($qi->rfq_item_id === null) {
                continue;
            }
            $total = round((float) $qi->total_price + (float) $qi->vat_amount, 2);
            $key = (int) $qi->rfq_item_id;
            $min[$key] = isset($min[$key]) ? min($min[$key], $total) : $total;
        }

        return $min;
    }

    /**
     * @param  Collection<int, RfqAward>  $awards
     */
    private function updateQuotationStatuses(RFQ $rfq, Collection $awards, User $user): void
    {
        $winningQuotationIds = $awards->pluck('quotation_id')->unique()->all();

        Quotation::query()->where('rfq_id', $rfq->id)->whereIn('id', $winningQuotationIds ?: [0])->update([
            'status' => 'Approved',
            'review_status' => 'approved',
            'approved_by' => $user->id,
            'approved_at' => now(),
            'reviewed_by' => $user->id,
            'reviewed_at' => now(),
        ]);

        Quotation::query()->where('rfq_id', $rfq->id)->whereNotIn('id', $winningQuotationIds ?: [0])->update([
            'status' => 'Rejected',
            'review_status' => 'rejected',
            'rejection_reason' => 'Not selected for award',
            'reviewed_by' => $user->id,
            'reviewed_at' => now(),
        ]);
    }

    private function notifyWinningVendors(RFQ $rfq): void
    {
        $awards = RfqAward::query()
            ->where('rfq_id', $rfq->id)
            ->where('status', RfqAward::STATUS_APPROVED)
            ->with(['item', 'vendor'])
            ->get()
            ->groupBy('vendor_id');

        $rfqNumber = $rfq->formatted_id ?: $rfq->rfq_id;
        $contact = $rfq->award_approved_by ? User::find($rfq->award_approved_by) : null;

        foreach ($awards as $vendorAwards) {
            /** @var Vendor|null $vendor */
            $vendor = $vendorAwards->first()->vendor;
            $email = trim((string) ($vendor?->email ?: $vendor?->contact_person_email));
            if (! $vendor || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            $unregistered = $vendor->isUnregistered();
            try {
                Mail::to($email)->send(new RfqVendorMail(
                    "Award notification: {$rfqNumber}",
                    [
                        'heading' => 'Quotation accepted',
                        'vendorName' => $vendor->name,
                        'intro' => ['We are pleased to inform you that your quotation has been accepted for the item(s) below.'],
                        'outro' => ['A purchase order will follow from our procurement team.'],
                        'rfqNumber' => $rfqNumber,
                        'title' => $rfq->title,
                        'lines' => $vendorAwards->map(fn (RfqAward $a) => [
                            'itemName' => $a->item->item_name,
                            'quantity' => (int) $a->item->quantity,
                            'unit' => $a->item->unit,
                            'currency' => $a->currency,
                        ])->values()->all(),
                        'deadline' => null,
                        'showPortalButton' => ! $unregistered,
                        'portalUrl' => RfqLinks::vendorPortal(),
                        'contactName' => $contact?->name ?? 'Procurement team',
                    ],
                    replyToEmail: $contact?->email,
                    replyToName: $contact?->name,
                ));
            } catch (\Throwable $e) {
                Log::error('RFQ award email failed', ['rfq_id' => $rfq->rfq_id, 'vendor_id' => $vendor->vendor_id, 'error' => $e->getMessage()]);
            }
        }
    }

    private function activity(RFQ $rfq, User $user, string $type, string $title): void
    {
        try {
            Activity::create([
                'type' => $type,
                'title' => $title,
                'description' => "{$title}: ".($rfq->formatted_id ?: $rfq->rfq_id),
                'user_id' => $user->id,
                'user_name' => $user->name,
                'entity_type' => 'rfq',
                'entity_id' => $rfq->rfq_id,
                'status' => $rfq->workflow_state,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to log RFQ activity', ['type' => $type, 'error' => $e->getMessage()]);
        }
    }
}
