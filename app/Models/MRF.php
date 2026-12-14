<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use App\Services\DashboardStatsCache;
use App\Services\MrfParallelFirstApprovalService;
use App\Services\WorkflowStateService;
use App\Support\ListCountCache;
use App\Support\PurchaseOrderCurrency;
use App\Support\TableColumnCache;

class MRF extends Model
{
    protected $table = 'm_r_f_s';

    protected static function booted(): void
    {
        static::creating(function (MRF $mrf) {
            if (empty($mrf->scm_transaction_id)) {
                $mrf->scm_transaction_id = (string) Str::uuid();
            }
        });

        static::updating(function (MRF $mrf) {
            if ($mrf->isDirty('scm_transaction_id')) {
                $mrf->scm_transaction_id = $mrf->getOriginal('scm_transaction_id');
            }
        });

        static::saved(function (MRF $mrf) {
            ListCountCache::bump('mrf');
            // PO list uses a separate ListCountCache scope (`mrf_po`).
            ListCountCache::bump('mrf_po');
            // Draft autosaves mutate PO form fields frequently. Busting every
            // dashboard cache on each keystroke-save makes draft saves and
            // subsequent dashboard loads unnecessarily expensive.
            if ($mrf->isPoDraftOnlyAttributeChange()) {
                // PO draft/pending bucket counts still change on first draft save.
                DashboardStatsCache::forget('dashboard.po.summary_counts');

                return;
            }
            DashboardStatsCache::forgetAll();
        });
        static::deleted(function () {
            DashboardStatsCache::forgetAll();
            ListCountCache::bump('mrf');
            ListCountCache::bump('mrf_po');
        });
    }

    /**
     * True when the latest save only touched PO draft / form fields (no workflow progress).
     */
    public function isPoDraftOnlyAttributeChange(): bool
    {
        $changed = array_keys($this->getChanges());
        if ($changed === []) {
            return false;
        }

        $draftOnly = [
            'po_draft_saved_at',
            'ship_to_address',
            'tax_rate',
            'tax_amount',
            'tax_mode',
            'discount_type',
            'discount_value',
            'discount_amount',
            'po_special_terms',
            'custom_terms',
            'po_terms_mode',
            'po_type',
            'po_payment_terms',
            'invoice_submission_email',
            'invoice_submission_cc',
            'remarks',
            'expected_delivery_date',
            'procurement_manager_id',
            'currency',
            'po_number',
            'linked_po_id',
            'updated_at',
            'po_generation_error',
            'po_generation_failed_at',
        ];

        return collect($changed)->diff($draftOnly)->isEmpty();
    }

    /**
     * Cross-system identifier fields for API responses.
     *
     * @return array{scmTransactionId: ?string, scm_transaction_id: ?string}
     */
    public function scmTransactionApiFields(): array
    {
        return array_merge([
            'scmTransactionId' => $this->scm_transaction_id,
            'scm_transaction_id' => $this->scm_transaction_id,
        ], $this->poOriginApiFields(), $this->poDraftApiFields(), $this->poRevisionApiFields());
    }

    public function isPoDraft(): bool
    {
        return $this->po_draft_saved_at !== null
            && trim((string) ($this->unsigned_po_url ?? '')) === '';
    }

    /**
     * PO list rows: finalised POs (po_number) and in-progress drafts (po_draft_saved_at, no PDF yet).
     *
     * Uses index-friendly predicates: po_number equality / NOT NULL, and a single
     * draft branch with (NULL OR '') on unsigned_po_url so planners can use
     * mrfs_po_number_idx / mrfs_po_draft_saved_at_idx / mrfs_po_draft_active_idx.
     */
    public function scopeForPoList($query)
    {
        return $query->where(function ($q) {
            $q->where(function ($inner) {
                $inner->whereNotNull('po_number')->where('po_number', '!=', '');
            })->orWhere(function ($inner) {
                $inner->whereNotNull('unsigned_po_url')->where('unsigned_po_url', '!=', '');
            })->orWhere(function ($inner) {
                $inner->whereNotNull('po_draft_saved_at')
                    ->where(function ($unsigned) {
                        $unsigned->whereNull('unsigned_po_url')
                            ->orWhere('unsigned_po_url', '=', '');
                    });
            });
        });
    }

    /**
     * Workflow states indicating a PO lifecycle rejection.
     *
     * @return list<string>
     */
    public static function poRejectedWorkflowStates(): array
    {
        return [
            WorkflowStateService::STATE_SUPPLY_CHAIN_DIRECTOR_REJECTED,
            WorkflowStateService::STATE_EXECUTIVE_REJECTED,
        ];
    }

    /**
     * Workflow states indicating a PO lifecycle completion.
     *
     * @return list<string>
     */
    public static function poCompletedWorkflowStates(): array
    {
        return [
            WorkflowStateService::STATE_CLOSED,
            WorkflowStateService::STATE_OPERATIONALLY_COMPLETE,
            WorkflowStateService::STATE_FINANCIALLY_COMPLETE,
            WorkflowStateService::STATE_GRN_COMPLETED,
            WorkflowStateService::STATE_PAYMENT_PROCESSED,
        ];
    }

