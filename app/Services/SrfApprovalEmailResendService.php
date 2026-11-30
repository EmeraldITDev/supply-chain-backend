<?php

namespace App\Services;

use App\Models\SRF;
use App\Models\User;
use App\Notifications\SRFApprovedNotification;

/**
 * Manually resends the requester "SRF Approved" email, for SRFs approved before
 * that email existed or where delivery failed. Used by the
 * POST /api/srfs/{id}/resend-approval-email endpoint and the
 * srf:resend-approved-email command. Safe to delete together with both.
 */
class SrfApprovalEmailResendService
{
    /** Stages an SRF can only be in before Supply Chain Director approval. */
    private const NOT_APPROVED_STAGES = ['supply_chain_director_review', 'rejected', ''];

    /**
     * Why the email cannot be resent, or null when it can.
     */
    public function refusalReason(SRF $srf): ?string
    {
        $stage = strtolower(trim((string) $srf->current_stage));
        if ($this->approvalEntry($srf) === null || in_array($stage, self::NOT_APPROVED_STAGES, true)) {
            return 'This SRF has not been approved by the Supply Chain Director.';
        }

        $srf->loadMissing('requester');
        if (! $srf->requester || ! filter_var($srf->requester->email, FILTER_VALIDATE_EMAIL)) {
            return 'The requester has no valid email address.';
        }

        return null;
    }

    /**
     * Send the email and in-app notification to the requester now. Throws when
     * the mail cannot be sent, so the caller can report it. Call refusalReason()
     * first.
     */
    public function send(SRF $srf): User
    {
        $srf->loadMissing('requester');
        $approval = $this->approvalEntry($srf) ?? [];

        $srf->requester->notifyNow(new SRFApprovedNotification(
            $srf,
            $this->approverName($approval),
            $this->remarks($approval),
        ));

        return $srf->requester;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function approvalEntry(SRF $srf): ?array
    {
        $entry = collect($srf->approval_history ?? [])
            ->filter(fn ($row) => is_array($row) && ($row['stage'] ?? null) === 'supply_chain_director_approved')
            ->last();

        return is_array($entry) ? $entry : null;
    }

    /**
     * @param  array<string, mixed>  $approval
     */
    public function approverName(array $approval): string
    {
        $actorId = $approval['actor_id'] ?? null;
        $user = $actorId ? User::query()->find($actorId) : null;

        return $user?->name ?? (string) ($approval['actor_name'] ?? 'Supply Chain Director');
    }

    /**
     * @param  array<string, mixed>  $approval
     */
    private function remarks(array $approval): ?string
    {
        $note = trim((string) ($approval['note'] ?? ''));

        // The controller stores this default when the director typed no remarks.
        return $note === '' || $note === 'Approved by Supply Chain Director.' ? null : $note;
    }
}
