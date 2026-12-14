<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RFQ extends Model
{
    protected $table = 'r_f_q_s';

    protected $fillable = [
        'rfq_id',
        'formatted_id',
        'incoterm',
        'quote_validity_days',
        'requester_phone',
        'custom_fields',
        'line_custom_columns',
        'mrf_id',
        'mrf_title',
        'title',
        'category',
        'description',
        'quantity',
        'estimated_cost',
        'deadline',
        'payment_terms',
        'custom_payment_schedule',
        'delivery_terms',
        'technical_requirements',
        'notes',
        'additional_notes',
        'terms_and_conditions',
        'supporting_documents',
        'status',
        'workflow_state',
        'created_by',
        'selected_vendor_id',
        'selected_quotation_id',
        'selection_reason',
        'selected_at',
        'selected_by',
        // Multi-line RFQ module
        'rfq_type',
        'department',
        'contract_type',
        'quotation_deadline_at',
        'deadline_notified_at',
        'version',
        'submitted_at',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
        'approved_by',
        'approved_at',
        'issued_by',
        'issued_at',
        'award_submitted_by',
        'award_submitted_at',
        'award_approved_by',
        'award_approved_at',
        'award_rejection_reason',
        'cancelled_by',
        'cancelled_at',
        'cancellation_reason',
    ];

    public const TYPE_MRF_LINKED = 'mrf_linked';

    public const TYPE_MULTI_LINE = 'multi_line';

    public const STATE_DRAFT = 'draft';

    public const STATE_PENDING_REVIEW = 'pending_review';

    public const STATE_REJECTED = 'rejected';

    public const STATE_APPROVED = 'approved';

    public const STATE_ISSUED = 'issued';

    public const STATE_AWARD_PENDING_APPROVAL = 'award_pending_approval';

    public const STATE_AWARDED = 'awarded';

    public const STATE_PO_CREATED = 'po_created';

    public const STATE_CANCELLED = 'cancelled';

    protected $casts = [
        'estimated_cost' => 'decimal:2',
        'deadline' => 'date',
        'supporting_documents' => 'array',
        'custom_payment_schedule' => 'array',
        'custom_fields' => 'array',
        'line_custom_columns' => 'array',
        'quote_validity_days' => 'integer',
        'selected_at' => 'datetime',
        'quotation_deadline_at' => 'datetime',
        'deadline_notified_at' => 'datetime',
        'version' => 'integer',
        'submitted_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'approved_at' => 'datetime',
        'issued_at' => 'datetime',
        'award_submitted_at' => 'datetime',
        'award_approved_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function isMultiLine(): bool
    {
        return $this->rfq_type === self::TYPE_MULTI_LINE;
    }

    public function scopeMultiLine($query)
    {
        return $query->where('rfq_type', self::TYPE_MULTI_LINE);
    }

    public function scopeMrfLinked($query)
    {
        return $query->where(function ($q) {
            $q->where('rfq_type', self::TYPE_MRF_LINKED)->orWhereNull('rfq_type');
        });
    }

    /**
     * True once the quotation deadline (multi-line: datetime) has passed.
     */
    public function deadlinePassed(): bool
    {
        if ($this->quotation_deadline_at) {
            return $this->quotation_deadline_at->isPast();
        }

        return $this->deadline ? $this->deadline->endOfDay()->isPast() : false;
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(RfqRevision::class, 'rfq_id')->orderBy('id');
    }

    public function awards(): HasMany
    {
        return $this->hasMany(RfqAward::class, 'rfq_id');
    }

    public function generatedPurchaseOrders(): HasMany
    {
        return $this->hasMany(MRF::class, 'source_rfq_id');
    }

    /**
     * Get the MRF this RFQ is based on
     */
    public function mrf()
    {
        return $this->belongsTo(\App\Models\MRF::class, 'mrf_id');
    }

    /**
     * Get the user who created this RFQ
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Get vendors associated with this RFQ (with engagement tracking)
     */
    public function vendors(): BelongsToMany
    {
        return $this->belongsToMany(Vendor::class, 'rfq_vendors', 'rfq_id', 'vendor_id')
            ->withPivot([
                'sent_at', 'viewed_at', 'responded', 'responded_at',
                'email_status', 'email_error', 'send_count', 'last_sent_at',
                'declined_at', 'decline_reason', 'reminder_48h_sent_at', 'reminder_24h_sent_at',
            ])
            ->withTimestamps();
    }

    /**
     * Get RFQ items
     */
    public function items(): HasMany
    {
        return $this->hasMany(RFQItem::class, 'rfq_id')->orderBy('line_no')->orderBy('id');
    }

    /**
     * Get quotations for this RFQ
     */
    public function quotations()
    {
        return $this->hasMany(\App\Models\Quotation::class, 'rfq_id');
    }
    
    /**
     * Get selected vendor for this RFQ
     */
    public function selectedVendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'selected_vendor_id');
    }
    
    /**
     * Get selected quotation for this RFQ
     */
    public function selectedQuotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class, 'selected_quotation_id');
    }

    /**
     * Extended RFQ detail fields for vendor portal and procurement views.
     *
     * @return array<string, mixed>
     */
    public function extendedDetailApiFields(): array
    {
        $additionalNotes = $this->additional_notes ?? $this->notes;
        $isStandalone = $this->mrf_id === null;

        return [
            'isStandalone' => $isStandalone,
            'is_standalone' => $isStandalone,
            'linkedToMrf' => ! $isStandalone,
            'linked_to_mrf' => ! $isStandalone,
            'paymentTerms' => $this->payment_terms,
            'payment_terms' => $this->payment_terms,
            'customPaymentSchedule' => $this->custom_payment_schedule,
            'custom_payment_schedule' => $this->custom_payment_schedule,
            'deliveryTerms' => $this->delivery_terms,
            'delivery_terms' => $this->delivery_terms,
            'technicalRequirements' => $this->technical_requirements,
            'technical_requirements' => $this->technical_requirements,
            'additionalNotes' => $additionalNotes,
            'additional_notes' => $additionalNotes,
            'selectionReason' => $this->selection_reason,
            'selection_reason' => $this->selection_reason,
            'selectedAt' => optional($this->selected_at)?->toIso8601String(),
            'selected_at' => optional($this->selected_at)?->toIso8601String(),
            'selectedBy' => $this->selected_by,
            'selected_by' => $this->selected_by,
            'termsAndConditions' => $this->terms_and_conditions,
            'terms_and_conditions' => $this->terms_and_conditions,
            'notes' => $this->notes,
        ];
    }

    /**
     * Generate RFQ ID
     */
    public static function generateRFQId(): string
    {
        $year = date('Y');
        $lastRFQ = self::where('rfq_id', 'like', "RFQ-{$year}-%")
            ->orderBy('rfq_id', 'desc')
            ->first();

        if ($lastRFQ) {
            $lastNumber = (int) substr($lastRFQ->rfq_id, -3);
            $newNumber = str_pad($lastNumber + 1, 3, '0', STR_PAD_LEFT);
        } else {
            $newNumber = '001';
        }

        return "RFQ-{$year}-{$newNumber}";
    }

    /**
     * Generate meaningful RFQ title based on MRF details
     * Format: "{Product/Service} – {Contract Type} RFQ"
     * Example: "Laptop Supply – Heritage RFQ"
     */
    public function getDisplayTitle(): string
    {
        // Ensure MRF relationship is loaded if not already
        if (!$this->relationLoaded('mrf') && $this->mrf_id) {
            $this->load('mrf');
        }
        
        // Get product/service name from title, category, or MRF title
        $productName = $this->title;
        
        // If title is empty or generic, try alternatives
        if (empty($productName) || in_array(strtolower(trim($productName)), ['rfq', 'request', 'quotation request', 'unknown rfq', 'unknown'])) {
            // Try category first
            $productName = $this->category;
            
            // If category is also empty, try MRF title
            if (empty($productName) && $this->mrf) {
                $productName = $this->mrf->title ?? $this->mrf_title;
            }
            
            // If still empty, try description (first few words)
            if (empty($productName) && !empty($this->description)) {
                $words = explode(' ', trim($this->description));
                $productName = implode(' ', array_slice($words, 0, 3)); // First 3 words
            }
            
            // Final fallback
            if (empty($productName)) {
                $productName = 'Supply';
            }
        }
        
        // Get contract type from MRF
        $contractType = null;
        if ($this->mrf && $this->mrf->contract_type) {
            $contractType = ucfirst($this->mrf->contract_type);
        }
        
        // Build title
        if ($contractType) {
            return "{$productName} – {$contractType} RFQ";
        }
        
        return "{$productName} RFQ";
    }
}
