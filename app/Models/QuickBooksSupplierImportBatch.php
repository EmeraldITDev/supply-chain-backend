<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One uploaded supplier matching workbook: the validated rows, what the
 * preview found, and the result of applying each row.
 */
class QuickBooksSupplierImportBatch extends Model
{
    public const STATUS_PREVIEWED = 'previewed';

    public const STATUS_APPLYING = 'applying';

    public const STATUS_APPLIED = 'applied';

    protected $table = 'quickbooks_supplier_import_batches';

    protected $fillable = [
        'realm_id',
        'uploaded_by',
        'file_name',
        'file_sha256',
        'status',
        'summary',
        'rows',
        'applied_by',
        'applied_at',
    ];

    protected $casts = [
        'summary' => 'array',
        'rows' => 'array',
        'applied_at' => 'datetime',
    ];

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function appliedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applied_by');
    }
}
