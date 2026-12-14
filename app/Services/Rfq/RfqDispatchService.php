<?php

namespace App\Services\Rfq;

use App\Jobs\SendRfqVendorEmailsJob;
use App\Mail\RfqVendorMail;
use App\Models\Activity;
use App\Models\RFQ;
use App\Models\RfqItemVendor;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ScmAuditService;
use App\Support\RfqLinks;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Sends the RFQ to vendors: one email per vendor with a PDF of only that
 * vendor's lines. Tracks delivery per vendor on rfq_vendors.
 *
 * User-triggered sends (issue, resend, add vendor, deadline extension) are
 * queued to run after the HTTP response (SendRfqVendorEmailsJob), so the
 * request stays fast regardless of vendor count; rows show "pending" until
 * each email is sent or fails.
 */
class RfqDispatchService
{
    public const KIND_INVITATION = 'invitation';

    public const KIND_REMINDER = 'reminder';

    public const KIND_DEADLINE_EXTENDED = 'deadline_extended';

    public function __construct(
        private readonly RfqLifecycleService $lifecycle,
        private readonly RfqPdfService $pdf,
        private readonly RfqNotifier $notifier,
        private readonly ScmAuditService $audit,
    ) {
    }

    /**
     * "Email vendor(s)": first issue after approval.
     *
     * @return array{queued: int}
     */
    public function issue(RFQ $rfq, User $user, ?Carbon $newDeadline = null): array
    {
        $this->lifecycle->assertMultiLine($rfq);
        $this->lifecycle->assertReviewer($user);

        if ($rfq->workflow_state !== RFQ::STATE_APPROVED) {
            throw RfqWorkflowException::invalidState('Only approved RFQs can be sent to vendors.');
        }

        $this->lifecycle->assertEveryLineHasVendor($rfq, 'emailing vendors');

        if ($newDeadline !== null) {
            if ($newDeadline->isPast()) {
                throw RfqWorkflowException::validation('The new deadline must be in the future.', ['deadline' => ['The new deadline must be in the future.']]);
            }
            $rfq->update(['quotation_deadline_at' => $newDeadline, 'deadline' => $newDeadline->toDateString()]);
        } elseif ($rfq->deadlinePassed()) {
            throw RfqWorkflowException::validation(
                'The quotation deadline has passed. Set a new deadline before emailing vendors.',
                ['deadline' => ['Set a new deadline before emailing vendors.']],
            );
        }

        DB::transaction(function () use ($rfq, $user) {
            $this->lifecycle->syncDispatchRows($rfq);
            $rfq->update([
                'workflow_state' => RFQ::STATE_ISSUED,
                'issued_by' => $user->id,
                'issued_at' => now(),
            ]);
        });

        $rfq->refresh();
        $vendorIds = $rfq->vendors()->pluck('vendors.id')->map(fn ($id) => (int) $id)->all();
        $result = $this->queue($rfq, $vendorIds, self::KIND_INVITATION, $user);

        $this->activity($rfq, $user, 'rfq_sent', "RFQ sent to {$result['queued']} vendor(s)");
        $this->audit->record('rfq_issued', 'RFQ', $rfq->rfq_id, $user, 'RFQ emailed to vendors', $result);
        $this->notifier->issued($rfq, $result['queued']);

        return $result;
    }

    /**
     * @return array{queued: int}
     */
    public function resend(RFQ $rfq, User $user, Vendor $vendor): array
    {
        $this->assertIssued($rfq, $user);

        if (! $rfq->vendors()->whereKey($vendor->id)->exists()) {
            throw RfqWorkflowException::validation('This vendor is not on the RFQ.');
        }

        $result = $this->queue($rfq, [(int) $vendor->id], self::KIND_INVITATION, $user);
        $this->audit->record('rfq_resent', 'RFQ', $rfq->rfq_id, $user, "RFQ resent to {$vendor->name}");

        return $result;
    }

