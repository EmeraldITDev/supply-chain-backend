<?php

use App\Models\MRF;
use App\Notifications\MRFApprovedNotification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

return new class extends Migration
{
    private const MRF_REFERENCE = 'MRF-EMERALD-2026-188';

    public function up(): void
    {
        // One-off production resend. Fresh test databases (PHPUnit / CI) have no such MRF
        // and no recipient configured, so skip instead of failing every migration run.
        if (app()->runningUnitTests()) {
            return;
        }

        $recipient = trim((string) (getenv('MRF_RESEND_RECIPIENT') ?: env('MRF_RESEND_RECIPIENT', '')));
        $markerPath = null;
        $sendStarted = false;

        try {
            if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Set MRF_RESEND_RECIPIENT to a valid recipient email before running this one-use migration.');
            }

            Log::info('MRF approval email resend attempt', $this->logContext($recipient));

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

            $markerPath = $this->claimAttempt($recipient);
            $this->writeLine('Verified MRF: '.(string) ($mrf->mrf_id ?: $mrf->formatted_id));
            $this->writeLine('Formatted ID: '.(string) ($mrf->formatted_id ?: '—'));
            $this->writeLine('Title: '.(string) ($mrf->title ?: '—'));
            $this->writeLine('Stored requester: '.(string) ($mrf->requester?->name ?: $mrf->requester_name ?: '—'));
            $this->writeLine('Approval state: '.(string) ($mrf->workflow_state ?: $mrf->status ?: '—'));
            $this->writeLine('Approval email recipient: '.$recipient);

            $sendStarted = true;
            Notification::route('mail', $recipient)->notifyNow(new MRFApprovedNotification(
                $mrf,
                $approverName,
                'Resent approval notification',
            ));

            Log::info('MRF approval email resend completed', $this->logContext($recipient, [
                'outcome' => 'success',
                'transport_accepted' => true,
                'inbox_delivery_guaranteed' => false,
            ]));

            $this->writeMarker($markerPath, 'success', $recipient);
            $this->writeLine('Sent MRF approval email using the current custom HTML template.');
        } catch (Throwable $exception) {
            if ($markerPath && ! $sendStarted) {
                $this->writeMarker($markerPath, 'failed', $recipient, $exception->getMessage());
            }

            Log::error('MRF approval email resend failed', $this->logContext($recipient, [
                'outcome' => 'failed',
                'exception' => get_class($exception),
                'error' => $exception->getMessage(),
                'send_started' => $sendStarted,
            ]));

            throw $exception;
        }
    }

    public function down(): void
    {
        // This migration sends one notification and does not change database data.
    }

    private function writeLine(string $message): void
    {
        fwrite(STDOUT, $message.PHP_EOL);
    }

    private function claimAttempt(string $recipient): string
    {
        $directory = storage_path('app/mrf-email-resends');
        $path = $directory.'/mrf-emerald-2026-188.json';

        if (is_file($path)) {
            $existing = json_decode((string) file_get_contents($path), true);
            if (($existing['status'] ?? null) === 'success') {
                throw new RuntimeException('A successful resend is already recorded; refusing to send again.');
            }
            if (($existing['status'] ?? null) === 'pending') {
                throw new RuntimeException('A previous resend may have reached the mail transport; inspect logs before retrying.');
            }
        }

        if (! is_dir($directory) && ! mkdir($directory, 0750, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create the resend safety marker directory.');
        }

        $this->writeMarker($path, 'pending', $recipient);

        return $path;
    }

    private function writeMarker(string $path, string $status, string $recipient, ?string $error = null): void
    {
        $payload = [
            'mrf_reference' => self::MRF_REFERENCE,
            'recipient_email' => $recipient,
            'status' => $status,
            'attempted_at' => now()->toIso8601String(),
        ];
        if ($error !== null) {
            $payload['error'] = $error;
        }

        $temporaryPath = $path.'.tmp';
        if (file_put_contents($temporaryPath, json_encode($payload, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), LOCK_EX) === false
            || ! rename($temporaryPath, $path)) {
            throw new RuntimeException('Unable to write the resend safety marker.');
        }
    }

    private function logContext(string $recipient, array $extra = []): array
    {
        return array_merge([
            'mrf_reference' => self::MRF_REFERENCE,
            'recipient_email' => $recipient,
            'attempted_at' => now()->toIso8601String(),
        ], $extra);
    }
};
