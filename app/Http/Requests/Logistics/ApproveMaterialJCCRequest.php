<?php

namespace App\Http\Requests\Logistics;

use Illuminate\Foundation\Http\FormRequest;

class ApproveMaterialJCCRequest extends FormRequest
{
    /**
     * Only the Supply Chain Director (or an admin) signs off a materials JCC,
     * matching the portal, which shows "Approve JCC" to the SCD only.
     */
    public function authorize(): bool
    {
        return in_array($this->user()?->scmRole(), ['supply_chain_director', 'admin'], true);
    }

    protected function failedAuthorization(): void
    {
        throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
            'success' => false,
            'error' => 'Only the Supply Chain Director can approve a Job Completion Certificate',
            'code' => 'FORBIDDEN',
        ], 403));
    }

    public function rules(): array
    {
        return [
            // No additional fields required for approval
            // The user ID comes from the authenticated request
        ];
    }
}