    /**
     * Add vendors to lines after issue; only the newly added vendors are emailed.
     *
     * @param  list<int>  $vendorIds  numeric vendor ids
     * @param  list<int>  $itemIds
     * @return array{queued: int}
     */
    public function addVendors(RFQ $rfq, User $user, array $vendorIds, array $itemIds): array
    {
        $this->assertIssued($rfq, $user);

        if ($rfq->deadlinePassed()) {
            throw RfqWorkflowException::invalidState('The quotation deadline has passed. Extend it before adding vendors.');
        }

        $validItemIds = $rfq->items()->pluck('id')->map(fn ($id) => (int) $id)->all();
        $itemIds = array_values(array_intersect($validItemIds, array_map('intval', $itemIds)));
        if ($itemIds === []) {
            throw RfqWorkflowException::validation('Select at least one line item for the vendor.');
        }

        $vendors = Vendor::query()->whereIn('id', $vendorIds)->get();
        if ($vendors->count() !== count(array_unique($vendorIds))) {
            throw RfqWorkflowException::validation('One or more vendors were not found.');
        }

        foreach ($vendors as $vendor) {
            if (! in_array($vendor->status, Vendor::RFQ_ELIGIBLE_STATUSES, true)) {
                throw RfqWorkflowException::validation("{$vendor->name} is not an active vendor.");
            }
        }

        $alreadyInvited = $rfq->vendors()->pluck('vendors.id')->map(fn ($id) => (int) $id)->all();

        DB::transaction(function () use ($vendors, $itemIds, $user) {
            foreach ($vendors as $vendor) {
                foreach ($itemIds as $itemId) {
                    RfqItemVendor::query()->firstOrCreate(
                        ['rfq_item_id' => $itemId, 'vendor_id' => $vendor->id],
                        ['added_by' => $user->id, 'added_after_issue' => true],
                    );
                }
            }
        });

        $this->lifecycle->syncDispatchRows($rfq);
        $rfq->unsetRelation('items');

        // Email the targeted vendors (new vendors, or existing ones given extra lines).
        $result = $this->queue($rfq, $vendors->pluck('id')->map(fn ($id) => (int) $id)->all(), self::KIND_INVITATION, $user);

        $newCount = $vendors->reject(fn (Vendor $v) => in_array((int) $v->id, $alreadyInvited, true))->count();
        $this->audit->record('rfq_vendors_added', 'RFQ', $rfq->rfq_id, $user, "Added {$newCount} vendor(s) after issue", [
            'vendor_ids' => $vendors->pluck('vendor_id')->all(),
            'rfq_item_ids' => $itemIds,
        ]);

        return $result;
    }

