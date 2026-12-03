<?php

namespace Tests\Unit;

use App\Models\Logistics\Trip;
use App\Services\Logistics\TripRequestProgressTrackerService;
use Tests\TestCase;

class TripRequestProgressTrackerServiceTest extends TestCase
{
    public function test_new_trip_request_is_at_submitted_step(): void
    {
        $trip = new Trip([
            'trip_code' => 'TRQ-TEST',
            'workflow_stage' => Trip::WORKFLOW_TRIP_REQUEST,
            'status' => Trip::STATUS_DRAFT,
        ]);

        $payload = app(TripRequestProgressTrackerService::class)->build($trip);

        // Submitting is done; the request now waits on the Logistics Manager.
        $this->assertSame('lm_review', $payload['currentStepKey']);
        $this->assertSame('completed', collect($payload['steps'])->firstWhere('key', 'submitted')['status']);
        $this->assertSame('in_progress', collect($payload['steps'])->firstWhere('key', 'lm_review')['status']);
    }

    public function test_forwarded_request_waits_on_director_approval(): void
    {
        $trip = new Trip([
            'trip_code' => 'TRQ-TEST',
            'workflow_stage' => Trip::WORKFLOW_SCD_REVIEW,
            'status' => Trip::STATUS_SUBMITTED,
        ]);

        $payload = app(TripRequestProgressTrackerService::class)->build($trip);

        $this->assertSame('director_approval', $payload['currentStepKey']);
        $this->assertSame('in_progress', collect($payload['steps'])->firstWhere('key', 'director_approval')['status']);
    }

    public function test_converted_request_is_fully_complete(): void
    {
        $trip = new Trip([
            'trip_code' => 'TRQ-TEST',
            'workflow_stage' => Trip::WORKFLOW_SCD_REVIEW,
            'status' => Trip::STATUS_CONVERTED,
            'metadata' => ['logistics_trip_id' => 42],
        ]);

        $payload = app(TripRequestProgressTrackerService::class)->build($trip);

        $this->assertSame('converted', $payload['currentStepKey']);
        $this->assertSame(100, $payload['progressPercent']);
    }

    public function test_po_signed_maps_to_completed(): void
    {
        $trip = new Trip([
            'trip_code' => 'TRQ-TEST',
            'workflow_stage' => Trip::WORKFLOW_PO_SIGNED,
            'status' => Trip::STATUS_CLOSED,
        ]);

        $payload = app(TripRequestProgressTrackerService::class)->build($trip);

        $this->assertSame('converted', $payload['currentStepKey']);
        $this->assertSame('completed', collect($payload['steps'])->last()['status']);
    }
}
