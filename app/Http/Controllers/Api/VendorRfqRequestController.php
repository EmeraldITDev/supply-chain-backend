<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RFQ;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Rfq\RfqPresenter;
use App\Services\Rfq\RfqQuotationService;
use App\Services\Rfq\RfqWorkflowException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Vendor portal side of multi-line RFQs: view own lines, quote, decline.
 * Routes: /api/vendors/rfq-requests/*
 */
class VendorRfqRequestController extends Controller
{
    public function __construct(
        private readonly RfqQuotationService $quotations,
        private readonly RfqPresenter $presenter,
    ) {
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->withVendorRfq($request, $id, function (RFQ $rfq, Vendor $vendor) {
            $pivot = $rfq->vendors()->whereKey($vendor->id)->first()?->pivot;
            if ($pivot && empty($pivot->viewed_at)) {
                $rfq->vendors()->updateExistingPivot($vendor->id, ['viewed_at' => now()]);
            }

            return response()->json(['success' => true, 'data' => $this->presenter->vendorView($rfq, $vendor)]);
        });
    }

    /**
     * Multipart or JSON. Fields: lines (array or JSON string) [{rfqItemId, notQuoting?, unitPrice, vatRate, leadTimeDays, remarks}],
     * validUntil, notes, document (file).
     */
    public function submitQuotation(Request $request, string $id): JsonResponse
    {
        $input = $this->quotationInput($request);
        if ($input instanceof JsonResponse) {
            return $input;
        }

        return $this->withVendorRfq($request, $id, function (RFQ $rfq, Vendor $vendor) use ($request, $input) {
            $this->quotations->submitFromPortal($rfq, $vendor, $request->user(), $input, $request->file('document'));

            return response()->json(['success' => true, 'data' => $this->presenter->vendorView($rfq->fresh(), $vendor)]);
        });
    }

    public function decline(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), ['reason' => 'nullable|string|max:2000']);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'error' => 'Validation failed', 'code' => 'VALIDATION_ERROR', 'errors' => $validator->errors()], 422);
        }

        return $this->withVendorRfq($request, $id, function (RFQ $rfq, Vendor $vendor) use ($request) {
            $this->quotations->decline($rfq, $vendor, $request->user(), $request->input('reason'));

            return response()->json(['success' => true, 'data' => $this->presenter->vendorView($rfq->fresh(), $vendor)]);
        });
    }

    /**
     * Shared parsing for portal + offline quotation payloads.
     *
     * @return array<string, mixed>|JsonResponse
     */
    public static function quotationInput(Request $request, bool $offline = false): array|JsonResponse
    {
        $lines = $request->input('lines');
        if (is_string($lines)) {
            $lines = json_decode($lines, true);
        }

        $data = [
            'lines' => is_array($lines) ? $lines : null,
            'validUntil' => $request->input('validUntil'),
            'notes' => $request->input('notes'),
            'lateReason' => $request->input('lateReason'),
            'document' => $request->file('document'),
        ];

        $rules = [
            'lines' => 'required|array|min:1',
            'lines.*.rfqItemId' => 'required|integer',
            'lines.*.notQuoting' => 'nullable|boolean',
            'lines.*.unitPrice' => 'nullable|numeric|min:0',
            'lines.*.vatRate' => 'nullable|numeric|min:0|max:100',
            'lines.*.leadTimeDays' => 'nullable|integer|min:0|max:3650',
            'lines.*.remarks' => 'nullable|string|max:2000',
            'validUntil' => ($offline ? 'nullable' : 'required').'|date',
            'notes' => 'nullable|string|max:5000',
            'lateReason' => 'nullable|string|max:2000',
            'document' => 'nullable|file|max:20480|mimes:pdf,doc,docx,xls,xlsx,png,jpg,jpeg',
        ];

        $validator = Validator::make($data, $rules);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'error' => 'Validation failed', 'code' => 'VALIDATION_ERROR', 'errors' => $validator->errors()], 422);
        }

        unset($data['document']);

        return $data;
    }

    /**
     * @param  callable(RFQ, Vendor): JsonResponse  $action
     */
    private function withVendorRfq(Request $request, string $id, callable $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $vendor = Vendor::forPortalUser($user);
        if (! $vendor) {
            return response()->json(['success' => false, 'error' => 'Only vendor accounts can do this.', 'code' => 'FORBIDDEN'], 403);
        }

        $rfq = RFQ::query()->multiLine()
            ->where(fn ($q) => $q->where('rfq_id', $id)->orWhere('formatted_id', $id))
            ->first();

        if (! $rfq || ! $rfq->vendors()->whereKey($vendor->id)->exists()) {
            return response()->json(['success' => false, 'error' => 'RFQ not found', 'code' => 'NOT_FOUND'], 404);
        }

        try {
            return $action($rfq, $vendor);
        } catch (RfqWorkflowException $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
                'code' => $e->errorCode,
                'errors' => $e->errors ?: null,
            ], $e->status);
        }
    }
}