    /**
     * PO tab status buckets (draft / pending / signed / rejected / completed).
     */
    public function scopeWithPoLifecycleStatus($query, string $status)
    {
        $bucket = strtolower(trim($status));
        if ($bucket === '' || $bucket === 'all') {
            return $query;
        }

        return match ($bucket) {
            'draft' => $query->whereNotNull('po_draft_saved_at')
                ->where(function ($unsigned) {
                    $unsigned->whereNull('unsigned_po_url')
                        ->orWhere('unsigned_po_url', '=', '');
                }),
            'signed' => $query->where(function ($signed) {
                $signed->where(function ($url) {
                    $url->whereNotNull('signed_po_url')->where('signed_po_url', '!=', '');
                })->orWhereNotNull('po_signed_at');
            }),
            'rejected' => $query->where(function ($q) {
                $q->where('status', 'rejected')
                    ->orWhereIn('workflow_state', self::poRejectedWorkflowStates())
                    ->orWhereNotNull('rejected_at');
            }),
            'completed' => $query->where(function ($q) {
                $q->where('grn_completed', true)
                    ->orWhere('status', 'completed')
                    ->orWhereIn('workflow_state', self::poCompletedWorkflowStates());
            }),
            'pending' => $query->whereNotNull('unsigned_po_url')
                ->where('unsigned_po_url', '!=', '')
                ->where(function ($signed) {
                    $signed->whereNull('signed_po_url')->orWhere('signed_po_url', '=', '');
                })
                ->whereNull('po_signed_at'),
            default => $query,
        };
    }

    /**
     * Filter by one or more workflow_state values.
     *
     * @param  list<string>  $states
     */
    public function scopeWorkflowStates($query, array $states)
    {
        $states = array_values(array_filter(array_map('trim', $states)));

        if ($states === []) {
            return $query;
        }

        return $query->whereIn('workflow_state', $states);
    }

    /**
     * MRFs awaiting parallel first approval (Executive or SCD).
     */
    public function scopePendingParallelFirstApproval($query)
    {
        return $query
            ->where('workflow_state', MrfParallelFirstApprovalService::STATE)
            ->whereNull('first_approval_by_role')
            // Defensive: exclude items where a Supply Chain Director approval was
            // already recorded in the approval history table. This handles cases
            // where the approval log was written but the `first_approval_by_role`
            // column was not updated due to a bug or race.
            ->whereNotExists(function ($q) {
                $q->select(\DB::raw(1))
                    ->from('mrf_approval_history')
                    ->whereColumn('mrf_approval_history.mrf_id', 'm_r_f_s.id')
                    ->where('mrf_approval_history.action', 'approved')
                    ->where(function ($sq) {
                        $sq->where('mrf_approval_history.stage', 'like', '%supply_chain%')
                           ->orWhere('mrf_approval_history.performer_role', 'supply_chain_director')
                           ->orWhere('mrf_approval_history.performer_role', 'supply_chain')
                           ->orWhere('mrf_approval_history.performer_role', 'director');
                    });
            });
    }

    /**
     * MRFs awaiting action on role-specific approval dashboards.
     *
     * Membership is based on workflow_state (the field the approve endpoints
     * check). A stale current_stage such as parallel_first_approval must not
     * keep an MRF in this queue after workflow_state has moved to
     * supply_chain_director_approved or procurement_review. The dashboard asks
     * for pending_for_role=scd, so role aliases are matched against the
     * canonical performer_role stored on approval history.
     */
    public function scopePendingForRole($query, string $role)
    {
        $role = strtolower(trim($role));

        $canonical = match ($role) {
            'scd', 'supply_chain_director', 'supply_chain', 'director' => 'supply_chain_director',
            'executive' => 'executive',
            'chairman' => 'chairman',
            default => $role,
        };

        $historyRoles = match ($canonical) {
            'supply_chain_director' => ['supply_chain_director', 'supply_chain', 'director', 'scd'],
            'executive' => ['executive'],
            default => array_values(array_unique([$canonical, $role])),
        };

        $notYetApprovedByRole = function ($q) use ($canonical, $historyRoles): void {
            $q->whereNotExists(function ($subquery) use ($historyRoles): void {
                $subquery->select(\DB::raw(1))
                    ->from('mrf_approval_history')
                    ->whereColumn('mrf_approval_history.mrf_id', 'm_r_f_s.id')
                    ->where('mrf_approval_history.action', 'approved')
                    ->where('mrf_approval_history.stage', 'parallel_first_approval')
                    ->whereIn('mrf_approval_history.performer_role', $historyRoles);
            });

            if ($canonical === 'supply_chain_director') {
                $q->whereNull('director_approved_at')
                    ->whereNull('scd_approved_at')
                    ->where(function ($flag): void {
                        $flag->whereNull('first_approval_by_role')
                            ->orWhereNotIn('first_approval_by_role', [
                                'supply_chain_director',
                                'supply_chain',
                                'director',
                                'scd',
                            ]);
                    });
            }

            if ($canonical === 'executive') {
                $q->where(function ($flag): void {
                    $flag->whereNull('executive_approved')
                        ->orWhere('executive_approved', false);
                })->where(function ($flag): void {
                    $flag->whereNull('first_approval_by_role')
                        ->orWhere('first_approval_by_role', '!=', 'executive');
                });
            }
        };

        return match ($canonical) {
            'executive' => $query->where(function ($q) use ($notYetApprovedByRole): void {
                $q->where('workflow_state', 'executive_review')
                    ->orWhere(function ($parallel) use ($notYetApprovedByRole): void {
                        $parallel->where('workflow_state', MrfParallelFirstApprovalService::STATE)
                            ->where($notYetApprovedByRole);
                    })
                    ->orWhere(function ($legacy) use ($notYetApprovedByRole): void {
                        $legacy->where(function ($empty): void {
                            $empty->whereNull('workflow_state')->orWhere('workflow_state', '');
                        })->where(function ($stages) use ($notYetApprovedByRole): void {
                            $stages->whereIn('current_stage', ['executive_review', 'executive'])
                                ->orWhere(function ($parallel) use ($notYetApprovedByRole): void {
                                    $parallel->where('current_stage', 'parallel_first_approval')
                                        ->where($notYetApprovedByRole);
                                });
                        });
                    });
            }),
            'supply_chain_director' => $query->where(function ($q) use ($notYetApprovedByRole): void {
                $q->whereIn('workflow_state', [
                    'supply_chain_director_review',
                    'vendor_selected',
                    'invoice_received',
                ])
                    ->orWhere(function ($parallel) use ($notYetApprovedByRole): void {
                        // workflow_state only. A leftover current_stage of
                        // parallel_first_approval must not resurrect an MRF
                        // whose workflow has already moved on.
                        $parallel->where('workflow_state', MrfParallelFirstApprovalService::STATE)
                            ->where($notYetApprovedByRole);
                    })
                    ->orWhere(function ($legacy) use ($notYetApprovedByRole): void {
                        $legacy->where(function ($empty): void {
                            $empty->whereNull('workflow_state')->orWhere('workflow_state', '');
                        })->where(function ($stages) use ($notYetApprovedByRole): void {
                            $stages->whereIn('current_stage', [
                                'supply_chain_director_review',
                                'director_review',
                                'final_approval',
                            ])->orWhere(function ($parallel) use ($notYetApprovedByRole): void {
                                $parallel->where('current_stage', 'parallel_first_approval')
                                    ->where($notYetApprovedByRole);
                            });
                        });
                    })
                    ->orWhere(function ($stagePending): void {
                        $stagePending->whereIn('current_stage', [
                            'supply_chain_director_review',
                            'director_review',
                            'final_approval',
                        ])->whereIn('workflow_state', [
                            'supply_chain_director_review',
                            'director_review',
                            'final_approval',
                            'vendor_selected',
                            'invoice_received',
                        ]);
                    })
                    ->orWhere(function ($po): void {
                        $po->whereIn('workflow_state', ['po_generated', 'pending_scd_signature'])
                            ->whereNotNull('unsigned_po_url')
                            ->where('unsigned_po_url', '!=', '')
                            ->where(function ($signed): void {
                                $signed->whereNull('signed_po_url')->orWhere('signed_po_url', '=', '');
                            })
                            ->whereNull('po_signed_at');
                    });
            }),
            'chairman' => $query->where(function ($q) {
                $q->whereIn('current_stage', ['chairman_review', 'chairman', 'chairman_payment'])
                    ->orWhere('status', 'chairman_payment')
                    ->orWhere('status', 'like', '%chairman%');
            }),
            default => $query,
        };
    }

