<?php

namespace App\Http\Controllers\Api\V1\Logistics;

use App\Models\Logistics\Journey;
use App\Models\Logistics\Trip;
use App\Models\User;
use App\Services\Logistics\TripCommentService;
use App\Services\Logistics\TripRequestEditAuditService;
use App\Services\Logistics\TripRequestNotificationService;
use App\Services\Logistics\TripRequestProgressTrackerService;
use App\Services\RequesterEditWindowService;
use App\Services\TripRequestWorkflowService;
use App\Support\LogisticsListCache;
use App\Support\ExternalPassengerRequest;
use App\Support\InternationalTransportModeRequest;
use App\Support\PassengerEligibility;
use App\Support\ProcurementOperationalRoles;
use App\Support\TripBookingRules;
use App\Support\TripDisplayStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class TripRequestWorkflowController extends ApiController
{
    public function __construct(
        private TripRequestWorkflowService $workflow,
        private TripRequestProgressTrackerService $progressTracker,
        private TripRequestNotificationService $tripRequestNotifications,
        private TripCommentService $commentService,
        private RequesterEditWindowService $requesterEditService,
        private TripRequestEditAuditService $tripRequestEditAuditService,
    ) {
    }

    /**
     * List trip requests for staff (own requests) or logistics inbox (all pending).
     */
    public function index(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return $this->error('Unauthenticated', 'UNAUTHENTICATED', 401);
        }

        $isLogisticsInbox = $this->isLogisticsInternal($user);

        if (! $isLogisticsInbox && ! PassengerEligibility::canCreateTripRequest($user)) {
            return $this->error('You are not allowed to view trip requests', 'FORBIDDEN', 403);
        }

        $perPage = min(100, max(1, (int) $request->input('limit', $request->input('per_page', 50))));

        $query = Trip::query()
            ->where('trip_code', 'like', 'TRQ-%')
            ->where(function ($q) use ($user, $isLogisticsInbox): void {
                if ($isLogisticsInbox) {
                    // Logistics inbox excludes converted trips — they move to logistics processing
                    $q->where('status', '!=', Trip::STATUS_CONVERTED)
                      ->where('workflow_stage', '!=', Trip::WORKFLOW_CONVERTED_TO_LOGISTICS_REQUEST)
                      ->where('workflow_stage', '!=', Trip::WORKFLOW_CONVERTED);
                } else {
                    // Requesters always see their own trips regardless of conversion status
                    $q->where('created_by', $user->id);
                }
            })
            ->with('creator')
            ->orderByDesc('created_at');

        if ($isLogisticsInbox) {
            $statusFilter = strtolower((string) $request->input('status'));

            if ($statusFilter !== '' && ! in_array($statusFilter, ['submitted', 'pending'], true)) {
                $query->where('status', $statusFilter);
            } else {
                // Pending approval inbox: submitted requests still awaiting the first logistics
                // action. Once confirmed (workflow_stage advances) or rejected (status cancelled)
                // they drop out so the queue stays focused on actionable items.
                $query->where('status', Trip::STATUS_SUBMITTED)
                    ->whereIn('workflow_stage', [
                        Trip::WORKFLOW_TRIP_REQUEST,
                        Trip::WORKFLOW_CHANGES_REQUESTED,
                    ]);
            }
        } else {
            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }
        }

        $cacheKey = LogisticsListCache::key('trip_requests', $user->id, $request->except(['_token']));
        $result = Cache::remember($cacheKey, 20, function () use ($query, $perPage, $user, $request) {
            $paginator = $query->paginate($perPage);
            $includeProgress = $request->boolean('include_progress');
            $trips = $this->presentTripRequestPage(collect($paginator->items()), $user, $includeProgress);
            return [
                'trips' => $trips,
                'pagination' => [
                    'total' => $paginator->total(),
                    'per_page' => $paginator->perPage(),
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                ],
            ];
        });
        return $this->success($result);
    }

    /**
     * Organization-wide trip visibility list available to every authenticated staff member.
     *
     * Returns all staff trip requests (pending and approved) across all departments,
     * regardless of who submitted them. This is a separate, broader, read-only view
     * distinct from the Logistics Manager's actionable pending-approval inbox (index()).
     */
    public function allTrips(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return $this->error('Unauthenticated', 'UNAUTHENTICATED', 401);
        }

        $perPage = min(100, max(1, (int) $request->input('limit', $request->input('per_page', 50))));

        $query = Trip::query()
            ->where('trip_code', 'like', 'TRQ-%')
            ->where('status', '!=', Trip::STATUS_DRAFT)
            ->with('creator')
            ->orderByDesc('created_at');

        $query->where(function ($q): void {
            $q->where('status', '!=', Trip::STATUS_CONVERTED)
                ->orWhere(function ($convertedQuery): void {
                    $convertedQuery->where('status', Trip::STATUS_CONVERTED)
                        ->where(function ($pendingQuery): void {
                            $pendingQuery->whereNull('approval_status')
                                ->orWhereNotIn('approval_status', ['approved', 'rejected', 'director_approved', 'converted']);
                        });
                });
        });

        $query->where(function ($q): void {
            $q->where('workflow_stage', '!=', Trip::WORKFLOW_CONVERTED_TO_LOGISTICS_REQUEST)
                ->where('workflow_stage', '!=', Trip::WORKFLOW_CONVERTED)
                ->orWhere(function ($convertedQuery): void {
                    $convertedQuery->whereIn('workflow_stage', [Trip::WORKFLOW_CONVERTED_TO_LOGISTICS_REQUEST, Trip::WORKFLOW_CONVERTED])
                        ->where(function ($pendingQuery): void {
                            $pendingQuery->whereNull('approval_status')
                                ->orWhereNotIn('approval_status', ['approved', 'rejected', 'director_approved', 'converted']);
                        });
                });
        });

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('q')) {
            $term = '%' . $request->input('q') . '%';
            $query->where(function ($q) use ($term) {
                $q->where('destination', 'like', $term)
                    ->orWhere('origin', 'like', $term)
                    ->orWhere('purpose', 'like', $term)
                    ->orWhere('trip_code', 'like', $term);
            });
        }

        $paginator = $query->paginate($perPage);
        $includeProgress = $request->boolean('include_progress');
        $trips = $this->presentTripRequestPage(collect($paginator->items()), $user, $includeProgress);

        return $this->success([
            'trips' => $trips,
            'pagination' => [
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, int $id)
    {
        $trip = Trip::find($id);
        if (! $trip) {
            return $this->error('Trip request not found', 'NOT_FOUND', 404);
        }

        // Organization-wide read-only visibility: any authenticated staff member may view full
        // trip detail. Action capabilities (approve/reject/assign/edit) are gated separately on
        // their own endpoints and surfaced via the `viewer`/`canManage` flags in the payload.
        if (! $request->user()) {
            return $this->error('Unauthenticated', 'UNAUTHENTICATED', 401);
        }

        return $this->success([
            'trip' => $this->presentTripRequest($trip->load(['creator']), includeProgressSummary: true, viewer: $request->user()),
        ]);
    }

    /**
     * Permanently delete a staff trip request that is still in draft (creator only).
     */
    public function destroy(Request $request, int $id)
    {
        // Invalidate the cached trip / trip-request lists for every user.
        LogisticsListCache::bump();

        $user = $request->user();
        if (! $user || ! PassengerEligibility::canCreateTripRequest($user)) {
            return $this->error('You are not allowed to delete trip requests', 'FORBIDDEN', 403);
        }

        $trip = Trip::find($id);
        if (! $trip) {
            return $this->error('Trip request not found', 'NOT_FOUND', 404);
        }

        if ((int) $trip->created_by !== (int) $user->id) {
            return $this->error('Only the creator can delete this trip request', 'FORBIDDEN', 403);
        }

        if (! $this->isDeletableDraft($trip)) {
            return $this->error(
                'Only draft trip requests can be deleted. Submitted or in-progress trips cannot be removed.',
                'INVALID_STATE',
                422
            );
        }

        $trip->delete();

        return $this->success([
            'message' => 'Draft trip request deleted successfully',
            'deletedId' => $id,
        ]);
    }

    public function progressTracker(Request $request, int $id)
    {
        $trip = Trip::find($id);
        if (! $trip) {
            return $this->error('Trip request not found', 'NOT_FOUND', 404);
        }

        if (! $request->user()) {
            return $this->error('Unauthenticated', 'UNAUTHENTICATED', 401);
        }

        return $this->success([
            'progress' => $this->progressTracker->build($trip),
        ]);
    }

    public function store(Request $request)
    {
        // Invalidate the cached trip / trip-request lists for every user.
        LogisticsListCache::bump();

        $user = $request->user();
        if (! $user || ! PassengerEligibility::canCreateTripRequest($user)) {
            return $this->error('You are not allowed to create trip requests', 'FORBIDDEN', 403);
        }

        $bookingScope = TripBookingRules::normalizeScope(
            $request->input('bookingScope', $request->input('booking_scope', $request->input('tripType', $request->input('trip_type'))))
        );

        ExternalPassengerRequest::mergeIntoRequest($request);
        InternationalTransportModeRequest::mergeIntoRequest($request);

        $validator = Validator::make($request->all(), array_merge([
            'destination' => [
                Rule::when(
                    ! $request->boolean('save_as_draft'),
                    ['required', 'string', 'max:255'],
                    ['nullable', 'string', 'max:255']
                ),
            ],
            'purpose' => [
                Rule::when(
                    ! $request->boolean('save_as_draft'),
                    ['required', 'string', 'max:500'],
                    ['nullable', 'string', 'max:500']
                ),
            ],
            'scheduled_departure_at' => [
                Rule::when(
                    ! $request->boolean('save_as_draft'),
                    ['required', 'date'],
                    ['nullable', 'date']
                ),
            ],
            'scheduled_arrival_at' => 'nullable|date|after_or_equal:scheduled_departure_at',
            'origin' => 'nullable|string|max:255',
            'passenger_user_ids' => [
                Rule::when(
                    ! $request->boolean('save_as_draft'),
                    ['required', 'array', 'min:1'],
                    ['nullable', 'array']
                ),
            ],
            'passenger_user_ids.*' => 'integer|exists:users,id',
            'bookingScope' => 'nullable|string',
            'booking_scope' => 'nullable|string',
            'tripType' => 'nullable|string',
            'trip_type' => 'nullable|string',
            'accommodation_required' => [
                Rule::when(
                    ! $request->boolean('save_as_draft'),
                    ['required', 'boolean'],
                    ['nullable', 'boolean']
                ),
            ],
            'accommodation_name' => 'nullable|string|max:255',
            'accommodation_address' => 'nullable|string|max:255',
            'accommodation_contact' => 'nullable|string|max:50',
            'accommodation_details' => 'nullable|string|max:2000',
            'accommodation_estimated_cost' => 'nullable|numeric|min:0',
            'escort_required' => [
                Rule::when(
                    ! $request->boolean('save_as_draft'),
                    ['required', 'boolean'],
                    ['nullable', 'boolean']
                ),
            ],
            'escort_description' => 'nullable|string|max:2000',
        ], ExternalPassengerRequest::validationRules(), InternationalTransportModeRequest::validationRules()));

        if ($bookingScope === null) {
            $validator->after(function ($v) {
                $v->errors()->add(
                    'bookingScope',
                    'Trip type is required. Choose Out of State (Local) or International (Out of Nigeria).'
                );
            });
        }

        InternationalTransportModeRequest::assertIntegrity($validator, $request, $bookingScope);

        if ($validator->fails()) {
            return $this->error('Validation failed', 'VALIDATION_ERROR', 422, $validator->errors()->toArray());
        }

        $leadCheck = TripBookingRules::validateDeparture($bookingScope, $request->scheduled_departure_at);
        if (! $leadCheck['valid']) {
            return $this->error($leadCheck['message'], 'BOOKING_LEAD_TIME_VIOLATION', 422, [
                'bookingScope' => [$leadCheck['message']],
                'scheduled_departure_at' => [$leadCheck['message']],
                'minimum_trip_date' => [$leadCheck['minimum_trip_date']],
            ]);
        }

        $isDraft = $request->boolean('save_as_draft')
            || $request->boolean('saveAsDraft')
            || $request->boolean('isDraft');

        $trip = Trip::create([
            'trip_code' => 'TRQ-' . now()->format('Ymd') . '-' . Str::upper(Str::random(6)),
            'title' => 'Trip request: ' . $request->destination,
            'purpose' => $request->purpose,
            'origin' => $request->input('origin', 'Office'),
            'destination' => $request->destination,
            'scheduled_departure_at' => $request->scheduled_departure_at,
            'scheduled_arrival_at' => $request->scheduled_arrival_at,
            'passenger_user_ids' => $request->passenger_user_ids,
            'external_passengers' => ExternalPassengerRequest::resolve($request),
            'status' => $isDraft ? Trip::STATUS_DRAFT : Trip::STATUS_SUBMITTED,
            'workflow_stage' => Trip::WORKFLOW_TRIP_REQUEST,
            'approval_status' => $isDraft ? 'draft' : 'submitted',
            'trip_type' => Trip::TYPE_PERSONNEL,
            'booking_scope' => $bookingScope,
            'international_transport_mode' => InternationalTransportModeRequest::resolve($request, $bookingScope),
            'accommodation_required' => (bool) $request->input('accommodation_required', false),
            'accommodation_name' => $request->input('accommodation_name'),
            'accommodation_address' => $request->input('accommodation_address'),
            'accommodation_contact' => $request->input('accommodation_contact'),
            'accommodation_details' => $request->input('accommodation_details'),
            'accommodation_estimated_cost' => $request->filled('accommodation_estimated_cost') ? (float) $request->input('accommodation_estimated_cost') : null,
            'escort_required' => (bool) $request->input('escort_required', false),
            'escort_description' => $request->input('escort_description'),
            'submitted_at' => $isDraft ? null : now(),
            'created_by' => $user->id,
        ]);

        if (! $isDraft) {
            $this->tripRequestNotifications->notifySubmitted($trip, $user);
        }

        return $this->success([
            'trip' => $this->presentTripRequest($trip->load(['creator']), includeProgressSummary: true, viewer: $user),
            'bookingRules' => $this->bookingRulesPayload(),
        ], 201);
    }

    public function submit(Request $request, int $id)
    {
        // Invalidate the cached trip / trip-request lists for every user.
        LogisticsListCache::bump();

        $user = $request->user();
        if (! $user || ! PassengerEligibility::canCreateTripRequest($user)) {
            return $this->error('You are not allowed to submit trip requests', 'FORBIDDEN', 403);
        }

        $trip = Trip::find($id);
        if (! $trip) {
            return $this->error('Trip request not found', 'NOT_FOUND', 404);
        }

        if ((int) $trip->created_by !== (int) $user->id) {
            return $this->error('Only the creator can submit this trip request', 'FORBIDDEN', 403);
        }

        if (strtolower((string) $trip->status) !== Trip::STATUS_DRAFT) {
            return $this->error('Only draft trip requests can be submitted', 'INVALID_STATE', 422);
        }

        $trip->update([
            'status' => Trip::STATUS_SUBMITTED,
            'approval_status' => 'submitted',
            'workflow_stage' => Trip::WORKFLOW_TRIP_REQUEST,
            'submitted_at' => now(),
            'updated_by' => $user->id,
        ]);

        $trip->refresh();
        $this->tripRequestNotifications->notifySubmitted($trip, $user);

        return $this->success([
            'trip' => $this->presentTripRequest($trip->load(['creator']), includeProgressSummary: true, viewer: $user),
            'data' => [
                'id' => $trip->id,
                'status' => $trip->status,
                'submitted_at' => $trip->submitted_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * Send a reminder to the Supply Chain Director for approval. No body expected.
     */
    public function remindScd(Request $request, int $id)
    {
        $user = $request->user();
        if (! $user || ! $this->isLogisticsInternal($user)) {
            return $this->error('Only logistics staff can send reminders to SCD', 'FORBIDDEN', 403);
        }

        $trip = $this->findActionableTripRequest($id);
        if ($trip instanceof \Illuminate\Http\JsonResponse) {
            return $trip;
        }

        if (! $trip->requiresScdApproval()) {
            return $this->error('Trip request does not require SCD approval', 'INVALID_STATE', 422);
        }

        // Dispatch the same notification used when forwarding to director.
        app(\App\Services\WorkflowNotificationService::class)
            ->notifyScdTripPendingApproval($trip->fresh(['creator']), $user);

        return $this->success([
            'message' => 'Reminder dispatched to Supply Chain Director',
            'trip' => $this->presentTripRequest($trip->fresh(['creator']), includeProgressSummary: true, viewer: $user),
        ]);
    }

    /**
     * Update a trip request within the requester edit window (creator only).
     */
    public function update(Request $request, int $id)
    {
        // Invalidate the cached trip / trip-request lists for every user.
        LogisticsListCache::bump();

        $user = $request->user();
        if (! $user || ! PassengerEligibility::canCreateTripRequest($user)) {
            return $this->error('You are not allowed to update trip requests', 'FORBIDDEN', 403);
        }

        $trip = Trip::find($id);
        if (! $trip) {
            return $this->error('Trip request not found', 'NOT_FOUND', 404);
        }

        $editCheck = $this->requesterEditService->evaluateTripEdit($user, $trip);
        if (! $editCheck['allowed']) {
            return $this->error($editCheck['message'], $editCheck['code'], 403);
        }

        $before = $trip->only([
            'destination', 'purpose', 'origin', 'scheduled_departure_at',
            'scheduled_arrival_at', 'passenger_user_ids', 'booking_scope', 'external_passengers',
            'international_transport_mode', 'accommodation_required', 'accommodation_name',
            'accommodation_address', 'accommodation_contact', 'accommodation_details',
            'accommodation_estimated_cost', 'escort_required', 'escort_description',
        ]);

        ExternalPassengerRequest::mergeIntoRequest($request);
        InternationalTransportModeRequest::mergeIntoRequest($request);

        $validator = Validator::make($request->all(), array_merge([
            'destination' => 'sometimes|required|string|max:255',
            'purpose' => 'sometimes|required|string|max:500',
            'scheduled_departure_at' => 'sometimes|required|date',
            'scheduled_arrival_at' => 'nullable|date|after_or_equal:scheduled_departure_at',
            'origin' => 'nullable|string|max:255',
            'passenger_user_ids' => 'sometimes|required|array|min:1',
            'passenger_user_ids.*' => 'integer|exists:users,id',
            'bookingScope' => 'nullable|string',
            'booking_scope' => 'nullable|string',
            'tripType' => 'nullable|string',
            'trip_type' => 'nullable|string',
            'remarks' => 'nullable|string|max:1000',
            'accommodation_required' => 'sometimes|nullable|boolean',
            'accommodation_name' => 'nullable|string|max:255',
            'accommodation_address' => 'nullable|string|max:255',
            'accommodation_contact' => 'nullable|string|max:50',
            'accommodation_details' => 'nullable|string|max:2000',
            'accommodation_estimated_cost' => 'nullable|numeric|min:0',
            'escort_required' => 'sometimes|nullable|boolean',
            'escort_description' => 'nullable|string|max:2000',
        ], ExternalPassengerRequest::validationRules(), InternationalTransportModeRequest::validationRules()));

        $bookingScope = TripBookingRules::normalizeScope(
            $request->input('bookingScope', $request->input('booking_scope', $request->input('tripType', $trip->booking_scope)))
        );

        InternationalTransportModeRequest::assertIntegrity($validator, $request, $bookingScope);

        if ($validator->fails()) {
            return $this->error('Validation failed', 'VALIDATION_ERROR', 422, $validator->errors()->toArray());
        }

        if ($request->has('scheduled_departure_at') && $bookingScope !== null) {
            $leadCheck = TripBookingRules::validateDeparture($bookingScope, $request->scheduled_departure_at);
            if (! $leadCheck['valid']) {
                return $this->error($leadCheck['message'], 'BOOKING_LEAD_TIME_VIOLATION', 422, [
                    'bookingScope' => [$leadCheck['message']],
                    'scheduled_departure_at' => [$leadCheck['message']],
                    'minimum_trip_date' => [$leadCheck['minimum_trip_date']],
                ]);
            }
        }

        $fill = array_filter([
            'destination' => $request->input('destination'),
            'purpose' => $request->input('purpose'),
            'origin' => $request->input('origin'),
            'scheduled_departure_at' => $request->input('scheduled_departure_at'),
            'scheduled_arrival_at' => $request->input('scheduled_arrival_at'),
            'passenger_user_ids' => $request->input('passenger_user_ids'),
            'booking_scope' => $bookingScope,
            'accommodation_required' => $request->has('accommodation_required') ? (bool) $request->input('accommodation_required') : null,
            'accommodation_name' => $request->input('accommodation_name'),
            'accommodation_address' => $request->input('accommodation_address'),
            'accommodation_contact' => $request->input('accommodation_contact'),
            'accommodation_details' => $request->input('accommodation_details'),
            'accommodation_estimated_cost' => $request->has('accommodation_estimated_cost') ? (float) $request->input('accommodation_estimated_cost') : null,
            'escort_required' => $request->has('escort_required') ? (bool) $request->input('escort_required') : null,
            'escort_description' => $request->input('escort_description'),
        ], fn ($value) => $value !== null);

        if ($request->has('external_passengers') || $request->has('externalPassengers')) {
            $fill['external_passengers'] = ExternalPassengerRequest::resolve($request);
        }

        $shouldUpdateTransportMode = $request->has('international_transport_mode')
            || $request->has('internationalTransportMode')
            || $request->has('bookingScope')
            || $request->has('booking_scope')
            || $request->has('tripType')
            || $request->has('trip_type');

        if ($shouldUpdateTransportMode) {
            $fill['international_transport_mode'] = InternationalTransportModeRequest::resolveForUpdate(
                $request,
                $bookingScope,
                $trip->international_transport_mode
            );
        }

        if (isset($fill['destination'])) {
            $fill['title'] = 'Trip request: ' . $fill['destination'];
        }

        $wasChangesRequested = $trip->workflow_stage === Trip::WORKFLOW_CHANGES_REQUESTED;
        $trip->fill($fill);
        if ($trip->workflow_stage === Trip::WORKFLOW_CHANGES_REQUESTED) {
            $trip->workflow_stage = Trip::WORKFLOW_TRIP_REQUEST;
            $trip->status = Trip::STATUS_SUBMITTED;
        }
        $trip->save();
        $trip->refresh();

        $changedFields = $this->requesterEditService->detectChangedFieldLabels(
            $before,
            $trip->only(array_keys($before)),
            [
                'destination' => 'destination',
                'purpose' => 'purpose',
                'origin' => 'origin',
                'departure' => 'scheduled_departure_at',
                'arrival' => 'scheduled_arrival_at',
                'passengers' => 'passenger_user_ids',
                'booking scope' => 'booking_scope',
                'external passengers' => 'external_passengers',
            ]
        );

        $remarks = $request->input('remarks');
        $changeSummary = $this->requesterEditService->summarizeChangedFields($changedFields);
        $this->requesterEditService->recordTripEdit($trip, $user, $remarks, $changedFields);
        $this->tripRequestNotifications->notifyRequesterUpdated($trip, $user, $changeSummary, $wasChangesRequested);

        return $this->success([
            'trip' => $this->presentTripRequest($trip->load(['creator']), includeProgressSummary: true, viewer: $user),
        ]);
    }

    /**
     * @deprecated LM approval was replaced by forward → director approve → convert workflow.
     */
    public function confirm(Request $request, int $id)
    {
        return $this->error(
            'Direct approval is no longer supported. Forward the trip request to the Supervising Director, then convert after approval.',
            'WORKFLOW_DEPRECATED',
            422
        );
    }

    /**
     * Logistics manager forwards, requests changes, or rejects a trip request.
     */
    public function logisticsReview(Request $request, int $id)
    {
        // Invalidate the cached trip / trip-request lists for every user.
        LogisticsListCache::bump();

        $user = $request->user();

        if (! $user || ! in_array($user->scmRole(), ['logistics_manager', 'logistics_officer', 'admin'], true)) {
            return response()->json([
                'success' => false,
                'error' => 'Only Logistics staff can perform this action.',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        $trip = $this->findTripByIdOrCode($id);

        if (! $trip) {
            return response()->json([
                'success' => false,
                'error' => 'Trip request not found.',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $validator = Validator::make($request->all(), [
            'action' => 'required|in:forward,request_changes,reject',
            'reason' => 'nullable|string|max:1000',
            'comments' => 'nullable|string|max:2000',
            'estimated_cost' => 'nullable|numeric|min:0',
            'accommodation_name' => 'nullable|string|max:500',
            'accommodation_address' => 'nullable|string|max:1000',
            'accommodation_contact' => 'nullable|string|max:255',
            'accommodation_estimated_cost' => 'nullable|numeric|min:0',
            'escort_description' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed.',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        $nextStage = match ($request->action) {
            'forward' => Trip::WORKFLOW_SCD_REVIEW,
            'request_changes' => Trip::WORKFLOW_SUBMITTED,
            'reject' => Trip::WORKFLOW_CANCELLED,
        };

        $updates = ['workflow_stage' => $nextStage];

        if ($request->has('estimated_cost')) {
            $updates['estimated_cost'] = $request->input('estimated_cost');
        }
        if ($request->has('accommodation_name')) {
            $updates['accommodation_name'] = $request->input('accommodation_name');
            if (Schema::hasColumn('logistics_trips', 'accommodation_hotel_name')) {
                $updates['accommodation_hotel_name'] = $request->input('accommodation_name');
            }
        }
        if ($request->has('accommodation_address')) {
            $updates['accommodation_address'] = $request->input('accommodation_address');
        }
        if ($request->has('accommodation_contact')) {
            $updates['accommodation_contact'] = $request->input('accommodation_contact');
        }
        if ($request->has('accommodation_estimated_cost')) {
            $updates['accommodation_estimated_cost'] = $request->input('accommodation_estimated_cost');
        }
        if ($request->has('escort_description')) {
            $updates['escort_description'] = $request->input('escort_description');
        }
        if ($request->action === 'reject' || $request->action === 'request_changes') {
            $updates['rejection_reason'] = $request->input('reason') ?? $request->input('comments');
        }

        $beforeState = [];
        foreach (['estimated_cost', 'accommodation_name', 'accommodation_address', 'accommodation_contact', 'accommodation_estimated_cost', 'escort_description', 'workflow_stage', 'rejection_reason'] as $field) {
            $beforeState[$field] = $trip->getAttribute($field);
        }

        $trip->update($updates);
        $trip->refresh();

        $afterState = [];
        foreach (['estimated_cost', 'accommodation_name', 'accommodation_address', 'accommodation_contact', 'accommodation_estimated_cost', 'escort_description', 'workflow_stage', 'rejection_reason'] as $field) {
            $afterState[$field] = $trip->getAttribute($field);
        }

        $this->tripRequestEditAuditService->logChanges(
            $trip,
            $user,
            $beforeState,
            $afterState,
            $request->input('comments') ?? $request->input('reason')
        );

        if ($request->action === 'forward') {
            $this->tripRequestNotifications->notifyForwardedToDirector($trip->fresh(['creator']), $user);
        } elseif ($request->action === 'request_changes') {
            $this->tripRequestNotifications->notifyChangesRequested($trip->fresh(['creator']), $user, $request->input('comments'));
        } elseif ($request->action === 'reject') {
            $requester = $trip->creator ?? User::find($trip->created_by);
            if ($requester) {
                $this->tripRequestNotifications->notifyRejected($trip, $requester, $request->input('reason'));
            }
        }

        $message = 'Trip request updated.';
        if ($request->action === 'forward') {
            $message = 'Trip forwarded to Supply Chain Director for approval.';
        } elseif ($request->action === 'request_changes') {
            $message = 'Changes requested. Requester has been notified.';
        } elseif ($request->action === 'reject') {
            $message = 'Trip request rejected.';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'trip' => $this->presentTripRequest($trip->fresh(['creator']), includeProgressSummary: true, viewer: $user),
            'data' => [
                'trip_id' => $trip->id,
                'trip_code' => $trip->trip_code,
                'workflow_stage' => $trip->workflow_stage,
                'available_actions' => $trip->availableActions($user->scmRole()),
            ],
        ]);
    }

    public function forward(Request $request, int $id)
    {
        // Invalidate the cached trip / trip-request lists for every user.
        LogisticsListCache::bump();

        $user = $request->user();
        if (! $user || ! $this->isLogisticsInternal($user)) {
            return $this->error('Only logistics managers can forward trip requests', 'FORBIDDEN', 403);
        }

        $trip = $this->findActionableTripRequest($id);
        if ($trip instanceof \Illuminate\Http\JsonResponse) {
            return $trip;
        }

        if (! in_array($trip->workflow_stage, [Trip::WORKFLOW_TRIP_REQUEST, Trip::WORKFLOW_CHANGES_REQUESTED], true)) {
            return $this->error('Trip request is not awaiting logistics manager review', 'INVALID_STATE', 422);
        }

        $validator = Validator::make($request->all(), [
            'notes' => 'nullable|string|max:1000',
        ]);
        if ($validator->fails()) {
            return $this->error('Validation failed', 'VALIDATION_ERROR', 422, $validator->errors()->toArray());
        }

        $metadata = is_array($trip->metadata) ? $trip->metadata : [];
        $trip->workflow_stage = Trip::WORKFLOW_DIRECTOR_REVIEW;
        $trip->metadata = array_merge($metadata, [
            'forwarded_at' => now()->toIso8601String(),
            'forwarded_by' => $user->id,
            'forward_notes' => $request->input('notes'),
        ]);
        $trip->updated_by = $user->id;
        $trip->save();

        $this->tripRequestNotifications->notifyForwardedToDirector($trip->fresh(['creator']), $user);

        return $this->success([
            'trip' => $this->presentTripRequest($trip->fresh(['creator']), includeProgressSummary: true, viewer: $user),
            'auditTrail' => $this->tripRequestEditAuditService->getAuditTrail($trip),
            'message' => 'Trip request forwarded to Supervising Director',
        ]);
    }

    /**
     * Logistics manager requests changes from the employee.
     */
    public function requestChanges(Request $request, int $id)
    {
        // Invalidate the cached trip / trip-request lists for every user.
        LogisticsListCache::bump();

        $user = $request->user();
        if (! $user || ! $this->isLogisticsInternal($user)) {
            return $this->error('Only logistics managers can request changes', 'FORBIDDEN', 403);
        }

        $trip = $this->findActionableTripRequest($id);
        if ($trip instanceof \Illuminate\Http\JsonResponse) {
            return $trip;
        }

        if (! in_array($trip->workflow_stage, [Trip::WORKFLOW_TRIP_REQUEST, Trip::WORKFLOW_CHANGES_REQUESTED], true)) {
            return $this->error('Trip request is not awaiting logistics manager review', 'INVALID_STATE', 422);
        }

        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|max:1000',
        ]);
        if ($validator->fails()) {
            return $this->error('Validation failed', 'VALIDATION_ERROR', 422, $validator->errors()->toArray());
        }

        $reason = (string) $request->input('reason');
        $metadata = is_array($trip->metadata) ? $trip->metadata : [];
        $trip->workflow_stage = Trip::WORKFLOW_CHANGES_REQUESTED;
        $trip->approval_status = 'changes_requested';
        $trip->metadata = array_merge($metadata, [
            'changes_requested_at' => now()->toIso8601String(),
            'changes_requested_by' => $user->id,
            'changes_requested_reason' => $reason,
        ]);
        $trip->updated_by = $user->id;
        $trip->save();

        $this->tripRequestNotifications->notifyChangesRequested($trip->fresh(['creator']), $user, $reason);

        return $this->success([
            'trip' => $this->presentTripRequest($trip->fresh(['creator']), includeProgressSummary: true, viewer: $user),
            'auditTrail' => $this->tripRequestEditAuditService->getAuditTrail($trip),
            'message' => 'Change request sent to employee',
        ]);
    }

    public function directorApprove(Request $request, int $id)
    {
        // Invalidate the cached trip / trip-request lists for every user.
        LogisticsListCache::bump();

        $user = $request->user();
        if (! $user || ! $this->isSupervisingDirector($user)) {
            return $this->error('Supervising Director role required', 'FORBIDDEN', 403);
        }

        $trip = $this->findActionableTripRequest($id);
        if ($trip instanceof \Illuminate\Http\JsonResponse) {
            return $trip;
        }

        if ($trip->workflow_stage !== Trip::WORKFLOW_DIRECTOR_REVIEW) {
            return $this->error('Trip request is not awaiting director approval', 'INVALID_STATE', 422);
        }

        $metadata = is_array($trip->metadata) ? $trip->metadata : [];
        $trip->workflow_stage = Trip::WORKFLOW_DIRECTOR_APPROVED;
        $trip->approval_status = 'director_approved';
        $trip->metadata = array_merge($metadata, [
            'director_approved_at' => now()->toIso8601String(),
            'director_approved_by' => $user->id,
        ]);
        $trip->updated_by = $user->id;
        $trip->save();

        $this->tripRequestNotifications->notifyDirectorApproved($trip->fresh(['creator']), $user);

        return $this->success([
            'trip' => $this->presentTripRequest($trip->fresh(['creator']), includeProgressSummary: true, viewer: $user),
            'auditTrail' => $this->tripRequestEditAuditService->getAuditTrail($trip),
            'message' => 'Trip request approved by Supervising Director',
        ]);
    }

    public function directorReject(Request $request, int $id)
    {
        // Invalidate the cached trip / trip-request lists for every user.
        LogisticsListCache::bump();

        $user = $request->user();
        if (! $user || ! $this->isSupervisingDirector($user)) {
            return $this->error('Supervising Director role required', 'FORBIDDEN', 403);
        }

        $trip = $this->findActionableTripRequest($id);
        if ($trip instanceof \Illuminate\Http\JsonResponse) {
            return $trip;
        }

        if ($trip->workflow_stage !== Trip::WORKFLOW_DIRECTOR_REVIEW) {
            return $this->error('Trip request is not awaiting director approval', 'INVALID_STATE', 422);
        }

        $validator = Validator::make($request->all(), [
            'reason' => 'nullable|string|max:1000',
        ]);
        if ($validator->fails()) {
            return $this->error('Validation failed', 'VALIDATION_ERROR', 422, $validator->errors()->toArray());
        }

        $reason = $request->input('reason');
        $metadata = is_array($trip->metadata) ? $trip->metadata : [];
        $trip->status = Trip::STATUS_CANCELLED;
        $trip->approval_status = 'rejected';
        $trip->metadata = array_merge($metadata, [
            'director_rejected_at' => now()->toIso8601String(),
            'director_rejected_by' => $user->id,
            'director_rejection_reason' => $reason,
        ]);
        $trip->updated_by = $user->id;
        $trip->save();

        $requester = $trip->creator ?? User::find($trip->created_by);
        if ($requester) {
            $this->tripRequestNotifications->notifyDirectorRejected($trip, $user, $requester, $reason);
        }

        return $this->success([
            'trip' => $this->presentTripRequest($trip->fresh(['creator']), includeProgressSummary: true, viewer: $user),
            'message' => 'Trip request rejected',
        ]);
    }

    public function directorReturn(Request $request, int $id)
    {
        // Invalidate the cached trip / trip-request lists for every user.
        LogisticsListCache::bump();

        $user = $request->user();
        if (! $user || ! $this->isSupervisingDirector($user)) {
            return $this->error('Supervising Director role required', 'FORBIDDEN', 403);
        }

        $trip = $this->findActionableTripRequest($id);
        if ($trip instanceof \Illuminate\Http\JsonResponse) {
            return $trip;
        }

        if ($trip->workflow_stage !== Trip::WORKFLOW_DIRECTOR_REVIEW) {
            return $this->error('Trip request is not awaiting director approval', 'INVALID_STATE', 422);
        }

        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|max:1000',
        ]);
        if ($validator->fails()) {
            return $this->error('Validation failed', 'VALIDATION_ERROR', 422, $validator->errors()->toArray());
        }

        $reason = (string) $request->input('reason');
        $metadata = is_array($trip->metadata) ? $trip->metadata : [];
        $trip->workflow_stage = Trip::WORKFLOW_CHANGES_REQUESTED;
        $trip->approval_status = 'revision_required';
        $trip->metadata = array_merge($metadata, [
            'director_returned_at' => now()->toIso8601String(),
            'director_returned_by' => $user->id,
            'director_return_reason' => $reason,
        ]);
        $trip->updated_by = $user->id;
        $trip->save();

        $requester = $trip->creator ?? User::find($trip->created_by);
        if ($requester) {
            $this->tripRequestNotifications->notifyDirectorReturned($trip, $user, $requester, $reason);
        }

        return $this->success([
            'trip' => $this->presentTripRequest($trip->fresh(['creator']), includeProgressSummary: true, viewer: $user),
            'auditTrail' => $this->tripRequestEditAuditService->getAuditTrail($trip),
            'message' => 'Trip request returned for revision',
        ]);
    }

    /**
     * Logistics manager converts a director-approved trip request into a logistics trip.
     */
    public function convert(Request $request, int $id)
    {
        // Invalidate the cached trip / trip-request lists for every user.
        LogisticsListCache::bump();

        $user = $request->user();
        if (! $user || ! $this->isLogisticsInternal($user)) {
            return $this->error('Only logistics managers can convert trip requests', 'FORBIDDEN', 403);
        }

        $tripRequest = Trip::with('creator')->find($id);
        if (! $tripRequest || ! str_starts_with((string) $tripRequest->trip_code, 'TRQ-')) {
            return $this->error('Trip request not found', 'NOT_FOUND', 404);
        }

        $metadata = is_array($tripRequest->metadata) ? $tripRequest->metadata : [];
        $existingLogisticsTripId = $metadata['logistics_trip_id'] ?? $metadata['logisticsTripId'] ?? null;
        if ($existingLogisticsTripId) {
            $logisticsTrip = Trip::with(['vendor', 'vehicle', 'driver'])->find($existingLogisticsTripId);

            return $this->success([
                'trip' => $this->presentTripRequest($tripRequest, includeProgressSummary: true, viewer: $user),
                'logistics_trip_id' => (int) $existingLogisticsTripId,
                'logisticsTrip' => $logisticsTrip,
                'message' => 'Trip request was already converted',
            ]);
        }

        if (in_array($tripRequest->workflow_stage, [
            Trip::WORKFLOW_CONVERTED,
            Trip::WORKFLOW_LOGISTICS_PROCESSING,
            Trip::WORKFLOW_JOURNEY_ACTIVE,
            Trip::WORKFLOW_COMPLETED,
            'converted',
            'logistics_processing',
            'journey_active',
            'completed',
        ], true)) {
            return $this->error('This trip has already been converted.', 'ALREADY_CONVERTED', 422, [
                'current_stage' => $tripRequest->workflow_stage,
            ]);
        }

        $allowedStages = [
            Trip::STATUS_SUBMITTED,
            Trip::STATUS_LOGISTICS_REVIEW,
            Trip::STATUS_SCD_APPROVED,
            'submitted',
            'logistics_review',
            'scd_approved',
        ];

        if (! in_array($tripRequest->workflow_stage, $allowedStages, true)
            && ! in_array($tripRequest->status, $allowedStages, true)) {
            return $this->error('This trip cannot be converted at its current stage.', 'INVALID_STATE', 422, [
                'current_stage' => $tripRequest->workflow_stage,
                'current_status' => $tripRequest->status,
            ]);
        }

        $typeValidator = Validator::make($request->all(), [
            'fulfillment_type' => 'required|in:external_vendor,internal_vehicle',
        ]);
        if ($typeValidator->fails()) {
            return $this->error('Validation failed', 'VALIDATION_ERROR', 422, $typeValidator->errors()->toArray());
        }

        $fulfillmentType = (string) $request->input('fulfillment_type');
        $rules = [
            'fulfillment_type' => 'required|in:external_vendor,internal_vehicle',
            'passenger_user_ids' => 'nullable|array',
            'passenger_user_ids.*' => 'integer|exists:users,id',
            'external_passengers' => 'nullable|array',
            'notes' => 'nullable|string|max:1000',
        ];

        if ($fulfillmentType === 'external_vendor') {
            $rules = array_merge($rules, [
                'vendor_id' => 'required|exists:vendors,id',
                'vehicle_type' => 'required|string|max:100',
                'driver_type' => 'required|in:internal,external',
                'driver_user_id' => 'required_if:driver_type,internal|nullable|integer|exists:users,id',
                'external_driver' => 'required_if:driver_type,external|nullable|array',
                'external_driver.name' => 'required_if:driver_type,external|nullable|string|max:255',
                'external_driver.phone' => 'nullable|string|max:50',
                'external_driver.email' => 'nullable|email|max:255',
                'estimated_vendor_cost' => 'required|numeric|min:0',
            ]);
        } else {
            $rules = array_merge($rules, [
                'vehicle_id' => 'required|exists:logistics_vehicles,id',
                'driver_type' => 'required|in:internal,external',
                'driver_user_id' => 'required_if:driver_type,internal|nullable|integer|exists:users,id',
                'external_driver' => 'required_if:driver_type,external|nullable|array',
                'external_driver.name' => 'required_if:driver_type,external|nullable|string|max:255',
                'external_driver.phone' => 'nullable|string|max:50',
                'external_driver.email' => 'nullable|email|max:255',
            ]);
        }

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return $this->error('Validation failed', 'VALIDATION_ERROR', 422, $validator->errors()->toArray());
        }

        $passengerIds = $request->input('passenger_user_ids', $tripRequest->passenger_user_ids ?? []);
        $externalPassengers = $request->has('external_passengers')
            ? $request->input('external_passengers')
            : ($tripRequest->external_passengers ?? []);

        $driverType = (string) $request->input('driver_type');
        $driverUserId = $driverType === 'internal' ? (int) $request->input('driver_user_id') : null;
        $externalDriver = $driverType === 'external' ? $request->input('external_driver') : null;

        $logisticsTrip = DB::transaction(function () use ($tripRequest, $user, $request, $metadata, $fulfillmentType, $passengerIds, $externalPassengers, $driverUserId, $externalDriver) {
            $tripMeta = [
                'trip_request_id' => $tripRequest->id,
                'trip_request_code' => $tripRequest->trip_code,
                'fulfillment_type' => $fulfillmentType,
            ];

            if ($fulfillmentType === 'external_vendor') {
                $tripMeta['vehicle_type'] = $request->input('vehicle_type');
                $tripMeta['estimated_vendor_cost'] = (float) $request->input('estimated_vendor_cost');
            }

            $logisticsTrip = Trip::create([
                'trip_code' => 'TRIP-' . now()->format('Ymd') . '-' . Str::upper(Str::random(6)),
                'title' => $tripRequest->title ?? ('Trip: ' . $tripRequest->destination),
                'purpose' => $tripRequest->purpose,
                'origin' => $tripRequest->origin,
                'destination' => $tripRequest->destination,
                'scheduled_departure_at' => $tripRequest->scheduled_departure_at,
                'scheduled_arrival_at' => $tripRequest->scheduled_arrival_at,
                'passenger_user_ids' => $passengerIds,
                'external_passengers' => $externalPassengers,
                'booking_scope' => $tripRequest->booking_scope,
                'trip_type' => Trip::TYPE_PERSONNEL,
                'status' => Trip::STATUS_SCHEDULED,
                'workflow_stage' => $fulfillmentType === 'external_vendor'
                    ? Trip::WORKFLOW_PROCUREMENT_REVIEW
                    : Trip::WORKFLOW_LOGISTICS_REVIEW,
                'vendor_id' => $fulfillmentType === 'external_vendor' ? (int) $request->input('vendor_id') : null,
                'vehicle_id' => $fulfillmentType === 'internal_vehicle' ? (int) $request->input('vehicle_id') : null,
                'driver_user_id' => $driverUserId,
                'external_driver' => $externalDriver,
                'accommodation_required' => (bool) $tripRequest->accommodation_required,
                'accommodation_name' => $tripRequest->accommodation_name,
                'accommodation_address' => $tripRequest->accommodation_address,
                'accommodation_contact' => $tripRequest->accommodation_contact,
                'accommodation_details' => $tripRequest->accommodation_details,
                'accommodation_estimated_cost' => $tripRequest->accommodation_estimated_cost,
                'escort_required' => (bool) $tripRequest->escort_required,
                'escort_description' => $tripRequest->escort_description,
                'estimated_cost' => $tripRequest->estimated_cost,
                'comments' => $tripRequest->comments,
                'notes' => $request->input('notes'),
                'metadata' => $tripMeta,
                'quotation_required' => $request->boolean('quotation_required', false),
                'logistics_request_id' => $tripRequest->id,
                'created_by' => $user->id,
            ]);

            $tripRequest->metadata = array_merge($metadata, [
                'converted_at' => now()->toIso8601String(),
                'converted_by' => $user->id,
                'logistics_trip_id' => $logisticsTrip->id,
                'fulfillment_type' => $fulfillmentType,
                'quotation_required' => $request->boolean('quotation_required', false),
            ]);
            $tripRequest->quotation_required = $request->boolean('quotation_required', false);
            $tripRequest->workflow_stage = Trip::WORKFLOW_SCD_REVIEW;
            $tripRequest->status = Trip::STATUS_CONVERTED;
            $tripRequest->approval_status = 'converted';
            $tripRequest->updated_by = $user->id;
            $tripRequest->save();

            // Re-use a journey created for the request by an older approval flow
            // instead of leaving a duplicate behind.
            $legacyJourney = Journey::query()
                ->where('trip_id', $tripRequest->id)
                ->where('status', Journey::STATUS_NOT_STARTED)
                ->first();

            $journeyAttributes = [
                'trip_id' => $logisticsTrip->id,
                'trip_request_id' => $tripRequest->id,
                'trip_code' => $logisticsTrip->trip_code,
                'title' => $logisticsTrip->title,
                'origin' => $logisticsTrip->origin,
                'destination' => $logisticsTrip->destination,
                'purpose' => $tripRequest->purpose,
                'scheduled_departure_at' => $tripRequest->scheduled_departure_at,
                'scheduled_arrival_at' => $tripRequest->scheduled_arrival_at,
                // Prefer logistics trip values, but fall back to original trip request when missing
                'vehicle_id' => $logisticsTrip->vehicle_id ?? $tripRequest->vehicle_id,
                'driver_id' => $logisticsTrip->driver_user_id ?? $tripRequest->driver_user_id,
                'driver_name' => $logisticsTrip->driver_name ?? $tripRequest->driver_name,
                'driver_phone' => $logisticsTrip->driver_phone ?? $tripRequest->driver_phone,
                'driver_source' => $logisticsTrip->driver_source ?? ($tripRequest->driver_source ?? 'system'),
                'vendor_id' => $logisticsTrip->vendor_id ?? $tripRequest->vendor_id,
                'accommodation_required' => $tripRequest->accommodation_required,
                'accommodation_hotel_name' => $tripRequest->accommodation_hotel_name ?? $tripRequest->accommodation_name,
                'accommodation_address' => $tripRequest->accommodation_address,
                'accommodation_contact' => $tripRequest->accommodation_contact,
                'accommodation_estimated_cost' => $tripRequest->accommodation_estimated_cost,
                'escort_required' => $tripRequest->escort_required,
                'escort_type' => $tripRequest->escort_type,
                'escort_description' => $tripRequest->escort_description,
                'status' => Journey::STATUS_NOT_STARTED,
                'created_by' => $user->id,
            ];

            if ($legacyJourney) {
                $legacyJourney->fill(Arr::except($journeyAttributes, ['created_by']))->save();
            } else {
                Journey::create($journeyAttributes);
            }

            return $logisticsTrip;
        });

        $logisticsTrip->load(['vendor', 'vehicle', 'driver']);
        $this->tripRequestNotifications->notifyConverted($tripRequest->fresh(['creator']), $logisticsTrip, $user);

        if ($fulfillmentType === 'external_vendor') {
            $this->workflow->notifyStage(
                $logisticsTrip,
                'trip_logistics_converted',
                "Trip {$logisticsTrip->trip_code} converted with external vendor — estimated cost ₦" . number_format((float) $request->input('estimated_vendor_cost'), 2),
                ['procurement_manager', 'procurement']
            );
        }

        return $this->success([
            'trip' => $this->presentTripRequest($tripRequest->fresh(['creator']), includeProgressSummary: true, viewer: $user),
            'logistics_trip_id' => $logisticsTrip->id,
            'logisticsTrip' => $logisticsTrip,
            'message' => 'Trip request converted to logistics request',
        ]);
    }

    /**
     * Logistics manager rejects a pending trip request.
     */
    public function reject(Request $request, int $id)
    {
        // Invalidate the cached trip / trip-request lists for every user.
        LogisticsListCache::bump();

        $user = $request->user();
        if (! $user || ! $this->isLogisticsInternal($user)) {
            return $this->error('Only logistics managers can reject trip requests', 'FORBIDDEN', 403);
        }

        $trip = Trip::with('creator')->find($id);
        if (! $trip || ! str_starts_with((string) $trip->trip_code, 'TRQ-')) {
            return $this->error('Trip request not found', 'NOT_FOUND', 404);
        }

        if ($trip->status === Trip::STATUS_CANCELLED) {
            return $this->success([
                'trip' => $this->presentTripRequest($trip, includeProgressSummary: true, viewer: $user),
                'message' => 'Trip request was already rejected',
            ]);
        }

        $metadata = is_array($trip->metadata) ? $trip->metadata : [];
        if (! empty($metadata['logistics_trip_id'])) {
            return $this->error('Cannot reject a trip request that has already been confirmed', 'INVALID_STATE', 422);
        }

        $validator = Validator::make($request->all(), [
            'reason' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', 'VALIDATION_ERROR', 422, $validator->errors()->toArray());
        }

        $reason = $request->input('reason');
        $trip->status = Trip::STATUS_CANCELLED;
        $trip->metadata = array_merge($metadata, [
            'rejected_at' => now()->toIso8601String(),
            'rejected_by' => $user->id,
            'rejection_reason' => $reason,
        ]);
        $trip->updated_by = $user->id;
        $trip->save();

        $requester = $trip->creator ?? User::find($trip->created_by);
        if ($requester) {
            $this->tripRequestNotifications->notifyRejected($trip, $requester, $reason);
        }

        return $this->success([
            'trip' => $this->presentTripRequest($trip->fresh(['creator']), includeProgressSummary: true, viewer: $user),
            'message' => 'Trip request rejected',
        ]);
    }

    public function getComments(Request $request, int $id)
    {
        $trip = Trip::find($id);
        if (! $trip) {
            return $this->error('Trip request not found', 'NOT_FOUND', 404);
        }

        // Organization-wide read-only visibility: any authenticated staff member may read the
        // comment thread for full context. Posting remains restricted to involved parties (addComment).
        if (! $request->user()) {
            return $this->error('Unauthenticated', 'UNAUTHENTICATED', 401);
        }

        return $this->success([
            'comments' => $this->commentService->listForTrip($trip),
            'canComment' => $this->canAccessTripRequest($request->user(), $trip),
        ]);
    }

    public function addComment(Request $request, int $id)
    {
        $user = $request->user();
        if (! $user) {
            return $this->error('Unauthenticated', 'UNAUTHENTICATED', 401);
        }

        $trip = Trip::find($id);
        if (! $trip) {
            return $this->error('Trip request not found', 'NOT_FOUND', 404);
        }

        if (! $this->canAccessTripRequest($user, $trip)) {
            return $this->error('You are not allowed to comment on this trip request', 'FORBIDDEN', 403);
        }

        $validator = Validator::make($request->all(), [
            'body' => 'required|string|max:5000',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', 'VALIDATION_ERROR', 422, $validator->errors()->toArray());
        }

        $comment = $this->commentService->add($trip, $user, (string) $request->input('body'));
        $this->tripRequestNotifications->notifyComment($trip, $user, $comment->body, true);

        return $this->success([
            'comment' => $this->commentService->present($comment),
        ], 201);
    }

    /**
     * Lead-time rules for the trip request form (frontend can use for inline validation).
     */
    public function bookingRules(Request $request)
    {
        return $this->success([
            'bookingRules' => $this->bookingRulesPayload(),
        ]);
    }

    public function convertToLogisticsRequest(Request $request, int $id)
    {
        // Invalidate the cached trip / trip-request lists for every user.
        LogisticsListCache::bump();

        $user = $request->user();
        if (! $user || ! $this->isLogisticsInternal($user)) {
            return $this->error('Only logistics managers can convert trip requests', 'FORBIDDEN', 403);
        }

        $trip = Trip::find($id);
        if (! $trip) {
            return $this->error('Trip not found', 'NOT_FOUND', 404);
        }

        if (in_array($trip->workflow_stage, [
            Trip::WORKFLOW_CONVERTED,
            Trip::WORKFLOW_LOGISTICS_PROCESSING,
            Trip::WORKFLOW_JOURNEY_ACTIVE,
            Trip::WORKFLOW_COMPLETED,
            'converted',
            'logistics_processing',
            'journey_active',
            'completed',
        ], true)) {
            return $this->error('This trip has already been converted.', 'ALREADY_CONVERTED', 422, [
                'current_stage' => $trip->workflow_stage,
            ]);
        }

        $allowedStages = [
            Trip::STATUS_SUBMITTED,
            Trip::STATUS_LOGISTICS_REVIEW,
            Trip::STATUS_SCD_APPROVED,
            'submitted',
            'logistics_review',
            'scd_approved',
        ];

        if (! in_array($trip->workflow_stage, $allowedStages, true)
            && ! in_array($trip->status, $allowedStages, true)) {
            return $this->error('This trip cannot be converted at its current stage.', 'INVALID_STATE', 422, [
                'current_stage' => $trip->workflow_stage,
                'current_status' => $trip->status,
            ]);
        }

        $validator = Validator::make($request->all(), [
            'vendor_id' => 'nullable|exists:vendors,id',
            'vehicle_id' => 'nullable|exists:logistics_vehicles,id',
            'passenger_user_ids' => 'nullable|array',
            'passenger_user_ids.*' => 'integer|exists:users,id',
            'driver' => 'nullable|array',
            'driver.driver_type' => 'nullable|in:existing,external',
            'driver.driver_id' => 'nullable|integer|exists:users,id',
            'driver.driver_name' => 'nullable|string|max:255',
            'driver.driver_phone' => 'nullable|string|max:50',
            'driver.driver_licence' => 'nullable|string|max:255',
            'driver.driver_source' => 'nullable|in:system,manual',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', 'VALIDATION_ERROR', 422, $validator->errors()->toArray());
        }

        $driverPayload = $request->input('driver', []);
        $driverType = $driverPayload['driver_type'] ?? 'existing';

        $driverId = null;
        $driverName = null;
        $driverPhone = null;
        $driverLicence = null;
        $driverSource = 'system';

        if ($driverType === 'existing') {
            $driverId = (int) ($driverPayload['driver_id'] ?? $request->input('driver_user_id'));
            $driverSource = 'system';

            if (! $driverId) {
                return $this->error('driver_id is required when driver_type is existing', 'VALIDATION_ERROR', 422);
            }

            $driver = User::find($driverId);
            if (! $driver) {
                return $this->error('Selected driver not found', 'NOT_FOUND', 404);
            }

            $driverName = $driver->name;
            $driverPhone = $driver->phone;
            $driverLicence = $driver->licence_number ?? null;
        } elseif ($driverType === 'external') {
            $driverName = trim((string) ($driverPayload['driver_name'] ?? ''));
            $driverPhone = trim((string) ($driverPayload['driver_phone'] ?? ''));
            $driverLicence = trim((string) ($driverPayload['driver_licence'] ?? ''));
            $driverSource = 'manual';

            if ($driverName === '') {
                return $this->error('driver_name is required for external drivers', 'VALIDATION_ERROR', 422);
            }
        } else {
            return $this->error('driver_type must be existing or external', 'VALIDATION_ERROR', 422);
        }

        $trip->fill([
            'vendor_id' => $request->input('vendor_id'),
            'vehicle_id' => $request->input('vehicle_id'),
            'passenger_user_ids' => $request->input('passenger_user_ids'),
            'notes' => $request->input('notes'),
            'accommodation_required' => $request->boolean('accommodation_required'),
            'accommodation_name' => $request->input('accommodation_details.hotel_name'),
            'accommodation_address' => $request->input('accommodation_details.address'),
            'accommodation_contact' => $request->input('accommodation_details.contact'),
            'accommodation_estimated_cost' => $request->input('accommodation_details.estimated_cost'),
            'escort_required' => $request->boolean('escort_required'),
            'escort_description' => $request->input('escort_details.description'),
        ]);

        $trip->driver_user_id = $driverId;
        $trip->driver_name = $driverName;
        $trip->driver_phone = $driverPhone;
        $trip->driver_licence = $driverLicence;
        $trip->driver_source = $driverSource;
        $trip->external_driver = $driverType === 'external'
            ? [
                'name' => $driverName,
                'phone' => $driverPhone,
                'license_number' => $driverLicence,
            ]
            : null;
        $trip->workflow_stage = Trip::WORKFLOW_LOGISTICS_PROCESSING;
        $trip->status = Trip::STATUS_SCHEDULED;
        $trip->updated_by = $user->id;
        $trip->save();

        $this->workflow->notifyStage(
            $trip,
            'trip_logistics_converted',
            "Trip {$trip->trip_code} converted to logistics request and sent to procurement",
            ['procurement_manager', 'procurement']
        );

        return $this->success(['trip' => $trip->fresh(['vendor', 'vehicle', 'driver'])]);
    }

    public function procurementApproveQuote(Request $request, int $id)
    {
        $user = $request->user();
        if (! ProcurementOperationalRoles::allows($user)) {
            return $this->error('Procurement role required', 'FORBIDDEN', 403);
        }

        $trip = Trip::find($id);
        if (! $trip || ! $trip->selected_vendor_id) {
            return $this->error('Select a vendor quote before approval', 'INVALID_STATE', 422);
        }

        $trip->approval_status = 'approved';
        $trip->workflow_stage = Trip::WORKFLOW_SCD_APPROVAL;
        $trip->updated_by = $user->id;
        $trip->save();

        $this->workflow->advance(
            $trip,
            Trip::WORKFLOW_SCD_APPROVAL,
            "Trip {$trip->trip_code} vendor quote approved by procurement; awaiting Supply Chain Director"
        );

        return $this->success(['trip' => $trip]);
    }

    public function scdApprove(Request $request, int $id)
    {
        // Invalidate the cached trip / trip-request lists for every user.
        LogisticsListCache::bump();

        $user = $request->user();

        if (! $user || ! in_array($user->scmRole(), ['supply_chain_director', 'supply_chain', 'admin'], true)) {
            return response()->json([
                'success' => false,
                'error' => 'Only Supply Chain Director can approve trip requests',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        $trip = $this->findTripByIdOrCode($id);
        if (! $trip) {
            return response()->json([
                'success' => false,
                'error' => 'Trip not found',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        if ($trip->workflow_stage === Trip::WORKFLOW_CONVERTED) {
            return response()->json([
                'success' => false,
                'error' => 'This trip has already been converted to a logistics request.',
                'code' => 'ALREADY_CONVERTED',
                'current_stage' => $trip->workflow_stage,
            ], 422);
        }

        if ($trip->workflow_stage === Trip::WORKFLOW_SCD_APPROVED) {
            return response()->json([
                'success' => false,
                'error' => 'This trip has already been approved.',
                'code' => 'ALREADY_APPROVED',
                'current_stage' => $trip->workflow_stage,
            ], 422);
        }

        if (! in_array($trip->workflow_stage, [Trip::WORKFLOW_SCD_REVIEW, Trip::WORKFLOW_SCD_APPROVAL], true)) {
            return response()->json([
                'success' => false,
                'error' => 'Trip is not in a state that requires Supply Chain Director approval.',
                'code' => 'INVALID_STATE',
                'current_stage' => $trip->workflow_stage,
            ], 422);
        }

        $validator = Validator::make($request->all(), [
            'action' => 'required|in:approve,reject',
            'remarks' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        $isApproved = $request->action === 'approve';

        DB::transaction(function () use ($trip, $user, $request, $isApproved): void {
            $trip->update([
                'workflow_stage' => $isApproved ? Trip::WORKFLOW_SCD_APPROVED : Trip::WORKFLOW_SCD_REJECTED,
                'approval_status' => $isApproved ? 'approved' : 'rejected',
                'approved_by' => $isApproved ? $user->id : null,
                'approved_at' => $isApproved ? now() : null,
                'rejection_reason' => $isApproved ? null : $request->remarks,
                'updated_by' => $user->id,
            ]);

            // One journey per logistics trip: a trip request gets its journey when it is
            // converted, and a trip that already has one is not given another.
            $needsJourney = $isApproved
                && ! str_starts_with((string) $trip->trip_code, 'TRQ-')
                && ! Journey::query()->where('trip_id', $trip->id)->exists();

            if ($needsJourney) {
                Journey::create([
                    'trip_id' => $trip->id,
                    'trip_request_id' => $trip->id,
                    'trip_code' => $trip->trip_code,
                    'title' => $trip->title ?? $trip->purpose,
                    'origin' => $trip->origin,
                    'destination' => $trip->destination,
                    'purpose' => $trip->purpose,
                    'scheduled_departure_at' => $trip->scheduled_departure_at,
                    'scheduled_arrival_at' => $trip->scheduled_arrival_at,
                    'vehicle_id' => $trip->vehicle_id,
                    'driver_id' => $trip->driver_user_id,
                    'driver_name' => $trip->driver_name,
                    'driver_phone' => $trip->driver_phone,
                    'driver_source' => $trip->driver_source,
                    'vendor_id' => $trip->vendor_id,
                    'accommodation_required' => $trip->accommodation_required,
                    'accommodation_hotel_name' => $trip->accommodation_name,
                    'accommodation_address' => $trip->accommodation_address,
                    'accommodation_contact' => $trip->accommodation_contact,
                    'accommodation_estimated_cost' => $trip->accommodation_estimated_cost,
                    'escort_required' => $trip->escort_required,
                    'escort_description' => $trip->escort_description,
                    'status' => Journey::STATUS_NOT_STARTED,
                    'created_by' => $user->id,
                ]);

            }
        });

        if ($isApproved) {
            $this->tripRequestNotifications->notifyScdApproved($trip->fresh(['creator']), $user);
        }

        $trip->refresh();

        return response()->json([
            'success' => true,
            'message' => $isApproved ? 'Trip request approved' : 'Trip request rejected',
            'data' => [
                'trip_id' => $trip->id,
                'trip_code' => $trip->trip_code,
                'workflow_stage' => $trip->workflow_stage,
                'status' => $trip->approval_status,
                'next_actor' => $isApproved ? 'logistics_manager' : null,
                'next_action' => $isApproved ? 'convert_to_logistics' : null,
            ],
        ]);
    }

    public function generatePo(Request $request, int $id)
    {
        $user = $request->user();
        if (! ProcurementOperationalRoles::allows($user)) {
            return $this->error('Procurement role required', 'FORBIDDEN', 403);
        }

        $trip = Trip::find($id);
        if (! $trip) {
            return $this->error('Trip not found', 'NOT_FOUND', 404);
        }

        $validator = Validator::make($request->all(), [
            'po_number' => 'nullable|string|max:100',
            'unsigned_po_url' => 'required|string|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', 'VALIDATION_ERROR', 422, $validator->errors()->toArray());
        }

        $validated = $validator->validated();

        // Keep an existing number on regeneration; auto-generate in the canonical
        // PO-DDMMYY-SupplierToken-NNNN format when none is supplied.
        $poNumber = trim((string) ($validated['po_number'] ?? '')) !== ''
            ? $validated['po_number']
            : (trim((string) ($trip->po_number ?? '')) !== ''
                ? $trip->po_number
                : app(\App\Services\PoNumberGenerator::class)->generate($this->resolveTripSupplierName($trip)));

        $trip->po_number = $poNumber;
        $trip->unsigned_po_url = $validated['unsigned_po_url'];
        $trip->workflow_stage = Trip::WORKFLOW_PO_PENDING_SIGN;
        $trip->updated_by = $user->id;
        $trip->save();

        $this->workflow->notifyStage(
            $trip,
            'trip_po_generated',
            "PO {$trip->po_number} generated for trip {$trip->trip_code}; awaiting SCD signature",
            ['supply_chain_director', 'supply_chain']
        );

        return $this->success(['trip' => $trip]);
    }

    /**
     * Carrier/vendor name used as the PO supplier token for a trip.
     */
    private function resolveTripSupplierName(Trip $trip): string
    {
        $vendor = $trip->selectedVendor ?? $trip->vendor;
        if ($vendor && trim((string) $vendor->name) !== '') {
            return (string) $vendor->name;
        }

        return 'Vendor';
    }

    public function uploadSignedPo(Request $request, int $id)
    {
        $user = $request->user();
        if (! $user || ! in_array($user->scmRole(), ['supply_chain_director', 'supply_chain', 'admin'], true)) {
            return $this->error('Supply Chain Director role required', 'FORBIDDEN', 403);
        }

        $validator = Validator::make($request->all(), [
            'signed_po_url' => 'required|string|max:500',
        ]);

        if ($validator->fails()) {
            return $this->error('Validation failed', 'VALIDATION_ERROR', 422, $validator->errors()->toArray());
        }

        $trip = Trip::find($id);
        if (! $trip) {
            return $this->error('Trip not found', 'NOT_FOUND', 404);
        }

        $trip->signed_po_url = $request->signed_po_url;
        $trip->workflow_stage = Trip::WORKFLOW_PO_SIGNED;
        $trip->status = Trip::STATUS_CLOSED;
        $trip->updated_by = $user->id;
        $trip->save();

        $this->workflow->notifyStage(
            $trip,
            'trip_po_signed',
            "Signed PO uploaded for trip {$trip->trip_code}",
            ['procurement_manager', 'procurement']
        );

        return $this->success(['trip' => $trip]);
    }

    private function isLogisticsInternal(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return in_array($user->scmRole(), ['logistics_manager', 'logistics_officer', 'admin'], true);
    }

    private function isSupervisingDirector(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return in_array($user->scmRole(), ['supply_chain_director', 'supply_chain', 'director', 'admin'], true);
    }

    /**
     * @return Trip|\Illuminate\Http\JsonResponse
     */
    private function findActionableTripRequest(int $id)
    {
        $trip = Trip::with('creator')->find($id);
        if (! $trip || ! str_starts_with((string) $trip->trip_code, 'TRQ-')) {
            return $this->error('Trip request not found', 'NOT_FOUND', 404);
        }

        if ($trip->status === Trip::STATUS_CANCELLED) {
            return $this->error('Trip request is cancelled', 'INVALID_STATE', 422);
        }

        return $trip;
    }

    private function canAccessTripRequest(?User $user, Trip $trip): bool
    {
        if (! $user) {
            return false;
        }

        if (in_array($user->scmRole(), [
            'logistics_manager', 'logistics_officer', 'procurement_manager', 'procurement',
            'supply_chain_director', 'supply_chain', 'admin',
        ], true)) {
            return true;
        }

        if ((int) $trip->created_by === (int) $user->id) {
            return true;
        }

        $passengers = $trip->passenger_user_ids ?? [];

        return in_array($user->id, $passengers, true);
    }

    /**
     * Whether the viewer is directly involved in the trip (requester, passenger, driver,
     * or a logistics/internal role). Drives whether action controls are surfaced; non-involved
     * staff still have full read-only visibility.
     */
    private function isInvolved(?User $user, Trip $trip): bool
    {
        if (! $user) {
            return false;
        }

        if ($this->isLogisticsInternal($user)) {
            return true;
        }

        if ((int) $trip->created_by === (int) $user->id) {
            return true;
        }

        if ($trip->driver_user_id && (int) $trip->driver_user_id === (int) $user->id) {
            return true;
        }

        return in_array($user->id, $trip->passenger_user_ids ?? [], true);
    }

    /**
     * @return array<string, mixed>
     */
    private function isDeletableDraft(Trip $trip): bool
    {
        if (! str_starts_with((string) $trip->trip_code, 'TRQ-')) {
            return false;
        }

        return strtolower((string) $trip->status) === Trip::STATUS_DRAFT
            && $trip->workflow_stage === Trip::WORKFLOW_TRIP_REQUEST;
    }

    private function presentTripRequest(
        Trip $trip,
        bool $includeProgressSummary = false,
        ?User $viewer = null,
        ?\Illuminate\Support\Collection $linkedTrips = null,
        ?\Illuminate\Support\Collection $passengersById = null,
    ): array {
        $scope = $trip->booking_scope;
        $canDelete = $viewer && $this->isDeletableDraft($trip) && (int) $trip->created_by === (int) $viewer->id;
        $logisticsTripId = $trip->logisticsTripIdFromMetadata();

        $linkedTrip = $logisticsTripId
            ? ($linkedTrips?->get((int) $logisticsTripId) ?? Trip::with(['vehicle', 'driver'])->find($logisticsTripId))
            : null;

        $requester = $trip->relationLoaded('creator') ? $trip->creator : null;
        $canManage = $this->isLogisticsInternal($viewer);
        $isInvolved = $this->isInvolved($viewer, $trip);

        $displayStatus = $this->resolveDisplayStatus($trip, $linkedTrip);

        // Merge controller + model action matrices so reject/forward/convert stay aligned
        // across availableActions / available_actions (frontend reads either key).
        $availableActions = array_values(array_unique(array_merge(
            $this->availableActionsForTrip($trip, $viewer),
            $trip->availableActions($viewer?->scmRole() ?? 'admin'),
        )));

        $payload = array_merge(
            $this->requesterEditService->metaForTrip($viewer, $trip),
            [
            'isConverted' => strtolower((string) $trip->status) === Trip::STATUS_CONVERTED
                || in_array(strtolower((string) $trip->workflow_stage), [Trip::WORKFLOW_CONVERTED_TO_LOGISTICS_REQUEST, Trip::WORKFLOW_CONVERTED], true),
            'is_converted' => strtolower((string) $trip->status) === Trip::STATUS_CONVERTED
                || in_array(strtolower((string) $trip->workflow_stage), [Trip::WORKFLOW_CONVERTED_TO_LOGISTICS_REQUEST, Trip::WORKFLOW_CONVERTED], true),
            'id' => $trip->id,
            'tripId' => $logisticsTripId,
            'trip_id' => $logisticsTripId,
            'logisticsTripId' => $logisticsTripId,
            'logistics_trip_id' => $logisticsTripId,
            'tripCode' => $trip->trip_code,
            'trip_code' => $trip->trip_code,
            'title' => $trip->title,
            'purpose' => $trip->purpose,
            'origin' => $trip->origin,
            'destination' => $trip->destination,
            'requesterName' => $requester?->name,
            'requester_name' => $requester?->name,
            'requesterDepartment' => $requester?->department,
            'requester_department' => $requester?->department,
            'requesterEmail' => $requester?->email,
            'requester_email' => $requester?->email,
            'viewer' => [
                'isInvolved' => $isInvolved,
                'canManage' => $canManage,
                'readOnly' => ! $canManage,
            ],
            'canManage' => $canManage,
            'readOnly' => ! $canManage,
            'availableActions' => $availableActions,
            'bookingScope' => $scope,
            'booking_scope' => $scope,
            'bookingScopeLabel' => $scope ? TripBookingRules::label($scope) : null,
            'internationalTransportMode' => $trip->international_transport_mode,
            'international_transport_mode' => $trip->international_transport_mode,
            'tripType' => $scope,
            'trip_type' => $scope,
            'tripTypeLabel' => $scope ? TripBookingRules::label($scope) : null,
            'scheduledDepartureAt' => $trip->scheduled_departure_at?->toIso8601String(),
            'scheduled_departure_at' => $trip->scheduled_departure_at?->toIso8601String(),
            'scheduledArrivalAt' => $trip->scheduled_arrival_at?->toIso8601String(),
            'scheduled_arrival_at' => $trip->scheduled_arrival_at?->toIso8601String(),
            'passengerUserIds' => $trip->passenger_user_ids ?? [],
            'passenger_user_ids' => $trip->passenger_user_ids ?? [],
            'passengers' => $this->internalPassengersPayload($trip, $passengersById),
            'externalPassengers' => $trip->external_passengers ?? [],
            'external_passengers' => $trip->external_passengers ?? [],
            'workflowStage' => $trip->workflow_stage,
            'workflow_stage' => $trip->workflow_stage,
            'status' => $trip->status,
            'displayStatus' => $displayStatus,
            'display_status' => $displayStatus,
            'displayStatusLabel' => $this->displayStatusLabel($displayStatus),
            'display_status_label' => $this->displayStatusLabel($displayStatus),
            'available_actions' => $availableActions,
            'accommodationRequired' => (bool) $trip->accommodation_required,
            'accommodation_required' => (bool) $trip->accommodation_required,
            'accommodationName' => $trip->accommodation_hotel_name ?? $trip->accommodation_name,
            'accommodation_name' => $trip->accommodation_hotel_name ?? $trip->accommodation_name,
            'accommodationHotelName' => $trip->accommodation_hotel_name ?? $trip->accommodation_name,
            'accommodation_hotel_name' => $trip->accommodation_hotel_name ?? $trip->accommodation_name,
            'accommodationAddress' => $trip->accommodation_address,
            'accommodation_address' => $trip->accommodation_address,
            'accommodationContact' => $trip->accommodation_contact,
            'accommodation_contact' => $trip->accommodation_contact,
            'accommodationDetails' => $trip->accommodation_details,
            'accommodation_details' => $trip->accommodation_details,
            'accommodationEstimatedCost' => $trip->accommodation_estimated_cost,
            'accommodation_estimated_cost' => $trip->accommodation_estimated_cost,
            'escortRequired' => (bool) $trip->escort_required,
            'escort_required' => (bool) $trip->escort_required,
            'escortDescription' => $trip->escort_description,
            'escort_description' => $trip->escort_description,
            'estimatedCost' => $trip->estimated_cost,
            'estimated_cost' => $trip->estimated_cost,
            'comments' => $trip->comments,
            'approvalStatus' => $trip->approval_status,
            'createdBy' => $trip->created_by,
            'createdAt' => $trip->created_at?->toIso8601String(),
            'created_at' => $trip->created_at?->toIso8601String(),
            'canDelete' => $canDelete,
            'isDraft' => $this->isDeletableDraft($trip),
            'ui' => [
                'viewDetails' => [
                    'showButton' => true,
                    'label' => 'View Details',
                    'method' => 'GET',
                    'path' => '/api/trip-requests/' . $trip->id,
                ],
                'deleteDraft' => $canDelete ? [
                    'showButton' => true,
                    'label' => 'Delete draft',
                    'method' => 'DELETE',
                    'path' => '/api/trip-requests/' . $trip->id,
                    'confirmMessage' => 'Are you sure you want to delete this draft trip request? This cannot be undone.',
                ] : null,
            ],
            ]
        );

        $metadata = is_array($trip->metadata) ? $trip->metadata : [];
        $payload['approvalHistory'] = $metadata['requester_edit_history'] ?? [];
        $payload['approval_history'] = $payload['approvalHistory'];
        $payload['auditTrail'] = $this->tripRequestEditAuditService->getAuditTrail($trip);
        $payload['audit_trail'] = $payload['auditTrail'];

        if ($includeProgressSummary) {
            $progress = $this->progressTracker->build($trip);
            $current = collect($progress['steps'])->firstWhere('status', 'in_progress')
                ?? collect($progress['steps'])->last(fn (array $s) => $s['status'] === 'completed');
            $payload['progress'] = $progress;
            $payload['progressSummary'] = [
                'currentStepKey' => $progress['currentStepKey'],
                'currentStepLabel' => $current['label'] ?? null,
                'progressPercent' => $progress['progressPercent'],
            ];
        }

        if ($linkedTrip) {
            $payload['vehicle'] = $linkedTrip->vehicle;
            $payload['driver'] = $linkedTrip->driver;
            $payload['linkedTripStatus'] = $linkedTrip->status;
            $payload['linked_trip_status'] = $linkedTrip->status;
            $payload = array_merge($payload, $linkedTrip->driverApiFields());
        }

        return $payload;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Trip>  $trips
     * @return list<array<string, mixed>>
     */
    private function presentTripRequestPage(\Illuminate\Support\Collection $trips, ?User $viewer, bool $includeProgressSummary = false): array
    {
        $linkedTripIds = $trips
            ->map(fn (Trip $trip) => $trip->logisticsTripIdFromMetadata())
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $linkedTrips = $linkedTripIds === []
            ? collect()
            : Trip::with(['vehicle', 'driver'])->whereIn('id', $linkedTripIds)->get()->keyBy('id');

        $passengerIds = $trips
            ->flatMap(fn (Trip $trip) => $trip->passenger_user_ids ?? [])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $passengersById = $passengerIds === []
            ? collect()
            : User::query()
                ->whereIn('id', $passengerIds)
                ->get(['id', 'name', 'email', 'phone', 'department', 'role'])
                ->keyBy('id');

        return $trips
            ->map(fn (Trip $trip) => $this->presentTripRequest(
                $trip,
                includeProgressSummary: $includeProgressSummary,
                viewer: $viewer,
                linkedTrips: $linkedTrips,
                passengersById: $passengersById,
            ))
            ->values()
            ->all();
    }

    /**
     * Resolve a single user-facing status for the org-wide trips list, combining the request's
     * own state with the linked logistics trip's operational progress once confirmed.
     */
    private function resolveDisplayStatus(Trip $trip, ?Trip $linkedTrip): string
    {
        return TripDisplayStatus::resolve($trip, $linkedTrip);
    }

    private function displayStatusLabel(string $status): string
    {
        return TripDisplayStatus::label($status);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function internalPassengersPayload(Trip $trip, ?\Illuminate\Support\Collection $passengersById = null): array
    {
        $ids = $trip->passenger_user_ids ?? [];
        if ($ids === []) {
            return [];
        }

        if ($passengersById !== null) {
            return collect($ids)
                ->map(fn ($id) => $passengersById->get((int) $id))
                ->filter()
                ->map(fn (User $u) => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'phone' => $u->phone,
                    'department' => $u->department,
                    'role' => $u->scmRole(),
                ])
                ->values()
                ->all();
        }

        return User::query()
            ->whereIn('id', $ids)
            ->get(['id', 'name', 'email', 'phone', 'department', 'role'])
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'phone' => $u->phone,
                'department' => $u->department,
                'role' => $u->scmRole(),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * @return list<string>
     */
    private function availableActionsForTrip(Trip $trip, ?User $viewer): array
    {
        if (! $viewer || $trip->status === Trip::STATUS_CANCELLED) {
            return [];
        }

        $metadata = is_array($trip->metadata) ? $trip->metadata : [];
        if (! empty($metadata['logistics_trip_id'])) {
            return [];
        }

        $stage = (string) $trip->workflow_stage;
        $actions = [];

        if ($this->isLogisticsInternal($viewer) && in_array($stage, [
            Trip::WORKFLOW_TRIP_REQUEST,
            Trip::WORKFLOW_CHANGES_REQUESTED,
            Trip::WORKFLOW_SUBMITTED,
        ], true)) {
            $actions = array_merge($actions, ['forward', 'reject', 'request_changes']);
        }

        if ($this->isLogisticsInternal($viewer) && $stage === Trip::WORKFLOW_DIRECTOR_APPROVED) {
            $actions[] = 'convert';
        }

        if ($this->isLogisticsInternal($viewer) && in_array($stage, [Trip::WORKFLOW_LOGISTICS_PROCESSING, Trip::WORKFLOW_CONVERTED], true)) {
            $actions = array_merge($actions, ['assign_vehicle', 'assign_driver', 'confirm_trip']);
        }

        if ($this->isSupervisingDirector($viewer) && $stage === Trip::WORKFLOW_DIRECTOR_REVIEW) {
            $actions = array_merge($actions, ['director_approve', 'director_reject', 'director_return']);
        }

        return array_values(array_unique($actions));
    }

    private function bookingRulesPayload(): array
    {
        return [
            'scopes' => TripBookingRules::scopesPayload(),
            'referenceDate' => now()->toDateString(),
        ];
    }

    /**
     * Resolve a trip by numeric id or trip_code.
     *
     * trip_code is varchar — always compare it as a string so PostgreSQL does not
     * raise "operator does not exist: character varying = integer".
     */
    private function findTripByIdOrCode(int|string $id): ?Trip
    {
        return Trip::query()
            ->where(function ($q) use ($id): void {
                $q->where('id', (int) $id)
                    ->orWhere('trip_code', (string) $id);
            })
            ->first();
    }
}
