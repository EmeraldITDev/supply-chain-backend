<?php

namespace App\Http\Controllers\Api;

use App\Enums\VendorCategory;
use App\Http\Controllers\Controller;
use App\Models\RFQ;
use App\Models\Vendor;
use App\Services\Rfq\RfqAwardService;
use App\Services\Rfq\RfqDispatchService;
use App\Services\Rfq\RfqLifecycleService;
use App\Services\Rfq\RfqPdfService;
use App\Services\Rfq\RfqQuotationService;
use App\Services\Rfq\RfqVendorRecommendationService;
use App\Services\Rfq\RfqPresenter;
use App\Services\Rfq\RfqWorkflowException;
use App\Services\RfqAttachmentService;
use App\Support\ContractTypeHelper;
use App\Support\PurchaseOrderCurrency;
use App\Support\RfqDocumentDefaults;
use App\Support\RfqRoles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Multi-line RFQ module: creation, review and the consolidated workspace.
 * Routes: /api/rfq-requests/*
 */
class RfqRequestController extends Controller
{
    public function __construct(
        private readonly RfqLifecycleService $lifecycle,
        private readonly RfqPresenter $presenter,
        private readonly RfqAttachmentService $attachments,
        private readonly RfqDispatchService $dispatch,
        private readonly RfqPdfService $pdf,
        private readonly RfqQuotationService $quotations,
        private readonly RfqAwardService $awards,
        private readonly RfqVendorRecommendationService $recommendations,
    ) {
    }

