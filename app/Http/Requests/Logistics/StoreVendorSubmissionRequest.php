<?php

namespace App\Http\Requests\Logistics;

use Illuminate\Foundation\Http\FormRequest;

class StoreVendorSubmissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Vendor ownership of the trip is enforced in VendorPortalTripController
        // (Vendor::forPortalUser + invitation check), which returns a 403.
        return true;
    }

    public function rules(): array
    {
        return [
            'vehicle_make' => 'required|string|max:100',
            'vehicle_model' => 'required|string|max:100',
            // A vehicle can serve many trips; it just can't be submitted twice for the same trip.
            'plate_number' => [
                'required', 'string', 'max:50',
                \Illuminate\Validation\Rule::unique('trip_vendor_submissions', 'plate_number')
                    ->where('trip_id', (int) $this->route('tripId'))
                    // Re-submitting (editing) your own submission keeps the same plate.
                    ->where(fn ($q) => $q->where('vendor_id', '!=', \App\Models\Vendor::forPortalUser($this->user())?->id ?? 0)),
            ],
            'driver_name' => 'required|string|max:100',
            'driver_phone' => 'required|string|max:20',
            'driver_license_no' => 'required|string|max:50',
            'security_info' => 'nullable|string',
            'quoted_price' => 'nullable|numeric|min:0',
            'currency' => 'nullable|string|size:3',
        ];
    }

    public function messages(): array
    {
        return [
            'vehicle_make.required' => 'Vehicle make is required',
            'vehicle_model.required' => 'Vehicle model is required',
            'plate_number.required' => 'Plate number is required',
            'plate_number.unique' => 'This vehicle has already been submitted for this trip',
            'driver_name.required' => 'Driver name is required',
            'driver_phone.required' => 'Driver phone is required',
            'driver_license_no.required' => 'Driver license number is required',
        ];
    }
}
