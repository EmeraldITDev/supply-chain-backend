<?php

namespace App\Http\Controllers\Api\V1\Logistics;

use App\Enums\MaterialStatus;
use App\Http\Requests\Logistics\StoreMaterialMovementRequest;
use App\Http\Requests\Logistics\UpdateMaterialMovementRequest;
use App\Http\Requests\Logistics\MarkMaterialInTransitRequest;
use App\Http\Requests\Logistics\MarkMaterialDeliveredRequest;
use App\Models\Logistics\MaterialMovement;
use App\Services\Logistics\AuditLogger;
use Carbon\Carbon;
use Illuminate\Http\Request;

class MaterialMovementController extends ApiController
{
    /** Roles that may create, edit, advance or cancel movements (mirrors the portal). */
    private const MANAGE_ROLES = ['logistics_manager', 'logistics_officer', 'admin'];

    public function __construct(private AuditLogger $auditLogger)
    {
    }

    private function forbidUnlessManager(Request $request)
    {
        if (! in_array($request->user()?->scmRole(), self::MANAGE_ROLES, true)) {
            return $this->error('Only Logistics staff can manage material movements', 'FORBIDDEN', 403);
        }

        return null;
    }

    private function loadForResponse(MaterialMovement $material): MaterialMovement
    {
        return $material->fresh(['vendor', 'jcc']) ?? $material;
    }

    /**
     * Create a new material movement record.
     */
    public function store(StoreMaterialMovementRequest $request)
    {
        if ($denied = $this->forbidUnlessManager($request)) {
            return $denied;
        }

        try {
            $data = $request->validated();
            $data['created_by'] = $request->user()->id;

            $material = MaterialMovement::create($data);

            $this->auditLogger->log(
                'material_movement_created',
                $request->user(),
                'material_movement',
                $material->id,
                $material->toArray(),
                $request
            );

            return $this->success([
                'message' => 'Material movement created successfully',
                'material' => $this->loadForResponse($material),
            ], 201);
        } catch (\Exception $e) {
            return $this->error('Failed to create material movement: ' . $e->getMessage(), 'CREATION_FAILED', 400);
        }
    }

    /**
     * List all material movements (filterable by status, category, date range, destination).
     */
    public function index(Request $request)
    {
        $query = MaterialMovement::query();

        // Filter by status
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // Filter by category
        if ($request->filled('category')) {
            $query->where('category', $request->category);
        }

        // Filter by destination
        if ($request->filled('destination')) {
            $query->where('destination', 'like', '%' . $request->destination . '%');
        }

        if ($request->filled('search')) {
            $term = '%' . trim((string) $request->input('search')) . '%';
            $query->where(function ($q) use ($term) {
                $q->where('material_name', 'like', $term)
                    ->orWhere('category', 'like', $term)
                    ->orWhere('destination', 'like', $term)
                    ->orWhere('vehicle_plate_number', 'like', $term)
                    ->orWhere('vendor_name', 'like', $term);
            });
        }

        // Filter by date range (portal sends dateFrom / dateTo)
        $startDate = $request->input('start_date', $request->input('dateFrom'));
        $endDate = $request->input('end_date', $request->input('dateTo'));

        if (filled($startDate)) {
            $query->whereDate('expected_pickup_datetime', '>=', $startDate);
        }

        if (filled($endDate)) {
            $query->whereDate('expected_delivery_datetime', '<=', $endDate);
        }

        // Filter by vendor
        if ($request->filled('vendor_id')) {
            $query->where('vendor_id', $request->vendor_id);
        }

        $materials = $query->with(['vendor', 'createdBy', 'jcc'])
            ->orderBy('created_at', 'desc')
            ->paginate($request->input('per_page', 20));

        return $this->success([
            'materials' => $materials,
        ]);
    }

    /**
     * Status counts for the Movements tab header cards.
     */
    public function summary()
    {
        $counts = MaterialMovement::query()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $count = fn (MaterialStatus $status) => (int) ($counts[$status->value] ?? 0);

        return $this->success([
            'summary' => [
                'total' => (int) $counts->sum(),
                'pending' => $count(MaterialStatus::PENDING),
                'in_transit' => $count(MaterialStatus::IN_TRANSIT),
                'delivered' => $count(MaterialStatus::DELIVERED),
                'cancelled' => $count(MaterialStatus::CANCELLED),
            ],
        ]);
    }

    /**
     * Get a single material movement with full details.
     */
    public function show(string $id)
    {
        $material = MaterialMovement::with(['vendor', 'createdBy', 'updatedByUser', 'jcc', 'jcc.lineItems'])
            ->find($id);

        if (!$material) {
            return $this->error('Material movement not found', 'NOT_FOUND', 404);
        }

        return $this->success([
            'material' => $material,
        ]);
    }