    /**
     * Draft PO badge fields for list/detail responses.
     *
     * @return array{
     *   is_po_draft: bool,
     *   isPoDraft: bool,
     *   po_draft_saved_at: ?string,
     *   poDraftSavedAt: ?string,
     *   po_generation_error: ?string,
     *   poGenerationError: ?string,
     *   po_generation_failed_at: ?string,
     *   poGenerationFailedAt: ?string
     * }
     */
    public function poDraftApiFields(): array
    {
        $isDraft = $this->isPoDraft();
        $savedAt = $this->po_draft_saved_at?->toIso8601String();
        $genError = filled($this->po_generation_error ?? null) ? (string) $this->po_generation_error : null;
        $genFailedAt = $this->po_generation_failed_at?->toIso8601String();

        return [
            'is_po_draft' => $isDraft,
            'isPoDraft' => $isDraft,
            'po_draft_saved_at' => $savedAt,
            'poDraftSavedAt' => $savedAt,
            'po_generation_error' => $genError,
            'poGenerationError' => $genError,
            'po_generation_failed_at' => $genFailedAt,
            'poGenerationFailedAt' => $genFailedAt,
        ];
    }

    /**
     * Signed-PO revision fields for list/detail/edit payloads.
     *
     * @return array<string, mixed>
     */
    public function poRevisionApiFields(): array
    {
        $history = is_array($this->revision_history) ? array_values($this->revision_history) : [];
        $latest = $history !== [] ? $history[array_key_last($history)] : null;
        $unlockedAt = $this->unlocked_at?->toIso8601String();

        $revisionNumber = (int) ($this->revision_number ?? 0);
        $status = strtolower(trim((string) ($this->status ?? '')));
        $state = strtolower(trim((string) ($this->workflow_state ?? '')));
        $awaitingRenewedApproval = $revisionNumber > 0 && (
            $status === WorkflowStateService::STATE_PENDING_SCD_SIGNATURE
            || $status === 'awaiting_scd_signature'
            || $state === WorkflowStateService::STATE_PENDING_SCD_SIGNATURE
            || $state === WorkflowStateService::STATE_PENDING_REVISION
            || $status === WorkflowStateService::STATE_PENDING_REVISION
        );

        return [
            'revision_number' => $revisionNumber,
            'revisionNumber' => $revisionNumber,
            'revision_history' => $history,
            'revisionHistory' => $history,
            'latest_revision_summary' => is_array($latest) ? ($latest['changed_fields'] ?? null) : null,
            'latestRevisionSummary' => is_array($latest) ? ($latest['changed_fields'] ?? null) : null,
            'awaiting_renewed_approval' => $awaitingRenewedApproval,
            'awaitingRenewedApproval' => $awaitingRenewedApproval,
            'unlocked_by' => $this->unlocked_by,
            'unlockedBy' => $this->unlocked_by,
            'unlocked_at' => $unlockedAt,
            'unlockedAt' => $unlockedAt,
            'unlock_reason' => $this->unlock_reason,
            'unlockReason' => $this->unlock_reason,
        ];
    }

