<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PoCreationAttestation extends Model
{
    protected $fillable = [
        'mrf_id',
        'procurement_event_id',
        'scm_transaction_id',
        'mrf_reference',
        'formatted_mrf_id',
        'po_number',
        'source',
        'integration_activated_at',
        'created_by',
    ];

    protected $casts = [
        'integration_activated_at' => 'datetime',
    ];

    public function mrf(): BelongsTo
    {
        return $this->belongsTo(MRF::class, 'mrf_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
