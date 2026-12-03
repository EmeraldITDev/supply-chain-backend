<?php

namespace App\Http\Requests\Logistics\Concerns;

use Carbon\Carbon;

/**
 * Accepts the portal's field names (vehicle_plate, expected_pickup_at, …),
 * ISO / datetime-local values and upper-case enum values, and maps them onto
 * the canonical movement columns before validation.
 */
trait NormalizesMaterialMovementInput
{
    /** @var array<string, string> alias => canonical */
    private array $movementAliases = [
        'vehicle_plate' => 'vehicle_plate_number',
        'vehiclePlate' => 'vehicle_plate_number',
        'expected_pickup_at' => 'expected_pickup_datetime',
        'expectedPickupAt' => 'expected_pickup_datetime',
        'expected_delivery_at' => 'expected_delivery_datetime',
        'expectedDeliveryAt' => 'expected_delivery_datetime',
        'actual_pickup_at' => 'actual_pickup_datetime',
        'actual_delivery_at' => 'actual_delivery_datetime',
        'conditionOfGoods' => 'condition_of_goods',
        'materialName' => 'material_name',
        'pickupLocation' => 'pickup_location',
        'vendorId' => 'vendor_id',
        'vendorName' => 'vendor_name',
        'vendorPhone' => 'vendor_phone',
        'driverName' => 'driver_name',
        'driverPhone' => 'driver_phone',
    ];

    /** @var list<string> */
    private array $movementDateFields = [
        'expected_pickup_datetime',
        'expected_delivery_datetime',
        'actual_pickup_datetime',
        'actual_delivery_datetime',
    ];

    protected function prepareForValidation(): void
    {
        $merge = [];

        foreach ($this->movementAliases as $alias => $canonical) {
            if (! $this->has($canonical) && $this->has($alias)) {
                $merge[$canonical] = $this->input($alias);
            }
        }

        foreach ($this->movementDateFields as $field) {
            $value = $merge[$field] ?? $this->input($field);
            $normalized = $this->normalizeMovementDate($value);
            if ($normalized !== null) {
                $merge[$field] = $normalized;
            }
        }

        $condition = $merge['condition_of_goods'] ?? $this->input('condition_of_goods');
        if (is_string($condition) && $condition !== '') {
            $merge['condition_of_goods'] = strtolower(trim($condition));
        }

        foreach (['vendor_id', 'vendor_name', 'vendor_phone'] as $nullable) {
            $value = $merge[$nullable] ?? $this->input($nullable);
            if ($value === '') {
                $merge[$nullable] = null;
            }
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * Converts any parseable date string to the canonical `Y-m-d H:i:s` in the
     * application timezone. Unparseable values are left untouched so the
     * validator reports them.
     */
    private function normalizeMovementDate(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }
}
