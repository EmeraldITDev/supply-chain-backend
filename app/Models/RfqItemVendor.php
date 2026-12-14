<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Vendor assigned to a multi-line RFQ line item by the reviewer.
 */
class RfqItemVendor extends Model
{
    protected $table = 'rfq_item_vendors';

    protected $fillable = [
        'rfq_item_id',
        'vendor_id',
        'added_by',
        'added_after_issue',
    ];

    protected $casts = [
        'added_after_issue' => 'boolean',
    ];

    public function item(): BelongsTo
    {
        return $this->belongsTo(RFQItem::class, 'rfq_item_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class, 'vendor_id');
    }
}
