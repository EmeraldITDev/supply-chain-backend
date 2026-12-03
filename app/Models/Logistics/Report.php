<?php

namespace App\Models\Logistics;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Report extends Model
{
    use HasFactory;

    protected $table = 'logistics_reports';

    public const STATUS_DRAFT = 'draft';
    public const STATUS_PENDING = 'pending';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_OVERDUE = 'overdue';

    protected $fillable = [
        'trip_id',
        'journey_id',
        'report_type',
        'status',
        'submitted_at',
        'payload',
        'created_by',
    ];

    protected $casts = [
        'submitted_at' => 'datetime',
        'payload' => 'array',
    ];

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class, 'trip_id');
    }

    public function journey(): BelongsTo
    {
        return $this->belongsTo(Journey::class, 'journey_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Shape used by the portal's Reporting & Compliance tab (LogisticsReport).
     *
     * @return array<string, mixed>
     */
    public function toPortalArray(): array
    {
        $payload = is_array($this->payload) ? $this->payload : [];
        $year = ($this->created_at ?? now())->format('Y');

        return [
            'id' => (string) $this->id,
            'reportNumber' => sprintf('RPT-%s-%03d', $year, $this->id),
            'type' => $this->report_type,
            'report_type' => $this->report_type,
            'title' => $payload['title'] ?? ucfirst(str_replace('_', ' ', (string) $this->report_type)) . ' report',
            'description' => $payload['description'] ?? null,
            'status' => $this->status,
            'periodStart' => $payload['period_start'] ?? null,
            'periodEnd' => $payload['period_end'] ?? null,
            'tripId' => $this->trip_id ? (string) $this->trip_id : null,
            'journeyId' => $this->journey_id ? (string) $this->journey_id : null,
            'content' => $payload['content'] ?? null,
            'dueAt' => $payload['due_at'] ?? null,
            'submittedBy' => $this->created_by ? (string) $this->created_by : '',
            'submittedByName' => $this->creator?->name,
            'submittedAt' => $this->submitted_at?->toIso8601String(),
            'createdAt' => $this->created_at?->toIso8601String(),
            'updatedAt' => $this->updated_at?->toIso8601String(),
            'payload' => $payload,
        ];
    }
}
