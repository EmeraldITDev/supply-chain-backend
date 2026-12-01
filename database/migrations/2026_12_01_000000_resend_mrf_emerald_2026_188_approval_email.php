<?php

use App\Models\MRF;
use App\Notifications\MRFApprovedNotification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Notification;

return new class extends Migration
{
    private const MRF_REFERENCE = 'MRF-EMERALD-2026-188';

    public function up(): void
    {
        $recipient = trim((string) (getenv('MRF_RESEND_RECIPIENT') ?: env('MRF_RESEND_RECIPIENT', '')));
        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Set MRF_RESEND_RECIPIENT to a valid recipient email before running this one-use migration.');
        }

        $mrf = MRF::query()
            ->where(function ($query) {
                $query->where('mrf_id', self::MRF_REFERENCE)
                    ->orWhere('formatted_id', self::MRF_REFERENCE);
            })
            ->with('requester')
            ->first();

        if (! $mrf) {
            throw new RuntimeException('Target MRF was not found: '.self::MRF_REFERENCE);
        }

        $approvedAt = $mrf->scd_approved_at
            ?? $mrf->director_approved_at
            ?? $mrf->supply_chain_approved_at;
        $approved = (bool) $approvedAt
            || (bool) $mrf->executive_approved
            || in_array((string) $mrf->workflow_state, [
                'supply_chain_director_approved',
                'procurement_review',
                'procurement_approved',
                'executive_approved',
                'rfq_issued',
            ], true);

        if (! $approved) {
            throw new RuntimeException('Target MRF is not recorded as approved; no email was sent.');
        }

        $approverName = (string) (
            $mrf->director_approved_by
            ?? $mrf->scd_approved_by
            ?? $mrf->supply_chain_approved_by
            ?? 'Supply Chain Director'
        );

        $this->writeLine('Verified MRF: '.(string) ($mrf->mrf_id ?: $mrf->formatted_id));
        $this->writeLine('Formatted ID: '.(string) ($mrf->formatted_id ?: '—'));
        $this->writeLine('Title: '.(string) ($mrf->title ?: '—'));
        $this->writeLine('Stored requester: '.(string) ($mrf->requester?->name ?: $mrf->requester_name ?: '—'));
        $this->writeLine('Approval state: '.(string) ($mrf->workflow_state ?: $mrf->status ?: '—'));
        $this->writeLine('Approval email recipient: '.$recipient);

        Notification::route('mail', $recipient)->notifyNow(new MRFApprovedNotification(
            $mrf,
            $approverName,
            'Resent approval notification',
        ));

        $this->writeLine('Sent MRF approval email using the current custom HTML template.');
    }

    public function down(): void
    {
        // This migration sends one notification and does not change database data.
    }

    private function writeLine(string $message): void
    {
        fwrite(STDOUT, $message.PHP_EOL);
    }
};
