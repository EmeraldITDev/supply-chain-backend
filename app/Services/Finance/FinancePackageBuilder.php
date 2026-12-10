<?php

namespace App\Services\Finance;

use App\Models\FinanceSyncEvent;
use App\Models\MRF;
use App\Models\MRFApprovalHistory;
use App\Models\PaymentMilestone;
use App\Models\PaymentSchedule;
use App\Models\PoCreationAttestation;
use App\Models\ProcurementDocument;
use App\Models\Vendor;
use App\Services\PaymentScheduleService;
use App\Services\ProcurementDocumentService;
use App\Services\WorkflowStateService;
use Illuminate\Support\Facades\Storage;
use App\Support\PoTaxCalculator;

class FinancePackageBuilder
{
    private const ROLE_LABELS = [
        'supply_chain' => 'Supply Chain Director',
        'supply_chain_director' => 'Supply Chain Director',
        'procurement' => 'Procurement Manager',
        'procurement_manager' => 'Procurement Manager',
        'executive' => 'Executive',
        'executive_review' => 'Executive',
        'chairman' => 'Chairman',
        'chairman_review' => 'Chairman',
        'chairman_payment' => 'Chairman',
        'finance' => 'Finance',
        'employee' => 'Employee',
        'admin' => 'Administrator',
    ];

