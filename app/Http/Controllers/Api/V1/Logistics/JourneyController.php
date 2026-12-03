<?php

namespace App\Http\Controllers\Api\V1\Logistics;

use App\Http\Requests\Logistics\StoreJourneyCheckpointRequest;
use App\Http\Requests\Logistics\StoreJourneyRequest;
use App\Http\Requests\Logistics\UpdateJourneyRequest;
use App\Http\Requests\Logistics\UpdateJourneyStatusRequest;
use App\Models\Logistics\Journey;
use App\Models\Logistics\Trip;
use App\Models\Logistics\Report;
use App\Models\User;
use App\Http\Requests\Logistics\StoreJourneyFeedbackRequest;
use App\Http\Requests\Logistics\StoreJourneyIncidentRequest;
use App\Notifications\JourneyStatusUpdatedNotification;
use App\Services\Logistics\AuditLogger;
use App\Services\Logistics\JourneyFeedbackService;
use App\Services\Logistics\JourneyService;
use Illuminate\Http\Request;

class JourneyController extends ApiController
{
    public function __construct(
        private JourneyService $journeyService,
        private AuditLogger $auditLogger,
        private JourneyFeedbackService $feedbackService,
    )
    {
    }

    public function index(Request $request)
    {
        $perPage = min(100, max(1, (int) $request->input('limit', $request->input('per_page', 20))));

        $query = Journey::query()
            ->with(['trip' => fn ($q) => $q->with(['vehicle', 'driver', 'vendor'])])
            ->orderByDesc('created_at');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $paginator = $query->paginate($perPage);

        $items = collect($paginator->items())->map(fn ($j) => $this->presentJourney($j))->values()->all();

        return $this->success([
            'journeys' => $items,
            'pagination' => [
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(StoreJourneyRequest $request)
    {
        $data = $request->validated();
        $data['status'] = $data['status'] ?? Journey::STATUS_NOT_STARTED;
        $data['created_by'] = $request->user()?->id;

        $journey = Journey::create($data);

        $this->auditLogger->log('journey_created', $request->user(), 'journey', (string) $journey->id, $data, $request);

        return $this->success([
            'journey' => $this->presentJourney($journey->load(['trip' => fn ($q) => $q->with(['vehicle', 'driver', 'vendor'])])),
        ], 201);
    }

    /**
     * Single journey by journey id. Open to logistics/SCM staff and to the
     * trip's own passengers (the feedback page loads it).
     */
    public function show(Request $request, int $id)
    {
        $journey = Journey::with(['trip' => fn ($q) => $q->with(['vehicle', 'driver', 'vendor'])])->find($id);

        if (! $journey) {
            return $this->error('Journey not found', 'NOT_FOUND', 404);
        }

        if (! $this->feedbackService->canView($request->user(), $journey)) {
            return $this->error('You are not allowed to view this journey', 'FORBIDDEN', 403);
        }

        return $this->success([
            'journey' => $this->presentJourney($journey),
        ]);
    }

    public function listByTrip(int $tripId)
    {
        $paginator = Journey::where(function ($query) use ($tripId) {
            $query->where('trip_id', $tripId)
                ->orWhere('trip_request_id', $tripId);
        })->paginate(20);

        $items = collect($paginator->items())->map(fn ($j) => $this->presentJourney($j))->values()->all();

        return $this->success([
            'journeys' => $items,
        ]);
    }

    public function update(UpdateJourneyRequest $request, int $id)
    {
        $journey = Journey::find($id);

        if (!$journey) {
            return $this->error('Journey not found', 'NOT_FOUND', 404);
        }

        $data = $request->validated();

        if (isset($data['status']) && !$this->journeyService->canTransition($journey->status, $data['status'])) {
            return $this->error('Invalid status transition', 'INVALID_TRANSITION', 422);
        }

        $data['updated_by'] = $request->user()?->id;
        $journey->fill($data)->save();

        $this->auditLogger->log('journey_updated', $request->user(), 'journey', (string) $journey->id, $data, $request);

        return $this->success([
            'journey' => $this->presentJourney($journey->fresh()->load(['trip' => fn ($q) => $q->with(['vehicle', 'driver', 'vendor'])])),
        ]);
    }

    public function updateStatus(UpdateJourneyStatusRequest $request, int $id)
    {
        $journey = Journey::find($id);

        if (!$journey) {
            return $this->error('Journey not found', 'NOT_FOUND', 404);
        }

        $previousStatus = $journey->status;
        $status = $request->status;

        if (!$this->journeyService->canTransition($journey->status, $status)) {
            return $this->error('Invalid status transition', 'INVALID_TRANSITION', 422);
        }

        $timestamp = $request->input('timestamp', now());

        $journey->status = $status;
        if ($status === Journey::STATUS_DEPARTED) {
            $journey->departed_at = $timestamp;
        }
        if ($status === Journey::STATUS_ARRIVED) {
            $journey->arrived_at = $timestamp;
        }
        if ($status === Journey::STATUS_EN_ROUTE) {
            $journey->last_checkpoint_at = $timestamp;
            $journey->last_checkpoint_location = $request->input('location');
        }
        $journey->save();

        $trip = $journey->trip;
        if ($trip && in_array($status, [Journey::STATUS_COMPLETED, Journey::STATUS_CLOSED], true)) {
            if ($trip->status !== Trip::STATUS_COMPLETED) {
                $trip->status = Trip::STATUS_COMPLETED;
                $trip->save();
            }
        }

        if ($this->feedbackService->isFinished($journey)) {
            try {
                $this->feedbackService->requestFeedback($journey);
            } catch (\Throwable $e) {
                \Log::warning('Failed to request journey feedback', ['journey_id' => $journey->id, 'error' => $e->getMessage()]);
            }
        }

        // Send notification for status change
        try {
            $trip = $journey->trip;
            if ($trip && $trip->vendor && $trip->vendor->email) {
                $trip->vendor->notifyNow(new JourneyStatusUpdatedNotification($journey, $previousStatus, $status));
            }
        } catch (\Throwable $e) {
            // Log but don't fail the request if notification fails
            \Log::warning('Failed to send journey status notification', [
                'journey_id' => $journey->id,
                'status' => $status,
                'error' => $e->getMessage()
            ]);
        }

        $this->auditLogger->log('journey_status_updated', $request->user(), 'journey', (string) $journey->id, ['status' => $status], $request);

        return $this->success([
            'journey' => $this->presentJourney($journey->fresh()->load(['trip' => fn ($q) => $q->with(['vehicle', 'driver', 'vendor'])])),
        ]);
    }

    public function storeCheckpoint(StoreJourneyCheckpointRequest $request, int $id)
    {
        $journey = Journey::find($id);

        if (! $journey) {
            return $this->error('Journey not found', 'NOT_FOUND', 404);
        }

        $data = $request->validated();
        $timestamp = $data['timestamp'] ?? now();
        $location = $data['location'] ?? null;
        $notes = $data['notes'] ?? null;

        $metadata = is_array($journey->metadata) ? $journey->metadata : [];
        $checkpoints = $metadata['checkpoints'] ?? [];
        $checkpoints[] = [
            'location' => $location,
            'notes' => $notes,
            'timestamp' => $timestamp instanceof \DateTimeInterface ? $timestamp->toIso8601String() : (string) $timestamp,
        ];

        $metadata['checkpoints'] = $checkpoints;
        if ($notes !== null) {
            $metadata['notes'] = $notes;
        }
        $metadata['last_checkpoint_notes'] = $notes;

        $journey->metadata = $metadata;
        $journey->last_checkpoint_at = $timestamp;
        $journey->last_checkpoint_location = $location;
        $journey->save();

        $this->auditLogger->log('journey_checkpoint_created', $request->user(), 'journey', (string) $journey->id, $data, $request);

        return $this->success([
            'journey' => $this->presentJourney($journey->fresh()->load(['trip' => fn ($q) => $q->with(['vehicle', 'driver', 'vendor'])])),
        ]);
    }

    /**
     * Passenger (or logistics staff) feedback on a finished journey.
     */
    public function feedback(StoreJourneyFeedbackRequest $request, int $id)
    {
        $journey = Journey::with(['trip', 'tripRequest'])->find($id);
        if (! $journey) {
            return $this->error('Journey not found', 'NOT_FOUND', 404);
        }

        $user = $request->user();
        if (! $this->feedbackService->canView($user, $journey)) {
            return $this->error('Only passengers on this trip can leave feedback', 'FORBIDDEN', 403);
        }

        if (! $this->feedbackService->isFinished($journey)) {
            return $this->error('Feedback opens once the journey has arrived', 'JOURNEY_NOT_FINISHED', 422);
        }

        $report = $this->feedbackService->record($journey, $user, $request->validated());

        $this->auditLogger->log('journey_feedback_created', $user, 'journey', (string) $journey->id, $report->toArray(), $request);

        return $this->success([
            'feedback' => $this->feedbackService->present($report, $user),
        ], 201);
    }

    public function listFeedback(Request $request, int $id)
    {
        $journey = Journey::with(['trip', 'tripRequest'])->find($id);
        if (! $journey) {
            return $this->error('Journey not found', 'NOT_FOUND', 404);
        }

        if (! $this->feedbackService->canView($request->user(), $journey)) {
            return $this->error('You are not allowed to view this journey', 'FORBIDDEN', 403);
        }

        return $this->success([
            'feedback' => $this->feedbackService->listFor($journey, $request->user())->values()->all(),
        ]);
    }

    /**
     * Log an incident against a journey (stored in the journey's metadata timeline).
     */
    public function storeIncident(StoreJourneyIncidentRequest $request, int $id)
    {
        $journey = Journey::find($id);
        if (! $journey) {
            return $this->error('Journey not found', 'NOT_FOUND', 404);
        }

        $data = $request->validated();
        $incident = [
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'type' => $data['type'],
            'severity' => $data['severity'],
            'description' => $data['description'],
            'location' => $data['location'] ?? null,
            'reported_by' => $request->user()?->id,
            'reported_by_name' => $request->user()?->name,
            'reported_at' => now()->toIso8601String(),
        ];

        $metadata = is_array($journey->metadata) ? $journey->metadata : [];
        $metadata['incidents'] = array_values(array_merge($metadata['incidents'] ?? [], [$incident]));
        $journey->metadata = $metadata;
        $journey->updated_by = $request->user()?->id;
        $journey->save();

        $this->auditLogger->log('journey_incident_reported', $request->user(), 'journey', (string) $journey->id, $incident, $request);

        // In-app alert to the logistics team (no email).
        $tripCode = $journey->trip?->trip_code ?? $journey->trip_code ?? ('Journey #' . $journey->id);
        User::query()
            ->whereIn('supply_chain_role', ['logistics_manager', 'logistics_officer'])
            ->where('id', '!=', $request->user()?->id)
            ->get()
            ->each(function (User $user) use ($incident, $journey, $tripCode) {
                try {
                    \App\Support\DatabaseNotifications::send($user, new \App\Notifications\LogisticsEventNotification('journey_incident_reported', [
                        'title' => 'Journey incident: ' . ucfirst($incident['type']),
                        'message' => "{$tripCode}: {$incident['description']}",
                        'action_url' => '/logistics?tab=journeys&journey=' . $journey->id,
                        'journey_id' => $journey->id,
                        'icon' => 'alert-triangle',
                        'color' => in_array($incident['severity'], ['high', 'critical'], true) ? 'red' : 'amber',
                        'priority' => in_array($incident['severity'], ['high', 'critical'], true) ? 'high' : 'normal',
                    ]));
                } catch (\Throwable $e) {
                    \Log::warning('Journey incident notification failed', ['journey_id' => $journey->id, 'user_id' => $user->id, 'error' => $e->getMessage()]);
                }
            });

        return $this->success([
            'journey' => $this->presentJourney($journey->fresh()->load(['trip' => fn ($q) => $q->with(['vehicle', 'driver', 'vendor'])])),
        ], 201);
    }

    /**
     * Present a journey with flat fields merged from linked trip where missing.
     *
     * @param Journey|object $journey
     * @return array<string, mixed>
     */
    private function presentJourney($journey): array
    {
        if (! $journey instanceof Journey) {
            // If it's a stdClass from paginator items, re-hydrate
            $journey = Journey::with(['trip' => fn ($q) => $q->with(['vehicle', 'driver', 'vendor'])])->find($journey->id);
        }

        $trip = $journey->relationLoaded('trip') ? $journey->trip : ($journey->trip ?? null);

        $vehiclePlate = $journey->vehicle_plate_number ?? $trip?->vehicle?->plate_number ?? null;
        $vehicleMake = $journey->vehicle_make ?? $trip?->vehicle?->make ?? null;
        $vehicleModel = $journey->vehicle_model ?? $trip?->vehicle?->model ?? null;
        $driverName = $journey->driver_name ?? $trip?->driver?->name ?? ($trip?->external_driver['name'] ?? null);

        // Build passengers list from linked trip if necessary
        $passengers = $journey->passengers ?? null;
        if (($passengers === null || $passengers === []) && $trip) {
            $ids = $trip->passenger_user_ids ?? [];
            $passengers = $ids === [] ? [] : User::whereIn('id', $ids)->get(['id', 'name', 'email', 'phone', 'department'])->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'phone' => $u->phone,
                'department' => $u->department,
            ])->values()->all();
        }

        $base = $journey->toArray();
        $base['id'] = $journey->id;
        $base['journeyId'] = $journey->id;
        $base['journey_id'] = $journey->id;
        $base['tripId'] = $journey->trip_id;
        $base['trip_id'] = $journey->trip_id;
        $base['tripRequestId'] = $journey->trip_request_id;
        $base['trip_request_id'] = $journey->trip_request_id;
        $base['logisticsRequestId'] = $trip?->logistics_request_id ?? null;
        $base['logistics_request_id'] = $trip?->logistics_request_id ?? null;
        $base['vehicle_plate_number'] = $vehiclePlate;
        $base['vehicle_make'] = $vehicleMake;
        $base['vehicle_model'] = $vehicleModel;
        $base['driver_name'] = $driverName;
        $base['passengers'] = $passengers;
        $base['jccGenerated'] = $journey->jcc_generated ?? false;
        $base['jcc_generated'] = $journey->jcc_generated ?? false;
        $base['jccDocumentId'] = $journey->jcc_document_id ?? null;
        $base['jcc_document_id'] = $journey->jcc_document_id ?? null;
        $base['trip'] = $trip ? $trip->load(['vehicle', 'driver', 'vendor'])->toArray() : null;

        return $base;
    }
}
