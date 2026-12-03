<?php

namespace App\Http\Requests\Logistics;

use App\Http\Requests\Logistics\Concerns\NormalizesMaterialMovementInput;
use Illuminate\Foundation\Http\FormRequest;

class MarkMaterialDeliveredRequest extends FormRequest
{
    use NormalizesMaterialMovementInput;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * The delivery time is optional: the portal's one-click action records "now".
     */
    public function rules(): array
    {
        return [
            'actual_delivery_datetime' => 'nullable|date_format:Y-m-d H:i:s',
        ];
    }

    public function messages(): array
    {
        return [
            'actual_delivery_datetime.date_format' => 'Actual delivery datetime must be a valid date and time.',
        ];
    }
}
