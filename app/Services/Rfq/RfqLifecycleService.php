<?php

namespace App\Services\Rfq;

use App\Models\Activity;
use App\Models\RFQ;
use App\Models\RFQItem;
use App\Models\RfqItemVendor;
use App\Models\RfqRevision;
use App\Models\User;
use App\Models\Vendor;
use App\Services\FormattedIdGenerator;
use App\Services\ScmAuditService;
use App\Services\SupplierResolutionService;
use App\Support\RfqRoles;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Create → submit → review (vendor assignment) → approve / reject → resubmit.
 */
class RfqLifecycleService
{
    public function __construct(
        private readonly FormattedIdGenerator $formattedIdGenerator,
        private readonly SupplierResolutionService $supplierResolution,
        private readonly ScmAuditService $audit,
        private readonly RfqNotifier $notifier,
    ) {
    }

    /**
     * @param  array<string, mixed>  $data  validated header + lines
     */
    public function create(User $user, array $data): RFQ
    {
        if (! RfqRoles::canCreate($user)) {
            throw RfqWorkflowException::forbidden('Only designated requisition creators and procurement can create RFQs.');
        }

        return DB::transaction(function () use ($user, $data) {
            $createdAt = now();
            $deadline = Carbon::parse($data['quotationDeadline']);

            $rfq = RFQ::create([
                'rfq_id' => RFQ::generateRFQId(),
                'formatted_id' => $this->formattedIdGenerator->generate('RFQ', [
                    'contract_type' => $data['contractType'],
                    'department' => $user->department,
                    'category' => $data['lines'][0]['category'] ?? null,
                    'created_at' => $createdAt,
                ]),
                'rfq_type' => RFQ::TYPE_MULTI_LINE,
                'department' => $user->department,
                ...$this->headerAttributes($data, $deadline),
                'status' => 'Open',
                'workflow_state' => RFQ::STATE_DRAFT,
                'version' => 1,
                'created_by' => $user->id,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);

            $this->syncLines($rfq, $data['lines']);

            $this->audit->record('rfq_created', 'RFQ', $rfq->rfq_id, $user, 'Multi-line RFQ draft created');

            return $rfq->fresh(['items']);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(RFQ $rfq, User $user, array $data): RFQ
    {
        $this->assertMultiLine($rfq);
        $this->assertCreatorCanEdit($rfq, $user);

        return DB::transaction(function () use ($rfq, $user, $data) {
            $rfq->update($this->headerAttributes($data, Carbon::parse($data['quotationDeadline'])));
            $this->syncLines($rfq, $data['lines']);

            $this->audit->record('rfq_updated', 'RFQ', $rfq->rfq_id, $user, 'Multi-line RFQ edited');

            return $rfq->fresh(['items']);
        });
    }

    public function submit(RFQ $rfq, User $user): RFQ
    {
        $this->assertMultiLine($rfq);
        $this->assertCreatorCanEdit($rfq, $user);

        $rfq->loadMissing('items');
        if ($rfq->items->isEmpty()) {
            throw RfqWorkflowException::validation('Add at least one line item before submitting.');
        }

        // A PM / SCD (or admin) raising their own RFQ skips review: it is approved on
        // submit, and they assign vendors before emailing them.
        $selfApproved = RfqRoles::isReviewer($user);

        DB::transaction(function () use ($rfq, $user, $selfApproved) {
            $isResubmit = $rfq->workflow_state === RFQ::STATE_REJECTED;

            $rfq->update([
                'workflow_state' => RFQ::STATE_PENDING_REVIEW,
                'version' => $isResubmit ? ((int) $rfq->version + 1) : (int) $rfq->version,
                'submitted_at' => now(),
                'rejection_reason' => null,
                'reviewed_by' => null,
                'reviewed_at' => null,
            ]);

            $this->writeRevision($rfq->fresh(['items']), RfqRevision::ACTION_SUBMITTED, $user);

            if ($selfApproved) {
                $rfq->update([
                    'workflow_state' => RFQ::STATE_APPROVED,
                    'reviewed_by' => $user->id,
                    'reviewed_at' => now(),
                    'approved_by' => $user->id,
                    'approved_at' => now(),
                ]);
                $this->writeRevision($rfq->fresh(['items']), RfqRevision::ACTION_APPROVED, $user, 'Raised by procurement; review not required.');
                $this->activity($rfq, $user, 'rfq_approved', 'RFQ raised and approved by procurement');
                $this->audit->record('rfq_approved', 'RFQ', $rfq->rfq_id, $user, 'Raised by a reviewer; approved on submit', ['version' => $rfq->version]);

                return;
            }

            $this->activity($rfq, $user, 'rfq_submitted', $isResubmit ? 'RFQ resubmitted for review' : 'RFQ submitted for review');
            $this->audit->record('rfq_submitted', 'RFQ', $rfq->rfq_id, $user, 'Submitted for review', ['version' => $rfq->version]);
        });

        $rfq->refresh();
        if (! $selfApproved) {
            $this->notifier->submitted($rfq);
        }

        return $rfq;
    }

    public function cancel(RFQ $rfq, User $user, ?string $reason): RFQ
    {
        $this->assertMultiLine($rfq);

        $creatorMayCancel = RfqRoles::isCreatorOf($user, $rfq)
            && in_array($rfq->workflow_state, [RFQ::STATE_DRAFT, RFQ::STATE_REJECTED, RFQ::STATE_PENDING_REVIEW], true);
        $reviewerMayCancel = RfqRoles::isReviewer($user)
            && in_array($rfq->workflow_state, [
                RFQ::STATE_PENDING_REVIEW, RFQ::STATE_APPROVED, RFQ::STATE_ISSUED, RFQ::STATE_AWARD_PENDING_APPROVAL,
            ], true);

        if (! $creatorMayCancel && ! $reviewerMayCancel) {
            throw RfqWorkflowException::forbidden('You cannot cancel this RFQ at its current stage.');
        }

        if ($reviewerMayCancel && ! $creatorMayCancel && trim((string) $reason) === '') {
            throw RfqWorkflowException::validation('A cancellation reason is required.', ['reason' => ['A cancellation reason is required.']]);
        }

        $rfq->update([
            'workflow_state' => RFQ::STATE_CANCELLED,
            'status' => 'Cancelled',
            'cancelled_by' => $user->id,
            'cancelled_at' => now(),
            'cancellation_reason' => $reason ? trim($reason) : null,
        ]);

        $this->activity($rfq, $user, 'rfq_cancelled', 'RFQ cancelled');
        $this->audit->record('rfq_cancelled', 'RFQ', $rfq->rfq_id, $user, 'RFQ cancelled', ['reason' => $reason]);
        $this->notifier->cancelled($rfq, $user);

        return $rfq->fresh();
    }

    /**
     * Replace vendor assignments for the given lines (during review, or after approval until the RFQ is emailed).
     *
     * @param  list<array{rfq_item_id: int, vendor_ids: list<string|int>}>  $lines
     */
    public function assignVendors(RFQ $rfq, User $user, array $lines): RFQ
    {
        $this->assertMultiLine($rfq);
        $this->assertReviewer($user);

        if (! in_array($rfq->workflow_state, [RFQ::STATE_PENDING_REVIEW, RFQ::STATE_APPROVED], true)) {
            throw RfqWorkflowException::invalidState('Vendors can only be assigned before the RFQ is emailed. Use "Add vendor" after that.');
        }

        $itemIds = $rfq->items()->pluck('id')->map(fn ($id) => (int) $id)->all();

        DB::transaction(function () use ($lines, $itemIds, $user) {
            foreach ($lines as $line) {
                $itemId = (int) $line['rfq_item_id'];
                if (! in_array($itemId, $itemIds, true)) {
                    throw RfqWorkflowException::validation('Line item does not belong to this RFQ.');
                }

                $vendorIds = $this->resolveVendorIds($line['vendor_ids'] ?? []);

                RfqItemVendor::query()
                    ->where('rfq_item_id', $itemId)
                    ->whereNotIn('vendor_id', $vendorIds ?: [0])
                    ->delete();

                foreach ($vendorIds as $vendorId) {
                    RfqItemVendor::query()->firstOrCreate(
                        ['rfq_item_id' => $itemId, 'vendor_id' => $vendorId],
                        ['added_by' => $user->id, 'added_after_issue' => false],
                    );
                }
            }
        });

        $this->audit->record('rfq_vendors_assigned', 'RFQ', $rfq->rfq_id, $user, 'Vendor assignments updated');

        return $rfq->fresh();
    }

    /**
     * Find or create an external (unregistered) vendor by name + email.
     *
     * @return array{vendor: Vendor, status: string, matchedOn: ?string}
     */
    public function addExternalVendor(User $user, string $name, string $email, ?string $phone): array
    {
        $this->assertReviewer($user);

        $result = $this->supplierResolution->resolveOrCreate(
            $name,
            $email,
            fn (string $resolvedName, string $resolvedEmail) => Vendor::create([
                'vendor_id' => Vendor::generateVendorId(),
                'name' => $resolvedName,
                'category' => 'Others',
                'rating' => 0,
                'total_orders' => 0,
                'status' => 'Active',
                'email' => $resolvedEmail,
                'phone' => $phone ? trim($phone) : null,
                'notes' => 'External vendor added on a multi-line RFQ (unregistered, not onboarded).',
                'profile_completed' => false,
                'onboarding_source' => Vendor::ONBOARDING_SOURCE_RFQ_EXTERNAL,
            ]),
            function (Vendor $existing) use ($phone) {
                if ($phone && empty($existing->phone)) {
                    $existing->forceFill(['phone' => trim($phone)])->save();
                }
            },
        );

        if ($result['status'] === 'review_required') {
            throw RfqWorkflowException::validation(
                $result['message'] ?? 'This name/email matches more than one vendor. Pick the vendor from the directory instead.',
                ['email' => [$result['message'] ?? 'Supplier identity requires review.']],
            );
        }

        /** @var Vendor $vendor */
        $vendor = $result['vendor'];

        if ($result['status'] !== 'created' && ! in_array($vendor->status, Vendor::RFQ_ELIGIBLE_STATUSES, true)) {
            throw RfqWorkflowException::validation(
                "This email belongs to {$vendor->name}, whose status is {$vendor->status}. Reactivate the vendor before using them on an RFQ.",
                ['email' => ["Matches {$vendor->name} ({$vendor->status})."]],
            );
        }

        if ($result['status'] === 'created') {
            $this->audit->record('rfq_external_vendor_created', 'Vendor', $vendor->vendor_id, $user, 'External RFQ vendor created');
        }

        return [
            'vendor' => $vendor,
            'status' => $result['status'] === 'created' ? 'created' : 'matched',
            'matchedOn' => $result['matched_on'] ?? null,
        ];
    }

    public function approve(RFQ $rfq, User $user): RFQ
    {
        $this->assertMultiLine($rfq);
        $this->assertReviewer($user);

        if ($rfq->workflow_state !== RFQ::STATE_PENDING_REVIEW) {
            throw RfqWorkflowException::invalidState('Only RFQs pending review can be approved.');
        }

        $this->assertEveryLineHasVendor($rfq, 'approving');

        DB::transaction(function () use ($rfq, $user) {
            $rfq->update([
                'workflow_state' => RFQ::STATE_APPROVED,
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]);

            $this->writeRevision($rfq->fresh(['items']), RfqRevision::ACTION_APPROVED, $user);
            $this->activity($rfq, $user, 'rfq_approved', 'RFQ approved');
            $this->audit->record('rfq_approved', 'RFQ', $rfq->rfq_id, $user, 'RFQ approved');
        });

        $rfq->refresh();
        $this->notifier->approved($rfq, $user);

        return $rfq;
    }

    public function reject(RFQ $rfq, User $user, string $reason): RFQ
    {
        $this->assertMultiLine($rfq);
        $this->assertReviewer($user);

        if ($rfq->workflow_state !== RFQ::STATE_PENDING_REVIEW) {
            throw RfqWorkflowException::invalidState('Only RFQs pending review can be rejected.');
        }

        $reason = trim($reason);
        if ($reason === '') {
            throw RfqWorkflowException::validation('A rejection reason is required.', ['reason' => ['A rejection reason is required.']]);
        }

        DB::transaction(function () use ($rfq, $user, $reason) {
            $rfq->update([
                'workflow_state' => RFQ::STATE_REJECTED,
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
                'rejection_reason' => $reason,
            ]);

            $this->writeRevision($rfq->fresh(['items']), RfqRevision::ACTION_REJECTED, $user, $reason);
            $this->activity($rfq, $user, 'rfq_rejected', 'RFQ rejected');
            $this->audit->record('rfq_rejected', 'RFQ', $rfq->rfq_id, $user, 'RFQ rejected', ['reason' => $reason]);
        });

        $rfq->refresh();
        $this->notifier->rejected($rfq, $user, $reason);

        return $rfq;
    }

    /**
     * Ensure one rfq_vendors row per vendor assigned to any line (the per-vendor dispatch record).
     * Called when the RFQ is issued, so vendors never see an RFQ before it is emailed.
     */
    public function syncDispatchRows(RFQ $rfq): void
    {
        $vendorIds = RfqItemVendor::query()
            ->whereIn('rfq_item_id', $rfq->items()->pluck('id'))
            ->distinct()
            ->pluck('vendor_id')
            ->all();

        $existing = $rfq->vendors()->pluck('vendors.id')->all();
        $toAttach = array_diff($vendorIds, $existing);
        foreach ($toAttach as $vendorId) {
            $rfq->vendors()->attach($vendorId, ['email_status' => 'pending', 'send_count' => 0]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(RFQ $rfq): array
    {
        $rfq->loadMissing('items');

        return [
            'title' => $rfq->title,
            'description' => $rfq->description,
            'contractType' => $rfq->contract_type,
            'quotationDeadline' => $rfq->quotation_deadline_at?->toIso8601String(),
            'paymentTerms' => $rfq->payment_terms,
            'deliveryTerms' => $rfq->delivery_terms,
            'termsAndConditions' => $rfq->terms_and_conditions,
            'notes' => $rfq->notes,
            'incoterm' => $rfq->incoterm,
            'quoteValidityDays' => $rfq->quote_validity_days,
            'requesterPhone' => $rfq->requester_phone,
            'customFields' => $rfq->custom_fields ?? [],
            'lineCustomColumns' => $rfq->line_custom_columns ?? [],
            'lines' => $rfq->items->map(fn (RFQItem $item) => [
                'id' => $item->id,
                'lineNo' => $item->line_no,
                'lineType' => $item->line_type,
                'category' => $item->category,
                'itemName' => $item->item_name,
                'description' => $item->description,
                'quantity' => $item->quantity,
                'unit' => $item->unit,
                'specifications' => $item->specifications,
                'currency' => $item->currency,
                'partNumber' => $item->part_number,
                'customValues' => $item->custom_values ?? [],
            ])->values()->all(),
        ];
    }

    // ── internals ───────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function headerAttributes(array $data, Carbon $deadline): array
    {
        $lineCount = count($data['lines'] ?? []);
        $description = trim((string) ($data['description'] ?? ''));

        return [
            'title' => trim((string) $data['title']),
            'description' => $description !== '' ? $description : trim((string) $data['title']),
            'category' => $data['lines'][0]['category'] ?? null,
            'contract_type' => $data['contractType'],
            'quantity' => $lineCount.' line item'.($lineCount === 1 ? '' : 's'),
            'quotation_deadline_at' => $deadline,
            'deadline' => $deadline->toDateString(),
            'payment_terms' => $data['paymentTerms'] ?? null,
            'delivery_terms' => $data['deliveryTerms'] ?? null,
            'terms_and_conditions' => $data['termsAndConditions'] ?? null,
            'notes' => $data['notes'] ?? null,
            'additional_notes' => $data['notes'] ?? null,
            'incoterm' => $this->nullableString($data['incoterm'] ?? null),
            'quote_validity_days' => isset($data['quoteValidityDays']) && $data['quoteValidityDays'] !== '' ? (int) $data['quoteValidityDays'] : null,
            'requester_phone' => $this->nullableString($data['requesterPhone'] ?? null),
            'custom_fields' => $this->normalizeCustomFields($data['customFields'] ?? []),
            'line_custom_columns' => $this->normalizeColumns($data['lineCustomColumns'] ?? []),
        ];
    }

    /**
     * @return list<array{label: string, value: string}>|null
     */
    private function normalizeCustomFields(mixed $fields): ?array
    {
        $out = [];
        foreach (is_array($fields) ? $fields : [] as $field) {
            $label = trim((string) ($field['label'] ?? ''));
            if ($label === '') {
                continue;
            }
            $out[] = ['label' => $label, 'value' => trim((string) ($field['value'] ?? ''))];
        }

        return $out === [] ? null : $out;
    }

    /**
     * @return list<string>|null
     */
    private function normalizeColumns(mixed $columns): ?array
    {
        $out = [];
        foreach (is_array($columns) ? $columns : [] as $column) {
            $column = trim((string) $column);
            if ($column !== '' && ! in_array(mb_strtolower($column), array_map('mb_strtolower', $out), true)) {
                $out[] = $column;
            }
        }

        return $out === [] ? null : $out;
    }

    /**
     * Keep only values for the RFQ's declared line columns.
     *
     * @param  list<string>|null  $columns
     * @return array<string, string>|null
     */
    private function normalizeLineValues(mixed $values, ?array $columns): ?array
    {
        if (! $columns || ! is_array($values)) {
            return null;
        }

        $out = [];
        foreach ($columns as $column) {
            $value = trim((string) ($values[$column] ?? ''));
            if ($value !== '') {
                $out[$column] = $value;
            }
        }

        return $out === [] ? null : $out;
    }

    private function nullableString(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }

    /**
     * Upsert lines in the submitted order; lines missing from the payload are deleted.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private function syncLines(RFQ $rfq, array $lines): void
    {
        $columns = $rfq->line_custom_columns;
        $keep = [];
        foreach (array_values($lines) as $index => $line) {
            $attributes = [
                'line_no' => $index + 1,
                'line_type' => $line['lineType'],
                'category' => $line['category'],
                'item_name' => trim((string) $line['itemName']),
                'description' => $line['description'] ?? null,
                'quantity' => (int) $line['quantity'],
                'unit' => trim((string) $line['unit']),
                'specifications' => $line['specifications'] ?? null,
                'currency' => strtoupper((string) ($line['currency'] ?? 'NGN')),
                'part_number' => $this->nullableString($line['partNumber'] ?? null),
                'custom_values' => $this->normalizeLineValues($line['customValues'] ?? null, $columns),
            ];

            $existing = isset($line['id'])
                ? RFQItem::query()->where('rfq_id', $rfq->id)->whereKey((int) $line['id'])->first()
                : null;

            if ($existing) {
                $existing->update($attributes);
                $keep[] = $existing->id;
            } else {
                $keep[] = RFQItem::create(['rfq_id' => $rfq->id, ...$attributes])->id;
            }
        }

        RFQItem::query()->where('rfq_id', $rfq->id)->whereNotIn('id', $keep ?: [0])->delete();
    }

    /**
     * @param  list<string|int>  $ids  vendor_id strings (V-…) or numeric ids
     * @return list<int>
     */
    private function resolveVendorIds(array $ids): array
    {
        $resolved = [];
        foreach ($ids as $id) {
            $vendor = is_numeric($id)
                ? Vendor::query()->find((int) $id)
                : Vendor::query()->where('vendor_id', (string) $id)->first();

            if (! $vendor) {
                throw RfqWorkflowException::validation("Vendor {$id} was not found.");
            }

            if (! in_array($vendor->status, Vendor::RFQ_ELIGIBLE_STATUSES, true)) {
                throw RfqWorkflowException::validation("{$vendor->name} is not an active vendor.");
            }

            $resolved[] = (int) $vendor->id;
        }

        return array_values(array_unique($resolved));
    }

    private function writeRevision(RFQ $rfq, string $action, User $user, ?string $reason = null): void
    {
        RfqRevision::create([
            'rfq_id' => $rfq->id,
            'version' => (int) $rfq->version,
            'action' => $action,
            'snapshot' => $action === RfqRevision::ACTION_SUBMITTED ? $this->snapshot($rfq) : null,
            'reason' => $reason,
            'actor_id' => $user->id,
        ]);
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

    /**
     * Every line needs at least one vendor before the RFQ can be approved or emailed.
     */
    public function assertEveryLineHasVendor(RFQ $rfq, string $action): void
    {
        $rfq->load('items.vendorAssignments');
        $missing = $rfq->items->filter(fn (RFQItem $item) => $item->vendorAssignments->isEmpty());
        if ($missing->isNotEmpty()) {
            $names = $missing->pluck('item_name')->implode(', ');
            throw RfqWorkflowException::validation("Assign at least one vendor to every line item before {$action}. Missing: {$names}");
        }
    }

    public function assertMultiLine(RFQ $rfq): void
    {
        if (! $rfq->isMultiLine()) {
            throw RfqWorkflowException::invalidState('This action is only available on multi-line RFQs.');
        }
    }

    public function assertReviewer(User $user): void
    {
        if (! RfqRoles::isReviewer($user)) {
            throw RfqWorkflowException::forbidden('Only the Procurement Manager or Supply Chain Director can do this.');
        }
    }

    private function assertCreatorCanEdit(RFQ $rfq, User $user): void
    {
        if (! RfqRoles::isCreatorOf($user, $rfq)) {
            throw RfqWorkflowException::forbidden('Only the RFQ creator can edit or submit it.');
        }

        if (! in_array($rfq->workflow_state, [RFQ::STATE_DRAFT, RFQ::STATE_REJECTED], true)) {
            throw RfqWorkflowException::invalidState('This RFQ can only be edited while it is a draft or after it has been rejected.');
        }
    }
}