    public function __construct(
        private PaymentScheduleService $paymentScheduleService,
        private ProcurementDocumentService $documentService,
        private FinanceApVendorSnapshotBuilder $vendorSnapshotBuilder,
        private FinanceApPaymentTypeMapper $paymentTypeMapper,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(
        MRF $mrf,
        ?int $requestedMilestoneId = null,
        ?string $deltaReason = null,
        ?int $packageVersion = null,
        bool $recalculateAmounts = true,
    ): array
    {
        $mrf->loadMissing([
            'requester:id,name,email,department',
            'selectedVendor',
            'items',
            'paymentSchedule.milestones',
        ]);

        $schedule = $mrf->paymentSchedule;
        $vendor = $this->vendorSnapshotBuilder->resolveForMrf($mrf);
        $poTotal = $this->resolvePoTotal($mrf, $schedule);
        $documentManifest = $this->buildDocumentManifest($mrf);
        $paymentTerms = $this->resolvePaymentTerms($mrf, $schedule);
        $paymentType = $this->paymentTypeMapper->map($paymentTerms, $schedule, $documentManifest);
        $provenance = $this->buildProvenance($mrf);

        if ($schedule && $recalculateAmounts) {
            $this->paymentScheduleService->recalculateAmounts($schedule, $poTotal);
            $schedule->load('milestones');
        }

        return [
            'packageVersion' => $packageVersion ?? $this->nextPackageVersion($mrf),
            'deltaReason' => $deltaReason,
            'provenance' => $provenance,
            'header' => $this->buildHeader($mrf, $vendor, $poTotal, $paymentTerms, $paymentType),
            'paymentSchedule' => $schedule ? $this->buildPaymentScheduleSection($schedule) : null,
            'paymentPlan' => $this->buildStructuredPaymentPlan($mrf, $schedule, $paymentTerms, $poTotal),
            'lineItems' => $this->buildLineItems($mrf),
            'approvalsSummary' => $this->buildApprovalsSummary($mrf),
            'poSignOff' => $this->buildPoSignOffSummary($mrf),
            'documentManifest' => $documentManifest,
            'context' => [
                'requestedMilestoneId' => $requestedMilestoneId,
                'workflowState' => $mrf->workflow_state,
                'paymentType' => $paymentType,
                'payment_type' => $paymentType,
                'paymentTerms' => $paymentTerms,
                'payment_terms' => $paymentTerms,
                'poSignOff' => $this->buildPoSignOffSummary($mrf),
            ],
        ];
    }

    /**
     * Authoritative SCM Director PO signature status for Finance AP.
     * Uses recorded signature fields — not MRF approval history alone.
     *
     * @return array<string, mixed>
     */
    public function buildPoSignOffSummary(MRF $mrf): array
    {
        $signed = WorkflowStateService::hasRecordedSignature($mrf->signed_po_url, $mrf->po_signed_at);
        $awaiting = WorkflowStateService::isAwaitingScdSignature(
            $mrf->status,
            $mrf->workflow_state,
            $mrf->signed_po_url,
            $mrf->po_signed_at,
        );

        $signedDocument = ProcurementDocument::query()
            ->with('uploader:id,name')
            ->where('mrf_id', $mrf->id)
            ->where('type', ProcurementDocument::TYPE_SIGNED_PO)
            ->where('is_active', true)
            ->orderByDesc('version')
            ->orderByDesc('id')
            ->first();

        $history = MRFApprovalHistory::query()
            ->where('mrf_id', $mrf->id)
            ->where('action', 'signed_po')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        $signerName = trim((string) ($history?->performer_name ?? ''));
        if ($signerName === '' && $signedDocument?->uploader) {
            $signerName = trim((string) $signedDocument->uploader->name);
        }

        $signedAt = $mrf->po_signed_at?->toIso8601String()
            ?? $history?->created_at?->toIso8601String()
            ?? $signedDocument?->uploaded_at?->toIso8601String();

        $status = 'unavailable';
        if ($signed) {
            $status = 'signed';
        } elseif ($awaiting) {
            $status = 'awaiting';
        }

        return [
            'status' => $status,
            'signed' => $signed,
            'awaitingSignature' => $awaiting,
            'signerName' => $signerName !== '' ? $signerName : null,
            'signerNameAvailable' => $signerName !== '',
            'signedAt' => $signedAt,
            'signedPoDocumentId' => $signedDocument ? (string) $signedDocument->id : null,
            'signedPoFileName' => $signedDocument?->file_name,
            'documentVerified' => $signedDocument !== null || filled($mrf->signed_po_url),
            'poNumber' => $mrf->po_number,
            'workflowState' => $mrf->workflow_state,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildHeader(MRF $mrf, ?Vendor $vendor, float $poTotal, ?string $paymentTerms, string $paymentType): array
    {
        return [
            'scmTransactionId' => $mrf->scm_transaction_id,
            'mrfId' => $mrf->mrf_id,
            'formattedId' => $mrf->formatted_id,
            'scmPoNumber' => $mrf->po_number,
            'title' => $mrf->title,
            'contractType' => $mrf->contract_type,
            'department' => $mrf->department,
            'currency' => $mrf->currency ?? 'NGN',
            'poTotal' => $poTotal,
            'estimatedCost' => (float) ($mrf->estimated_cost ?? 0),
            'paymentTerms' => $paymentTerms,
            'payment_terms' => $paymentTerms,
            'paymentType' => $paymentType,
            'payment_type' => $paymentType,
            'requester' => [
                'name' => $mrf->requester_name ?? $mrf->requester?->name,
                'department' => $mrf->department,
            ],
            'vendor' => $vendor ? $this->vendorSnapshotBuilder->toArray($vendor) : null,
        ];
    }

    private function resolvePaymentTerms(MRF $mrf, ?PaymentSchedule $schedule): ?string
    {
        if (filled($mrf->po_payment_terms)) {
            return (string) $mrf->po_payment_terms;
        }

        $quotation = $mrf->selectedQuotation();

        if ($quotation?->payment_terms) {
            return (string) $quotation->payment_terms;
        }

        if ($schedule?->template_name) {
            $template = config('payment_term_templates.'.$schedule->template_name);

            if (is_array($template) && ! empty($template['name'])) {
                return (string) $template['name'];
            }

            return (string) $schedule->template_name;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function buildPaymentScheduleSection(PaymentSchedule $schedule): array
    {
        return [
            'paymentSchedule' => $this->paymentScheduleService->toApiArray($schedule),
            'milestones' => $schedule->milestones->map(fn (PaymentMilestone $m) => [
                'scmMilestoneId' => (string) $m->id,
                'stageId' => 'scm-milestone-'.$m->id,
                'sequence' => (int) $m->milestone_number,
                'milestoneNumber' => $m->milestone_number,
                'label' => $m->label,
                'percentage' => (float) $m->percentage,
                'paymentPercentage' => (float) $m->percentage,
                'amount' => $m->amount !== null ? (float) $m->amount : null,
                'triggerCondition' => $m->trigger_condition,
                'triggerEvent' => $m->trigger_condition,
                'requiredDocuments' => $m->required_documents ?? [],
                'status' => $m->status,
            ])->values()->all(),
        ];
    }

    /**
     * Send configured payment stages as source data without inferring percentages
     * from free-text terms.
     *
     * @return array<string, mixed>
     */
    private function buildStructuredPaymentPlan(
        MRF $mrf,
        ?PaymentSchedule $schedule,
        ?string $paymentTerms,
        float $poTotal,
    ): array {
        $approvedTerms = filled($mrf->po_payment_terms)
            ? (string) $mrf->po_payment_terms
            : null;
        $stages = $schedule
            ? $schedule->milestones->map(fn (PaymentMilestone $milestone) => [
                'stageId' => 'scm-milestone-'.$milestone->id,
                'scmMilestoneId' => (string) $milestone->id,
                'sequence' => (int) $milestone->milestone_number,
                'paymentPercentage' => (float) $milestone->percentage,
                'triggerEvent' => $milestone->trigger_condition,
                'requiredEvidenceCategories' => $milestone->required_documents ?? [],
                'label' => $milestone->label,
                'originalApprovedTerms' => $approvedTerms,
                'sourcePaymentTerms' => $paymentTerms,
                'poNumber' => $mrf->po_number,
            ])->values()->all()
            : [];

        return [
            'classificationStatus' => $schedule ? 'configured_from_payment_schedule' : 'requires_finance_ap_classification',
            'originalApprovedTerms' => $approvedTerms,
            'sourcePaymentTerms' => $paymentTerms,
            'poNumber' => $mrf->po_number,
            'poAmount' => $poTotal,
            'currency' => $mrf->currency ?? 'NGN',
            'stages' => $stages,
        ];
    }

    /**
     * Return a configured stage only when its required evidence includes the
     * uploaded document category. An absent/ambiguous schedule is not guessed.
     *
     * @return array<string, mixed>|null
     */
    public function milestoneForSupportingDocument(MRF $mrf, ProcurementDocument $document): ?array
    {
        if (! in_array($document->type, [
            ProcurementDocument::TYPE_WAYBILL,
            ProcurementDocument::TYPE_JCC,
        ], true)) {
            return null;
        }

        $schedule = $mrf->paymentSchedule;
        if (! $schedule) {
            return null;
        }

        $schedule->loadMissing('milestones');
        $milestone = $schedule->milestones->first(function (PaymentMilestone $milestone) use ($document) {
            $requiredDocuments = is_array($milestone->required_documents)
                ? $milestone->required_documents
                : [];
            $triggerMatchesDocument = match ($milestone->trigger_condition) {
                PaymentMilestone::TRIGGER_UPON_DELIVERY => in_array($document->type, $requiredDocuments, true),
                PaymentMilestone::TRIGGER_UPON_COMPLETION => $document->type === ProcurementDocument::TYPE_JCC
                    && in_array($document->type, $requiredDocuments, true),
                default => false,
            };

            return ! in_array($milestone->status, [
                PaymentMilestone::STATUS_PAID,
                PaymentMilestone::STATUS_COMPLETE,
            ], true)
                && $triggerMatchesDocument;
        });

        if (! $milestone) {
            return null;
        }

        return [
            'stage_id' => 'scm-milestone-'.$milestone->id,
            'scm_milestone_id' => (string) $milestone->id,
            'sequence' => (int) $milestone->milestone_number,
            'payment_percentage' => (float) $milestone->percentage,
            'trigger' => $milestone->trigger_condition,
            'required_evidence_categories' => $milestone->required_documents ?? [],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildLineItems(MRF $mrf): array
    {
        return $mrf->items->map(fn ($item) => [
            'description' => $item->item_name ?? $item->description,
            'quantity' => (float) ($item->quantity ?? 0),
            'unit' => $item->unit,
            'unitPrice' => (float) ($item->unit_price ?? 0),
            'total' => (float) ($item->quantity ?? 0) * (float) ($item->unit_price ?? 0),
        ])->values()->all();
    }

    /**
     * Authoritative SCM approval history for Finance AP (read-only).
     * Includes authority label, actual approver name (when recorded), role, and timestamp.
     *
     * @return list<array<string, mixed>>
     */
    public function buildApprovalsSummary(MRF $mrf): array
    {
        return MRFApprovalHistory::query()
            ->with('performer:id,name')
            ->where('mrf_id', $mrf->id)
            ->orderBy('created_at')
            ->get()
            ->map(function (MRFApprovalHistory $row) {
                $authority = $this->approvalAuthority($row->stage, $row->performer_role);
                $performerName = trim((string) ($row->performer_name ?? ''));
                if ($performerName === '' && $row->performer) {
                    $performerName = trim((string) $row->performer->name);
                }

                return [
                    'stage' => $row->stage,
                    'action' => $row->action,
                    'status' => $this->approvalStatus($row->action),
                    'authority' => $authority['key'],
                    'authorityLabel' => $authority['label'],
                    'roleLabel' => $this->roleLabel($row->stage, $row->performer_role),
                    'performerRole' => $row->performer_role,
                    'performerName' => $performerName !== '' ? $performerName : null,
                    'performerNameAvailable' => $performerName !== '',
                    'remarks' => $row->remarks,
                    'eventReference' => (string) $row->id,
                    'timestamp' => $row->created_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Preserve SCD vs Executive vs Chairman as distinct authorities.
     * Does not treat chairman_payment (payment gate) as Chairman procurement approval.
     *
     * @return array{key: string, label: string}
     */
    private function approvalAuthority(string $stage, ?string $performerRole): array
    {
        $role = strtolower(trim((string) $performerRole));
        $stageKey = strtolower(trim($stage));

        // Payment-gate history is not a procurement-request Chairman approval.
        if ($stageKey === 'chairman_payment') {
            return ['key' => 'other', 'label' => $this->roleLabel($stage, $performerRole)];
        }

        if ($role === 'chairman' || $stageKey === 'chairman_review') {
            return ['key' => 'chairman', 'label' => 'Chairman'];
        }

        if ($role === 'executive' || $stageKey === 'executive_review') {
            return ['key' => 'executive', 'label' => 'Executive'];
        }

        if (in_array($role, ['supply_chain_director', 'supply_chain', 'director'], true)
            || in_array($stageKey, ['supply_chain_director_review', 'supply_chain_director_approved'], true)) {
            return ['key' => 'scd', 'label' => 'SCD'];
        }

        // Parallel first approval is the SCD/Executive gate. Admin actors for SCD
        // still count as SCD unless the performer role is explicitly executive.
        if ($stageKey === 'parallel_first_approval') {
            if ($role === 'executive') {
                return ['key' => 'executive', 'label' => 'Executive'];
            }

            return ['key' => 'scd', 'label' => 'SCD'];
        }

        return [
            'key' => 'other',
            'label' => $this->roleLabel($stage, $performerRole),
        ];
    }

    private function approvalStatus(?string $action): string
    {
        $value = strtolower(trim((string) $action));

        return match ($value) {
            'approved', 'vendor_approved', 'signed_po' => 'approved',
            'rejected' => 'rejected',
            'returned', 'changes_requested' => 'returned',
            default => $value !== '' ? $value : 'completed',
        };
    }

    private function roleLabel(string $stage, ?string $performerRole): string
    {
        if ($performerRole && isset(self::ROLE_LABELS[$performerRole])) {
            return self::ROLE_LABELS[$performerRole];
        }

        if (isset(self::ROLE_LABELS[$stage])) {
            return self::ROLE_LABELS[$stage];
        }

        return ucwords(str_replace('_', ' ', $performerRole ?: $stage));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildDocumentManifest(MRF $mrf): array
    {
        $documents = $this->activeDocuments($mrf);
        $availability = $this->documentAvailability($documents);
        $primaryPoId = $this->primaryPurchaseOrderId($documents, $availability);

        return $documents
            ->map(function (ProcurementDocument $doc) use ($availability, $primaryPoId, $mrf) {
                $isAvailable = $availability[$doc->id];

                return [
                    'documentId' => (string) $doc->id,
                    'type' => $this->mapFinanceApDocumentType($doc->type),
                    'scmDocumentType' => $doc->type,
                    'fileName' => $doc->file_name,
                    'fileUrl' => $isAvailable
                        ? $this->documentService->freshAuthorizedUrlForDocument($doc)
                        : null,
                    'version' => (int) $doc->version,
                    'uploadedAt' => $doc->uploaded_at?->toIso8601String(),
                    'isLatest' => true,
                    'available' => $isAvailable,
                    'isPrimary' => $primaryPoId === $doc->id,
                    'poNumber' => $mrf->po_number,
                    'remarks' => $doc->metadata['remarks'] ?? null,
                    ...$this->invoiceClassification($doc),
                    'sha256' => $this->documentChecksum($doc),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * The MRF's documents as Finance AP lists them for a PO, without download links:
     * Finance AP fetches a file through the document refresh endpoint when it is used.
     *
     * @return list<array<string, mixed>>
     */
    public function buildDocumentList(MRF $mrf): array
    {
        $documents = $this->activeDocuments($mrf);
        $availability = $this->documentAvailability($documents);
        $primaryPoId = $this->primaryPurchaseOrderId($documents, $availability);

        return $documents
            ->map(fn (ProcurementDocument $doc) => [
                'documentId' => (string) $doc->id,
                'type' => $this->mapFinanceApDocumentType($doc->type),
                'scmDocumentType' => $doc->type,
                'fileName' => $doc->file_name,
                'version' => (int) $doc->version,
                'uploadedAt' => $doc->uploaded_at?->toIso8601String(),
                'isLatest' => true,
                'available' => $availability[$doc->id],
                'isPrimary' => $primaryPoId === $doc->id,
                'poNumber' => $mrf->po_number,
                'remarks' => $doc->metadata['remarks'] ?? null,
                ...$this->invoiceClassification($doc),
            ])
            ->values()
            ->all();
    }

    /**
     * Active documents for the MRF and its selected vendor.
     *
     * @return \Illuminate\Support\Collection<int, ProcurementDocument>
     */
    private function activeDocuments(MRF $mrf)
    {
        $vendorId = $this->documentService->resolveVendorId($mrf);

        $documents = ProcurementDocument::query()
            ->where('mrf_id', $mrf->id)
            ->where('is_active', true)
            ->where(function ($query) use ($vendorId) {
                $query->whereNull('vendor_id');
                if ($vendorId) {
                    $query->orWhere('vendor_id', $vendorId);
                }
            })
            ->orderBy('type')
            ->orderBy('version')
            ->orderBy('uploaded_at')
            ->orderBy('id')
            ->get();

        return $documents
            ->groupBy('type')
            ->map(fn ($versions) => $versions->last())
            ->values()
            ->sortBy(fn (ProcurementDocument $doc) => match ($doc->type) {
                ProcurementDocument::TYPE_SIGNED_PO => 0,
                ProcurementDocument::TYPE_PO_PDF => 1,
                default => 2,
            })
            ->values();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ProcurementDocument>  $documents
     * @return array<int, bool>
     */
    private function documentAvailability($documents): array
    {
        return $documents
            ->mapWithKeys(fn (ProcurementDocument $doc) => [
                $doc->id => $this->documentService->isAvailableForFinanceAp($doc),
            ])
            ->all();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ProcurementDocument>  $documents
     * @param  array<int, bool>  $availability
     */
    private function primaryPurchaseOrderId($documents, array $availability): ?int
    {
        $primary = $documents->first(fn (ProcurementDocument $doc) =>
            in_array($doc->type, [
                ProcurementDocument::TYPE_SIGNED_PO,
                ProcurementDocument::TYPE_PO_PDF,
            ], true)
            && ($availability[$doc->id] ?? false)
        );

        return $primary?->id;
    }

    /**
     * @return array{invoiceStatus?: string, isSubmitted?: bool, isVerified?: bool}
     */
    private function invoiceClassification(ProcurementDocument $document): array
    {
        return match ($document->type) {
            ProcurementDocument::TYPE_VENDOR_INVOICE => [
                'invoiceStatus' => 'submitted',
                'isSubmitted' => true,
                'isVerified' => false,
            ],
            ProcurementDocument::TYPE_SUPPORTING_VENDOR_INVOICE => [
                'invoiceStatus' => 'supporting',
                'isSubmitted' => false,
                'isVerified' => false,
            ],
            default => [],
        };
    }

    public function mapFinanceApDocumentType(string $scmType): string
    {
        return match ($scmType) {
            ProcurementDocument::TYPE_SIGNED_PO,
            ProcurementDocument::TYPE_PO_PDF => 'purchase_order',
            ProcurementDocument::TYPE_VENDOR_INVOICE => 'invoice',
            ProcurementDocument::TYPE_SUPPORTING_VENDOR_INVOICE => 'supporting_invoice',
            ProcurementDocument::TYPE_PFI => 'pfi',
            ProcurementDocument::TYPE_GRN => 'grn',
            ProcurementDocument::TYPE_WAYBILL => 'waybill',
            ProcurementDocument::TYPE_DELIVERY_CONFIRMATION => 'delivery_note',
            default => $scmType,
        };
    }

    private function documentChecksum(ProcurementDocument $document): ?string
    {
        $path = $document->file_path;

        if (! $path || str_starts_with($path, 'http')) {
            return null;
        }

        $disk = config('filesystems.documents_disk', env('DOCUMENTS_DISK', 's3'));

        try {
            if (Storage::disk($disk)->exists($path)) {
                return hash('sha256', Storage::disk($disk)->get($path));
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    private function resolvePoTotal(MRF $mrf, ?PaymentSchedule $schedule): float
    {
        // Per-line VAT POs store the VAT-inclusive total in po_value. Legacy POs keep
        // the original (pre-tax quotation) resolution below.
        if (PoTaxCalculator::isPerLine($mrf->tax_mode) && (float) ($mrf->po_value ?? 0) > 0) {
            return (float) $mrf->po_value;
        }

        $quotation = $mrf->selectedQuotation();

        if ($quotation && (float) $quotation->total_amount > 0) {
            return (float) $quotation->total_amount;
        }

        if ($schedule && $schedule->milestones->isNotEmpty()) {
            return (float) $schedule->milestones->sum(fn (PaymentMilestone $m) => (float) ($m->amount ?? 0));
        }

        return (float) ($mrf->estimated_cost ?? 0);
    }

    private function nextPackageVersion(MRF $mrf): int
    {
        return (int) FinanceSyncEvent::query()
            ->where('mrf_id', $mrf->id)
            ->where('event_type', 'package_push')
            ->where('status', FinanceSyncEvent::STATUS_SUCCESS)
            ->count() + 1;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildProvenance(MRF $mrf): array
    {
        $attestation = PoCreationAttestation::query()
            ->where('mrf_id', $mrf->id)
            ->first();

        if (! $attestation) {
            return [
                'schema' => 'scm.po.provenance.v1',
                'status' => 'unverified_historical_or_legacy',
                'reason' => 'no_server_recorded_creation_attestation',
                'scmTransactionId' => $mrf->scm_transaction_id,
                'mrfId' => $mrf->mrf_id,
                'formattedMrfId' => $mrf->formatted_id,
                'poNumber' => $mrf->po_number,
            ];
        }

        return [
            'schema' => 'scm.po.provenance.v1',
            'status' => 'scm_created_under_active_integration',
            'procurementEventId' => $attestation->procurement_event_id,
            'scmTransactionId' => $attestation->scm_transaction_id,
            'mrfId' => $attestation->mrf_reference,
            'formattedMrfId' => $attestation->formatted_mrf_id,
            'poNumber' => $mrf->po_number,
            'createdPoNumber' => $attestation->po_number,
            'source' => $attestation->source,
            'attestedAt' => $attestation->created_at?->toIso8601String(),
            'integrationActivatedAt' => $attestation->integration_activated_at?->toIso8601String(),
            'createdByUserId' => $attestation->created_by,
        ];
    }
}
