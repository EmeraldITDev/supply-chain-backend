<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\MRF;
use App\Models\Vendor;
use App\Services\FinanceAp\VendorInvoiceSubmissionService;
use App\Services\NotificationService;
use App\Services\ProcurementDocumentService;
use App\Services\ScmAuditService;
use App\Support\RfqRoles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Unregistered (external RFQ) vendors have no portal login, so the PM or SCD
 * uploads their invoice for them. Same gate and single-active-invoice rule as
 * the vendor portal upload.
 *
 * GET  /api/mrfs/{id}/vendor-invoice/on-behalf  → eligibility + gate status
 * POST /api/mrfs/{id}/vendor-invoice/on-behalf  → upload (field: invoice)
 */
class VendorInvoiceOnBehalfController extends Controller
{
    public function __construct(
        private readonly VendorInvoiceSubmissionService $submissionService,
        private readonly ProcurementDocumentService $documentService,
        private readonly NotificationService $notificationService,
        private readonly ScmAuditService $audit,
    ) {
    }

    public function status(Request $request, string $id): JsonResponse
    {
        [$mrf, $vendor, $error] = $this->resolve($request, $id, requireUnregistered: false);
        if ($error) {
            return $error;
        }

        $eligible = $vendor !== null && $vendor->isUnregistered();
        $status = $eligible ? $this->safeStatus($mrf, $vendor) : null;

        return response()->json([
            'success' => true,
            'data' => [
                'eligible' => $eligible,
                'vendor' => $vendor ? ['vendorId' => $vendor->vendor_id, 'name' => $vendor->name, 'isUnregistered' => $vendor->isUnregistered()] : null,
                'canSubmit' => (bool) ($status['canSubmit'] ?? false),
                'reason' => $status['reason'] ?? ($eligible ? null : 'Only available for unregistered vendors.'),
                'submitted' => (bool) ($status['submitted'] ?? false),
                'document' => $status['document'] ?? null,
            ],
        ]);
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'invoice' => 'required|file|mimes:pdf,jpg,jpeg,png|max:10240',
        ]);
        if ($validator->fails()) {
            return response()->json(['success' => false, 'error' => 'Validation failed', 'errors' => $validator->errors(), 'code' => 'VALIDATION_ERROR'], 422);
        }

        [$mrf, $vendor, $error] = $this->resolve($request, $id, requireUnregistered: true);
        if ($error) {
            return $error;
        }

        $user = $request->user();

        try {
            $document = $this->submissionService->submit($mrf, $vendor, $user, $request->file('invoice'));
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'error' => $e->getMessage(), 'code' => 'INVOICE_GATE_CLOSED'], 422);
        }

        $label = "Invoice uploaded by {$user->name} on behalf of {$vendor->name}";
        $this->audit->record('vendor_invoice_uploaded_on_behalf', 'MRF', $mrf->mrf_id, $user, $label, [
            'vendor_id' => $vendor->vendor_id,
            'document_id' => $document->id,
        ], $request);

        try {
            Activity::create([
                'type' => 'vendor_invoice_on_behalf',
                'title' => 'Vendor invoice uploaded on behalf',
                'description' => $label.' ('.($mrf->formatted_id ?: $mrf->mrf_id).')',
                'user_id' => $user->id,
                'user_name' => $user->name,
                'entity_type' => 'mrf',
                'entity_id' => $mrf->mrf_id,
                'status' => $mrf->workflow_state,
                'metadata' => ['vendor_id' => $vendor->vendor_id, 'on_behalf' => true],
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to log on-behalf invoice activity', ['error' => $e->getMessage()]);
        }

        try {
            $this->notificationService->notifyVendorInvoiceSubmitted($mrf->fresh(), $document);
        } catch (\Throwable $e) {
            Log::warning('On-behalf invoice notification failed', ['error' => $e->getMessage()]);
        }

        return response()->json([
            'success' => true,
            'message' => $label.'.',
            'data' => [
                'document' => $this->documentService->transform($document),
                'submitted' => true,
                'canSubmit' => false,
            ],
        ], 201);
    }

    /**
     * @return array{0: ?MRF, 1: ?Vendor, 2: ?JsonResponse}
     */
    private function resolve(Request $request, string $id, bool $requireUnregistered): array
    {
        if (! RfqRoles::isReviewer($request->user())) {
            return [null, null, response()->json([
                'success' => false,
                'error' => 'Only the Procurement Manager or Supply Chain Director can upload invoices on behalf of vendors.',
                'code' => 'FORBIDDEN',
            ], 403)];
        }

        $mrf = MRF::query()
            ->where(function ($q) use ($id) {
                $q->where('formatted_id', $id)->orWhere('mrf_id', $id);
                if (is_numeric($id)) {
                    $q->orWhere('id', (int) $id);
                }
            })
            ->first();

        if (! $mrf) {
            return [null, null, response()->json(['success' => false, 'error' => 'PO not found', 'code' => 'NOT_FOUND'], 404)];
        }

        $vendor = $mrf->selected_vendor_id ? Vendor::query()->find($mrf->selected_vendor_id) : null;

        if ($requireUnregistered && (! $vendor || ! $vendor->isUnregistered())) {
            return [null, null, response()->json([
                'success' => false,
                'error' => 'Invoices can only be uploaded on behalf of unregistered vendors. Registered vendors upload through the vendor portal.',
                'code' => 'VENDOR_REGISTERED',
            ], 422)];
        }

        return [$mrf, $vendor, null];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function safeStatus(MRF $mrf, Vendor $vendor): ?array
    {
        try {
            return $this->submissionService->statusForVendor($mrf, $vendor);
        } catch (\RuntimeException $e) {
            return ['canSubmit' => false, 'reason' => $e->getMessage(), 'submitted' => false, 'document' => null];
        }
    }
}
