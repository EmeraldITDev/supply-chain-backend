<?php

namespace App\Http\Requests\Logistics;

use Illuminate\Foundation\Http\FormRequest;

class SelectVendorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return in_array($this->user()?->scmRole(), ['logistics_manager', 'logistics_officer', 'admin'], true);
    }

    protected function failedAuthorization(): void
    {
        throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
            'success' => false,
            'error' => 'Only Logistics staff can select a vendor for a trip',
            'code' => 'FORBIDDEN',
        ], 403));
    }

    public function rules(): array
    {
        return [
            'vendor_id' => 'required|integer|exists:vendors,id',
        ];
    }

    public function messages(): array
    {
        return [
            'vendor_id.required' => 'Vendor selection is required',
            'vendor_id.exists' => 'The selected vendor is invalid',
        ];
    }
}
