<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RFQItem extends Model
{
    use HasFactory;

    protected $table = 'rfq_items';

    protected $fillable = [
        'rfq_id',
        'item_name',
        'description',
        'quantity',
        'unit',
        'specifications',
        'line_no',
        'line_type',
        'category',
        'currency',
        'award_status',
        'no_award_reason',
        'part_number',
        'custom_values',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'line_no' => 'integer',
        'custom_values' => 'array',
    ];

    public const TYPE_MATERIAL = 'material';

    public const TYPE_SERVICE = 'service';

    public const AWARD_OPEN = 'open';

    public const AWARD_AWARDED = 'awarded';

    public const AWARD_NONE = 'no_award';

    /**
     * Vendors the reviewer assigned to this line (multi-line RFQs).
     */
    public function assignedVendors(): BelongsToMany
    {
        return $this->belongsToMany(Vendor::class, 'rfq_item_vendors', 'rfq_item_id', 'vendor_id')
            ->withPivot(['added_by', 'added_after_issue'])
            ->withTimestamps();
    }

    public function vendorAssignments(): HasMany
    {
        return $this->hasMany(RfqItemVendor::class, 'rfq_item_id');
    }

    public function awards(): HasMany
    {
        return $this->hasMany(RfqAward::class, 'rfq_item_id');
    }

    /**
     * Get the RFQ that owns this item
     */
    public function rfq(): BelongsTo
    {
        return $this->belongsTo(RFQ::class, 'rfq_id');
    }

    /**
     * Get quotation items for this RFQ item
     */
    public function quotationItems(): HasMany
    {
        return $this->hasMany(QuotationItem::class, 'rfq_item_id');
    }
}
