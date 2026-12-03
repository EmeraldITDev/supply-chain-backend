<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\PoWorkflowNotificationSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class PoWorkflowNotificationSettingsController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        if (! PoWorkflowNotificationSettings::canManage($request->user())) {
            return $this->forbidden();
        }

        return response()->json([
            'success' => true,
            'data' => ['emails' => PoWorkflowNotificationSettings::recipients()],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! PoWorkflowNotificationSettings::canManage($user)) {
            return $this->forbidden();
        }

        $input = $request->input('emails');
        if (! is_array($input)) {
            return response()->json([
                'success' => false,
                'error' => 'Send emails as a list of valid email addresses.',
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        $emails = array_map(static fn ($email) => is_string($email) ? trim($email) : $email, $input);
        $validator = Validator::make(['emails' => $emails], [
            'emails' => ['array', 'max:50'],
            'emails.*' => ['required', 'string', 'email', 'max:254'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Enter up to 50 valid email addresses.',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        $savedEmails = PoWorkflowNotificationSettings::save($emails);
        Log::info('PO workflow notification recipients updated', [
            'user_id' => $user?->id,
            'recipient_count' => count($savedEmails),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'PO notification recipients saved.',
            'data' => ['emails' => $savedEmails],
        ]);
    }

    private function forbidden(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => 'Only Admins, Supply Chain Directors, and Procurement Managers can manage PO notification recipients.',
            'code' => 'FORBIDDEN',
        ], 403);
    }
}
