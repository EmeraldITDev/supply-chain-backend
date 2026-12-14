<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-line award on a multi-line RFQ. One active award per line; the PO-backed
 * MRF created from it is stored in mrf_id.
 */
class RfqAward extends Model
{
    protected $table = 'rfq_awards';

    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'rfq_id',
        'rfq_item_id',
        'quotation_id',
        'quotation_item_id',
        'vendor_id',
        'unit_price',
        'vat_rate',
        'total',
        'currency',
        'is_cheapest',
        'reason',
        'status',
        'awarded_by',
        'awarded_at',
        'approved_by',
        'approved_at',
        'mrf_id',
    ];

    protected $casts = [
        'unit_price' => 'decimal:2',
        'vat_rate' => 'decimal:2',
        'total' => 'decimal:2',
        'is_cheapest' => 'boolean',
        'awarded_at' => 'datetime',
        'approved_at' => 'datetime',
    ];

    public function rfq(): BelongsTo
    {
        return $this->belongsTo(RFQ::class, 'rfq_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(RFQItem::class, 'rfq_item_id');
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class, 'quotation_id');
    }

    public function quotationItem(): BelongsTo
    {
        return $this->belongsTo(QuotationItem::class, 'quotation_item_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(MRF::class, 'mrf_id');
    }
}
