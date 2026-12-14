<?php

namespace App\Services\Rfq;

use App\Models\RFQ;
use App\Models\User;
use App\Notifications\RfqWorkflowNotification;
use App\Support\DatabaseNotifications;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Internal (staff) notifications for the multi-line RFQ workflow.
 * Vendor-facing emails live in RfqDispatchService / RfqAwardService.
 */
class RfqNotifier
{
    private const PM_ROLES = ['procurement_manager', 'procurement'];

    private const SCD_ROLES = ['supply_chain_director', 'supply_chain'];

    public function submitted(RFQ $rfq): void
    {
        $verb = (int) $rfq->version > 1 ? 'resubmitted' : 'submitted';
        $this->send(
            $this->reviewers(),
            $rfq,
            'rfq_submitted',
            'RFQ awaiting review',
            "{$this->label($rfq)} was {$verb} by {$this->creatorName($rfq)} and needs vendor assignment and approval.",
            withMail: true,
            priority: 'high',
        );
    }

    public function approved(RFQ $rfq, User $actor): void
    {
        $this->send(
            $this->creator($rfq),
            $rfq,
            'rfq_approved',
            'RFQ approved',
            "{$this->label($rfq)} was approved by {$actor->name}.",
            withMail: true,
        );
    }

    public function rejected(RFQ $rfq, User $actor, string $reason): void
    {
        $this->send(
            $this->creator($rfq),
            $rfq,
            'rfq_rejected',
            'RFQ rejected',
            "{$this->label($rfq)} was rejected by {$actor->name}. Reason: {$reason}",
            withMail: true,
            priority: 'high',
        );
    }

    public function issued(RFQ $rfq, int $vendorCount): void
    {
        $this->send(
            $this->creator($rfq),
            $rfq,
            'rfq_issued',
            'RFQ sent to vendors',
            "{$this->label($rfq)} is being emailed to {$vendorCount} vendor(s).",
        );
    }

    public function quotationReceived(RFQ $rfq, string $vendorName, bool $offline): void
    {
        $how = $offline ? 'recorded offline' : 'submitted';
        $this->send(
            $this->creator($rfq)->merge($this->reviewers())->unique('id'),
            $rfq,
            'rfq_quotation_received',
            'Quotation received',
            "A quotation from {$vendorName} was {$how} for {$this->label($rfq)}.",
        );
    }

    public function vendorDeclined(RFQ $rfq, string $vendorName, ?string $reason): void
    {
        $suffix = $reason ? " Reason: {$reason}" : '';
        $this->send(
            $this->creator($rfq)->merge($this->reviewers())->unique('id'),
            $rfq,
            'rfq_vendor_declined',
            'Vendor declined to quote',
            "{$vendorName} declined to quote for {$this->label($rfq)}.{$suffix}",
        );
    }

    public function deadlineReached(RFQ $rfq): void
    {
        $this->send(
            $this->reviewers(),
            $rfq,
            'rfq_deadline_reached',
            'RFQ ready to evaluate',
            "The quotation deadline for {$this->label($rfq)} has passed. Quotations are ready to evaluate.",
            withMail: true,
        );
    }

    public function awardPendingApproval(RFQ $rfq, User $actor): void
    {
        $this->send(
            $this->usersWithRoles(self::SCD_ROLES),
            $rfq,
            'rfq_award_pending_approval',
            'RFQ award awaiting approval',
            "{$actor->name} submitted the award for {$this->label($rfq)}. Your approval is required.",
            withMail: true,
            priority: 'high',
        );
    }

    public function awardApproved(RFQ $rfq, User $actor, int $poCount): void
    {
        $this->send(
            $this->creator($rfq)->merge($this->reviewers())->unique('id'),
            $rfq,
            'rfq_award_approved',
            'RFQ awarded',
            "The award for {$this->label($rfq)} was approved by {$actor->name}. {$poCount} PO draft(s) were created.",
            withMail: true,
        );
    }

    public function awardRejected(RFQ $rfq, User $actor, string $reason): void
    {
        $this->send(
            $this->usersWithRoles(self::PM_ROLES)->merge($this->creator($rfq))->unique('id'),
            $rfq,
            'rfq_award_rejected',
            'RFQ award rejected',
            "{$actor->name} rejected the award for {$this->label($rfq)}. Reason: {$reason}",
            withMail: true,
            priority: 'high',
        );
    }

    public function cancelled(RFQ $rfq, User $actor): void
    {
        $recipients = $this->creator($rfq)->merge($this->reviewers())->unique('id')
            ->reject(fn (User $u) => (int) $u->id === (int) $actor->id);
        $this->send(
            $recipients,
            $rfq,
            'rfq_cancelled',
            'RFQ cancelled',
            "{$this->label($rfq)} was cancelled by {$actor->name}.",
        );
    }

    /**
     * @return Collection<int, User>
     */
    public function reviewers(): Collection
    {
        return $this->usersWithRoles(array_merge(self::PM_ROLES, self::SCD_ROLES));
    }

    /**
     * @param  list<string>  $roles
     * @return Collection<int, User>
     */
    private function usersWithRoles(array $roles): Collection
    {
        return User::query()->whereIn('supply_chain_role', $roles)->get();
    }

    /**
     * @return Collection<int, User>
     */
    private function creator(RFQ $rfq): Collection
    {
        $rfq->loadMissing('creator');

        return $rfq->creator ? collect([$rfq->creator]) : collect();
    }

    private function creatorName(RFQ $rfq): string
    {
        $rfq->loadMissing('creator');

        return $rfq->creator?->name ?? 'the requester';
    }

    private function label(RFQ $rfq): string
    {
        $id = $rfq->formatted_id ?: $rfq->rfq_id;

        return trim("{$id} ({$rfq->title})");
    }

    /**
     * @param  Collection<int, User>  $users
     */
    private function send(
        Collection $users,
        RFQ $rfq,
        string $event,
        string $title,
        string $message,
        bool $withMail = false,
        string $priority = 'normal',
    ): void {
        if ($users->isEmpty()) {
            return;
        }

        try {
            DatabaseNotifications::sendMany(
                $users,
                new RfqWorkflowNotification($rfq, $event, $title, $message, $withMail, $priority)
            );
        } catch (\Throwable $e) {
            Log::warning('RFQ workflow notification failed', [
                'event' => $event,
                'rfq_id' => $rfq->rfq_id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
