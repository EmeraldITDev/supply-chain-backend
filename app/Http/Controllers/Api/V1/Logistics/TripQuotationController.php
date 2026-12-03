<?php

namespace App\Http\Controllers\Api\V1\Logistics;

use App\Models\Logistics\Trip;
use App\Models\Logistics\TripRfq;
use App\Models\Logistics\TripVendorSubmission;
use App\Models\User;
use App\Support\ProcurementOperationalRoles;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Vendor quotations for a trip and the pre-filled PO built from them.
 *
 * Quotations come from vendor-portal submissions on the logistics trip
 * (POST /trips/{id}/invite-vendors → vendor submits → select-vendor), plus any
 * TripRfq rows. Both are returned in the portal's TripRfq shape.
 */
class TripQuotationController extends ApiController
{
    private const INTERNAL_ROLES = [
        'logistics_manager', 'logistics_officer', 'procurement_manager', 'procurement',
        'supply_chain_director', 'supply_chain', 'finance', 'admin',
    ];

    /**
     * GET /trip-requests/{id}/rfqs — accepts a trip request or a logistics trip id/code.
     */
    public function quotes(Request $request, string $id)
    {
        $trip = $this->findTrip($id);
        if (! $trip) {
            return $this->error('Trip not found', 'NOT_FOUND', 404);
        }

        if (! $this->canView($request->user(), $trip)) {
            return $this->error('You are not allowed to view this trip', 'FORBIDDEN', 403);
        }

        $logisticsTrip = $this->logisticsTripFor($trip);
        $trips = collect([$trip, $logisticsTrip])->filter()->unique('id');

        return $this->success([
            'rfqs' => $this->quotesFor($trips, $logisticsTrip ?? $trip)->values()->all(),
        ]);
    }

    /**
     * GET /logistics-trips/{id}/po-payload — PO line items from the selected quotation.
     */
    public function poPayload(Request $request, string $id)
    {
        if (! ProcurementOperationalRoles::allows($request->user())) {
            return $this->error('Procurement role required', 'FORBIDDEN', 403);
        }

        $trip = $this->findTrip($id);
        if (! $trip) {
            return $this->error('Trip not found', 'NOT_FOUND', 404);
        }

        $trip = $this->logisticsTripFor($trip) ?? $trip;
        $vendorId = $trip->selected_vendor_id ?: $trip->vendor_id;
        if (! $vendorId) {
            return $this->error('The trip has no selected vendor quotation yet.', 'NO_APPROVED_QUOTATION', 422);
        }

        $quotes = $this->quotesFor(collect([$trip]), $trip)
            ->filter(fn (array $quote) => (int) $quote['vendor_id'] === (int) $vendorId && $quote['quoted_price'] !== null);

        $lineItems = $quotes->map(fn (array $quote) => [
            'description' => sprintf(
                '%s services: %s → %s (%s)',
                ucfirst((string) $quote['service_type']),
                $trip->origin ?? '—',
                $trip->destination ?? '—',
                $trip->trip_code
            ),
            'vendor_id' => (int) $quote['vendor_id'],
            'vendor_name' => $quote['vendor_name'],
            'unit_price' => (float) $quote['quoted_price'],
            'quantity' => 1,
            'total' => (float) $quote['quoted_price'],
            'currency' => $quote['currency'],
            'rfq_id' => $quote['id'],
            'document_url' => $quote['document_url'],
        ])->values();

        // Fall back to the estimate recorded at conversion when the vendor has not quoted.
        if ($lineItems->isEmpty()) {
            $estimate = (float) (($trip->metadata['estimated_vendor_cost'] ?? null) ?? $trip->estimated_cost ?? 0);
            if ($estimate <= 0) {
                return $this->error('The trip has no approved quotations yet.', 'NO_APPROVED_QUOTATION', 422);
            }

            $vendor = $trip->selectedVendor ?? $trip->vendor;
            $lineItems = collect([[
                'description' => sprintf('Transport services: %s → %s (%s)', $trip->origin ?? '—', $trip->destination ?? '—', $trip->trip_code),
                'vendor_id' => (int) $vendorId,
                'vendor_name' => $vendor?->name ?? 'Vendor',
                'unit_price' => $estimate,
                'quantity' => 1,
                'total' => $estimate,
                'currency' => 'NGN',
                'rfq_id' => 0,
                'document_url' => null,
            ]]);
        }

        return $this->success([
            'payload' => [
                'trip_reference' => $trip->trip_code,
                'trip_id' => $trip->id,
                'destination' => $trip->destination,
                'service_period' => [
                    'from' => $trip->scheduled_departure_at?->toDateString(),
                    'to' => ($trip->scheduled_arrival_at ?? $trip->scheduled_departure_at)?->toDateString(),
                ],
                'line_items' => $lineItems->all(),
                'total_amount' => round((float) $lineItems->sum('total'), 2),
                'currency' => $lineItems->first()['currency'] ?? 'NGN',
                'supporting_docs' => $lineItems->pluck('document_url')->filter()->values()->all(),
            ],
        ]);
    }

