<?php

namespace App\Services\Logistics;

use App\Models\Logistics\Journey;
use App\Models\Logistics\Report;
use App\Models\Logistics\Trip;
use App\Models\User;
use App\Notifications\LogisticsEventNotification;
use App\Support\DatabaseNotifications;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Passenger feedback on a finished journey: who may see/submit it, the
 * in-app request sent to passengers, and how stored feedback is presented.
 */
class JourneyFeedbackService
{
    public const REPORT_TYPE = 'feedback';

    /** Statuses at which the journey is over and passengers are asked for feedback. */
    public const FINISHED_STATUSES = [
        Journey::STATUS_ARRIVED,
        Journey::STATUS_CLOSED,
        Journey::STATUS_COMPLETED,
    ];

    /** Internal roles that can see any journey and all of its feedback. */
    private const STAFF_ROLES = [
        'logistics_manager',
        'logistics_officer',
        'procurement_manager',
        'supply_chain_director',
        'admin',
    ];

    public function isStaff(?User $user): bool
    {
        return $user !== null && in_array($user->scmRole(), self::STAFF_ROLES, true);
    }

    /**
     * Requester and internal passengers of the trip and of the originating trip request.
     *
     * @return list<int>
     */
    public function passengerUserIds(Journey $journey): array
    {
        $journey->loadMissing(['trip', 'tripRequest']);

        return collect([$journey->trip, $journey->tripRequest])
            ->filter(fn ($trip) => $trip instanceof Trip)
            ->flatMap(fn (Trip $trip) => array_merge(
                is_array($trip->passenger_user_ids) ? $trip->passenger_user_ids : [],
                [$trip->created_by]
            ))
            ->filter(fn ($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public function isPassenger(?User $user, Journey $journey): bool
    {
        return $user !== null && in_array((int) $user->id, $this->passengerUserIds($journey), true);
    }

    public function canView(?User $user, Journey $journey): bool
    {
        return $this->isStaff($user) || $this->isPassenger($user, $journey);
    }

    public function isFinished(Journey $journey): bool
    {
        return in_array($journey->status, self::FINISHED_STATUSES, true);
    }

    /**
     * Sends each passenger an in-app link to the feedback page, once per journey.
     * In-app only: no email is sent for feedback requests.
     */
    public function requestFeedback(Journey $journey): void
    {
        if ($journey->feedback_triggered || ! $this->isFinished($journey)) {
            return;
        }

        $tripCode = $journey->trip?->trip_code ?? $journey->tripRequest?->trip_code ?? ('Journey #' . $journey->id);

        User::query()
            ->whereIn('id', $this->passengerUserIds($journey))
            ->get()
            ->each(function (User $passenger) use ($journey, $tripCode) {
                try {
                    DatabaseNotifications::send($passenger, new LogisticsEventNotification('journey_feedback_requested', [
                        'title' => 'How was your trip?',
                        'message' => "Your trip {$tripCode} has ended. Please rate the journey.",
                        'action_url' => '/journeys/' . $journey->id . '/feedback',
                        'journey_id' => $journey->id,
                        'trip_id' => $journey->trip_id,
                        'icon' => 'star',
                        'color' => 'blue',
                        'priority' => 'normal',
                    ]));
                } catch (\Throwable $e) {
                    Log::warning('Journey feedback request notification failed', [
                        'journey_id' => $journey->id,
                        'user_id' => $passenger->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            });

        $journey->forceFill(['feedback_triggered' => true])->save();
    }

    /**
     * Stores (or replaces) the user's feedback for a journey.
     *
     * @param array{rating:int,status:string,comments?:string|null} $data
     */
    public function record(Journey $journey, User $user, array $data): Report
    {
        $payload = [
            'rating' => (int) $data['rating'],
            'status' => $data['status'],
            'comments' => $data['comments'] ?? null,
        ];

        $report = Report::query()
            ->where('journey_id', $journey->id)
            ->where('report_type', self::REPORT_TYPE)
            ->where('created_by', $user->id)
            ->first();

        if ($report) {
            $report->update(['payload' => $payload, 'submitted_at' => now()]);

            return $report->fresh();
        }

        return Report::create([
            'trip_id' => $journey->trip_id,
            'journey_id' => $journey->id,
            'report_type' => self::REPORT_TYPE,
            'status' => 'submitted',
            'submitted_at' => now(),
            'payload' => $payload,
            'created_by' => $user->id,
        ]);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function listFor(Journey $journey, User $viewer): Collection
    {
        $query = Report::query()
            ->where('journey_id', $journey->id)
            ->where('report_type', self::REPORT_TYPE)
            ->latest();

        if (! $this->isStaff($viewer)) {
            $query->where('created_by', $viewer->id);
        }

        $reports = $query->get();
        $authors = User::query()->whereIn('id', $reports->pluck('created_by')->filter())->get()->keyBy('id');

        return $reports->map(fn (Report $report) => $this->present($report, $authors->get($report->created_by)));
    }

    /**
     * @return array<string, mixed>
     */
    public function present(Report $report, ?User $author = null): array
    {
        $payload = is_array($report->payload) ? $report->payload : [];
        $createdAt = $report->created_at?->toIso8601String();

        return [
            'id' => $report->id,
            'journey_id' => $report->journey_id,
            'journeyId' => $report->journey_id,
            'passenger_name' => $author?->name,
            'passengerName' => $author?->name,
            'passenger_email' => $author?->email,
            'passengerEmail' => $author?->email,
            'rating' => isset($payload['rating']) ? (int) $payload['rating'] : null,
            'status' => $payload['status'] ?? null,
            'comments' => $payload['comments'] ?? null,
            'created_at' => $createdAt,
            'createdAt' => $createdAt,
        ];
    }
}
