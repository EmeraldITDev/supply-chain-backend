<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Review history of a multi-line RFQ: a snapshot per submit, plus each
 * approve / reject decision with its reason.
 */
class RfqRevision extends Model
{
    protected $table = 'rfq_revisions';

    public const ACTION_SUBMITTED = 'submitted';

    public const ACTION_REJECTED = 'rejected';

    public const ACTION_APPROVED = 'approved';

    protected $fillable = [
        'rfq_id',
        'version',
        'action',
        'snapshot',
        'reason',
        'actor_id',
    ];

    protected $casts = [
        'version' => 'integer',
        'snapshot' => 'array',
    ];

    public function rfq(): BelongsTo
    {
        return $this->belongsTo(RFQ::class, 'rfq_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