    /**
     * PO form fields for draft/edit hydrate (GET /mrfs/{id}?for_po=1 and draft save).
     *
     * @return array<string, mixed>
     */
    public function poFormApiFields(): array
    {
        $delivery = $this->expected_delivery_date
            ? $this->expected_delivery_date->format('Y-m-d')
            : null;
        $paymentTerms = filled($this->po_payment_terms ?? null)
            ? (string) $this->po_payment_terms
            : null;

        $selectedVendor = null;
        $selectedVendorId = null;

        if ($this->relationLoaded('selectedVendor')) {
            $selectedVendor = $this->selectedVendor;
        } elseif (! empty($this->selected_vendor_id)) {
            $selectedVendor = $this->selectedVendor()->first();
        }

        if ($selectedVendor) {
            $selectedVendorId = (string) ($selectedVendor->vendor_id ?? '');
            $selectedVendor = [
                'id' => $selectedVendor->vendor_id,
                'vendor_id' => $selectedVendor->vendor_id,
                'name' => $selectedVendor->name,
                'email' => $selectedVendor->email,
                'phone' => $selectedVendor->phone,
                'address' => $selectedVendor->address,
                'contact_person' => $selectedVendor->contact_person,
            ];
        }

        $poNumber = $this->effectivePoNumber();

        return array_merge([
            'po_number' => $poNumber,
            'poNumber' => $poNumber,
            'po_type' => $this->po_type,
            'poType' => $this->po_type,
            'ship_to_address' => $this->ship_to_address,
            'shipToAddress' => $this->ship_to_address,
            'tax_rate' => $this->tax_rate !== null ? (float) $this->tax_rate : null,
            'taxRate' => $this->tax_rate !== null ? (float) $this->tax_rate : null,
            'tax_amount' => $this->tax_amount !== null ? (float) $this->tax_amount : null,
            'taxAmount' => $this->tax_amount !== null ? (float) $this->tax_amount : null,
            'tax_mode' => $this->tax_mode,
            'taxMode' => $this->tax_mode,
            'discount_type' => $this->discount_type,
            'discountType' => $this->discount_type,
            'discount_value' => $this->discount_value !== null ? (float) $this->discount_value : null,
            'discountValue' => $this->discount_value !== null ? (float) $this->discount_value : null,
            'discount_amount' => $this->discount_amount !== null ? (float) $this->discount_amount : null,
            'discountAmount' => $this->discount_amount !== null ? (float) $this->discount_amount : null,
            'custom_terms' => $this->custom_terms,
            'customTerms' => $this->custom_terms,
            'po_terms_mode' => $this->po_terms_mode,
            'poTermsMode' => $this->po_terms_mode,
            'terms_mode' => $this->po_terms_mode,
            'termsMode' => $this->po_terms_mode,
            'po_payment_terms' => $paymentTerms,
            'poPaymentTerms' => $paymentTerms,
            'payment_terms' => $paymentTerms,
            'paymentTerms' => $paymentTerms,
            'invoice_submission_email' => $this->invoice_submission_email,
            'invoiceSubmissionEmail' => $this->invoice_submission_email,
            'invoice_submission_cc' => $this->invoice_submission_cc,
            'invoiceSubmissionCc' => $this->invoice_submission_cc,
            'remarks' => $this->remarks,
            'expected_delivery_date' => $delivery,
            'expectedDeliveryDate' => $delivery,
            'delivery_date' => $delivery,
            'deliveryDate' => $delivery,
            'actual_delivery_date' => $this->grn_completed_at?->toIso8601String(),
            'actualDeliveryDate' => $this->grn_completed_at?->toIso8601String(),
            'delivery_status' => \App\Support\ProcurementDeliveryStatus::calculate($this),
            'deliveryStatus' => \App\Support\ProcurementDeliveryStatus::calculate($this),
            'rfq_issued_at' => $this->rfq_issued_at?->toIso8601String(),
            'rfqIssuedAt' => $this->rfq_issued_at?->toIso8601String(),
            'quotation_received_at' => $this->quotation_received_at?->toIso8601String(),
            'quotationReceivedAt' => $this->quotation_received_at?->toIso8601String(),
            'unsigned_po_url' => $this->unsigned_po_url,
            'unsignedPoUrl' => $this->unsigned_po_url,
            'signed_po_url' => $this->signed_po_url,
            'signedPoUrl' => $this->signed_po_url,
            'selected_vendor_id' => $this->selected_vendor_id !== null ? (int) $this->selected_vendor_id : null,
            'selectedVendorId' => $selectedVendorId,
            'selected_vendor' => $selectedVendor,
            'selectedVendor' => $selectedVendor,
        ], $this->currencyApiFields(), $this->poDraftApiFields());
    }

    /**
     * Flags for PO-generated / manual-PO MRFs used by frontend list filters.
     *
     * @return array{source: string, is_po_linked: bool, isPoLinked: bool, linked_po_id: ?string, linkedPoId: ?string}
     */
    /**
     * @return array{quickbooks_po_id: ?string, quickbooks_synced_at: ?string, quickbooks_sync_status: ?string}
     */
    public function quickbooksApiFields(): array
    {
        return [
            'quickbooks_po_id' => filled($this->quickbooks_po_id) ? (string) $this->quickbooks_po_id : null,
            'quickbooks_synced_at' => $this->quickbooks_synced_at?->toIso8601String(),
            'quickbooks_sync_status' => filled($this->quickbooks_sync_status) ? (string) $this->quickbooks_sync_status : null,
        ];
    }

    public function poOriginApiFields(): array
    {
        $source = $this->source ?? 'standard';
        if (! in_array($source, ['standard', 'po_generated'], true)) {
            $source = 'standard';
        }

        $isPoLinked = (bool) ($this->is_po_linked ?? false);
        $linkedPoId = filled($this->linked_po_id) ? (string) $this->linked_po_id : null;

        return [
            'source' => $source,
            'is_po_linked' => $isPoLinked,
            'isPoLinked' => $isPoLinked,
            'linked_po_id' => $linkedPoId,
            'linkedPoId' => $linkedPoId,
        ];
    }

    public function effectivePoNumber(): ?string
    {
        if (filled($this->po_number)) {
            return $this->po_number;
        }

        if (filled($this->linked_po_id)) {
            return $this->linked_po_id;
        }

        return null;
    }

