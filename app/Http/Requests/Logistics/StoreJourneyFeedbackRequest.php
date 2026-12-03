<?php

namespace App\Http\Requests\Logistics;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Passenger feedback from the portal's /journeys/:id/feedback page.
 * Also accepts the older { report_type, payload: { rating, status, comments } } shape.
 */
class StoreJourneyFeedbackRequest extends FormRequest
{
    public const STATUSES = ['satisfactory', 'excellent', 'still_ongoing', 'took_longer_than_expected'];

    public function authorize(): bool
    {
        return true; // Passenger / staff access is checked in JourneyController.
    }

    protected function prepareForValidation(): void
    {
        $payload = $this->input('payload');
        if (! is_array($payload)) {
            return;
        }

        $merge = [];
        foreach (['rating', 'status', 'comments'] as $key) {
            if (! $this->has($key) && array_key_exists($key, $payload)) {
                $merge[$key] = $payload[$key];
            }
        }
        if (! $this->has('comments') && ! array_key_exists('comments', $merge) && isset($payload['comment'])) {
            $merge['comments'] = $payload['comment'];
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    public function rules(): array
    {
        return [
            'rating' => 'required|integer|min:1|max:5',
            'status' => 'required|string|in:' . implode(',', self::STATUSES),
            'comments' => 'nullable|string|max:2000',
        ];
    }

    public function messages(): array
    {
        return [
            'rating.required' => 'Please give the trip a rating.',
            'status.required' => 'Please pick how the trip went.',
        ];
    }
}
