<?php

namespace Tests\Feature\Logistics;

use App\Models\Logistics\Journey;
use App\Models\Logistics\Trip;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * End-to-end API checks for the logistics fixes made before go-live:
 * material movements + JCC, trip JCC guards, journeys/feedback/incidents,
 * reports, quotations / trip PO payload and vendor submissions.
 */
class LogisticsGoLiveTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;
    private User $otherEmployee;
    private User $lm;
    private User $scd;
    private User $pm;
    private User $finance;
    private User $vendorUser;
    private Vendor $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->employee = $this->user('employee', 'Operations');
        $this->otherEmployee = $this->user('employee', 'Operations');
        $this->lm = $this->user('logistics_manager', 'Logistics');
        $this->scd = $this->user('supply_chain_director', 'Supply Chain');
        $this->pm = $this->user('procurement_manager', 'Procurement');
        $this->finance = $this->user('finance', 'Finance');

        $this->vendor = Vendor::create([
            'vendor_id' => 'V-TEST-001',
            'name' => 'Test Transport Ltd',
            'category' => 'logistics',
            'status' => 'Active',
            'email' => 'vendor@scm-test.invalid',
            'phone' => '08000000000',
        ]);
        $this->vendorUser = $this->user('vendor', null, ['vendor_id' => $this->vendor->id]);
    }

    // ------------------------------------------------------------------
    // Material movements + materials JCC
    // ------------------------------------------------------------------

    public function test_material_movement_lifecycle_with_portal_payloads(): void
    {
        $pickup = now()->addDays(2)->setTime(9, 0);

        // Exactly what MaterialMovementForm sends.
        $create = $this->actingAs($this->lm, 'sanctum')->postJson('/api/material-movements', [
            'material_name' => 'HP Laptops',
            'category' => 'Electronics',
            'quantity' => 10,
            'pickup_location' => 'Lagos HQ',
            'destination' => 'Abuja',
            'vendor_id' => null,
            'vendor_name' => 'Emerald Fleet',
            'vendor_address' => '1 Emerald Way, Lagos',
            'vendor_phone' => '08012345678',
            'vehicle_plate_number' => 'LAG-123-AA',
            'driver_name' => 'Test Driver',
            'driver_phone' => '08011111111',
            'expected_pickup_datetime' => $pickup->copy()->utc()->toIso8601ZuluString(),
            'expected_delivery_datetime' => $pickup->copy()->addHours(8)->utc()->toIso8601ZuluString(),
            'condition_of_goods' => 'new',
        ]);
        $create->assertCreated();
        $movement = $create->json('data.material');
        $this->assertSame('LAG-123-AA', $movement['vehicle_plate']);
        $this->assertSame('new', $movement['condition_of_goods']);
        $this->assertSame('1 Emerald Way, Lagos', $movement['vendor_address']);
        $this->assertNotEmpty($movement['expected_pickup_at']);
        $id = $movement['id'];

        // Only logistics staff manage movements.
        $this->actingAs($this->finance, 'sanctum')->postJson("/api/material-movements/{$id}/mark-in-transit")->assertForbidden();

        // A JCC cannot be issued before the goods move.
        $this->actingAs($this->lm, 'sanctum')->postJson("/api/material-movements/{$id}/jcc", [])->assertStatus(422);

        // Same ISO timestamp payload the portal's one-click action sends.
        $this->actingAs($this->lm, 'sanctum')->postJson("/api/material-movements/{$id}/mark-in-transit", [
            'actual_pickup_datetime' => now()->toIso8601String(),
        ])
            ->assertOk()->assertJsonPath('data.material.status', 'in_transit');

        // Delivered requires an approved JCC.
        $this->actingAs($this->lm, 'sanctum')->postJson("/api/material-movements/{$id}/mark-delivered")
            ->assertStatus(422)->assertJsonPath('code', 'JCC_NOT_APPROVED');

        $this->actingAs($this->lm, 'sanctum')->getJson("/api/material-movements/{$id}/jcc/prefill")
            ->assertOk()->assertJsonPath('data.line_items.0.material_name', 'HP Laptops');

        // Exactly what MaterialJCCDialog sends.
        $this->actingAs($this->lm, 'sanctum')->postJson("/api/material-movements/{$id}/jcc", [
            'date_issued' => now()->toDateString(),
            'certification_statement' => 'Received in good condition.',
            'condition_on_arrival' => 'GOOD',
            'line_items' => [
                ['sn' => 1, 'material_name' => 'HP Laptops', 'quantity' => '10', 'condition' => 'NEW', 'remarks' => ''],
                ['sn' => 2, 'material_name' => '', 'quantity' => '', 'condition' => '', 'remarks' => ''],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.jcc.certification_statement', 'Received in good condition.')
            ->assertJsonPath('data.jcc.condition_on_arrival', 'good')
            ->assertJsonCount(1, 'data.jcc.line_items');

        $this->actingAs($this->lm, 'sanctum')->postJson("/api/material-movements/{$id}/jcc/submit")->assertOk();

        // Only the SCD approves.
        $this->actingAs($this->finance, 'sanctum')->postJson("/api/material-movements/{$id}/jcc/approve")->assertForbidden();
        $this->actingAs($this->lm, 'sanctum')->postJson("/api/material-movements/{$id}/jcc/approve")->assertForbidden();
        $this->actingAs($this->scd, 'sanctum')->postJson("/api/material-movements/{$id}/jcc/approve")
            ->assertOk()->assertJsonPath('data.jcc.status', 'approved');

        // JCC approval and physical delivery are separate actions in the portal.
        $this->actingAs($this->lm, 'sanctum')->postJson("/api/material-movements/{$id}/mark-delivered", [
            'actual_delivery_datetime' => now()->toIso8601String(),
        ])->assertOk()->assertJsonPath('data.material.status', 'delivered');

        $this->actingAs($this->lm, 'sanctum')->getJson("/api/material-movements/{$id}")
            ->assertOk()
            ->assertJsonPath('data.material.status', 'delivered')
            ->assertJsonPath('data.material.jcc_status', 'approved');

        $pdf = $this->actingAs($this->lm, 'sanctum')->get("/api/material-movements/{$id}/jcc/pdf");
        $pdf->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->actingAs($this->lm, 'sanctum')->getJson('/api/material-movements/summary')
            ->assertOk()
            ->assertJsonPath('data.summary.total', 1)
            ->assertJsonPath('data.summary.delivered', 1);

        $this->actingAs($this->lm, 'sanctum')->getJson('/api/material-movements?search=Laptops')
            ->assertOk()->assertJsonCount(1, 'data.materials.data');
    }

    // ------------------------------------------------------------------
    // Trip request → logistics trip → journey → feedback / JCC
    // ------------------------------------------------------------------

    public function test_trip_flow_creates_one_journey_and_guards_the_jcc(): void
    {
        [$tripRequestId, $logisticsTripId] = $this->approvedAndConvertedTrip();

        $this->assertSame(1, Journey::query()->where('trip_id', $logisticsTripId)->count());
        $this->assertSame(0, Journey::query()->where('trip_id', $tripRequestId)->count());

        // SCD approval on the logistics trip must not add a second journey.
        Trip::whereKey($logisticsTripId)->update(['workflow_stage' => Trip::WORKFLOW_SCD_APPROVAL]);
        $this->actingAs($this->scd, 'sanctum')->postJson("/api/trips/{$logisticsTripId}/scd-approve", ['action' => 'approve'])->assertOk();
        $this->assertSame(1, Journey::query()->where('trip_id', $logisticsTripId)->count());

        // JCC is blocked until the journey has arrived.
        $this->actingAs($this->lm, 'sanctum')->postJson("/api/trips/{$logisticsTripId}/jcc", [])
            ->assertStatus(422)->assertJsonPath('code', 'TRIP_NOT_COMPLETED');

        $journeyId = Journey::query()->where('trip_id', $logisticsTripId)->value('id');
        foreach (['departed', 'en_route', 'arrived'] as $status) {
            $this->actingAs($this->lm, 'sanctum')->postJson("/api/journeys/{$journeyId}/update-status", ['status' => $status])->assertOk();
        }

        $this->actingAs($this->lm, 'sanctum')->postJson("/api/trips/{$logisticsTripId}/jcc", [])->assertCreated();
        $this->actingAs($this->lm, 'sanctum')->postJson("/api/trips/{$logisticsTripId}/jcc/line-items", [
            'description' => 'Lagos → Abuja transport', 'item_type' => 'service', 'condition' => 'good',
        ])->assertCreated();
        $this->actingAs($this->lm, 'sanctum')->postJson("/api/trips/{$logisticsTripId}/jcc/submit")->assertOk();

        $this->actingAs($this->finance, 'sanctum')->postJson("/api/trips/{$logisticsTripId}/jcc/approve")->assertForbidden();
        $this->actingAs($this->scd, 'sanctum')->postJson("/api/trips/{$logisticsTripId}/jcc/approve")->assertOk();

        $pdf = $this->actingAs($this->lm, 'sanctum')->get("/api/trips/{$logisticsTripId}/jcc/pdf");
        $pdf->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_passenger_feedback_detail_and_incidents(): void
    {
        [, $logisticsTripId] = $this->approvedAndConvertedTrip();
        $journeyId = Journey::query()->where('trip_id', $logisticsTripId)->value('id');
        $feedback = ['rating' => 5, 'status' => 'excellent', 'comments' => 'Smooth trip'];
        Mail::fake(); // Only the journey / incident / feedback steps below are checked for email.

        // Detail is by journey id and open to the passenger, not to other staff.
        $this->actingAs($this->employee, 'sanctum')->getJson("/api/journeys/{$journeyId}/detail")
            ->assertOk()->assertJsonPath('data.journey.id', $journeyId);
        $this->actingAs($this->otherEmployee, 'sanctum')->getJson("/api/journeys/{$journeyId}/detail")->assertForbidden();

        // Feedback opens on arrival.
        $this->actingAs($this->employee, 'sanctum')->postJson("/api/journeys/{$journeyId}/feedback", $feedback)
            ->assertStatus(422)->assertJsonPath('code', 'JOURNEY_NOT_FINISHED');

        $this->actingAs($this->lm, 'sanctum')->postJson("/api/journeys/{$journeyId}/incidents", [
            'type' => 'delay', 'severity' => 'high', 'description' => 'Traffic at Lokoja', 'location' => 'Lokoja',
        ])->assertCreated();
        $this->assertSame(1, count(Journey::find($journeyId)->metadata['incidents'] ?? []));

        foreach (['departed', 'en_route', 'arrived'] as $status) {
            $this->actingAs($this->lm, 'sanctum')->postJson("/api/journeys/{$journeyId}/update-status", ['status' => $status])->assertOk();
        }

        // The passenger gets one in-app request with the deep link; no email.
        $requests = DB::table('notifications')
            ->where('notifiable_id', $this->employee->id)
            ->where('data', 'like', '%journey_feedback_requested%')
            ->get();
        $this->assertCount(1, $requests);
        $this->assertSame("/journeys/{$journeyId}/feedback", json_decode($requests->first()->data, true)['action_url']);
        $this->assertTrue((bool) Journey::find($journeyId)->feedback_triggered);

        $this->actingAs($this->otherEmployee, 'sanctum')->postJson("/api/journeys/{$journeyId}/feedback", $feedback)->assertForbidden();
        $this->actingAs($this->employee, 'sanctum')->postJson("/api/journeys/{$journeyId}/feedback", $feedback)
            ->assertCreated()->assertJsonPath('data.feedback.rating', 5);
        // Re-submitting replaces rather than duplicates.
        $this->actingAs($this->employee, 'sanctum')->postJson("/api/journeys/{$journeyId}/feedback", ['rating' => 4, 'status' => 'satisfactory'])->assertCreated();

        $this->actingAs($this->lm, 'sanctum')->getJson("/api/journeys/{$journeyId}/feedback")
            ->assertOk()
            ->assertJsonCount(1, 'data.feedback')
            ->assertJsonPath('data.feedback.0.rating', 4)
            ->assertJsonPath('data.feedback.0.passenger_name', $this->employee->name);

        Mail::assertNothingSent();
    }

    public function test_quotations_vendor_resubmission_and_trip_po_payload(): void
    {
        [$tripRequestId, $logisticsTripId] = $this->approvedAndConvertedTrip();

        $this->actingAs($this->finance, 'sanctum')->postJson("/api/trips/{$logisticsTripId}/invite-vendors", ['vendor_ids' => [$this->vendor->id]])->assertForbidden();
        $this->actingAs($this->lm, 'sanctum')->postJson("/api/trips/{$logisticsTripId}/invite-vendors", ['vendor_ids' => [$this->vendor->id]])->assertSuccessful();

        $submission = [
            'vehicle_make' => 'Toyota', 'vehicle_model' => 'Hilux', 'plate_number' => 'TST-001-AA',
            'driver_name' => 'Test Driver', 'driver_phone' => '08011111111', 'driver_license_no' => 'LIC1',
            'quoted_price' => 200000, 'currency' => 'NGN',
        ];
        $this->actingAs($this->vendorUser, 'sanctum')->postJson("/api/vendor-portal/trips/{$logisticsTripId}/submission", $submission)->assertCreated();
        // Editing your own submission keeps the same plate.
        $this->actingAs($this->vendorUser, 'sanctum')->postJson("/api/vendor-portal/trips/{$logisticsTripId}/submission", ['quoted_price' => 190000] + $submission)->assertSuccessful();

        $this->actingAs($this->lm, 'sanctum')->getJson("/api/trip-requests/{$tripRequestId}/rfqs")
            ->assertOk()
            ->assertJsonCount(1, 'data.rfqs')
            ->assertJsonPath('data.rfqs.0.vendor_id', $this->vendor->id)
            ->assertJsonPath('data.rfqs.0.quoted_price', 190000);

        $this->actingAs($this->lm, 'sanctum')->postJson("/api/trips/{$logisticsTripId}/select-vendor", ['vendor_id' => $this->vendor->id])->assertOk();

        $this->actingAs($this->employee, 'sanctum')->getJson("/api/logistics-trips/{$logisticsTripId}/po-payload")->assertForbidden();
        $this->actingAs($this->pm, 'sanctum')->getJson("/api/logistics-trips/{$logisticsTripId}/po-payload")
            ->assertOk()
            ->assertJsonPath('data.payload.trip_id', $logisticsTripId)
            ->assertJsonPath('data.payload.total_amount', 190000)
            ->assertJsonPath('data.payload.line_items.0.vendor_name', 'Test Transport Ltd');

        // The same vehicle can serve the vendor's next trip.
        [, $secondTripId] = $this->approvedAndConvertedTrip('Ibadan');
        $this->actingAs($this->lm, 'sanctum')->postJson("/api/trips/{$secondTripId}/invite-vendors", ['vendor_ids' => [$this->vendor->id]])->assertSuccessful();
        $this->actingAs($this->vendorUser, 'sanctum')->postJson("/api/vendor-portal/trips/{$secondTripId}/submission", $submission)->assertCreated();
    }

    public function test_reports_are_drafted_then_submitted_from_the_portal(): void
    {
        $create = $this->actingAs($this->lm, 'sanctum')->postJson('/api/reports', [
            'type' => 'weekly', 'title' => 'Week 48 fleet report', 'description' => 'Summary', 'content' => 'All good',
        ]);
        $create->assertCreated()
            ->assertJsonPath('data.report.status', 'draft')
            ->assertJsonPath('data.report.title', 'Week 48 fleet report')
            ->assertJsonPath('data.report.type', 'weekly');
        $id = $create->json('data.report.id');

        $this->actingAs($this->otherEmployee, 'sanctum')->postJson("/api/reports/{$id}/submit")->assertForbidden();
        $this->actingAs($this->lm, 'sanctum')->postJson("/api/reports/{$id}/submit")->assertOk()->assertJsonPath('data.report.status', 'submitted');
        $this->actingAs($this->lm, 'sanctum')->postJson("/api/reports/{$id}/submit")->assertStatus(422);

        $this->actingAs($this->lm, 'sanctum')->getJson('/api/reports')
            ->assertOk()->assertJsonPath('data.reports.data.0.reportNumber', sprintf('RPT-%s-%03d', now()->format('Y'), $id));
    }

    public function test_non_numeric_ids_are_not_found_rather_than_server_errors(): void
    {
        $this->actingAs($this->lm, 'sanctum')->getJson('/api/trips/not-a-number')->assertNotFound();
        $this->actingAs($this->lm, 'sanctum')->postJson('/api/trip-requests/abc/logistics-review', ['action' => 'forward'])->assertNotFound();
    }

    // ------------------------------------------------------------------

    /**
     * Employee raises a request → LM forwards → SCD approves → LM converts to an external-vendor trip.
     *
     * @return array{0:int,1:int} [trip request id, logistics trip id]
     */
    private function approvedAndConvertedTrip(string $destination = 'Abuja'): array
    {
        $departure = now()->addDays(10)->setTime(9, 0)->format('Y-m-d\TH:i:s');

        $tripRequestId = $this->actingAs($this->employee, 'sanctum')->postJson('/api/trip-requests', [
            'destination' => $destination,
            'origin' => 'Lagos',
            'purpose' => 'Site visit',
            'scheduled_departure_at' => $departure,
            'booking_scope' => 'out_of_state_local',
            'passenger_user_ids' => [$this->employee->id],
            'accommodation_required' => false,
            'escort_required' => false,
        ])->assertCreated()->json('data.trip.id');

        $this->actingAs($this->lm, 'sanctum')->postJson("/api/trip-requests/{$tripRequestId}/logistics-review", ['action' => 'forward'])->assertOk();
        $this->actingAs($this->scd, 'sanctum')->postJson("/api/trip-requests/{$tripRequestId}/scd-approve", ['action' => 'approve'])->assertOk();

        $logisticsTripId = $this->actingAs($this->lm, 'sanctum')->postJson("/api/trip-requests/{$tripRequestId}/convert", [
            'fulfillment_type' => 'external_vendor',
            'vendor_id' => $this->vendor->id,
            'vehicle_type' => 'SUV',
            'driver_type' => 'external',
            'external_driver' => ['name' => 'Test Driver'],
            'estimated_vendor_cost' => 150000,
        ])->assertOk()->json('data.logistics_trip_id');

        return [(int) $tripRequestId, (int) $logisticsTripId];
    }

    private function user(string $role, ?string $department, array $extra = []): User
    {
        return User::factory()->create(array_merge([
            'supply_chain_role' => $role,
            'department' => $department,
            'must_change_password' => false,
        ], $extra));
    }
}
