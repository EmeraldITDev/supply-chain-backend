<?php

namespace App\Http\Requests\Logistics;

use Illuminate\Foundation\Http\FormRequest;

class StoreReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The portal sends { type, title, description, periodStart, periodEnd, tripId, content, dueAt };
     * fold those into report_type / trip_id / payload.
     */
    protected function prepareForValidation(): void
    {
        $merge = [];

        if (! $this->filled('report_type') && $this->filled('type')) {
            $merge['report_type'] = $this->input('type');
        }

        if (! $this->filled('trip_id') && $this->filled('tripId')) {
            $merge['trip_id'] = $this->input('tripId');
        }

        $portalFields = [
            'title' => 'title',
            'description' => 'description',
            'periodStart' => 'period_start',
            'periodEnd' => 'period_end',
            'content' => 'content',
            'dueAt' => 'due_at',
        ];
        $payload = is_array($this->input('payload')) ? $this->input('payload') : [];
        foreach ($portalFields as $input => $key) {
            if ($this->filled($input) && ! array_key_exists($key, $payload)) {
                $payload[$key] = $this->input($input);
            }
        }
        if ($payload !== []) {
            $merge['payload'] = $payload;
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    public function rules(): array
    {
        return [
            'trip_id' => 'nullable|exists:logistics_trips,id',
            'journey_id' => 'nullable|exists:logistics_journeys,id',
            'report_type' => 'required|string|max:100',
            'payload' => 'nullable|array',
            'payload.title' => 'nullable|string|max:255',
            'status' => 'nullable|in:draft,submitted',
        ];
    }
}