    /**
     * @param Collection<int, Trip> $trips
     * @return Collection<int, array<string, mixed>>
     */
    private function quotesFor(Collection $trips, Trip $context): Collection
    {
        $tripIds = $trips->pluck('id')->all();
        $selectedVendorId = (int) ($context->selected_vendor_id ?: 0);
        $scdApproved = in_array($context->workflow_stage, [
            Trip::WORKFLOW_SCD_APPROVED,
            Trip::WORKFLOW_PO_PENDING_SIGN,
            Trip::WORKFLOW_PO_SIGNED,
        ], true);

        $submissions = TripVendorSubmission::query()
            ->with('vendor')
            ->whereIn('trip_id', $tripIds)
            ->orderBy('id')
            ->get()
            ->map(fn (TripVendorSubmission $s) => [
                'id' => $s->id,
                'source' => 'vendor_submission',
                'service_type' => 'transport',
                'vendor_id' => (int) $s->vendor_id,
                'vendor_name' => $s->vendor?->name ?? 'Vendor',
                'vendor_phone' => $s->vendor?->phone,
                'status' => $s->status === TripVendorSubmission::STATUS_PENDING ? 'sent' : 'quotation_received',
                'quoted_price' => $s->quoted_price !== null ? (float) $s->quoted_price : null,
                'currency' => $s->currency ?: 'NGN',
                'vendor_notes' => $s->security_info,
                'document_url' => $s->metadata['document_url'] ?? null,
                'valid_until' => null,
                'is_recommended' => $selectedVendorId > 0 && (int) $s->vendor_id === $selectedVendorId,
                'logistics_recommendation_note' => null,
                'scd_approved' => $scdApproved && (int) $s->vendor_id === $selectedVendorId,
                'sent_at' => $s->created_at?->toIso8601String(),
                'responded_at' => $s->submitted_at?->toIso8601String(),
            ]);

        // TripRfq has a model but its table is not created by any migration yet.
        if (! Schema::hasTable((new TripRfq())->getTable())) {
            return $submissions;
        }

        $rfqs = TripRfq::query()
            ->with('vendor')
            ->whereIn('trip_id', $tripIds)
            ->orderBy('id')
            ->get()
            ->map(fn (TripRfq $r) => [
                'id' => $r->id,
                'source' => 'trip_rfq',
                'service_type' => $r->service_type ?: 'transport',
                'vendor_id' => (int) $r->vendor_id,
                'vendor_name' => $r->vendor?->name ?? 'Vendor',
                'vendor_phone' => $r->vendor?->phone,
                'status' => $r->status ?: 'sent',
                'quoted_price' => $r->quoted_price !== null ? (float) $r->quoted_price : null,
                'currency' => $r->currency ?: 'NGN',
                'vendor_notes' => $r->vendor_notes,
                'document_url' => $r->document_url,
                'valid_until' => $r->valid_until?->toDateString(),
                'is_recommended' => (bool) $r->is_recommended,
                'logistics_recommendation_note' => $r->logistics_recommendation_note,
                'scd_approved' => (bool) $r->scd_approved,
                'sent_at' => $r->sent_at?->toIso8601String(),
                'responded_at' => $r->responded_at?->toIso8601String(),
            ]);

        return $submissions->concat($rfqs);
    }

    private function findTrip(string $id): ?Trip
    {
        return Trip::query()
            ->where(function ($q) use ($id) {
                if (ctype_digit($id)) {
                    $q->where('id', (int) $id);
                }
                $q->orWhere('trip_code', $id);
            })
            ->first();
    }

    /**
     * The logistics trip created from a trip request (or the trip itself).
     */
    private function logisticsTripFor(Trip $trip): ?Trip
    {
        if (! str_starts_with((string) $trip->trip_code, 'TRQ-')) {
            return $trip;
        }

        $metadata = is_array($trip->metadata) ? $trip->metadata : [];
        $logisticsTripId = $metadata['logistics_trip_id'] ?? $metadata['logisticsTripId'] ?? null;

        return $logisticsTripId ? Trip::find((int) $logisticsTripId) : null;
    }

    private function canView(?User $user, Trip $trip): bool
    {
        if (! $user) {
            return false;
        }

        if (in_array($user->scmRole(), self::INTERNAL_ROLES, true) || ($user->is_admin ?? false) === true) {
            return true;
        }

        if ((int) $trip->created_by === (int) $user->id) {
            return true;
        }

        return in_array((int) $user->id, array_map('intval', $trip->passenger_user_ids ?? []), true);
    }
}
