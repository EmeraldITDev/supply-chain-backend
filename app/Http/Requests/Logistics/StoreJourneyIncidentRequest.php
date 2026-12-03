<?php

namespace App\Http\Requests\Logistics;

use Illuminate\Foundation\Http\FormRequest;

class StoreJourneyIncidentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Route middleware restricts this to logistics / SCM staff.
    }

    public function rules(): array
    {
        return [
            'type' => 'required|string|in:delay,breakdown,accident,weather,other',
            'severity' => 'required|string|in:low,medium,high,critical',
            'description' => 'required|string|max:2000',
            'location' => 'nullable|string|max:255',
        ];
    }
}
