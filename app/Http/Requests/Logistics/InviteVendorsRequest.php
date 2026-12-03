<?php

namespace App\Http\Requests\Logistics;

use Illuminate\Foundation\Http\FormRequest;

class InviteVendorsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return in_array($this->user()?->scmRole(), ['logistics_manager', 'logistics_officer', 'admin'], true);
    }

    protected function failedAuthorization(): void
    {
        throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
            'success' => false,
            'error' => 'Only Logistics staff can invite vendors to a trip',
            'code' => 'FORBIDDEN',
        ], 403));
    }

    public function rules(): array
    {
        return [
            'vendor_ids' => 'required|array|min:1',
            'vendor_ids.*' => 'required|integer|exists:vendors,id',
        ];
    }

    public function messages(): array
    {
        return [
            'vendor_ids.required' => 'At least one vendor must be invited',
            'vendor_ids.array' => 'Vendor IDs must be an array',
            'vendor_ids.min' => 'At least one vendor must be invited',
            'vendor_ids.*.exists' => 'One or more vendor IDs are invalid',
        ];
    }
}
