<?php

namespace App\Http\Controllers\Api;

use App\Enums\VendorCategory;
use App\Http\Controllers\Concerns\ResolvesPaginatedLists;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorRating;
use App\Models\VendorRegistration;
use App\Models\VendorRegistrationDocument;
use App\Models\Quotation;
use App\Services\NotificationService;
use App\Services\VendorApprovalService;
use App\Services\VendorDirectoryExportService;
use App\Services\VendorDocumentService;
use App\Services\QuotationAttachmentService;
use App\Support\SqlDialect;
use App\Support\VendorCategoryDisplay;
use App\Support\VendorPerformanceMetrics;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class VendorController extends Controller
{
    use ResolvesPaginatedLists;

    protected NotificationService $notificationService;

    public function __construct(NotificationService $notificationService)
    {
        $this->notificationService = $notificationService;
    }

    /**
     * Get available vendor categories
     * Public endpoint - no authentication required
     */
    public function categories()
    {
        $slots = config('vendor_registration.compliance_document_slots', []);

        return response()->json([
            'success' => true,
            'categories' => VendorCategory::values(),
            // Optional compliance uploads (HSE, NUPRC, etc.) — all `required: false` so registration never fails for missing files.
            'complianceDocumentSlots' => $slots,
            'compliance_document_slots' => $slots,
            // When category is "Others", clients may send `categoryOther` / `category_other` (optional, max 500 chars).
            'categoryOtherField' => [
                'appliesWhenCategory' => VendorCategory::OTHERS->value,
                'requestKeys' => ['categoryOther', 'category_other'],
                'maxLength' => 500,
                'required' => false,
            ],
        ]);
    }

    /**
     * Mask account number for display (show last 4 digits only).
     * Sensitive data: only authorized roles see full number; UI can show masked.
     */
    private function maskAccountNumber(?string $accountNumber): ?string
    {
        if ($accountNumber === null || $accountNumber === '') {
            return null;
        }
        $len = strlen($accountNumber);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }
        return str_repeat('*', $len - 4) . substr($accountNumber, -4);
    }

    /**
     * Find vendor by ID (supports both primary key and vendor_id)
     *
     * @param mixed $id - Can be primary key (integer) or vendor_id (string like "V001")
     * @return Vendor|null
     */
    private function findVendor($id): ?Vendor
    {
        // Try to find by vendor_id first (business identifier like "V001")
        $vendor = Vendor::where('vendor_id', $id)->first();

        // If not found and $id is numeric, try by primary key
        if (!$vendor && is_numeric($id)) {
            $vendor = Vendor::find($id);
        }

        return $vendor;
    }

    /**
     * Get all vendors
     */
    public function index(Request $request)
    {
        if ($request->boolean('dropdown') || $request->boolean('for_dropdown')) {
            return $this->dropdownIndex($request);
        }

        $includeInactive = $request->boolean('include_inactive')
            || $request->boolean('includeInactive');

        $query = Vendor::query()->forDirectory($includeInactive);

        // Filter by status (overrides default directory filter when explicit)
        if ($request->has('status')) {
            $query = Vendor::query()->where('status', $request->status);
        }

        // Filter by category (exact or within comma-separated multi-category values)
        if ($request->filled('category')) {
            $this->applyVendorCategoryFilter($query, (string) $request->input('category'));
        }

        if ($request->filled('search')) {
            $term = '%' . trim((string) $request->search) . '%';
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', $term)
                    ->orWhere('email', 'like', $term)
                    ->orWhere('vendor_id', 'like', $term);
            });
        }

        [$sortBy, $sortDirection] = $this->resolveSort(
            $request,
            ['name', 'created_at', 'updated_at', 'status', 'rating', 'total_orders'],
            'name',
            'asc',
        );

        $perPage = $this->resolvePerPage($request);
        $cacheKey = 'vendors_list_' . md5(serialize($request->except(['_token'])));
        $cached = Cache::remember($cacheKey, 30, function () use ($query, $sortBy, $sortDirection, $perPage) {
            $paginator = $query
                ->select(array_values(array_filter([
                    'id', 'vendor_id', 'name', 'category', 'category_other', 'rating',
                    'total_orders', 'status', 'email', 'phone', 'address', 'tax_id',
                    'contact_person', 'created_at', 'updated_at',
                    \Illuminate\Support\Facades\Schema::hasColumn('vendors', 'completed_orders') ? 'completed_orders' : null,
                    \Illuminate\Support\Facades\Schema::hasColumn('vendors', 'on_time_deliveries') ? 'on_time_deliveries' : null,
                    \Illuminate\Support\Facades\Schema::hasColumn('vendors', 'quickbooks_vendor_id') ? 'quickbooks_vendor_id' : null,
                ])))
                ->orderBy($sortBy, $sortDirection)
                ->paginate($perPage);
            $items = collect($paginator->items())->map(function ($vendor) {
                return [
                    'id' => $vendor->vendor_id,
                    'name' => $vendor->name,
                    'category' => $vendor->category,
                    'categoryDisplay' => VendorCategoryDisplay::format($vendor->category, $vendor->category_other),
                    'categoryOther' => $vendor->category_other,
                    'category_other' => $vendor->category_other,
                    'rating' => $vendor->rating ? (float) $vendor->rating : 0,
                    'totalOrders' => $vendor->total_orders,
                    'total_orders' => (int) ($vendor->total_orders ?? 0),
                    'completedOrders' => (int) ($vendor->completed_orders ?? 0),
                    'completed_orders' => (int) ($vendor->completed_orders ?? 0),
                    'onTimeDeliveries' => (int) ($vendor->on_time_deliveries ?? 0),
                    'on_time_deliveries' => (int) ($vendor->on_time_deliveries ?? 0),
                    'status' => $vendor->status,
                    'kyc_status' => $vendor->kycStatus(),
                    'email' => $vendor->email,
                    'phone' => $vendor->phone,
                    'address' => $vendor->address,
                    'taxId' => $vendor->tax_id,
                    'contactPerson' => $vendor->contact_person,
                    'quickbooks_vendor_id' => $vendor->quickbooks_vendor_id,
                    'onboarding_source' => $vendor->onboarding_source,
                    'isUnregistered' => $vendor->isUnregistered(),
                    'performance' => VendorPerformanceMetrics::forVendor((int) $vendor->id),
                ];
            })->values()->all();
            return $this->paginatedJsonResponse($paginator, $items);
        });
        return response()->json($cached);
    }

    /**
     * Lightweight vendor search for PO/RFQ comboboxes.
     * For RFQ/PO purpose, empty search returns active eligible vendors (fixes Manual Select empty list).
     */
    private function dropdownIndex(Request $request): \Illuminate\Http\JsonResponse
    {
        $search = trim((string) $request->input('search', $request->input('q', '')));

        // Default: allow empty search so Manual Select is not blank on open.
        // Pass allow_empty=0 to require the user to type first.
        $allowEmpty = true;
        if ($request->has('allow_empty') || $request->has('allowEmpty')) {
            $allowEmpty = $request->boolean('allow_empty') || $request->boolean('allowEmpty');
        }

        $limit = (int) max(1, min(100, (int) $request->input('limit', $request->input('per_page', 50))));

        // Default Active-only; pass include_inactive=1 to broaden.
        $activeOnly = ! ($request->boolean('include_inactive') || $request->boolean('includeInactive'));
        if ($request->has('active_only') || $request->has('activeOnly')) {
            $activeOnly = $request->boolean('active_only') || $request->boolean('activeOnly');
        }

        if ($search === '' && ! $allowEmpty) {
            return response()->json([
                'success' => true,
                'data' => [],
            ]);
        }

        $itemsQuery = Vendor::query()->forDirectory(false)->select([
            'vendor_id',
            'name',
            'status',
            'category',
            'category_other',
            'email',
            'rating',
            'total_orders',
            'quickbooks_vendor_id',
        ]);

        if ($activeOnly) {
            $itemsQuery->whereRaw('LOWER(status) = ?', ['active']);
        }

        if ($search !== '') {
            // Sanitize search term and match across common fields (name, vendor_id, email, phone)
            $sanitized = str_replace(['%','\\'], ['', '\\'], $search);
            $term = '%'.$sanitized.'%';

            $itemsQuery->where(function ($q) use ($term) {
                $q->where('name', 'like', $term)
                    ->orWhere('vendor_id', 'like', $term)
                    ->orWhere('email', 'like', $term)
                    ->orWhere('phone', 'like', $term);
            });
        }

        if ($request->filled('category')) {
            $this->applyVendorCategoryFilter($itemsQuery, (string) $request->input('category'));
        }

        $items = $itemsQuery
            ->orderBy('name')
            ->limit($limit)
            ->get()
            ->map(fn ($vendor) => [
                'id' => $vendor->vendor_id,
                'name' => $vendor->name,
                'status' => $vendor->status,
                'category' => $vendor->category,
                'categoryDisplay' => VendorCategoryDisplay::format($vendor->category, $vendor->category_other),
                'categoryOther' => $vendor->category_other,
                'category_other' => $vendor->category_other,
                'email' => $vendor->email,
                'rating' => $vendor->rating ? (float) $vendor->rating : 0,
                'totalOrders' => (int) ($vendor->total_orders ?? 0),
                'total_orders' => (int) ($vendor->total_orders ?? 0),
                'quickbooks_vendor_id' => $vendor->quickbooks_vendor_id,
                'onboarding_source' => $vendor->onboarding_source,
                'isUnregistered' => $vendor->isUnregistered(),
            ])
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => $items,
        ]);
    }

    /**
     * Match exact category or a label within a comma-separated multi-category string.
     */
    private function applyVendorCategoryFilter($query, string $category): void
    {
        $cat = trim($category);
        if ($cat === '') {
            return;
        }

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $cat);

        $query->where(function ($q) use ($cat, $escaped) {
            $q->where('category', $cat)
                ->orWhereRaw('LOWER(TRIM(category)) = ?', [strtolower($cat)])
                ->orWhere('category', SqlDialect::like(), $escaped.',%')
                ->orWhere('category', SqlDialect::like(), '%, '.$escaped.',%')
                ->orWhere('category', SqlDialect::like(), '%, '.$escaped)
                ->orWhere('category', SqlDialect::like(), '%,'.$escaped.',%')
                ->orWhere('category', SqlDialect::like(), '%,'.$escaped);
        });
    }

    /**
     * Export vendor directory (PDF / Excel). Role-gated; mirrors directory filters.
     */
    public function exportDirectory(Request $request, VendorDirectoryExportService $exportService)
    {
        $user = $request->user();
        if (! $exportService->userCanExport($user)) {
            return response()->json([
                'success' => false,
                'error' => 'Insufficient permissions to export vendor directory',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        $format = strtolower((string) $request->query('format', ''));
        if (! in_array($format, ['pdf', 'xlsx'], true)) {
            return response()->json([
                'success' => false,
                'error' => 'Invalid export format. Use pdf or xlsx.',
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        $columns = $exportService->resolveRequestedColumns($request);
        if ($columns === []) {
            return response()->json([
                'success' => false,
                'error' => 'Select at least one column to export.',
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        return $exportService->export($request, $format);
    }

    /**
     * Vendor directory row data for client-side CSV assembly (role-gated).
     */
    public function exportDirectoryRows(Request $request, VendorDirectoryExportService $exportService)
    {
        if (! $exportService->userCanExport($request->user())) {
            return response()->json([
                'success' => false,
                'error' => 'Insufficient permissions',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        try {
            $dataset = $exportService->buildExportDataset($request);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
                'code' => 'VALIDATION_ERROR',
            ], $e->getStatusCode());
        }

        return response()->json([
            'success' => true,
            'data' => $dataset,
        ]);
    }

    /**
     * Available export columns for vendor directory (role-gated).
     */
    public function exportDirectoryColumns(Request $request, VendorDirectoryExportService $exportService)
    {
        if (! $exportService->userCanExport($request->user())) {
            return response()->json([
                'success' => false,
                'error' => 'Insufficient permissions',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'columns' => collect(VendorDirectoryExportService::COLUMN_LABELS)
                ->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label])
                ->values(),
        ]);
    }

    /**
     * Authoritative vendor lookup for manual PO duplicate detection.
     */
    public function lookup(Request $request)
    {
        $email = $request->query('email');
        $name = $request->query('name');

        if (trim((string) $email) === '' && trim((string) $name) === '') {
            return response()->json([
                'success' => false,
                'error' => 'Provide at least one of email or name.',
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        $match = app(\App\Services\ManualVendorOnboardingService::class)->lookup(
            is_string($email) ? $email : null,
            is_string($name) ? $name : null,
        );

        return response()->json([
            'success' => true,
            'data' => [
                'match' => $match,
            ],
        ]);
    }

    /**
     * Get vendor by ID
     */
    public function show($id)
    {
        $vendor = Vendor::where('vendor_id', $id)->firstOrFail();

        if (!$vendor) {
            return response()->json([
                'success' => false,
                'error' => 'Vendor not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        // Registration that owns KYC docs: prefer FK (survives vendor email changes), then email
        $registration = \App\Models\VendorRegistration::where('vendor_id', $vendor->id)
            ->orderByDesc('id')
            ->first()
            ?? \App\Models\VendorRegistration::whereRaw('LOWER(email) = ?', [strtolower((string) $vendor->email)])
                ->orderByDesc('id')
                ->first();

        $documents = [];
        if ($registration) {
            $documentService = app(\App\Services\VendorDocumentService::class);
            $isApproved = $registration->status === \App\Models\VendorRegistration::STATUS_APPROVED;

            foreach ($registration->getDocumentsMetadataList() as $doc) {
                $filePath = $doc['file_path'] ?? null;
                $freshUrl = null;

                if ($filePath) {
                    try {
                        $freshUrl = $documentService->getDocumentUrl(
                            $filePath,
                            $doc['id'] ?? null,
                            $registration->id,
                            $isApproved
                        );
                    } catch (\Exception $e) {
                        \Log::warning('Failed to regenerate document URL in show()', [
                            'file_path' => $filePath,
                            'error' => $e->getMessage()
                        ]);
                        $freshUrl = $doc['file_share_url'] ?? $doc['file_url'] ?? null;
                    }
                }

                $documents[] = [
                    'file_name'      => $doc['file_name'] ?? null,
                    'file_type'      => $doc['file_type'] ?? null,
                    'file_path'      => $doc['file_path'] ?? null,
                    'file_url'       => $freshUrl,
                    'file_share_url' => $freshUrl,
                    'uploaded_at'    => $doc['uploaded_at'] ?? null,
                ];
            }
        }

        // Fall back to the latest registration for profile fields that may not yet
        // have been persisted onto the vendor record (e.g. vendors approved before
        // the business-profile capture was wired up).
        $annualRevenue      = $vendor->annual_revenue      ?? $registration?->annual_revenue;
        $numberOfEmployees  = $vendor->number_of_employees ?? $registration?->number_of_employees;
        $yearEstablished    = $vendor->year_established    ?? $registration?->year_established;
        $website            = $vendor->website             ?? $registration?->website;
        $categoryOther      = $vendor->category_other      ?? $registration?->category_other;
        $bankName           = $vendor->bank_name           ?? $registration?->bank_name;
        $accountName        = $vendor->account_name        ?? $registration?->account_name;
        $accountNumber      = $vendor->account_number      ?? $registration?->account_number;

        return response()->json([
            'id'            => $vendor->vendor_id,
            'name'          => $vendor->name,
            'category'      => VendorCategoryDisplay::format($vendor->category, $categoryOther),
            'categoryRaw'   => $vendor->category,
            'categoryOther' => $categoryOther,
            'category_other' => $categoryOther,
            'rating'        => $vendor->rating ? (float) $vendor->rating : 0,
            'totalOrders'   => $vendor->total_orders,
            'total_orders'  => (int) ($vendor->total_orders ?? 0),
            'completedOrders' => (int) ($vendor->completed_orders ?? 0),
            'completed_orders' => (int) ($vendor->completed_orders ?? 0),
            'onTimeDeliveries' => (int) ($vendor->on_time_deliveries ?? 0),
            'on_time_deliveries' => (int) ($vendor->on_time_deliveries ?? 0),
            'performance'   => VendorPerformanceMetrics::forVendor((int) $vendor->id),
            'status'        => $vendor->status,
            'kyc_status'    => $vendor->kycStatus(),
            'email'         => $vendor->email,
            'phone'         => $vendor->phone,
            'alternate_phone' => $vendor->alternate_phone,
            'alternatePhone' => $vendor->alternate_phone,
            'address'       => $vendor->address,
            'city'          => $vendor->city,
            'state'         => $vendor->state,
            'postal_code'  => $vendor->postal_code,
            'postalCode'   => $vendor->postal_code,
            'country'       => $vendor->country_code,
            'country_code'  => $vendor->country_code,
            'taxId'         => $vendor->tax_id,
            'tax_id'        => $vendor->tax_id,
            'contactPerson' => $vendor->contact_person,
            'contact_person' => $vendor->contact_person,
            'contactPersonTitle' => $vendor->contact_person_title,
            'contact_person_title' => $vendor->contact_person_title,
            'notes'         => $vendor->notes,
            'documents'     => $documents,
            'annual_revenue'      => $annualRevenue,
            'annualRevenue'       => $annualRevenue,
            'number_of_employees' => $numberOfEmployees,
            'numberOfEmployees'   => $numberOfEmployees,
            'year_established'    => $yearEstablished,
            'yearEstablished'     => $yearEstablished,
            'website'             => $website,
            'bank_name'           => $bankName,
            'bankName'            => $bankName,
            'account_name'        => $accountName,
            'accountName'         => $accountName,
            'account_number'      => $accountNumber,
            'accountNumber'       => $this->maskAccountNumber($accountNumber),
            'created_at'          => $vendor->created_at,
            'quickbooks_vendor_id' => $vendor->quickbooks_vendor_id,
        ]);
    }

    /**
     * Register new vendor (public endpoint)
     * Improved with comprehensive error handling and null checks
     */
    public function register(Request $request, VendorDocumentService $documentService)
    {
        // Start timer to detect timeouts
        $startTime = microtime(true);

        \Log::info('Raw registration request received', [
            'content_type' => $request->header('Content-Type'),
            'input_keys' => array_keys($request->all()),
            'file_keys' => array_keys($request->allFiles()),
            'email_direct' => $request->email,
            'email_input' => $request->input('email'),
        ]);

        $requestId = \Illuminate\Support\Str::uuid();

        // Log without sensitive fields (account_number)
        $safeKeys = array_diff(array_keys($request->all()), ['account_number']);
        \Log::info('Vendor registration attempt', [
            'request_id' => $requestId,
            'all_fields' => array_values($safeKeys),
            'email' => $request->email ?? $request->get('email'),
            'has_documents' => $request->hasFile('documents'),
            'timestamp' => now()->toIso8601String(),
        ]);

        try {
            // Verify database connection before proceeding
            try {
                \DB::connection()->getPdo();
                \Log::info('Database connection verified', ['request_id' => $requestId]);
            } catch (\Exception $dbError) {
                \Log::error('Database connection failed', [
                    'request_id' => $requestId,
                    'error' => $dbError->getMessage()
                ]);
                return response()->json([
                    'success' => false,
                    'error' => 'Database connection error. Please try again later.',
                    'code' => 'DATABASE_ERROR'
                ], 503);
            }

            // Guard: Ensure request is a single object, not an array of registrations
            $allData = $request->all();
            if (is_array($allData) && isset($allData[0]) && is_array($allData[0])) {
                \Log::warning('Batch registration attempt received', [
                    'request_id' => $requestId,
                    'received_count' => count($allData)
                ]);
                return response()->json([
                    'success' => false,
                    'error' => 'Invalid request format: Batch registration not supported. Send one registration at a time.',
                    'code' => 'INVALID_REQUEST_FORMAT',
                    'expected' => 'Single object with companyName, email, category, etc.',
                    'received' => 'Array of objects'
                ], 422);
            }

            // Get and guard form fields - support both camelCase and snake_case
            $companyName = trim($request->input('companyName') ?? $request->input('company_name') ?? '');
            $category = trim($request->input('category') ?? '');
            $categoryOtherRaw = $request->input('categoryOther', $request->input('category_other'));
            $categoryOther = is_string($categoryOtherRaw) ? trim($categoryOtherRaw) : '';
            if ($categoryOther === '') {
                $categoryOther = null;
            } elseif (strlen($categoryOther) > 500) {
                $categoryOther = substr($categoryOther, 0, 500);
            }
            // Only persist free-text when "Others" is selected (ignore stray input for other categories).
            if (strcasecmp($category, VendorCategory::OTHERS->value) !== 0) {
                $categoryOther = null;
            }
            $phone = trim($request->input('phone') ?? '');
            $address = trim($request->input('address') ?? '');
            $taxId = trim($request->input('taxId') ?? $request->input('tax_id') ?? '');
            $contactPerson = trim($request->input('contactPerson') ?? $request->input('contact_person') ?? '');

            // DEBUG: Log all possible ways to access email
            \Log::info('Email access debugging', [
                'request_id' => $requestId,
                'input_email' => $request->input('email'),
                'get_email' => $request->get('email'),
                'email_direct' => $request->email,
                'post_email' => $request->post('email'),
                'all_data' => $request->all(),
                'raw_body_length' => strlen($request->getContent()),
            ]);

            // Guard: Email must be present and valid
            $rawEmail = $request->input('email') ?? $request->get('email') ?? $request->post('email');
            if (empty($rawEmail)) {
                \Log::warning('Email is missing from registration request', [
                    'request_id' => $requestId,
                    'tried_input' => $request->input('email'),
                    'tried_get' => $request->get('email'),
                    'tried_post' => $request->post('email'),
                ]);
                return response()->json([
                    'success' => false,
                    'error' => 'Email is required for registration',
                    'code' => 'MISSING_EMAIL'
                ], 422);
            }

            // Normalize email (trim and lowercase) for consistent checking
            $email = strtolower(trim($rawEmail));

            \Log::info('Email normalized', [
                'request_id' => $requestId,
                'email' => $email
            ]);

            // Check if registration with this email already exists (case-insensitive)
            try {
                $existingRegistration = VendorRegistration::whereRaw('LOWER(email) = ?', [strtolower($email)])->first();

                if ($existingRegistration) {
                    // Guard: Check if status is valid
                    $status = strtolower(trim($existingRegistration->status ?? 'pending'));

                    if ($status === 'pending') {
                        \Log::info('Existing pending registration found', [
                            'request_id' => $requestId,
                            'email' => $email,
                            'registration_id' => $existingRegistration->id
                        ]);
                        return response()->json([
                            'success' => true,
                            'message' => 'Vendor registration already submitted and pending approval',
                            'registration' => [
                                'id' => $existingRegistration->id,
                                'companyName' => $existingRegistration->company_name,
                                'status' => $existingRegistration->status,
                            ]
                        ], 200);
                    }

                    // If it's approved or rejected, return appropriate message
                    $message = ($status === 'approved')
                        ? 'A vendor registration with this email has already been approved.'
                        : 'A vendor registration with this email already exists.';

                    \Log::warning('Duplicate registration attempt', [
                        'request_id' => $requestId,
                        'email' => $email,
                        'status' => $status
                    ]);

                    return response()->json([
                        'success' => false,
                        'error' => $message,
                        'code' => 'DUPLICATE_EMAIL'
                    ], 422);
                }
            } catch (\Exception $e) {
                \Log::error('Error checking for existing registration', [
                    'request_id' => $requestId,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString()
                ]);
                return response()->json([
                    'success' => false,
                    'error' => 'Error during registration check. Please try again.',
                    'code' => 'REGISTRATION_CHECK_ERROR'
                ], 500);
            }

            // Financial and country fields (optional, from FormData snake_case)
            $bankName = trim($request->input('bank_name') ?? '');
            $accountNumber = $request->input('account_number'); // Don't trim - sensitive data
            $accountName = trim($request->input('account_name') ?? '');
            $currency = trim($request->input('currency') ?? '');
            // Accept country in any of these keys: financial_country_code, country_code, countryCode
            $financialCountryCode = trim(
                $request->input('financial_country_code')
                ?? $request->input('country_code')
                ?? $request->input('countryCode')
                ?? ''
            );

            // Business profile fields (accept both camelCase and snake_case from the form)
            $rawAnnualRevenue = $request->input('annualRevenue', $request->input('annual_revenue'));
            $rawNumberOfEmployees = $request->input('numberOfEmployees', $request->input('number_of_employees'));
            $rawYearEstablished = $request->input('yearEstablished', $request->input('year_established'));
            $rawWebsite = trim((string) ($request->input('website') ?? ''));

            // Annual revenue is stored as a string (ranges, currency text, bands, etc.)
            $annualRevenue = null;
            if ($rawAnnualRevenue !== null && trim((string) $rawAnnualRevenue) !== '') {
                $annualRevenue = trim((string) $rawAnnualRevenue);
            }

            // Number of employees may be a numeric string or a range like "11-50"; keep as string
            $numberOfEmployees = null;
            if ($rawNumberOfEmployees !== null && trim((string) $rawNumberOfEmployees) !== '') {
                $numberOfEmployees = trim((string) $rawNumberOfEmployees);
            }

            // Year established must be a 4-digit year
            $yearEstablished = null;
            if ($rawYearEstablished !== null && $rawYearEstablished !== '') {
                $yearInt = (int) preg_replace('/[^0-9]/', '', (string) $rawYearEstablished);
                if ($yearInt >= 1800 && $yearInt <= (int) date('Y')) {
                    $yearEstablished = $yearInt;
                }
            }

            $website = $rawWebsite === '' ? null : $rawWebsite;

            \Log::info('Vendor registration business profile fields parsed', [
                'request_id' => $requestId,
                'annual_revenue_raw' => $rawAnnualRevenue,
                'annual_revenue' => $annualRevenue,
                'number_of_employees_raw' => $rawNumberOfEmployees,
                'number_of_employees' => $numberOfEmployees,
                'year_established_raw' => $rawYearEstablished,
                'year_established' => $yearEstablished,
                'website' => $website,
            ]);

            // Prepare validation data with normalized email
            $validationData = [
                'companyName' => $companyName,
                'category' => $category,
                'category_other' => $categoryOther,
                'email' => $email,
                'phone' => $phone,
                'address' => $address,
                'taxId' => $taxId,
                'contactPerson' => $contactPerson,
                'bank_name' => empty($bankName) ? null : $bankName,
                'account_number' => $accountNumber,
                'account_name' => empty($accountName) ? null : $accountName,
                'currency' => empty($currency) ? null : $currency,
                'financial_country_code' => empty($financialCountryCode) ? null : $financialCountryCode,
                'annual_revenue' => $annualRevenue,
                'number_of_employees' => $numberOfEmployees,
                'year_established' => $yearEstablished,
                'website' => $website,
            ];

            // Validate input data
            $validator = Validator::make($validationData, [
                'companyName' => 'required|string|max:255',
                'category' => 'required|string|max:255',
                'category_other' => 'nullable|string|max:500',
                'email' => 'required|email',
                'phone' => 'nullable|string|max:20',
                'address' => 'nullable|string|max:1000',
                'taxId' => 'nullable|string|max:255',
                'contactPerson' => 'nullable|string|max:255',
                'documents' => 'nullable|array',
                'documents.*' => 'file|max:10240', // Max 10MB per file
                'bank_name' => 'nullable|string|max:255',
                'account_number' => 'nullable|string|max:64',
                'account_name' => 'nullable|string|max:255',
                'currency' => 'nullable|string|size:3',
                'financial_country_code' => 'nullable|string|size:2',
                'annual_revenue' => 'nullable|string|max:255',
                'number_of_employees' => 'nullable|string|max:50',
                'year_established' => 'nullable|integer|min:1800|max:' . date('Y'),
                'website' => 'nullable|url|max:255',
            ]);

            if ($validator->fails()) {
                \Log::warning('Validation failed', [
                    'request_id' => $requestId,
                    'errors' => $validator->errors()->toArray()
                ]);
                return response()->json([
                    'success' => false,
                    'error' => 'Validation failed',
                    'errors' => $validator->errors(),
                    'code' => 'VALIDATION_ERROR'
                ], 422);
            }

            \Log::info('Validation passed, creating registration', [
                'request_id' => $requestId,
                'company_name' => $companyName,
                'category' => $category,
                'email' => $email,
                'has_financial' => !empty($bankName) || !empty($accountNumber) || !empty($accountName) || !empty($currency)
            ]);

            // Create the vendor registration with proper error handling
            try {
                $registrationPayload = [
                    'company_name' => $companyName,
                    'category' => $category,
                    'email' => $email,
                    'phone' => empty($phone) ? null : $phone,
                    'address' => empty($address) ? null : $address,
                    'country_code' => empty($financialCountryCode) ? null : $financialCountryCode,
                    'bank_name' => empty($bankName) ? null : $bankName,
                    'account_number' => $accountNumber,
                    'account_name' => empty($accountName) ? null : $accountName,
                    'annual_revenue' => $annualRevenue,
                    'number_of_employees' => $numberOfEmployees,
                    'year_established' => $yearEstablished,
                    'currency' => empty($currency) ? null : $currency,
                    'tax_id' => empty($taxId) ? null : $taxId,
                    'contact_person' => empty($contactPerson) ? null : $contactPerson,
                    'website' => $website,
                    'status' => VendorRegistration::STATUS_PENDING,
                ];
                if (\Illuminate\Support\Facades\Schema::hasColumn('vendor_registrations', 'category_other')) {
                    $registrationPayload['category_other'] = $categoryOther;
                }

                $registration = VendorRegistration::create($registrationPayload);

                \Log::info('Registration created successfully', [
                    'request_id' => $requestId,
                    'registration_id' => $registration->id ?? 'unknown',
                    'elapsed_time' => round(microtime(true) - $startTime, 3) . 's'
                ]);
            } catch (\Exception $e) {
                \Log::error('Error creating vendor registration', [
                    'request_id' => $requestId,
                    'error' => $e->getMessage(),
                    'code' => $e->getCode(),
                    'trace' => $e->getTraceAsString()
                ]);
                return response()->json([
                    'success' => false,
                    'error' => 'Failed to create registration. Please try again.',
                    'code' => 'REGISTRATION_CREATION_ERROR',
                    'message' => config('app.debug') ? $e->getMessage() : null
                ], 500);
            }

            // Guard: Check if registration was created properly
            if (!$registration || !isset($registration->id)) {
                \Log::error('Registration created but ID is missing', [
                    'request_id' => $requestId,
                    'registration' => $registration
                ]);
                return response()->json([
                    'success' => false,
                    'error' => 'Registration created but ID is missing',
                    'code' => 'INVALID_REGISTRATION_ID'
                ], 500);
            }

            // Handle document uploads if provided
            $documentCount = 0;
            if ($request->hasFile('documents')) {
                try {
                    $documents = $request->file('documents');

                    // Guard: Normalize to array
                    if (!is_array($documents)) {
                        $documents = [$documents];
                    }

                    // Filter out null values and invalid documents
                    $documents = array_filter($documents, function($doc) {
                        return $doc !== null && $doc !== '';
                    });

                    if (!empty($documents)) {
                        \Log::info('Processing document uploads', [
                            'request_id' => $requestId,
                            'registration_id' => $registration->id,
                            'document_count' => count($documents)
                        ]);

                        $documentService->storeDocuments($registration, $documents);
                        $documentCount = count($documents);

                        \Log::info('Documents stored successfully', [
                            'request_id' => $requestId,
                            'registration_id' => $registration->id,
                            'document_count' => $documentCount
                        ]);
                    }
                } catch (\Exception $e) {
                    \Log::error('Error storing vendor documents', [
                        'request_id' => $requestId,
                        'registration_id' => $registration->id,
                        'error' => $e->getMessage(),
                        'trace' => $e->getTraceAsString()
                    ]);
                    // Continue with registration even if documents fail
                }
            }

            // Send notification to procurement managers
            try {
                if (isset($this->notificationService)) {
                    $this->notificationService->notifyVendorRegistration($registration);
                }
            } catch (\Exception $e) {
                \Log::error('Error sending vendor registration notification', [
                    'request_id' => $requestId,
                    'registration_id' => $registration->id,
                    'error' => $e->getMessage()
                ]);
                // Continue - notification failure shouldn't block registration
            }

          // Prepare response
            $response = [
                'success' => true,
                'message' => 'Vendor registration submitted successfully',
                'registration' => [
                    'id' => $registration->id,
                    'companyName' => $registration->company_name,
                    'status' => $registration->status,
                    'documentCount' => $documentCount,
                ]
            ];

            // Log BEFORE returning to ensure timing is captured without interfering with the response stream
            \Log::info('Vendor registration completed successfully', [
                'request_id' => $requestId ?? 'N/A',
                'registration_id' => $registration->id,
                'total_time' => isset($startTime) ? (round(microtime(true) - $startTime, 3) . 's') : '0s'
            ]);

            // Explicitly clear any existing output buffers to prevent "empty response" errors
            if (ob_get_length()) ob_clean();

            return response()->json($response, 201);

        } catch (\Throwable $e) {
            \Log::error('Unexpected error during vendor registration', [
                'request_id' => $requestId,
                'error' => $e->getMessage(),
                'code' => $e->getCode(),
                'trace' => $e->getTraceAsString(),
                'elapsed_time' => round(microtime(true) - $startTime, 3) . 's'
            ]);

            return response()->json([
                'success' => false,
                'error' => 'An unexpected error occurred during registration. Please try again or contact support.',
                'code' => 'UNEXPECTED_ERROR',
                'message' => config('app.debug') ? $e->getMessage() : null,
                'request_id' => $requestId
            ], 500);
        }
    }
    /**
     * Get all vendor registrations (procurement_manager and supply_chain_director only)
     */
    public function registrations(Request $request)
    {
        $user = $request->user();

        $allowedRoles = [
            'procurement_manager',
            'supply_chain_director',
            'supply_chain',
            'executive',
            'chairman',
            'admin'
        ];

        if (!in_array($user->scmRole(), $allowedRoles)) {
            return response()->json([
                'success' => false,
                'error' => 'Insufficient permissions',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        $query = VendorRegistration::with([
            'vendor:id,vendor_id,name',
            'approver:id,name',
        ]);

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        $perPage = $this->resolvePerPage($request);
        $paginator = $query->orderBy('created_at', 'desc')->paginate($perPage);

        $mappedRegistrations = collect($paginator->items())->map(function ($registration) {
            return [
                'id' => (string) $registration->id,
                'companyName' => $registration->company_name,
                'category' => $registration->category,
                'categoryDisplay' => VendorCategoryDisplay::format($registration->category, $registration->category_other),
                'categoryOther' => $registration->category_other,
                'category_other' => $registration->category_other,
                'email' => $registration->email,
                'phone' => $registration->phone,
                'address' => $registration->address,
                'taxId' => $registration->tax_id,
                'contactPerson' => $registration->contact_person,
                'status' => $registration->status,
                'submittedDate' => optional($registration->created_at)?->toIso8601String(),
                'reviewedDate' => optional($registration->approved_at)?->toIso8601String(),
                'reviewedBy' => $registration->approver->name ?? null,
                'reviewNotes' => $registration->approval_remarks,
            ];
        })->values()->all();

        return response()->json($this->paginatedJsonResponse($paginator, $mappedRegistrations));
    }

    /**
     * Get a single vendor registration by ID
     */
    public function getRegistration(Request $request, $id)
    {
        $user = $request->user();

        // Check permission - allow procurement manager, supply chain director, and executive-level roles
        $allowedRoles = [
            'procurement_manager',
            'supply_chain_director',
            'supply_chain', // alias for supply_chain_director
            'executive',
            'chairman',
            'admin'
        ];

        if (!in_array($user->scmRole(), $allowedRoles)) {
            return response()->json([
                'success' => false,
                'error' => 'Insufficient permissions',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        $registration = VendorRegistration::with(['vendor', 'approver', 'registrationDocuments'])->find($id);

        if (!$registration) {
            return response()->json([
                'success' => false,
                'error' => 'Vendor registration not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        // Format documents with download URLs (DB rows + JSON fallback via model helper)
        $formattedDocuments = [];
        $documentService = app(VendorDocumentService::class);

        $documentRecords = collect($registration->getDocumentsMetadataList())->map(function ($doc) {
            return (object) $doc;
        });

        foreach ($documentRecords as $doc) {
            // Handle both Eloquent models and array/object data
            $docId = is_object($doc) && isset($doc->id) ? $doc->id : (is_array($doc) ? ($doc['id'] ?? null) : null);
            $filePath = is_object($doc) && isset($doc->file_path) ? $doc->file_path : (is_array($doc) ? ($doc['file_path'] ?? null) : null);
            $fileName = is_object($doc) && isset($doc->file_name) ? $doc->file_name : (is_array($doc) ? ($doc['file_name'] ?? 'Unknown') : 'Unknown');
            $fileType = is_object($doc) && isset($doc->file_type) ? $doc->file_type : (is_array($doc) ? ($doc['file_type'] ?? null) : null);
            $fileSize = is_object($doc) && isset($doc->file_size) ? $doc->file_size : (is_array($doc) ? ($doc['file_size'] ?? null) : null);
            $fileShareUrl = is_object($doc) && isset($doc->file_share_url) ? $doc->file_share_url : (is_array($doc) ? ($doc['file_share_url'] ?? null) : null);
            $uploadedAt = is_object($doc) && isset($doc->uploaded_at) ? $doc->uploaded_at : (is_array($doc) ? ($doc['uploaded_at'] ?? now()->toIso8601String()) : now()->toIso8601String());

            $fileUrl = null;

            if ($filePath && !$fileShareUrl) {
                try {
                    $fileUrl = $documentService->getDocumentUrl(
                        $filePath,
                        $docId,
                        $registration->id,
                        $registration->status === VendorRegistration::STATUS_APPROVED
                    );
                } catch (\Exception $e) {
                    \Log::warning("Failed to generate document URL for {$filePath}: " . $e->getMessage());
                    // Fallback to API download endpoint
                    if ($docId) {
                        $fileUrl = url("/api/vendors/registrations/{$registration->id}/documents/{$docId}/download");
                    }
                }
            } else if ($fileShareUrl) {
                // If we have a share URL (S3 or other storage), use it as the file URL
                $fileUrl = $fileShareUrl;
            } else if ($docId) {
                // Last resort: use download endpoint
                $fileUrl = url("/api/vendors/registrations/{$registration->id}/documents/{$docId}/download");
            }

            // Format uploaded_at
            $uploadedAtFormatted = $uploadedAt;
            if ($uploadedAt instanceof \Carbon\Carbon || $uploadedAt instanceof \DateTime) {
                $uploadedAtFormatted = $uploadedAt->toIso8601String();
            } elseif (is_string($uploadedAt)) {
                // Already a string, keep as is
            } else {
                $uploadedAtFormatted = now()->toIso8601String();
            }

            $formattedDocuments[] = [
                'id' => (string) ($docId ?? ''),
                'type' => $fileType,
                'fileName' => $fileName,
                'name' => $fileName,
                'filePath' => $filePath,
                'fileUrl' => $fileUrl,
                'file_url' => $fileUrl,
                'url' => $fileUrl,
                'file_share_url' => $fileShareUrl,
                'fileShareUrl' => $fileShareUrl, // Also include camelCase for frontend compatibility
                'fileSize' => $fileSize,
                'fileData' => $fileUrl,
                'uploadedAt' => $uploadedAtFormatted,
            ];
        }

        $mappedRegistration = [
            'id' => (string) $registration->id,
            'companyName' => $registration->company_name,
            'category' => $registration->category,
            'categoryDisplay' => VendorCategoryDisplay::format($registration->category, $registration->category_other),
            'categoryOther' => $registration->category_other,
            'category_other' => $registration->category_other,
            'email' => $registration->email,
            'phone' => $registration->phone,
            'address' => $registration->address,
            'taxId' => $registration->tax_id,
            'contactPerson' => $registration->contact_person,
            'status' => $registration->status,
            'rejectionReason' => $registration->rejection_reason,
            'approvalRemarks' => $registration->approval_remarks,
            'vendorId' => $registration->vendor ? $registration->vendor->vendor_id : null,
            'documents' => $formattedDocuments,
            'approvedBy' => $registration->approver ? [
                'id' => $registration->approver->id,
                'name' => $registration->approver->name,
                'email' => $registration->approver->email,
            ] : null,
            'approvedAt' => $registration->approved_at
                ? \Carbon\Carbon::parse($registration->approved_at)->toIso8601String()
                : null,
            'createdAt' => $registration->created_at
                ? \Carbon\Carbon::parse($registration->created_at)->toIso8601String()
                : null,
            'updatedAt' => $registration->updated_at
                ? \Carbon\Carbon::parse($registration->updated_at)->toIso8601String()
                : null,
            // Financial and country (masked account number for display)
            'countryCode' => $registration->country_code,
            'bankName' => $registration->bank_name,
            'accountNumber' => $this->maskAccountNumber($registration->account_number),
            'accountName' => $registration->account_name,
            'currency' => $registration->currency,
        ];

        return response()->json([
            'success' => true,
            'data' => $mappedRegistration,
        ]);
    }

    /**
     * backfill vendor Profiles
     */
    public function backfillProfiles()
    {
        $vendors = Vendor::whereNull('annual_revenue')->get();

        foreach ($vendors as $vendor) {
            $registration = \App\Models\VendorRegistration::where('vendor_id', $vendor->id)
                ->orderByDesc('id')
                ->first()
                ?? \App\Models\VendorRegistration::whereRaw('LOWER(email) = ?', [strtolower((string) $vendor->email)])
                    ->orderByDesc('id')
                    ->first();

            if (!$registration) continue;

            $vendor->update([
                'annual_revenue'      => $registration->annual_revenue,
                'number_of_employees' => $registration->number_of_employees,
                'year_established'    => $registration->year_established,
                'website'             => $registration->website,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Vendor profiles backfilled successfully',
        ]);
    }
    /**
     * Approve vendor registration (procurement_manager and supply_chain_director only)
     */
    public function approveRegistration(Request $request, $id, VendorApprovalService $approvalService)
    {
        Cache::flush(); // Clear vendor list cache on any mutation

        $user = $request->user();

        // Check permission - allow procurement manager, supply chain director, and executive-level roles
        $allowedRoles = [
            'procurement_manager',
            'supply_chain_director',
            'supply_chain', // alias for supply_chain_director
            'executive',
            'chairman',
            'admin'
        ];

        $hasAllowedRole =
            ($user->scmRole() !== null && in_array($user->scmRole(), $allowedRoles)) ||
            (method_exists($user, 'hasAnyRole') && $user->hasAnyRole($allowedRoles));

        if (!$hasAllowedRole) {
            return response()->json([
                'success' => false,
                'error' => 'Insufficient permissions',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        $registration = VendorRegistration::find($id);

        if (!$registration) {
            return response()->json([
                'success' => false,
                'error' => 'Registration not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        if ($registration->status !== VendorRegistration::STATUS_PENDING) {
            return response()->json([
                'success' => false,
                'error' => 'Registration is not in Pending status',
                'code' => 'VALIDATION_ERROR'
            ], 422);
        }

        $validator = Validator::make($request->all(), [
            'remarks' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR'
            ], 422);
        }

        try {
            // Use approval service to handle the complete approval process
            $result = $approvalService->approveVendor($registration, $user->id);

            // Update approval remarks if provided
            if ($request->has('remarks')) {
                $registration->update([
                    'approval_remarks' => $request->remarks,
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Vendor registration approved. User account created and email sent.',
                'vendor' => [
                    'id' => $result['vendor']->vendor_id,
                    'name' => $result['vendor']->name,
                    'status' => $result['vendor']->status,
                ],
                'user' => [
                    'id' => $result['user']->id,
                    'email' => $result['user']->email,
                ],
                'registration' => [
                    'id' => $registration->id,
                    'status' => $registration->status,
                ],
                'temporaryPassword' => $result['temporary_password'] ?? null,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'error' => 'Supplier identity requires review before approval.',
                'code' => 'SUPPLIER_REVIEW_REQUIRED',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Illuminate\Database\QueryException $e) {
            // Handle duplicate email error
            if ($e->getCode() === '23000' && strpos($e->getMessage(), 'Duplicate entry') !== false) {
                return response()->json([
                    'success' => false,
                    'error' => 'A user with this email already exists. The vendor may have already been approved.',
                    'code' => 'DUPLICATE_EMAIL'
                ], 422);
            }

            // Log the full error for debugging
            \Log::error('Vendor approval database error: ' . $e->getMessage(), [
                'registration_id' => $id,
                'user_id' => $user->id,
                'sql_state' => $e->getCode(),
                'trace' => $e->getTraceAsString()
            ]);

            // Return detailed error in non-production or if debug is enabled
            $errorMessage = config('app.debug') || config('app.env') !== 'production'
                ? $e->getMessage()
                : 'Database error during vendor approval. Please check the logs.';

            return response()->json([
                'success' => false,
                'error' => $errorMessage,
                'code' => 'DATABASE_ERROR',
                'sql_state' => $e->getCode(),
            ], 500);
        } catch (\Exception $e) {
            // Log the full error for debugging
            \Log::error('Vendor approval error: ' . $e->getMessage(), [
                'registration_id' => $id,
                'user_id' => $user->id,
                'trace' => $e->getTraceAsString()
            ]);

            // Return detailed error in non-production or if debug is enabled
            $errorMessage = config('app.debug') || config('app.env') !== 'production'
                ? $e->getMessage() . ' (File: ' . basename($e->getFile()) . ', Line: ' . $e->getLine() . ')'
                : ($e->getMessage() ?: 'An unexpected error occurred during vendor approval.');

            return response()->json([
                'success' => false,
                'error' => $errorMessage,
                'code' => 'APPROVAL_ERROR'
            ], 500);
        }
    }

    /**
     * Reject vendor registration (procurement_manager and supply_chain_director only)
     */
    public function rejectRegistration(Request $request, $id)
    {
        $user = $request->user();

        // Check permission - allow procurement manager, supply chain director, and executive-level roles
        $allowedRoles = [
            'procurement_manager',
            'supply_chain_director',
            'supply_chain', // alias for supply_chain_director
            'executive',
            'chairman',
            'admin'
        ];

        $hasAllowedRole =
            ($user->scmRole() !== null && in_array($user->scmRole(), $allowedRoles)) ||
            (method_exists($user, 'hasAnyRole') && $user->hasAnyRole($allowedRoles));

        if (!$hasAllowedRole) {
            return response()->json([
                'success' => false,
                'error' => 'Insufficient permissions',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        $registration = VendorRegistration::find($id);

        if (!$registration) {
            return response()->json([
                'success' => false,
                'error' => 'Registration not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        if ($registration->status !== VendorRegistration::STATUS_PENDING) {
            return response()->json([
                'success' => false,
                'error' => 'Registration is not in Pending status',
                'code' => 'VALIDATION_ERROR'
            ], 422);
        }

        $validator = Validator::make($request->all(), [
            'rejectionReason' => 'required|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR'
            ], 422);
        }

        // Update registration status
        $registration->update([
            'status' => VendorRegistration::STATUS_REJECTED,
            'rejection_reason' => $request->rejectionReason,
            'approved_by' => $user->id,
            'approved_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Vendor registration rejected',
            'registration' => [
                'id' => $registration->id,
                'status' => $registration->status,
                'rejectionReason' => $registration->rejection_reason,
            ]
        ]);
    }

    /**
     * Update vendor credentials (procurement_manager and supply_chain_director only)
     * Supports both manual password setting and automatic password reset
     */
    public function updateVendorCredentials(Request $request, $id)
    {
        $user = $request->user();

        // Check permission - allow procurement manager, supply chain director, and executive-level roles
        $allowedRoles = [
            'procurement_manager',
            'supply_chain_director',
            'supply_chain', // alias for supply_chain_director
            'executive',
            'chairman',
            'admin'
        ];

        if (!in_array($user->scmRole(), $allowedRoles)) {
            return response()->json([
                'success' => false,
                'error' => 'Insufficient permissions',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        // Find vendor by either primary key or vendor_id
        $vendor = $this->findVendor($id);

        if (!$vendor) {
            return response()->json([
                'success' => false,
                'error' => 'Vendor not found',
                'code' => 'NOT_FOUND',
                'debug' => [
                    'searchedId' => $id,
                    'searchedType' => is_numeric($id) ? 'numeric (tried both primary key and vendor_id)' : 'string (tried vendor_id only)'
                ]
            ], 404);
        }

        // Find the user account associated with this vendor
        $vendorUser = User::where('vendor_id', $vendor->id)->first();

        if (!$vendorUser) {
            return response()->json([
                'success' => false,
                'error' => 'Vendor user account not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        // Check if this is an automatic password reset request
        if ($request->boolean('resetPassword', false)) {
            // Generate random secure password (12 characters)
            $newPassword = Str::random(12);

            // Update password and force change on next login
            $vendorUser->update([
                'password' => Hash::make($newPassword),
                'must_change_password' => true,
                'password_changed_at' => null,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Vendor password has been reset. The vendor will be required to change this temporary password on next login.',
                'data' => [
                    'temporaryPassword' => $newPassword,
                ],
                'user' => [
                    'id' => $vendorUser->id,
                    'email' => $vendorUser->email,
                ]
            ]);
        }

        // Manual password setting (existing behavior)
        $validator = Validator::make($request->all(), [
            'newPassword' => 'required|string|min:8|confirmed',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR'
            ], 422);
        }

        // Update password and force change on next login
        $vendorUser->update([
            'password' => Hash::make($request->newPassword),
            'must_change_password' => true,
            'password_changed_at' => null,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Vendor credentials updated. Vendor will be required to change password on next login.',
            'user' => [
                'id' => $vendorUser->id,
                'email' => $vendorUser->email,
            ]
        ]);
    }

    /**
     * Update vendor profile (Procurement Manager / Supply Chain Director).
     * Persists the full edit payload from VendorProfileEditDialog — including company name.
     */
    public function adminUpdate(Request $request, string $uuid)
    {
        Cache::flush();

        $user = $request->user();
        $allowedRoles = [
            'procurement_manager',
            'supply_chain_director',
            'supply_chain',
            'admin',
        ];

        if (! in_array($user->scmRole(), $allowedRoles, true)) {
            return response()->json([
                'success' => false,
                'error' => 'Insufficient permissions',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        $vendor = $this->findVendor($uuid);
        if (! $vendor) {
            return response()->json([
                'success' => false,
                'error' => 'Vendor not found',
                'code' => 'NOT_FOUND',
            ], 404);
        }

        $pick = static function (Request $request, array $keys, bool $allowEmpty = false): mixed {
            foreach ($keys as $key) {
                if (! $request->exists($key)) {
                    continue;
                }
                $value = $request->input($key);
                if ($value === null) {
                    return null;
                }
                if (is_string($value)) {
                    $value = trim($value);
                    if ($value === '' && ! $allowEmpty) {
                        continue;
                    }
                }

                return $value;
            }

            return new \stdClass(); // sentinel: not provided
        };

        $update = [];

        $name = $pick($request, ['name', 'company_name', 'companyName']);
        if (! $name instanceof \stdClass && $name !== null && $name !== '') {
            $update['name'] = (string) $name;
        }

        $stringMap = [
            'contact_person' => ['contact_person', 'contactPerson'],
            'contact_person_title' => ['contact_person_title', 'contactPersonTitle'],
            'email' => ['email'],
            'phone' => ['phone'],
            'alternate_phone' => ['alternate_phone', 'alternatePhone'],
            'address' => ['address'],
            'city' => ['city'],
            'state' => ['state'],
            'postal_code' => ['postal_code', 'postalCode'],
            'tax_id' => ['tax_id', 'taxId'],
            'status' => ['status'],
            'annual_revenue' => ['annual_revenue', 'annualRevenue'],
            'number_of_employees' => ['number_of_employees', 'numberOfEmployees'],
            'bank_name' => ['bank_name', 'bankName'],
            'account_name' => ['account_name', 'accountName'],
            'account_number' => ['account_number', 'accountNumber'],
            'category_other' => ['category_other', 'categoryOther'],
            'notes' => ['notes'],
        ];

        foreach ($stringMap as $column => $aliases) {
            // category_other may be cleared intentionally when "Others" is deselected
            $allowEmpty = $column === 'category_other';
            $value = $pick($request, $aliases, $allowEmpty);
            if ($value instanceof \stdClass) {
                continue;
            }
            $update[$column] = $value === '' ? null : $value;
        }

        $country = $pick($request, ['country_code', 'country', 'countryCode']);
        if (! $country instanceof \stdClass) {
            $update['country_code'] = $country === '' ? null : $country;
        }

        if ($request->has('categories') && is_array($request->input('categories'))) {
            $labels = array_values(array_filter(array_map(
                static fn ($c) => is_string($c) ? trim($c) : '',
                $request->input('categories')
            )));
            $update['category'] = $labels === [] ? null : implode(', ', $labels);
        } else {
            $category = $pick($request, ['category']);
            if (! $category instanceof \stdClass) {
                $update['category'] = $category === '' ? null : $category;
            }
        }

        $year = $pick($request, ['year_established', 'yearEstablished']);
        if (! $year instanceof \stdClass) {
            $update['year_established'] = $year === null || $year === ''
                ? null
                : (int) $year;
        }

        $website = $pick($request, ['website'], true);
        if (! $website instanceof \stdClass) {
            if ($website === null || $website === '') {
                $update['website'] = null;
            } else {
                $w = (string) $website;
                if (! preg_match('#^https?://#i', $w)) {
                    $w = 'https://'.$w;
                }
                $update['website'] = $w;
            }
        }

        if ($update === []) {
            return response()->json([
                'success' => false,
                'error' => 'No valid fields provided to update',
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        $validator = Validator::make($update, [
            'name' => 'sometimes|string|max:255',
            'contact_person' => 'nullable|string|max:255',
            'contact_person_title' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'alternate_phone' => 'nullable|string|max:50',
            'address' => 'nullable|string|max:1000',
            'city' => 'nullable|string|max:120',
            'state' => 'nullable|string|max:120',
            'postal_code' => 'nullable|string|max:40',
            'country_code' => 'nullable|string|max:10',
            'tax_id' => 'nullable|string|max:100',
            'status' => 'nullable|string|max:50',
            'category' => 'nullable|string|max:1000',
            'category_other' => 'nullable|string|max:255',
            'annual_revenue' => 'nullable|string|max:100',
            'number_of_employees' => 'nullable|string|max:100',
            'year_established' => 'nullable|integer|min:1900|max:'.date('Y'),
            'website' => 'nullable|string|max:255',
            'bank_name' => 'nullable|string|max:255',
            'account_name' => 'nullable|string|max:255',
            'account_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:5000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        $vendor->update($validator->validated());

        // Keep registration display name in sync when company name changes.
        if (isset($update['name'])) {
            $vendor->registrations()->update(['company_name' => $update['name']]);
        }

        // Reconcile denormalized order counter with live PO count.
        $liveOrders = VendorPerformanceMetrics::countVendorPOs((int) $vendor->id);
        if ((int) ($vendor->total_orders ?? 0) !== $liveOrders) {
            $vendor->forceFill(['total_orders' => $liveOrders])->save();
            Cache::forget("vendor_po_count_{$vendor->id}");
        }

        $fresh = $vendor->fresh();

        return response()->json([
            'success' => true,
            'message' => 'Vendor profile updated successfully',
            'data' => [
                'id' => $fresh->vendor_id,
                'vendor_id' => $fresh->vendor_id,
                'name' => $fresh->name,
                'company_name' => $fresh->name,
                'companyName' => $fresh->name,
                'category' => $fresh->category,
                'category_other' => $fresh->category_other,
                'status' => $fresh->status,
                'email' => $fresh->email,
                'phone' => $fresh->phone,
                'alternate_phone' => $fresh->alternate_phone,
                'address' => $fresh->address,
                'city' => $fresh->city,
                'state' => $fresh->state,
                'postal_code' => $fresh->postal_code,
                'country' => $fresh->country_code,
                'country_code' => $fresh->country_code,
                'tax_id' => $fresh->tax_id,
                'contact_person' => $fresh->contact_person,
                'contact_person_title' => $fresh->contact_person_title,
                'annual_revenue' => $fresh->annual_revenue,
                'number_of_employees' => $fresh->number_of_employees,
                'year_established' => $fresh->year_established,
                'website' => $fresh->website,
                'bank_name' => $fresh->bank_name,
                'account_name' => $fresh->account_name,
                'account_number' => $fresh->account_number,
                'total_orders' => (int) ($fresh->total_orders ?? 0),
                'performance' => VendorPerformanceMetrics::forVendor((int) $fresh->id),
            ],
        ]);
    }

    /**
     * @return list<string>
     */
    private function vendorDeletionRoles(): array
    {
        return [
            'procurement_manager',
            'supply_chain_director',
            'supply_chain',
            'executive',
            'chairman',
            'admin',
        ];
    }

    private function userCanDeleteVendors(?User $user): bool
    {
        return $user !== null && in_array($user->scmRole(), $this->vendorDeletionRoles(), true);
    }

    /**
     * @return array<string, mixed>|null Blocker payload when deletion is not allowed.
     */
    private function vendorDeletionBlocker(Vendor $vendor): ?array
    {
        $activeQuotations = $vendor->quotations()
            ->whereIn('status', ['Pending', 'Approved'])
            ->count();

        if ($activeQuotations > 0) {
            return [
                'error' => 'Cannot delete vendor with active quotations. Please complete or reject all pending quotations first.',
                'code' => 'VENDOR_HAS_ACTIVE_QUOTATIONS',
                'activeQuotations' => $activeQuotations,
            ];
        }

        return null;
    }

    /**
     * @return array{vendorId: string, vendorName: string}
     */
    private function deleteVendorRecord(Vendor $vendor): array
    {
        $vendorUser = User::where('vendor_id', $vendor->id)->first();
        if ($vendorUser) {
            $vendorUser->tokens()->delete();
            $vendorUser->delete();
        }

        $vendorName = $vendor->name;
        $vendorId = $vendor->vendor_id;
        $vendor->delete();

        return [
            'vendorId' => $vendorId,
            'vendorName' => $vendorName,
        ];
    }

    /**
     * Delete a vendor
     */
    public function destroy(Request $request, $id)
    {
        Cache::flush(); // Clear vendor list cache on any mutation

        $user = $request->user();

        if (! $this->userCanDeleteVendors($user)) {
            return response()->json([
                'success' => false,
                'error' => 'Insufficient permissions',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        $vendor = $this->findVendor($id);

        if (! $vendor) {
            return response()->json([
                'success' => false,
                'error' => 'Vendor not found',
                'code' => 'NOT_FOUND',
                'debug' => [
                    'searchedId' => $id,
                    'searchedType' => is_numeric($id) ? 'numeric (tried both primary key and vendor_id)' : 'string (tried vendor_id only)',
                ],
            ], 404);
        }

        $blocker = $this->vendorDeletionBlocker($vendor);
        if ($blocker !== null) {
            return response()->json([
                'success' => false,
                ...$blocker,
            ], 422);
        }

        $deleted = $this->deleteVendorRecord($vendor);

        return response()->json([
            'success' => true,
            'message' => "Vendor '{$deleted['vendorName']}' has been successfully deleted.",
            'data' => $deleted,
        ]);
    }

    /**
     * Delete multiple vendors in one request.
     */
    public function bulkDestroy(Request $request)
    {
        Cache::flush(); // Clear vendor list cache on any mutation

        $user = $request->user();

        if (! $this->userCanDeleteVendors($user)) {
            return response()->json([
                'success' => false,
                'error' => 'Insufficient permissions',
                'code' => 'FORBIDDEN',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'ids' => 'required|array|min:1|max:100',
            'ids.*' => 'required|string|max:32',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR',
            ], 422);
        }

        $deleted = [];
        $failed = [];
        $seen = [];

        foreach ($request->input('ids') as $id) {
            $id = trim((string) $id);
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;

            $vendor = $this->findVendor($id);
            if (! $vendor) {
                $failed[] = [
                    'vendorId' => $id,
                    'error' => 'Vendor not found',
                    'code' => 'NOT_FOUND',
                ];

                continue;
            }

            $blocker = $this->vendorDeletionBlocker($vendor);
            if ($blocker !== null) {
                $failed[] = [
                    'vendorId' => $vendor->vendor_id,
                    'vendorName' => $vendor->name,
                    ...$blocker,
                ];

                continue;
            }

            $deleted[] = $this->deleteVendorRecord($vendor);
        }

        $allSucceeded = $failed === [] && $deleted !== [];

        return response()->json([
            'success' => $allSucceeded,
            'message' => $allSucceeded
                ? count($deleted).' vendor(s) deleted successfully.'
                : (count($deleted) > 0
                    ? count($deleted).' deleted, '.count($failed).' failed.'
                    : 'No vendors were deleted.'),
            'data' => [
                'deleted' => $deleted,
                'failed' => $failed,
            ],
        ], $allSucceeded ? 200 : (count($deleted) > 0 ? 207 : 422));
    }

    /**
     * Download a vendor registration document
     */
    public function downloadDocument(Request $request, $registrationId, $documentId, VendorDocumentService $documentService)
    {
        $user = $request->user();

        // Check permission - allow procurement manager, supply chain director, and executive-level roles
        $allowedRoles = [
            'procurement_manager',
            'supply_chain_director',
            'supply_chain', // alias for supply_chain_director
            'executive',
            'chairman',
            'admin'
        ];

        if (!in_array($user->scmRole(), $allowedRoles)) {
            return response()->json([
                'success' => false,
                'error' => 'Insufficient permissions',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        // Verify registration exists
        $registration = VendorRegistration::find($registrationId);
        if (!$registration) {
            return response()->json([
                'success' => false,
                'error' => 'Vendor registration not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        // Find the document
        $document = VendorRegistrationDocument::where('id', $documentId)
            ->where('vendor_registration_id', $registrationId)
            ->first();

        if (!$document) {
            return response()->json([
                'success' => false,
                'error' => 'Document not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        // Check if document has expired
        if ($document->expiryDate && \Carbon\Carbon::parse($document->expiryDate)->isPast()) {
            return response()->json([
                'success' => false,
                'error' => 'Document has expired and cannot be downloaded',
                'code' => 'DOCUMENT_EXPIRED',
                'expiry_date' => $document->expiryDate
            ], 410); // 410 Gone status
        }

        // Check if document status is marked as Expired
        if ($document->status === 'Expired') {
            return response()->json([
                'success' => false,
                'error' => 'Document is no longer available',
                'code' => 'DOCUMENT_EXPIRED',
                'expiry_date' => $document->expiryDate
            ], 410); // 410 Gone status
        }

        // Check if document has a share URL (S3 temporary URL or other)
        if ($document->file_share_url) {
            // Redirect to share URL for download
            return redirect($document->file_share_url);
        }

        // Get document content from S3/local storage
        $content = $documentService->getDocumentContent($document);

        if ($content === false) {
            return response()->json([
                'success' => false,
                'error' => 'Document file not found in storage.',
                'code' => 'FILE_NOT_FOUND',
                'has_share_url' => !empty($document->file_share_url),
                'share_url' => $document->file_share_url
            ], 404);
        }

        // Determine content type from file extension if not set
        $contentType = $document->file_type;
        if (!$contentType) {
            $extension = strtolower(pathinfo($document->file_name, PATHINFO_EXTENSION));
            $mimeTypes = [
                'pdf' => 'application/pdf',
                'doc' => 'application/msword',
                'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'xls' => 'application/vnd.ms-excel',
                'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'jpg' => 'image/jpeg',
                'jpeg' => 'image/jpeg',
                'png' => 'image/png',
                'gif' => 'image/gif',
                'txt' => 'text/plain',
                'zip' => 'application/zip',
                'rar' => 'application/x-rar-compressed',
            ];
            $contentType = $mimeTypes[$extension] ?? 'application/octet-stream';
        }

        // Return file as download
        return response($content)
            ->header('Content-Type', $contentType)
            ->header('Content-Disposition', 'attachment; filename="' . $document->file_name . '"')
            ->header('Content-Length', strlen($content));
    }

    /**
     * Add rating/comment to vendor
     */
    public function addRating(Request $request, $id)
    {
        $user = $request->user();

        // Validate input
        $validator = Validator::make($request->all(), [
            'rating' => 'required|numeric|min:1|max:5',
            'comment' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR'
            ], 422);
        }

        // Find vendor
        $vendor = $this->findVendor($id);

        if (!$vendor) {
            return response()->json([
                'success' => false,
                'error' => 'Vendor not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        // Create rating
        $rating = VendorRating::create([
            'vendor_id' => $vendor->id,
            'user_id' => $user->id,
            'rating' => $request->rating,
            'comment' => $request->comment,
        ]);

        // Recalculate vendor average rating
        $this->updateVendorAverageRating($vendor);

        // Get all ratings with user info
        $ratings = VendorRating::where('vendor_id', $vendor->id)
            ->with('user')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function($r) {
                return [
                    'id' => $r->id,
                    'comment' => $r->comment,
                    'rating' => (float) $r->rating,
                    'createdAt' => $r->created_at
                        ? \Carbon\Carbon::parse($r->created_at)->toIso8601String()
                        : null,
                    'createdBy' => [
                        'id' => $r->user->id,
                        'name' => $r->user->name,
                        'email' => $r->user->email,
                    ],
                ];
            });

        return response()->json([
            'success' => true,
            'message' => 'Rating added successfully',
            'rating' => (float) $vendor->fresh()->rating,
            'comments' => $ratings,
        ]);
    }

    /**
     * Get vendor comments/ratings
     */
    public function getComments($id)
    {
        // Find vendor
        $vendor = $this->findVendor($id);

        if (!$vendor) {
            return response()->json([
                'success' => false,
                'error' => 'Vendor not found',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        // Get all ratings with user info
        $comments = VendorRating::where('vendor_id', $vendor->id)
            ->with('user')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function($r) {
                return [
                    'id' => $r->id,
                    'comment' => $r->comment,
                    'rating' => (float) $r->rating,
                    'createdAt' => $r->created_at
                        ? \Carbon\Carbon::parse($r->created_at)->toIso8601String()
                        : null,
                    'createdBy' => [
                        'id' => $r->user->id,
                        'name' => $r->user->name,
                        'email' => $r->user->email,
                    ],
                ];
            });

        return response()->json([
            'success' => true,
            'data' => $comments,
            'vendorRating' => (float) ($vendor->rating ?? 0),
            'totalComments' => $comments->count(),
        ]);
    }

    /**
     * Update vendor average rating
     */
    private function updateVendorAverageRating(Vendor $vendor): void
    {
        $avgRating = VendorRating::where('vendor_id', $vendor->id)
            ->avg('rating');

        $vendor->update([
            'rating' => $avgRating ? round($avgRating, 2) : 0,
        ]);
    }

    /**
     * Get quotations for the logged-in vendor (vendor-specific endpoint)
     */
    public function getVendorQuotations(Request $request)
    {
        $user = $request->user();

        // Verify user is a vendor - check both direct role field and Spatie roles
        $isVendor = false;
        if ($user->scmRole() === 'vendor') {
            $isVendor = true;
        } elseif (method_exists($user, 'hasRole') && $user->hasRole('vendor')) {
            $isVendor = true;
        }

        if (!$isVendor) {
            return response()->json([
                'success' => false,
                'error' => 'Only vendors can access this endpoint',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        // Get vendor from authenticated user - try multiple methods
        $vendor = null;

        // Method 1: Try vendor relationship
        if ($user->vendor_id && method_exists($user, 'vendor')) {
            $vendor = $user->vendor;
        }

        // Method 2: Find vendor by vendor_id if relationship didn't work
        if (!$vendor && $user->vendor_id) {
            $vendor = Vendor::find($user->vendor_id);
        }

        // Method 3: Try finding vendor by email as last resort
        if (!$vendor) {
            $vendor = Vendor::where('email', $user->email)->first();
        }

        if (!$vendor) {
            return response()->json([
                'success' => false,
                'error' => 'Vendor profile not found. Please ensure your account is linked to a vendor.',
                'code' => 'NOT_FOUND'
            ], 404);
        }

        // Build query for quotations - list view only needs RFQ/MRF identifiers for titles
        $query = Quotation::where('vendor_id', $vendor->id)
            ->select([
                'id', 'quotation_id', 'quote_number', 'rfq_id', 'vendor_id', 'vendor_name',
                'price', 'total_amount', 'currency', 'delivery_days', 'delivery_date',
                'payment_terms', 'validity_days', 'warranty_period', 'notes', 'status',
                'review_status', 'rejection_reason', 'revision_notes', 'approval_remarks',
                'attachments', 'created_at', 'updated_at',
            ])
            ->with([
                'rfq:id,rfq_id,mrf_id,title',
                'rfq.mrf:id,mrf_id,title',
                'approver:id,name',
            ]);

        // Filter by status if provided
        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        // Filter by RFQ ID if provided
        if ($request->has('rfqId')) {
            $rfq = \App\Models\RFQ::where('rfq_id', $request->rfqId)->first();
            if ($rfq) {
                $query->where('rfq_id', $rfq->id);
            }
        }

        // Order by most recent first
        $perPage = $this->resolvePerPage($request);
        $paginator = $query->orderBy('created_at', 'desc')->paginate($perPage);

        // Format quotations for response
        $formattedQuotations = collect($paginator->items())->map(function($quotation) use ($vendor) {
            // Safely format dates to prevent time errors
            $formatDate = function($date) {
                if (!$date) {
                    return null;
                }
                try {
                    if ($date instanceof \Carbon\Carbon || $date instanceof \DateTime) {
                        return $date->toIso8601String();
                    }
                    return null;
                } catch (\Exception $e) {
                    \Log::warning("Date formatting error: " . $e->getMessage());
                    return null;
                }
            };

            $formatDateOnly = function($date) {
                if (!$date) {
                    return null;
                }
                try {
                    if ($date instanceof \Carbon\Carbon || $date instanceof \DateTime) {
                        return $date->format('Y-m-d');
                    }
                    return null;
                } catch (\Exception $e) {
                    \Log::warning("Date formatting error: " . $e->getMessage());
                    return null;
                }
            };

            return [
                'id' => $quotation->quotation_id,
                'quoteNumber' => $quotation->quote_number,
                'rfqId' => $quotation->rfq ? $quotation->rfq->rfq_id : null,
                'rfqTitle' => $quotation->rfq ? $quotation->rfq->getDisplayTitle() : 'Unknown RFQ',
                'mrfId' => $quotation->rfq && $quotation->rfq->mrf ? $quotation->rfq->mrf->mrf_id : null,
                'mrfTitle' => $quotation->rfq && $quotation->rfq->mrf ? $quotation->rfq->mrf->title : null,
                'vendorId' => $vendor->vendor_id,
                'vendorName' => $quotation->vendor_name,
                'price' => (float) $quotation->price,
                'totalAmount' => (float) $quotation->total_amount,
                'currency' => $quotation->currency ?? 'NGN',
                'deliveryDays' => $quotation->delivery_days ?? null,
                'deliveryDate' => $formatDateOnly($quotation->delivery_date),
                'paymentTerms' => $quotation->payment_terms ?? null,
                'validityDays' => $quotation->validity_days,
                'warrantyPeriod' => $quotation->warranty_period,
                'notes' => $quotation->notes,
                'status' => $quotation->status,
                'reviewStatus' => $quotation->review_status ?? 'pending',
                'rejectionReason' => $quotation->rejection_reason,
                'revisionNotes' => $quotation->revision_notes,
                'approvalRemarks' => $quotation->approval_remarks,
                'attachments' => app(QuotationAttachmentService::class)->hydrateAttachments((function($attachments) {
                    if ($attachments === null || $attachments === '' || $attachments === []) {
                        return [];
                    }

                    if (is_string($attachments)) {
                        return [$attachments];
                    }

                    if (!is_array($attachments)) {
                        return [];
                    }

                    $isAssoc = array_keys($attachments) !== range(0, count($attachments) - 1);
                    if ($isAssoc) {
                        return [$attachments];
                    }

                    $out = [];
                    foreach ($attachments as $a) {
                        if ($a === null || $a === '') {
                            continue;
                        }

                        if (is_string($a)) {
                            $out[] = $a;
                            continue;
                        }

                        if (!is_array($a)) {
                            continue;
                        }

                        $aIsAssoc = array_keys($a) !== range(0, count($a) - 1);
                        if ($aIsAssoc) {
                            $out[] = $a;
                            continue;
                        }

                        foreach ($a as $inner) {
                            if ($inner !== null && $inner !== '') {
                                $out[] = $inner;
                            }
                        }
                    }

                    return array_values($out);
                })($quotation->attachments)),
                'submittedAt' => $formatDate($quotation->submitted_at),
                'reviewedAt' => $formatDate($quotation->reviewed_at),
                'approvedAt' => $formatDate($quotation->approved_at),
                'approvedBy' => $quotation->approver ? [
                    'id' => $quotation->approver->id,
                    'name' => $quotation->approver->name,
                    'email' => $quotation->approver->email,
                ] : null,
                'createdAt' => $formatDate($quotation->created_at) ?? ($quotation->created_at ? $quotation->created_at : null),
                'updatedAt' => $formatDate($quotation->updated_at) ?? ($quotation->updated_at ? $quotation->updated_at : null),
            ];
        })->values()->all();

        return response()->json(array_merge(
            $this->paginatedJsonResponse($paginator, $formattedQuotations),
            [
                'count' => $paginator->total(),
                'vendor' => [
                    'id' => $vendor->vendor_id,
                    'name' => $vendor->name,
                ],
            ],
        ));
    }

    /**
     * Send vendor invitation email
     */
    public function inviteVendor(Request $request)
    {
        $user = $request->user();

        // Check permissions - only procurement managers and higher
        $allowedRoles = [
            'procurement_manager',
            'supply_chain_director',
            'supply_chain',
            'executive',
            'chairman',
            'admin',
        ];

        if (!in_array($user->scmRole(), $allowedRoles)) {
            return response()->json([
                'success' => false,
                'error' => 'Insufficient permissions to invite vendors',
                'code' => 'FORBIDDEN'
            ], 403);
        }

        // Normalize input — frontend sends camelCase; API docs use snake_case
        $companyName = trim($request->input('companyName') ?? $request->input('company_name') ?? '');
        $email = strtolower(trim(
            $request->input('email')
            ?? $request->input('contactEmail')
            ?? $request->input('contact_email')
            ?? ''
        ));
        $category = trim($request->input('category') ?? '');
        $categoryOtherRaw = $request->input('categoryOther', $request->input('category_other'));
        $categoryOther = is_string($categoryOtherRaw) ? trim($categoryOtherRaw) : '';
        if ($categoryOther === '') {
            $categoryOther = null;
        }

        $validator = Validator::make([
            'email' => $email,
            'company_name' => $companyName,
            'category' => $category,
            'category_other' => $categoryOther,
        ], [
            'email' => 'required|email|max:255',
            'company_name' => 'required|string|max:255',
            'category' => 'required|string|max:255',
            'category_other' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR'
            ], 422);
        }

        // Normalize known categories to canonical casing; allow any non-empty string (matches registration).
        $resolvedCategory = VendorCategory::fromString($category);
        if ($resolvedCategory !== null) {
            $category = $resolvedCategory->value;
        }

        // Check if vendor already exists with this email
        $existingVendor = Vendor::whereRaw('LOWER(email) = ?', [$email])->first();
        if ($existingVendor) {
            return response()->json([
                'success' => false,
                'error' => 'A vendor with this email already exists',
                'code' => 'VENDOR_EXISTS'
            ], 409);
        }

        // Check if there's already a pending registration with this email
        $pendingRegistration = VendorRegistration::whereRaw('LOWER(email) = ?', [$email])
            ->whereIn('status', ['pending', 'Pending'])
            ->first();

        if ($pendingRegistration) {
            return response()->json([
                'success' => false,
                'error' => 'A registration with this email is already pending',
                'code' => 'REGISTRATION_PENDING'
            ], 409);
        }

        // Send invitation email
        $emailService = app(\App\Services\EmailService::class);
        $emailSent = $emailService->sendVendorInvitation(
            $email,
            $companyName
        );

        if (!$emailSent) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to send invitation email',
                'code' => 'EMAIL_FAILED'
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Vendor invitation sent successfully',
            'data' => [
                'email' => $email,
                'companyName' => $companyName,
                'category' => $category,
                'sentAt' => now()->toIso8601String(),
                'sentBy' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                ],
            ]
        ], 200);
    }

    /**
     * Get vendor registration documents expiring within N days
     * Query parameters: days (default 30)
     */
    public function getExpiringDocuments(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'days' => 'nullable|integer|min:1|max:365',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => 'Validation failed',
                'errors' => $validator->errors(),
                'code' => 'VALIDATION_ERROR'
            ], 422);
        }

        $user = $request->user();
        $daysToCheck = $request->input('days', 30);
        $now = \Carbon\Carbon::now();
        $expiryThreshold = $now->copy()->addDays($daysToCheck);

        // Get expiring documents (expiring within N days but not yet expired)
        $expiringDocuments = VendorRegistrationDocument::whereNotNull('expiryDate')
            ->where('expiryDate', '>', $now)
            ->where('expiryDate', '<=', $expiryThreshold)
            ->where('status', '!=', 'Expired')
            ->with(['vendorRegistration' => function ($query) {
                $query->with(['vendor', 'applicant']);
            }])
            ->orderBy('expiryDate', 'asc')
            ->get()
            ->map(function ($document) use ($now) {
                $expiryDate = \Carbon\Carbon::parse($document->expiryDate);
                $daysUntilExpiry = $now->diffInDays($expiryDate);

                return [
                    'id' => $document->id,
                    'file_name' => $document->file_name,
                    'file_type' => $document->file_type,
                    'expiry_date' => $document->expiryDate,
                    'days_until_expiry' => $daysUntilExpiry,
                    'is_required' => $document->is_required ?? false,
                    'status' => $document->status,
                    'uploaded_at' => $document->uploaded_at,
                    'vendor_registration' => [
                        'id' => $document->vendorRegistration->id,
                        'vendor_name' => $document->vendorRegistration->vendor->name ?? $document->vendorRegistration->applicant->name ?? 'Unknown',
                        'category' => $document->vendorRegistration->vendor?->category ?? $document->vendorRegistration->category,
                        'categoryDisplay' => VendorCategoryDisplay::format(
                            $document->vendorRegistration->vendor?->category ?? $document->vendorRegistration->category,
                            $document->vendorRegistration->vendor?->category_other ?? $document->vendorRegistration->category_other
                        ),
                        'status' => $document->vendorRegistration->status,
                    ]
                ];
            });

        return response()->json([
            'success' => true,
            'message' => 'Documents expiring within ' . $daysToCheck . ' days',
            'data' => [
                'count' => $expiringDocuments->count(),
                'days_to_check' => $daysToCheck,
                'current_date' => $now->toIso8601String(),
                'expiry_threshold' => $expiryThreshold->toIso8601String(),
                'documents' => $expiringDocuments,
            ]
        ], 200);
    }
}
