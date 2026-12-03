<?php

namespace App\Http\Requests\Logistics;

use Illuminate\Foundation\Http\FormRequest;

class ApproveJobCompletionCertificateRequest extends FormRequest
{
    /**
     * Only the Supply Chain Director (or an admin) approves a trip JCC,
     * matching the portal's JCC dialog.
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
            'approval_remarks' => 'nullable|string|max:1000',
        ];
    }

    public function messages(): array
    {
        return [
            'approval_remarks.max' => 'Approval remarks cannot exceed 1000 characters',
        ];
    }
}