    /**
     * ISO 4217 currency for PO line amounts (NGN default).
     *
     * @return array{currency: string}
     */
    public function currencyApiFields(): array
    {
        return [
            'currency' => PurchaseOrderCurrency::normalize($this->currency),
        ];
    }

    /**
     * Detect manual-PO quick-start payloads when explicit flags are omitted.
     */
    public static function inferPoGeneratedFromJustification(?string $justification): bool
    {
        $text = strtolower(trim((string) $justification));

        return $text !== ''
            && (
                str_contains($text, 'manual po created without rfq')
                || str_contains($text, 'vendor and pricing captured directly on the purchase order')
            );
    }

    protected $fillable = [
        'mrf_id',
        'formatted_id',
        'title',
        'category',
        'contract_type',
        'routed_reason',
        'urgency',
        'description',
        'quantity',
        'estimated_cost',
        'po_value',
        'currency',
        'justification',
        'requester_id',
        'requester_name',
        'department',
        'date',
        'status',
        'current_stage',
        'workflow_state',
        'first_approval_by_role',
        'approval_history',
        'rejection_reason',
        'rejection_comments',
        'rejected_by',
        'rejected_at',
        'is_resubmission',
        'previous_submission_id',
        'contract_type',
        'remarks',
        // PFI (Proforma Invoice)
        'pfi_url',
        'pfi_share_url',
        // Supporting Attachment
        'attachment_url',
        'attachment_share_url',
        'attachment_name',
        // Executive approval
        'executive_approved',
        'executive_approved_by',
        'executive_approved_at',
        'director_approved_at',
        'procurement_review_started_at',
        'procurement_approved_at',
        'scd_approved_at',
        'last_action_by_role',

        'director_approved_by',
        'director_remarks',

        'executive_remarks',
        // Chairman approval
        'chairman_approved',
        'chairman_approved_by',
        'chairman_approved_at',
        'chairman_remarks',
        // PO information
        'po_number',
        'quickbooks_po_id',
        'quickbooks_synced_at',
        'quickbooks_sync_status',
        'po_terms_mode',
        'payment_milestones',
        'unsigned_po_url',
        'unsigned_po_share_url',
        'signed_po_url',
        'signed_po_share_url',
        'po_version',
        'po_generated_at',
        'po_signed_at',
        'po_forwarded_to_vendor_at',
        'po_draft_saved_at',
        'rfq_issued_at',
        'quotation_received_at',
        // PO Details
        'ship_to_address',
        'tax_rate',
        'tax_amount',
        'tax_mode',
        'discount_type',
        'discount_value',
        'discount_amount',
        'po_special_terms',
        'invoice_submission_email',
        'invoice_submission_cc',
        'custom_terms',
        'po_terms_mode',
        'po_type',
        'po_payment_terms',
        'po_generation_error',
        'po_generation_failed_at',
        // Payment
        'payment_status',
        'payment_processed_at',
        'payment_approved_at',
        'payment_approved_by',
        'finance_approved_at',
        // GRN (Goods Received Note)
        'grn_requested',
        'grn_requested_at',
        'grn_requested_by',
        'grn_completed',
        'grn_completed_at',
        'grn_completed_by',
        'grn_url',
        'grn_share_url',
        // Vendor selection and invoice
        'selected_vendor_id',
        'source_rfq_id',
        'procurement_manager_id',
        'invoice_url',
        'invoice_share_url',
        'invoice_approved_by',
        'invoice_approved_at',
        'invoice_remarks',
        'expected_delivery_date',
        'scm_transaction_id',
        'source',
        'is_po_linked',
        'linked_po_id',
        'finance_ap_case_id',
        'finance_ap_status',
        'vendor_fulfilment_recorded_at',
        'force_closed_at',
        'force_closed_by',
        'force_close_reason',
        'force_close_previous_status',
        'force_close_previous_workflow_state',
        'unlocked_by',
        'unlocked_at',
        'unlock_reason',
        'revision_number',
        'revision_history',
        'revision_snapshot',
    ];

    protected $casts = [
        'estimated_cost' => 'decimal:2',
        'po_value' => 'decimal:2',
        'date' => 'date',
        'is_resubmission' => 'boolean',
        'is_po_linked' => 'boolean',
        'payment_milestones' => 'array',
        'approval_history' => 'array',
        'executive_approved' => 'boolean',
        'executive_approved_at' => 'datetime',
        'chairman_approved' => 'boolean',
        'chairman_approved_at' => 'datetime',
        'procurement_review_started_at' => 'datetime',
        'procurement_approved_at' => 'datetime',
        'scd_approved_at' => 'datetime',
        'director_approved_at' => 'datetime',
        'finance_approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'po_generated_at' => 'datetime',
        'quickbooks_synced_at' => 'datetime',
        'po_signed_at' => 'datetime',
        'po_forwarded_to_vendor_at' => 'datetime',
        'po_draft_saved_at' => 'datetime',
        'rfq_issued_at' => 'datetime',
        'quotation_received_at' => 'datetime',
        'po_generation_failed_at' => 'datetime',
        // Note: tax_rate and tax_amount casts commented out until migration runs
        // Uncomment after running: php artisan migrate (migration: 2026_01_24_180004_add_po_details_to_m_r_f_s_table)
        // 'tax_rate' => 'decimal:2',
        // 'tax_amount' => 'decimal:2',
        'payment_processed_at' => 'datetime',
        'payment_approved_at' => 'datetime',
        'grn_requested' => 'boolean',
        'grn_requested_at' => 'datetime',
        'grn_completed' => 'boolean',
        'grn_completed_at' => 'datetime',
        'invoice_approved_at' => 'datetime',
        'expected_delivery_date' => 'date',
        'unlocked_at' => 'datetime',
        'revision_number' => 'integer',
        'revision_history' => 'array',
        'revision_snapshot' => 'array',
        'vendor_fulfilment_recorded_at' => 'datetime',
        'force_closed_at' => 'datetime',
    ];