    /**
     * @return array{queued: int}
     */
    public function extendDeadline(RFQ $rfq, User $user, Carbon $deadline, string $reason): array
    {
        $this->assertIssued($rfq, $user);

        if ($deadline->isPast()) {
            throw RfqWorkflowException::validation('The new deadline must be in the future.', ['deadline' => ['The new deadline must be in the future.']]);
        }

        if ($rfq->quotation_deadline_at && $deadline->lessThanOrEqualTo($rfq->quotation_deadline_at)) {
            throw RfqWorkflowException::validation('The new deadline must be later than the current one.', ['deadline' => ['Must be later than the current deadline.']]);
        }

        $previous = $rfq->quotation_deadline_at?->toIso8601String();
        $rfq->update([
            'quotation_deadline_at' => $deadline,
            'deadline' => $deadline->toDateString(),
            'deadline_notified_at' => null,
        ]);

        // Reset reminders so vendors are reminded again before the new deadline.
        DB::table('rfq_vendors')->where('rfq_id', $rfq->id)->update([
            'reminder_48h_sent_at' => null,
            'reminder_24h_sent_at' => null,
        ]);

        // Only vendors who actually received the RFQ and have not declined.
        $recipientIds = $rfq->vendors()
            ->wherePivotNull('declined_at')
            ->wherePivotNotNull('sent_at')
            ->pluck('vendors.id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $result = $this->queue($rfq, $recipientIds, self::KIND_DEADLINE_EXTENDED, $user, ['reason' => $reason], recordAsInvitation: false);

        $this->audit->record('rfq_deadline_extended', 'RFQ', $rfq->rfq_id, $user, 'Quotation deadline extended', [
            'from' => $previous,
            'to' => $deadline->toIso8601String(),
            'reason' => $reason,
        ]);

        return $result;
    }

    /**
     * 48h / 24h reminders to invited vendors who have neither quoted nor declined.
     */
    public function sendDueReminders(): int
    {
        $sent = 0;
        $rfqs = RFQ::query()
            ->multiLine()
            ->where('workflow_state', RFQ::STATE_ISSUED)
            ->where('quotation_deadline_at', '>', now())
            ->where('quotation_deadline_at', '<=', now()->addHours(48))
            ->get();

        foreach ($rfqs as $rfq) {
            $hoursLeft = now()->diffInHours($rfq->quotation_deadline_at, false);
            $windowHours = $hoursLeft <= 24 ? 24 : 48;
            $column = "reminder_{$windowHours}h_sent_at";
            // A vendor (re)invited inside this window already has a fresh email — no reminder.
            $windowStart = $rfq->quotation_deadline_at->copy()->subHours($windowHours);
            $quoted = $rfq->quotations()->pluck('vendor_id')->filter()->map(fn ($id) => (int) $id)->all();

            $vendors = $rfq->vendors()
                ->wherePivotNull('declined_at')
                ->wherePivotNull($column)
                ->wherePivotNotNull('sent_at')
                ->get()
                ->reject(fn (Vendor $v) => in_array((int) $v->id, $quoted, true))
                ->reject(function (Vendor $v) use ($windowStart) {
                    $last = $v->pivot->last_sent_at ?? $v->pivot->sent_at;

                    return $last !== null && Carbon::parse($last)->greaterThanOrEqualTo($windowStart);
                });

            if ($vendors->isEmpty()) {
                continue;
            }

            $contact = $rfq->issued_by ? User::find($rfq->issued_by) : null;
            $result = $this->deliver($rfq, $vendors, self::KIND_REMINDER, $contact, recordAsInvitation: false);
            foreach ($vendors as $vendor) {
                $rfq->vendors()->updateExistingPivot($vendor->id, [$column => now()]);
            }
            $sent += $result['sent'];
        }

        return $sent;
    }

    /**
     * One "ready to evaluate" alert to PM/SCD per RFQ when its deadline passes.
     */
    public function notifyDeadlinesReached(): int
    {
        $rfqs = RFQ::query()
            ->multiLine()
            ->where('workflow_state', RFQ::STATE_ISSUED)
            ->whereNull('deadline_notified_at')
            ->where('quotation_deadline_at', '<=', now())
            ->get();

        foreach ($rfqs as $rfq) {
            $rfq->update(['deadline_notified_at' => now()]);
            $this->notifier->deadlineReached($rfq);
        }

        return $rfqs->count();
    }

    // ── sending ─────────────────────────────────────────────────────────────

    /**
     * Mark the targeted invitations pending and send them after the response.
     *
     * @param  list<int>  $vendorIds
     * @param  array<string, mixed>  $extra
     * @return array{queued: int}
     */
    private function queue(
        RFQ $rfq,
        array $vendorIds,
        string $kind,
        ?User $contact,
        array $extra = [],
        bool $recordAsInvitation = true,
    ): array {
        $vendorIds = array_values(array_unique($vendorIds));
        if ($vendorIds === []) {
            return ['queued' => 0];
        }

        if ($recordAsInvitation) {
            DB::table('rfq_vendors')
                ->where('rfq_id', $rfq->id)
                ->whereIn('vendor_id', $vendorIds)
                ->update(['email_status' => 'pending', 'email_error' => null, 'updated_at' => now()]);
        }

        SendRfqVendorEmailsJob::dispatch(
            (int) $rfq->id,
            $vendorIds,
            $kind,
            $contact?->id,
            $extra,
            $recordAsInvitation,
        )->afterResponse();

        return ['queued' => count($vendorIds)];
    }

    /**
     * Render + send now and record per-vendor status (used by the job and reminders).
     *
     * @param  iterable<Vendor>  $vendors
     * @param  array<string, mixed>  $extra
     * @return array{sent: int, failed: int}
     */
    public function deliver(
        RFQ $rfq,
        iterable $vendors,
        string $kind,
        ?User $contact,
        array $extra = [],
        bool $recordAsInvitation = true,
    ): array {
        $sent = 0;
        $failed = 0;
        $rfq->loadMissing('items.vendorAssignments');

        foreach ($vendors as $vendor) {
            $ok = $this->sendOne($rfq, $vendor, $kind, $contact, $extra, $error);
            $ok ? $sent++ : $failed++;

            if ($recordAsInvitation) {
                $pivot = DB::table('rfq_vendors')->where('rfq_id', $rfq->id)->where('vendor_id', $vendor->id)->first();
                $rfq->vendors()->updateExistingPivot($vendor->id, [
                    'email_status' => $ok ? 'sent' : 'failed',
                    'email_error' => $ok ? null : $error,
                    'send_count' => (int) ($pivot->send_count ?? 0) + ($ok ? 1 : 0),
                    'last_sent_at' => $ok ? now() : ($pivot->last_sent_at ?? null),
                    'sent_at' => $pivot->sent_at ?? ($ok ? now() : null),
                ]);
            }
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function sendOne(RFQ $rfq, Vendor $vendor, string $kind, ?User $contact, array $extra, ?string &$error = null): bool
    {
        $error = null;
        $recipient = $this->recipientFor($vendor);
        if ($recipient === null) {
            $error = 'Vendor has no valid email address.';

            return false;
        }

        $lines = $this->pdf->vendorLines($rfq, $vendor);
        if ($lines === []) {
            $error = 'Vendor has no lines on this RFQ.';

            return false;
        }

        $rfqNumber = $rfq->formatted_id ?: $rfq->rfq_id;
        $unregistered = $vendor->isUnregistered();
        $deadline = RfqPdfService::formatDeadline($rfq);

        [$subject, $heading, $intro, $outro] = match ($kind) {
            self::KIND_REMINDER => [
                "Reminder: quotation due for {$rfqNumber}",
                'Quotation reminder',
                ["This is a reminder that your quotation for the RFQ below is due on {$deadline}."],
                [$unregistered ? 'Please reply to this email with your priced quotation.' : 'Please submit your quotation in the vendor portal, or decline if you cannot quote.'],
            ],
            self::KIND_DEADLINE_EXTENDED => [
                "Deadline extended: {$rfqNumber}",
                'Quotation deadline extended',
                ["The quotation deadline for the RFQ below has been extended to {$deadline}.", 'Reason: '.($extra['reason'] ?? '—')],
                [$unregistered ? 'Please reply to this email with your priced quotation.' : 'You can submit or update your quotation in the vendor portal until the new deadline.'],
            ],
            default => [
                "Request for Quotation {$rfqNumber} — {$rfq->title}",
                'Request for Quotation',
                ['Emerald Industrial CFZE invites you to quote for the item(s) below. The full RFQ is attached as a PDF.'],
                [$unregistered
                    ? 'Please reply to this email with your priced quotation (unit price, VAT %, lead time and validity) before the deadline.'
                    : 'Please log in to the vendor portal to submit your quotation before the deadline. You may also decline if you are unable to quote.'],
            ],
        };

        $viewData = [
            'heading' => $heading,
            'vendorName' => $vendor->name,
            'intro' => $intro,
            'outro' => $outro,
            'rfqNumber' => $rfqNumber,
            'title' => $rfq->title,
            'lines' => $lines,
            'deadline' => $deadline,
            'showPortalButton' => ! $unregistered,
            'portalUrl' => RfqLinks::vendorPortal(),
            'contactName' => $contact?->name ?? 'Procurement team',
        ];

        try {
            $pdfBytes = $kind === self::KIND_INVITATION ? $this->pdf->render($rfq, $vendor, $contact) : null;

            Mail::to($recipient)->send(new RfqVendorMail(
                $subject,
                $viewData,
                $pdfBytes,
                $pdfBytes !== null ? $this->pdf->fileName($rfq, $vendor) : null,
                $contact?->email,
                $contact?->name,
            ));

            return true;
        } catch (\Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 500);
            Log::error('RFQ vendor email failed', [
                'rfq_id' => $rfq->rfq_id,
                'vendor_id' => $vendor->vendor_id,
                'kind' => $kind,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function recipientFor(Vendor $vendor): ?string
    {
        foreach ([$vendor->email, $vendor->contact_person_email] as $email) {
            $email = trim((string) $email);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return $email;
            }
        }

        return null;
    }

    private function assertIssued(RFQ $rfq, User $user): void
    {
        $this->lifecycle->assertMultiLine($rfq);
        $this->lifecycle->assertReviewer($user);

        if ($rfq->workflow_state !== RFQ::STATE_ISSUED) {
            throw RfqWorkflowException::invalidState('This action is only available after the RFQ has been sent to vendors.');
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
