<?php

namespace App\Console\Commands;

use App\Models\SRF;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\SrfApprovalEmailResendService;
use App\Support\SrfLinks;
use Illuminate\Console\Command;

/**
 * One-off resend of the "SRF Approved" email, for servers with shell access.
 * The same action is available in the app via POST /api/srfs/{id}/resend-approval-email.
 */
class ResendSrfApprovedEmail extends Command
{
    protected $signature = 'srf:resend-approved-email
                            {srf_id : SRF id or formatted id (e.g. SRF-EMERALD-SC-OTH-2026-054)}
                            {--dry-run : Only check the approval and recipient; send nothing}
                            {--procurement : Also send the "SRF Ready for Procurement" hand-off}';

    protected $description = 'Check that an SRF was approved by the Supply Chain Director and resend the requester "SRF Approved" email';

    public function handle(NotificationService $notificationService, SrfApprovalEmailResendService $resend): int
    {
        $id = trim((string) $this->argument('srf_id'));
        $srf = SRF::query()
            ->where('srf_id', $id)
            ->orWhere('formatted_id', $id)
            ->with('requester:id,name,email,supply_chain_role')
            ->first();

        if (! $srf) {
            $this->error("SRF not found: {$id}");

            return self::FAILURE;
        }

        $approval = $resend->approvalEntry($srf);

        $this->table(['Field', 'Value'], [
            ['srf_id', $srf->srf_id],
            ['formatted_id', $srf->formatted_id ?? '—'],
            ['title', $srf->title],
            ['status', $srf->status],
            ['current_stage', $srf->current_stage ?? '—'],
            ['approved by', $approval['actor_name'] ?? '—'],
            ['approved at', $approval['at'] ?? '—'],
            ['requester', $srf->requester?->name ?? $srf->requester_name ?? '—'],
            ['requester email', $srf->requester?->email ?? 'MISSING'],
            ['email subject', 'SRF Approved - '.SrfLinks::number($srf)],
            ['link in email', SrfLinks::url($srf)],
        ]);

        $refusal = $resend->refusalReason($srf);
        if ($refusal !== null) {
            $this->error($refusal.' Nothing sent.');

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->warn('Dry run: nothing sent.');

            return self::SUCCESS;
        }

        $requester = $resend->send($srf);
        $this->info("Sent \"SRF Approved\" email and in-app notification to {$requester->email}");

        if ($this->option('procurement')) {
            $approverName = $resend->approverName($approval ?? []);
            $notificationService->notifySRFPendingProcurement($srf, new User(['name' => $approverName]));
            $this->info('Sent "SRF Ready for Procurement" to Procurement and the logistics copy list (failures go to the log).');
        }

        return self::SUCCESS;
    }
}