    public function unlockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'unlocked_by');
    }

    /**
     * Get the user who requested this MRF
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requester_id');
    }

    /**
     * Get RFQs created from this MRF
     */
    /**
     * Multi-line RFQ this PO draft was generated from (award → PO).
     */
    public function sourceRfq(): BelongsTo
    {
        return $this->belongsTo(RFQ::class, 'source_rfq_id');
    }

    public function rfqs()
    {
        return $this->hasMany(RFQ::class, 'mrf_id');
    }

    public function quotations()
    {
        return $this->hasManyThrough(
            \App\Models\Quotation::class,
            \App\Models\RFQ::class,
            'mrf_id',
            'rfq_id',
            'id',
            'id'
        );
    }
    /**
     * Get MRF items
     */
    public function items(): HasMany
    {
        return $this->hasMany(MRFItem::class, 'mrf_id');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /**
     * Get approval history
     */
    public function approvalHistory(): HasMany
    {
        return $this->hasMany(MRFApprovalHistory::class, 'mrf_id')->orderBy('created_at', 'asc');
    }

    /**
     * Get executive who approved this MRF
     */
    public function executiveApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executive_approved_by');
    }

    /**
     * Get chairman who approved this MRF
     */
    public function chairmanApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'chairman_approved_by');
    }

    /**
     * User linked from director_approved_by when that column stores a user id.
     * If the column stores a plain name string, this relation resolves to null
     * and API consumers fall back to the raw string.
     */
    public function directorApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'director_approved_by');
    }

    /**
     * Get user who rejected this MRF
     */
    public function rejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    /**
     * Get previous submission if this is a resubmission
     */
    public function previousSubmission(): BelongsTo
    {
        return $this->belongsTo(MRF::class, 'previous_submission_id');
    }

    /**
     * Get payment approver
     */
    public function paymentApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payment_approved_by');
    }

    /**
     * Get selected vendor
     */
    public function selectedVendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'selected_vendor_id');
    }

    public function procurementManager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'procurement_manager_id');
    }

    public function priceComparisons(): HasMany
    {
        return $this->hasMany(PriceComparison::class, 'purchase_order_id');
    }

    public function procurementDocuments(): HasMany
    {
        return $this->hasMany(ProcurementDocument::class, 'mrf_id');
    }

    public function paymentSchedule(): HasOne
    {
        return $this->hasOne(PaymentSchedule::class, 'mrf_id');
    }

    /**
     * If procurement never used the price-comparison API, build rows from
     * RFQ quotations (one per vendor, latest quote) so vendor selection can proceed.
     */
    public function syncPriceComparisonsFromQuotations(): int
    {
        if ($this->priceComparisons()->exists()) {
            return $this->priceComparisons()->count();
        }

        $quotations = $this->quotations()
            ->with(['vendor', 'items'])
            ->orderByDesc('created_at')
            ->get()
            ->unique('vendor_id')
            ->values();

        $created = 0;
        foreach ($quotations as $quotation) {
            if (empty($quotation->vendor_id)) {
                continue;
            }

            $total = (float) ($quotation->total_amount ?? $quotation->price ?? 0);
            if ($total <= 0 && $quotation->relationLoaded('items')) {
                $total = (float) $quotation->items->sum('total_price');
            } elseif ($total <= 0) {
                $total = (float) $quotation->items()->sum('total_price');
            }
            if ($total <= 0) {
                continue;
            }

            $label = trim((string) ($this->title ?: 'RFQ quotation'));
            $vendorName = trim((string) ($quotation->vendor?->name ?? ''));

            PriceComparison::create([
                'purchase_order_id' => $this->id,
                'vendor_id' => (int) $quotation->vendor_id,
                'item_description' => $vendorName !== ''
                    ? "{$label} ({$vendorName})"
                    : $label,
                'unit_price' => $total,
                'quantity' => 1,
                'total_price' => $total,
                'is_selected' => false,
                'selection_reason' => null,
            ]);
            $created++;
        }

        return $created;
    }

    /**
     * Get selected quotation through RFQ
     */
    public function selectedQuotation()
    {
        if ($this->relationLoaded('rfqs') && $this->rfqs->isNotEmpty()) {
            $rfq = $this->rfqs->first();
            if ($rfq->relationLoaded('selectedQuotation') && $rfq->selectedQuotation) {
                return $rfq->selectedQuotation;
            }
            if ($rfq->selected_quotation_id) {
                if ($rfq->relationLoaded('quotations')) {
                    $fromLoaded = $rfq->quotations->firstWhere('id', $rfq->selected_quotation_id);
                    if ($fromLoaded) {
                        return $fromLoaded;
                    }
                }

                return Quotation::find($rfq->selected_quotation_id);
            }
        } else {
            // Find quotation through RFQ's selected_quotation_id
            $rfq = $this->rfqs()->first();
            if ($rfq && $rfq->selected_quotation_id) {
                return Quotation::find($rfq->selected_quotation_id);
            }
        }

        // Fallback: find approved quotation by selected vendor
        if ($this->selected_vendor_id) {
            return Quotation::where('vendor_id', $this->selected_vendor_id)
                ->whereHas('rfq', function($query) {
                    $query->where('mrf_id', $this->id);
                })
                ->where('status', 'Approved')
                ->orderBy('created_at', 'desc')
                ->first();
        }
        return null;
    }

    /**
     * Get user who approved the invoice
     */
    public function invoiceApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invoice_approved_by');
    }

    /**
     * Slimmer column set for default GET /api/mrfs table rows (avoids wide text/url columns).
     *
     * @var list<string>
     */
    public const LIST_TABLE_SELECT = [
        'id', 'mrf_id', 'formatted_id', 'scm_transaction_id', 'title', 'category', 'contract_type',
        'urgency', 'quantity', 'estimated_cost', 'currency', 'requester_id', 'requester_name', 'department',
        'date', 'created_at', 'updated_at', 'status', 'current_stage', 'workflow_state', 'first_approval_by_role',
        'rejection_reason', 'is_resubmission', 'executive_approved', 'executive_approved_at',
        'po_number', 'po_draft_saved_at', 'unsigned_po_url', 'signed_po_url', 'po_generated_at', 'po_signed_at', 'po_terms_mode',
        'quickbooks_po_id', 'quickbooks_synced_at', 'quickbooks_sync_status',
        'expected_delivery_date', 'rfq_issued_at', 'quotation_received_at', 'grn_completed_at',
        'po_value', 'executive_approved_at', 'director_approved_at', 'scd_approved_at',
        'procurement_approved_at', 'finance_approved_at', 'payment_approved_at', 'procurement_review_started_at',
        'source', 'is_po_linked', 'linked_po_id', 'grn_completed',
        'revision_number', 'revision_history', 'unlocked_by', 'unlocked_at', 'unlock_reason',
    ];

    /**
     * Columns loaded for paginated list endpoints (avoids large text / JSON blobs).
     *
     * @var list<string>
     */
    public const LIST_API_SELECT = [
        'id', 'mrf_id', 'formatted_id', 'scm_transaction_id', 'title', 'category', 'contract_type',
        'urgency', 'quantity', 'estimated_cost', 'currency', 'requester_id', 'requester_name', 'department',
        'date', 'created_at', 'updated_at', 'status', 'current_stage', 'workflow_state', 'first_approval_by_role', 'rejection_reason',
        'is_resubmission', 'pfi_url', 'pfi_share_url', 'attachment_url', 'attachment_share_url',
        'attachment_name', 'grn_requested', 'grn_requested_at', 'grn_completed', 'grn_completed_at',
        'grn_url', 'grn_share_url', 'executive_approved', 'executive_approved_at', 'executive_remarks',
        'director_approved_by', 'scd_approved_by', 'supply_chain_approved_by',
        'scd_approved_at', 'director_approved_at', 'supply_chain_approved_at',
        'scd_remarks', 'director_remarks', 'supply_chain_remarks', 'remarks',
        'chairman_approved', 'chairman_approved_at', 'chairman_remarks',
        'po_number', 'unsigned_po_url', 'unsigned_po_share_url', 'signed_po_url', 'signed_po_share_url', 'po_signed_at',
        'quickbooks_po_id', 'quickbooks_synced_at', 'quickbooks_sync_status',
        'po_generated_at', 'po_terms_mode', 'po_type', 'source', 'is_po_linked', 'linked_po_id', 'po_draft_saved_at',
        'expected_delivery_date', 'rfq_issued_at', 'quotation_received_at', 'po_value',
        'procurement_approved_at', 'finance_approved_at', 'scd_approved_at',
        'po_generation_error', 'po_generation_failed_at',
        'revision_number', 'revision_history', 'unlocked_by', 'unlocked_at', 'unlock_reason',
    ];

    /**
     * LIST_API_SELECT filtered to columns that exist in the current database schema.
     * Prevents list endpoints from 500ing (or returning fake empty lists) when
     * production code is ahead of pending migrations.
     *
     * @return list<string>
     */
    public static function resolveListApiSelect(): array
    {
        static $resolved = null;

        if ($resolved !== null) {
            return $resolved;
        }

        if (! TableColumnCache::hasTable('m_r_f_s')) {
            $resolved = self::LIST_API_SELECT;

            return $resolved;
        }

        $resolved = TableColumnCache::filterExisting('m_r_f_s', self::LIST_API_SELECT);

        $missing = array_values(array_diff(self::LIST_API_SELECT, $resolved));
        if ($missing !== []) {
            Log::warning('MRF list select omits missing columns', ['columns' => $missing]);
        }

        return $resolved;
    }

    /**
     * Table-view column list (narrower than resolveListApiSelect for PO mode).
     *
     * @return list<string>
     */
    public static function resolveTableListSelect(): array
    {
        static $resolved = null;

        if ($resolved !== null) {
            return $resolved;
        }

        if (! TableColumnCache::hasTable('m_r_f_s')) {
            $resolved = self::LIST_TABLE_SELECT;

            return $resolved;
        }

        $resolved = TableColumnCache::filterExisting('m_r_f_s', self::LIST_TABLE_SELECT);

        return $resolved;
    }

    /**
     * Slim API payload for GET /api/mrfs list rows (detail endpoint has full fields).
     *
     * @return array<string, mixed>
     */
    public function toListApiArray(): array
    {
        $presented = WorkflowStateService::presentedSignatureState(
            $this->status,
            $this->workflow_state,
            $this->signed_po_url,
            $this->po_signed_at,
        );
        $unsignedPoUrl = $this->freshUnsignedPoStreamUrl() ?? $this->unsigned_po_url;

        return array_merge(
            $this->scmTransactionApiFields(),
            [
                'id' => $this->mrf_id,
                'formattedId' => $this->formatted_id,
                'formatted_id' => $this->formatted_id,
                'legacyId' => $this->mrf_id,
                'legacy_id' => $this->mrf_id,
                'title' => $this->title,
                'category' => $this->category,
                'contractType' => $this->contract_type,
                'urgency' => $this->urgency,
                'quantity' => $this->quantity,
                'estimatedCost' => $this->estimated_cost !== null ? (float) $this->estimated_cost : null,
                'estimated_cost' => $this->estimated_cost !== null ? (float) $this->estimated_cost : null,
                'missing_estimated_cost' => $this->estimated_cost === null,
                'missingEstimatedCost' => $this->estimated_cost === null,
                ...$this->currencyApiFields(),
                'requester' => $this->requester_name,
                'requesterId' => (string) $this->requester_id,
                'department' => $this->department,
                'date' => $this->date ? $this->date->format('Y-m-d') : null,
                'createdAt' => $this->created_at?->toIso8601String(),
                'created_at' => $this->created_at?->toIso8601String(),
                'updatedAt' => $this->updated_at?->toIso8601String(),
                'updated_at' => $this->updated_at?->toIso8601String(),
                'status' => $presented['status'],
                'currentStage' => $this->current_stage,
                'workflowState' => $presented['workflow_state'],
                'workflow_state' => $presented['workflow_state'],
                ...app(\App\Services\MrfParallelFirstApprovalService::class)->apiFields($this),
                'approvalHistory' => [],
                'rejectionReason' => $this->rejection_reason,
                'isResubmission' => $this->is_resubmission,
                'pfiUrl' => $this->pfi_url,
                'pfiShareUrl' => $this->pfi_share_url,
                'attachmentUrl' => $this->attachment_url,
                'attachmentShareUrl' => $this->attachment_share_url,
                'attachment_url' => $this->attachment_url,
                'attachment_share_url' => $this->attachment_share_url,
                'attachmentName' => $this->attachment_name,
                'attachment_name' => $this->attachment_name,
                'grnRequested' => $this->grn_requested,
                'grnRequestedAt' => $this->grn_requested_at?->toIso8601String(),
                'grnCompleted' => $this->grn_completed,
                'grnCompletedAt' => $this->grn_completed_at?->toIso8601String(),
                'grnUrl' => $this->grn_url,
                'grnShareUrl' => $this->grn_share_url,
                'executive_approved' => $this->executive_approved ?? false,
                'executive_approved_at' => $this->executive_approved_at?->toIso8601String(),
                'executive_remarks' => $this->executive_remarks,
                'scd_approved_by' => $this->director_approved_by ?? $this->scd_approved_by ?? $this->supply_chain_approved_by ?? null,
                'scd_approved_at' => ($this->scd_approved_at ?? $this->director_approved_at ?? $this->supply_chain_approved_at)?->toIso8601String(),
                'scd_remarks' => $this->scd_remarks ?? $this->director_remarks ?? $this->supply_chain_remarks ?? $this->remarks ?? null,
                'chairman_approved' => $this->chairman_approved ?? false,
                'chairman_approved_at' => $this->chairman_approved_at?->toIso8601String(),
                'chairman_remarks' => $this->chairman_remarks,
                'po_number' => $this->po_number,
                'poNumber' => $this->po_number,
                'unsigned_po_url' => $unsignedPoUrl,
                'unsignedPOUrl' => $unsignedPoUrl,
                'unsigned_po_share_url' => $unsignedPoUrl,
                'unsignedPOShareUrl' => $unsignedPoUrl,
                'signed_po_url' => $this->signed_po_url,
                'signedPOUrl' => $this->signed_po_url,
                'po_generated_at' => $this->po_generated_at?->toIso8601String(),
                'poGeneratedAt' => $this->po_generated_at?->toIso8601String(),
                'po_terms_mode' => $this->po_terms_mode,
                'poTermsMode' => $this->po_terms_mode,
                'priceComparisons' => [],
            ],
            \App\Support\ExecutiveCommandCentreFields::apiFields($this),
            $this->poOriginApiFields(),
            $this->poDraftApiFields(),
            $this->quickbooksApiFields(),
        );
    }

    /**
     * Delivery status for procurement intelligence dashboards.
     */
    public function calculateDeliveryStatus(): string
    {
        return \App\Support\ProcurementDeliveryStatus::calculate($this);
    }

    /**
     * Generate MRF ID with contract type prefix
     * Format: MRF-{CONTRACT_TYPE}-{YEAR}-{NUMBER}
     * Example: MRF-EMERALD-2026-001, MRF-OANDO-2026-001
     */
    public static function generateMRFId(?string $contractType = null): string
    {
        $year = date('Y');
        $contractPrefix = $contractType ? strtoupper($contractType) : 'EMERALD'; // Default to EMERALD if not provided

        // Build pattern to find last MRF for this contract type and year
        $pattern = "MRF-{$contractPrefix}-{$year}-%";
        $lastMRF = self::where('mrf_id', 'like', $pattern)
            ->orderBy('mrf_id', 'desc')
            ->first();

        if ($lastMRF) {
            // Extract number from MRF ID (last 3 digits)
            $lastNumber = (int) substr($lastMRF->mrf_id, -3);
            $newNumber = str_pad($lastNumber + 1, 3, '0', STR_PAD_LEFT);
        } else {
            $newNumber = '001';
        }

        return "MRF-{$contractPrefix}-{$year}-{$newNumber}";
    }

    /**
     * Check whether this MRF uses Emerald contract workflow.
     */
    public function isEmeraldContract(): bool
    {
        return strtolower(trim((string) $this->contract_type)) === 'emerald';
    }

    /**
     * Time-limited URL that streams the unsigned PO PDF rendered from current data (not the S3 snapshot).
     * Use this for unsignedPoUrl in API responses so the layout always matches the latest template.
     */
    public function freshUnsignedPoStreamUrl(): ?string
    {
        if (empty($this->unsigned_po_url)) {
            return null;
        }

        try {
            return URL::temporarySignedRoute(
                'mrfs.po-signed-download',
                now()->addMinutes((int) env('PO_SIGNED_URL_TTL', 120)),
                ['id' => $this->mrf_id]
            );
        } catch (\Throwable $e) {
            Log::warning('Failed to build signed PO stream URL', [
                'mrf_id' => $this->mrf_id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
