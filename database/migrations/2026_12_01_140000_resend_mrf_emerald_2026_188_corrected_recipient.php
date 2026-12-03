<?php

use App\Models\MRF;
use App\Notifications\MRFApprovedNotification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

return new class extends Migration
{
    private const MRF_REFERENCE = 'MRF-EMERALD-2026-188';
    private const MARKER_NAME = 'mrf-emerald-2026-188-corrected-recipient.json';
    private const REPORT_NAME = 'mrf-emerald-2026-188-corrected-recipient-report.txt';

    public function up(): void
    {
        // One-off production resend. Fresh test databases (PHPUnit / CI) have no such MRF
        // and no recipient configured, so skip instead of failing every migration run.
        if (app()->runningUnitTests()) {
            return;
        }

        $recipient = trim((string) (getenv('MRF_CORRECTED_RESEND_RECIPIENT') ?: env('MRF_CORRECTED_RESEND_RECIPIENT', '')));
        $markerPath = null;
        $sendStarted = false;
        $attemptedAt = now()->toIso8601String();

        try {
            if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Set MRF_CORRECTED_RESEND_RECIPIENT to a valid email address.');
            }

            $this->writeReport([
                'MRF approval email resend report',
                'MRF reference: '.self::MRF_REFERENCE,
                'Recipient: '.$recipient,
                'Attempt timestamp: '.$attemptedAt,
                'Outcome: pending',
            ]);
            Log::info('MRF approval email corrected-recipient resend attempt', $this->context($recipient, $attemptedAt));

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

            $markerPath = $this->claimAttempt($recipient, $attemptedAt);
            $this->writeLine('Verified MRF: '.(string) ($mrf->mrf_id ?: $mrf->formatted_id));
            $this->writeLine('Approval email recipient: '.$recipient);

            $sendStarted = true;
            Notification::route('mail', $recipient)->notifyNow(new MRFApprovedNotification(
                $mrf,
                $approverName,
                'Resent approval notification',
            ));

            Log::info('MRF approval email corrected-recipient resend completed', $this->context($recipient, $attemptedAt, [
                'outcome' => 'success',
                'transport_accepted' => true,
                'inbox_delivery_confirmed' => false,
            ]));
            $this->writeMarker($markerPath, 'success', $recipient, $attemptedAt);
            $this->writeReport([
                'MRF approval email resend report',
                'MRF reference: '.self::MRF_REFERENCE,
                'Recipient: '.$recipient,
                'Attempt timestamp: '.$attemptedAt,
                'Outcome: success',
                'Mail transport accepted: yes',
                'Inbox delivery confirmed: no',
                'The transport acceptance does not guarantee inbox delivery.',
            ]);
            $this->writeLine('Mail transport accepted the corrected-recipient message.');
        } catch (Throwable $exception) {
            if ($markerPath && ! $sendStarted) {
                $this->writeMarker($markerPath, 'failed', $recipient, $attemptedAt, $exception->getMessage());
            }

            Log::error('MRF approval email corrected-recipient resend failed', $this->context($recipient, $attemptedAt, [
                'outcome' => 'failed',
                'exception' => get_class($exception),
                'error' => $exception->getMessage(),
                'send_started' => $sendStarted,
            ]));
            $this->writeReport([
                'MRF approval email resend report',
                'MRF reference: '.self::MRF_REFERENCE,
                'Recipient: '.$recipient,
                'Attempt timestamp: '.$attemptedAt,
                'Outcome: failed',
                'Error: '.$exception->getMessage(),
                'Send started: '.($sendStarted ? 'yes' : 'no'),
                'A failed or uncertain attempt must be reviewed before retrying.',
            ]);

            throw $exception;
        }
    }

    public function down(): void
    {
    }

    private function claimAttempt(string $recipient, string $attemptedAt): string
    {
        $directory = storage_path('app/mrf-email-resends');
        $path = $directory.'/'.self::MARKER_NAME;

        if (is_file($path)) {
            $existing = json_decode((string) file_get_contents($path), true);
            if (in_array($existing['status'] ?? null, ['success', 'pending'], true)) {
                throw new RuntimeException('A corrected-recipient resend is already successful or uncertain; inspect the marker and report before retrying.');
            }
        }

        if (! is_dir($directory) && ! mkdir($directory, 0750, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create the resend safety-marker directory.');
        }

        $this->writeMarker($path, 'pending', $recipient, $attemptedAt);

        return $path;
    }

    private function writeMarker(string $path, string $status, string $recipient, string $attemptedAt, ?string $error = null): void
    {
        $payload = [
            'mrf_reference' => self::MRF_REFERENCE,
            'recipient_email' => $recipient,
            'status' => $status,
            'attempted_at' => $attemptedAt,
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

    private function writeReport(array $lines): void
    {
        $directory = storage_path('app/mrf-email-resends');
        if (! is_dir($directory) && ! mkdir($directory, 0750, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create the resend report directory.');
        }

        file_put_contents(
            $directory.'/'.self::REPORT_NAME,
            implode(PHP_EOL, $lines).PHP_EOL,
            LOCK_EX,
        );
    }

    private function writeLine(string $message): void
    {
        fwrite(STDOUT, $message.PHP_EOL);
    }

    private function context(string $recipient, string $attemptedAt, array $extra = []): array
    {
        return array_merge([
            'mrf_reference' => self::MRF_REFERENCE,
            'recipient_email' => $recipient,
            'attempted_at' => $attemptedAt,
        ], $extra);
    }
};