    /**
     * Update a material movement (while status is PENDING or IN_TRANSIT).
     */
    public function update(UpdateMaterialMovementRequest $request, string $id)
    {
        if ($denied = $this->forbidUnlessManager($request)) {
            return $denied;
        }

        $material = MaterialMovement::find($id);

        if (!$material) {
            return $this->error('Material movement not found', 'NOT_FOUND', 404);
        }

        // Check if material can be updated
        if (!$material->isPending() && !$material->isInTransit()) {
            return $this->error(
                'Material movement cannot be updated in its current status',
                'UPDATE_NOT_ALLOWED',
                422
            );
        }

        try {
            $data = $request->validated();
            $data['updated_by'] = $request->user()->id;

            $material->update($data);

            $this->auditLogger->log(
                'material_movement_updated',
                $request->user(),
                'material_movement',
                $material->id,
                $material->toArray(),
                $request
            );

            return $this->success([
                'message' => 'Material movement updated successfully',
                'material' => $this->loadForResponse($material),
            ]);
        } catch (\Exception $e) {
            return $this->error('Failed to update material movement: ' . $e->getMessage(), 'UPDATE_FAILED', 400);
        }
    }

    /**
     * Soft-delete material movement (set status to CANCELLED).
     */
    public function destroy(string $id, Request $request)
    {
        if ($denied = $this->forbidUnlessManager($request)) {
            return $denied;
        }

        $material = MaterialMovement::find($id);

        if (!$material) {
            return $this->error('Material movement not found', 'NOT_FOUND', 404);
        }

        if ($material->isDelivered()) {
            return $this->error('Delivered material movements cannot be cancelled', 'STATUS_INVALID', 422);
        }

        try {
            $material->cancel();

            $this->auditLogger->log(
                'material_movement_cancelled',
                $request->user(),
                'material_movement',
                $material->id,
                $material->toArray(),
                $request
            );

            return $this->success([
                'message' => 'Material movement cancelled successfully',
                'material_id' => $id,
            ]);
        } catch (\Exception $e) {
            return $this->error('Failed to cancel material movement: ' . $e->getMessage(), 'CANCEL_FAILED', 400);
        }
    }

    /**
     * Advance status to IN_TRANSIT and record actual pickup datetime.
     */
    public function markInTransit(MarkMaterialInTransitRequest $request, string $id)
    {
        if ($denied = $this->forbidUnlessManager($request)) {
            return $denied;
        }

        $material = MaterialMovement::find($id);

        if (!$material) {
            return $this->error('Material movement not found', 'NOT_FOUND', 404);
        }

        if (!$material->isPending()) {
            return $this->error(
                'Only pending materials can be marked as in transit',
                'STATUS_INVALID',
                422
            );
        }

        try {
            $pickupAt = $request->validated('actual_pickup_datetime');
            $material->markInTransit($pickupAt ? Carbon::parse($pickupAt) : now());

            $this->auditLogger->log(
                'material_movement_in_transit',
                $request->user(),
                'material_movement',
                $material->id,
                $material->toArray(),
                $request
            );

            return $this->success([
                'message' => 'Material marked as in transit successfully',
                'material' => $this->loadForResponse($material),
            ]);
        } catch (\Exception $e) {
            return $this->error('Failed to mark material as in transit: ' . $e->getMessage(), 'UPDATE_FAILED', 400);
        }
    }

    /**
     * Advance status to DELIVERED and record actual delivery datetime.
     * Requires an approved JCC before physical delivery can be recorded.
     */
    public function markDelivered(MarkMaterialDeliveredRequest $request, string $id)
    {
        if ($denied = $this->forbidUnlessManager($request)) {
            return $denied;
        }

        $material = MaterialMovement::find($id);

        if (!$material) {
            return $this->error('Material movement not found', 'NOT_FOUND', 404);
        }

        if (!$material->isInTransit()) {
            return $this->error(
                'Only materials in transit can be marked as delivered',
                'STATUS_INVALID',
                422
            );
        }

        if ($material->jcc()->first()?->isApproved() !== true) {
            return $this->error(
                'Approve the Job Completion Certificate before marking this movement as delivered',
                'JCC_NOT_APPROVED',
                422
            );
        }

        try {
            $deliveredAt = $request->validated('actual_delivery_datetime');
            $material->markDelivered($deliveredAt ? Carbon::parse($deliveredAt) : now());

            $this->auditLogger->log(
                'material_movement_delivered',
                $request->user(),
                'material_movement',
                $material->id,
                $material->toArray(),
                $request
            );

            return $this->success([
                'message' => 'Material marked as delivered successfully',
                'material' => $this->loadForResponse($material),
            ]);
        } catch (\Exception $e) {
            return $this->error('Failed to mark material as delivered: ' . $e->getMessage(), 'UPDATE_FAILED', 400);
        }
    }
}