    /**
     * Form options + what the current user may do.
     */
    public function meta(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'success' => true,
            'data' => [
                'categories' => VendorCategory::values(),
                'currencies' => PurchaseOrderCurrency::SUPPORTED,
                'defaultCurrency' => PurchaseOrderCurrency::DEFAULT,
                'contractTypes' => ContractTypeHelper::standardOptions(),
                'lineTypes' => [
                    ['value' => 'material', 'label' => 'Material'],
                    ['value' => 'service', 'label' => 'Service'],
                ],
                'incoterms' => RfqDocumentDefaults::incotermOptions(),
                'defaultTermsAndConditions' => RfqDocumentDefaults::termsText(),
                'limits' => [
                    'customFields' => RfqDocumentDefaults::MAX_CUSTOM_FIELDS,
                    'lineCustomColumns' => RfqDocumentDefaults::MAX_LINE_CUSTOM_COLUMNS,
                ],
                'access' => [
                    'canCreate' => RfqRoles::canCreate($user),
                    'isReviewer' => RfqRoles::isReviewer($user),
                    'isScd' => RfqRoles::isScd($user),
                    'canViewAll' => RfqRoles::canViewAll($user),
                ],
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! RfqRoles::canCreate($user) && ! RfqRoles::canViewAll($user)) {
            return $this->error(RfqWorkflowException::forbidden('You do not have access to RFQs.'));
        }

        $tab = (string) $request->query('tab', 'all');
        $query = RFQ::query()->multiLine()->withCount(['vendors', 'quotations'])->with(['creator:id,name', 'items:id,rfq_id,currency']);

        if (! RfqRoles::canViewAll($user)) {
            $query->where('created_by', $user->id);
        }

        match ($tab) {
            'mine' => $query->where('created_by', $user->id),
            'pending_review' => $query->where('workflow_state', RFQ::STATE_PENDING_REVIEW),
            'issued' => $query->whereIn('workflow_state', [RFQ::STATE_APPROVED, RFQ::STATE_ISSUED]),
            'awarding' => $query->whereIn('workflow_state', [RFQ::STATE_AWARD_PENDING_APPROVAL]),
            'completed' => $query->whereIn('workflow_state', [RFQ::STATE_AWARDED, RFQ::STATE_PO_CREATED, RFQ::STATE_CANCELLED]),
            default => null,
        };

        if ($state = $request->query('state')) {
            $query->where('workflow_state', (string) $state);
        }

        if ($search = trim((string) $request->query('q', ''))) {
            $like = '%'.mb_strtolower($search).'%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(title) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(rfq_id) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(formatted_id) LIKE ?', [$like]);
            });
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $page = $query->orderByDesc('updated_at')->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn (RFQ $rfq) => $this->presenter->summary($rfq))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return $this->withRfq($request, $id, fn (RFQ $rfq) => $this->detail($rfq, $request));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validateRfq($request);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        return $this->run(function () use ($request, $data) {
            $rfq = $this->lifecycle->create($request->user(), $data);
            if ($request->boolean('submit')) {
                $rfq = $this->lifecycle->submit($rfq, $request->user());
            }

            return $this->detail($rfq, $request, 201);
        });
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $this->validateRfq($request);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        return $this->withRfq($request, $id, function (RFQ $rfq) use ($request, $data) {
            $rfq = $this->lifecycle->update($rfq, $request->user(), $data);
            if ($request->boolean('submit')) {
                $rfq = $this->lifecycle->submit($rfq, $request->user());
            }

            return $this->detail($rfq, $request);
        });
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        return $this->withRfq($request, $id, fn (RFQ $rfq) => $this->detail(
            $this->lifecycle->submit($rfq, $request->user()),
            $request,
        ));
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        return $this->withRfq($request, $id, fn (RFQ $rfq) => $this->detail(
            $this->lifecycle->cancel($rfq, $request->user(), $request->input('reason')),
            $request,
        ));
    }

    public function uploadAttachments(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'attachments' => 'required|array|min:1|max:10',
            'attachments.*' => 'file|max:20480|mimes:pdf,doc,docx,xls,xlsx,csv,png,jpg,jpeg',
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        return $this->withRfq($request, $id, function (RFQ $rfq) use ($request) {
            $this->lifecycle->assertMultiLine($rfq);
            $this->assertCreatorEditable($rfq, $request);

            $stored = $this->attachments->storeUploadedAttachments($request->file('attachments', []), $rfq->rfq_id);
            $existing = is_array($rfq->supporting_documents) ? $rfq->supporting_documents : [];
            $rfq->update(['supporting_documents' => array_values(array_merge($existing, $stored))]);

            return $this->detail($rfq->fresh(), $request);
        });
    }

    public function deleteAttachment(Request $request, string $id, string $attachmentId): JsonResponse
    {
        return $this->withRfq($request, $id, function (RFQ $rfq) use ($request, $attachmentId) {
            $this->lifecycle->assertMultiLine($rfq);
            $this->assertCreatorEditable($rfq, $request);

            $existing = is_array($rfq->supporting_documents) ? $rfq->supporting_documents : [];
            $kept = array_values(array_filter(
                $existing,
                fn ($doc) => ! (is_array($doc) && (string) ($doc['id'] ?? '') === $attachmentId)
            ));
            $rfq->update(['supporting_documents' => $kept ?: null]);

            return $this->detail($rfq->fresh(), $request);
        });
    }

    public function assignVendors(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'lines' => 'required|array|min:1',
            'lines.*.rfq_item_id' => 'required|integer',
            'lines.*.vendor_ids' => 'present|array',
            'lines.*.vendor_ids.*' => 'required',
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        return $this->withRfq($request, $id, fn (RFQ $rfq) => $this->detail(
            $this->lifecycle->assignVendors($rfq, $request->user(), $request->input('lines')),
            $request,
        ));
    }

    public function addExternalVendor(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|min:2|max:255',
            'email' => 'required|email|max:255',
            'phone' => 'nullable|string|max:50',
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        return $this->run(function () use ($request) {
            $result = $this->lifecycle->addExternalVendor(
                $request->user(),
                (string) $request->input('name'),
                (string) $request->input('email'),
                $request->input('phone'),
            );

            return response()->json([
                'success' => true,
                'data' => [
                    'vendor' => $this->presenter->vendor($result['vendor']),
                    'status' => $result['status'],
                    'matchedOn' => $result['matchedOn'],
                ],
            ], $result['status'] === 'created' ? 201 : 200);
        });
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        return $this->withRfq($request, $id, fn (RFQ $rfq) => $this->detail(
            $this->lifecycle->approve($rfq, $request->user()),
            $request,
        ));
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), ['reason' => 'required|string|min:3|max:2000']);
        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        return $this->withRfq($request, $id, fn (RFQ $rfq) => $this->detail(
            $this->lifecycle->reject($rfq, $request->user(), (string) $request->input('reason')),
            $request,
        ));
    }

    /**
     * Smart vendor recommendations (explainable, database-driven). Reviewers only.
     */
    public function vendorRecommendations(Request $request, string $id): JsonResponse
    {
        return $this->withRfq($request, $id, function (RFQ $rfq) use ($request) {
            $this->lifecycle->assertMultiLine($rfq);
            $this->lifecycle->assertReviewer($request->user());

            return response()->json([
                'success' => true,
                'data' => $this->recommendations->recommend($rfq),
            ]);
        });
    }

    // ── Issue / dispatch ────────────────────────────────────────────────────

    /**
     * "Email vendor(s)". Body: { deadline?: ISO datetime } — required when the deadline has passed.
     */
    public function issue(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), ['deadline' => 'nullable|date']);
        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        return $this->withRfq($request, $id, function (RFQ $rfq) use ($request) {
            $deadline = $request->filled('deadline') ? \Carbon\Carbon::parse($request->input('deadline')) : null;
            $result = $this->dispatch->issue($rfq, $request->user(), $deadline);

            return $this->detail($rfq, $request, 200, ['dispatch' => $result]);
        });
    }

    public function resend(Request $request, string $id, string $vendorId): JsonResponse
    {
        return $this->withRfq($request, $id, function (RFQ $rfq) use ($request, $vendorId) {
            $vendor = $this->findVendor($vendorId);
            if (! $vendor) {
                throw RfqWorkflowException::validation('Vendor not found.');
            }
            $result = $this->dispatch->resend($rfq, $request->user(), $vendor);

            return $this->detail($rfq, $request, 200, ['dispatch' => $result]);
        });
    }

    /**
     * Body: { vendor_ids: [vendor_id|id], rfq_item_ids: [int] }
     */
    public function addVendors(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'vendor_ids' => 'required|array|min:1',
            'vendor_ids.*' => 'required',
            'rfq_item_ids' => 'required|array|min:1',
            'rfq_item_ids.*' => 'integer',
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        return $this->withRfq($request, $id, function (RFQ $rfq) use ($request) {
            $vendorIds = [];
            foreach ($request->input('vendor_ids') as $vid) {
                $vendor = $this->findVendor((string) $vid);
                if (! $vendor || $vendor->status !== 'Active') {
                    throw RfqWorkflowException::validation("Vendor {$vid} was not found or is not active.");
                }
                $vendorIds[] = (int) $vendor->id;
            }
            $result = $this->dispatch->addVendors($rfq, $request->user(), $vendorIds, $request->input('rfq_item_ids'));

            return $this->detail($rfq, $request, 200, ['dispatch' => $result]);
        });
    }

    public function extendDeadline(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'deadline' => 'required|date',
            'reason' => 'required|string|min:3|max:2000',
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        return $this->withRfq($request, $id, function (RFQ $rfq) use ($request) {
            $result = $this->dispatch->extendDeadline(
                $rfq,
                $request->user(),
                \Carbon\Carbon::parse($request->input('deadline')),
                (string) $request->input('reason'),
            );

            return $this->detail($rfq, $request, 200, ['dispatch' => $result]);
        });
    }

    /**
     * Preview the PDF a vendor receives. Reviewers only.
     */
    public function vendorPdf(Request $request, string $id, string $vendorId)
    {
        $rfq = $this->findRfq($id);
        if (! $rfq) {
            return response()->json(['success' => false, 'error' => 'RFQ not found', 'code' => 'NOT_FOUND'], 404);
        }
        if (! RfqRoles::isReviewer($request->user())) {
            return $this->error(RfqWorkflowException::forbidden('Only the Procurement Manager or Supply Chain Director can preview vendor PDFs.'));
        }
        $vendor = $this->findVendor($vendorId);
        if (! $vendor || $this->pdf->vendorLines($rfq, $vendor) === []) {
            return response()->json(['success' => false, 'error' => 'Vendor has no lines on this RFQ', 'code' => 'NOT_FOUND'], 404);
        }

        $contact = $rfq->issued_by ? \App\Models\User::find($rfq->issued_by) : $request->user();

        return response($this->pdf->render($rfq, $vendor, $contact), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$this->pdf->fileName($rfq, $vendor).'"',
        ]);
    }

    // ── Offline quotations ──────────────────────────────────────────────────

    /**
     * Record (or replace) a quotation received offline. Multipart or JSON:
     * vendorId, lines[], validUntil, notes, lateReason (required after deadline), document (file).
     */
    public function recordOfflineQuotation(Request $request, string $id): JsonResponse
    {
        $input = VendorRfqRequestController::quotationInput($request, offline: true);
        if ($input instanceof JsonResponse) {
            return $input;
        }

        return $this->withRfq($request, $id, function (RFQ $rfq) use ($request, $input) {
            $vendor = $this->findVendor((string) $request->input('vendorId', ''));
            if (! $vendor) {
                throw RfqWorkflowException::validation('Select the vendor this quotation is from.', ['vendorId' => ['Vendor is required.']]);
            }

            $this->quotations->recordOffline($rfq, $vendor, $request->user(), $input, $request->file('document'));

            return $this->detail($rfq, $request);
        });
    }

    // ── Award ───────────────────────────────────────────────────────────────

    /**
     * Body: { lines: [{ rfqItemId, quotationItemId? , noAward?: bool, reason? }] } — every line decided.
     */
    public function submitAward(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'lines' => 'required|array|min:1',
            'lines.*.rfqItemId' => 'required|integer',
            'lines.*.quotationItemId' => 'nullable|integer',
            'lines.*.noAward' => 'nullable|boolean',
            'lines.*.reason' => 'nullable|string|max:2000',
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        return $this->withRfq($request, $id, function (RFQ $rfq) use ($request) {
            $drafts = $this->awards->submit($rfq, $request->user(), $request->input('lines'));

            return $this->detail($rfq, $request, 200, ['purchaseOrdersCreated' => count($drafts)]);
        });
    }

    public function approveAward(Request $request, string $id): JsonResponse
    {
        return $this->withRfq($request, $id, function (RFQ $rfq) use ($request) {
            $drafts = $this->awards->approve($rfq, $request->user());

            return $this->detail($rfq, $request, 200, ['purchaseOrdersCreated' => count($drafts)]);
        });
    }

    public function rejectAward(Request $request, string $id): JsonResponse
    {
        $validator = Validator::make($request->all(), ['reason' => 'required|string|min:3|max:2000']);
        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        return $this->withRfq($request, $id, fn (RFQ $rfq) => $this->detail(
            $this->awards->reject($rfq, $request->user(), (string) $request->input('reason')),
            $request,
        ));
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function findVendor(string $id): ?Vendor
    {
        return is_numeric($id)
            ? Vendor::query()->find((int) $id)
            : Vendor::query()->where('vendor_id', $id)->first();
    }

    /**
     * @return array<string, mixed>|JsonResponse
     */
    private function validateRfq(Request $request): array|JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:5000',
            'contractType' => 'required|string|max:255',
            'quotationDeadline' => 'required|date|after:now',
            'paymentTerms' => 'nullable|string|max:5000',
            'deliveryTerms' => 'nullable|string|max:5000',
            'termsAndConditions' => 'nullable|string|max:10000',
            'notes' => 'nullable|string|max:5000',
            'incoterm' => ['nullable', 'string', Rule::in(array_keys(RfqDocumentDefaults::INCOTERMS))],
            'quoteValidityDays' => 'nullable|integer|min:1|max:365',
            'requesterPhone' => 'nullable|string|max:50',
            'customFields' => 'nullable|array|max:'.RfqDocumentDefaults::MAX_CUSTOM_FIELDS,
            'customFields.*.label' => 'required|string|max:100',
            'customFields.*.value' => 'nullable|string|max:2000',
            'lineCustomColumns' => 'nullable|array|max:'.RfqDocumentDefaults::MAX_LINE_CUSTOM_COLUMNS,
            'lineCustomColumns.*' => 'required|string|max:60|distinct:ignore_case',
            'lines' => 'required|array|min:1|max:200',
            'lines.*.id' => 'nullable|integer',
            'lines.*.lineType' => 'required|in:material,service',
            'lines.*.category' => ['required', 'string', Rule::in(VendorCategory::values())],
            'lines.*.itemName' => 'required|string|min:2|max:500',
            'lines.*.description' => 'nullable|string|max:5000',
            'lines.*.quantity' => 'required|integer|min:1',
            'lines.*.unit' => 'required|string|max:50',
            'lines.*.specifications' => 'nullable|string|max:5000',
            'lines.*.currency' => ['required', 'string', Rule::in(PurchaseOrderCurrency::SUPPORTED)],
            'lines.*.partNumber' => 'nullable|string|max:100',
            'lines.*.customValues' => 'nullable|array',
            'lines.*.customValues.*' => 'nullable|string|max:1000',
        ], [
            'customFields.*.label.required' => 'Each custom field needs a label.',
            'lineCustomColumns.*.distinct' => 'Custom column names must be unique.',
            'quotationDeadline.after' => 'The quotation deadline must be in the future.',
            'lines.required' => 'Add at least one line item.',
            'lines.min' => 'Add at least one line item.',
        ]);

        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        return $validator->validated();
    }

    private function assertCreatorEditable(RFQ $rfq, Request $request): void
    {
        if (! RfqRoles::isCreatorOf($request->user(), $rfq)
            || ! in_array($rfq->workflow_state, [RFQ::STATE_DRAFT, RFQ::STATE_REJECTED], true)) {
            throw RfqWorkflowException::forbidden('Attachments can only be changed by the creator while the RFQ is a draft or rejected.');
        }
    }

    public function findRfq(string $id): ?RFQ
    {
        return RFQ::query()
            ->multiLine()
            ->where(fn ($q) => $q->where('rfq_id', $id)->orWhere('formatted_id', $id))
            ->first();
    }

    /**
     * @param  callable(RFQ): JsonResponse  $action
     */
    private function withRfq(Request $request, string $id, callable $action): JsonResponse
    {
        $rfq = $this->findRfq($id);
        if (! $rfq) {
            return response()->json(['success' => false, 'error' => 'RFQ not found', 'code' => 'NOT_FOUND'], 404);
        }

        if (! RfqRoles::canView($request->user(), $rfq)) {
            return $this->error(RfqWorkflowException::forbidden('You do not have access to this RFQ.'));
        }

        return $this->run(fn () => $action($rfq));
    }

    /**
     * @param  callable(): JsonResponse  $action
     */
    private function run(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (RfqWorkflowException $e) {
            return $this->error($e);
        }
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function detail(RFQ $rfq, Request $request, int $status = 200, array $extra = []): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->presenter->detail($rfq->fresh(), $request->user()),
            ...$extra,
        ], $status);
    }

    private function error(RfqWorkflowException $e): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => $e->getMessage(),
            'code' => $e->errorCode,
            'errors' => $e->errors ?: null,
        ], $e->status);
    }

    /**
     * @param  array<string, mixed>  $errors
     */
    private function validationError(array $errors): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => 'Validation failed',
            'code' => 'VALIDATION_ERROR',
            'errors' => $errors,
        ], 422);
    }
}
