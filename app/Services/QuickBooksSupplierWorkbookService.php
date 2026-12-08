<?php

namespace App\Services;

use App\Exceptions\QuickBooksException;
use App\Exceptions\QuickBooksSupplierConflictException;
use App\Models\QuickBooksSupplierImportBatch;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorQuickBooksMapping;
use App\Support\PurchaseOrderCurrency;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

/**
 * Supplier matching workbook: export every QuickBooks supplier that is not
 * linked yet next to the SCM supplier list, let finance decide per row, then
 * read the file back, check every row against live data, and apply it.
 */
class QuickBooksSupplierWorkbookService
{
    public const FORMAT_VERSION = '1';

    public const ACTION_MATCH = 'MATCH';

    public const ACTION_IMPORT_NEW = 'IMPORT_NEW';

    public const ACTION_EXCLUDE = 'EXCLUDE';

    public const ACTION_SKIP = 'SKIP';

    public const ACTIONS = [self::ACTION_MATCH, self::ACTION_IMPORT_NEW, self::ACTION_EXCLUDE, self::ACTION_SKIP];

    public const MAX_ROWS = 5000;

    /**
     * Rows applied per request, per action. Each request applies one action
     * only: MATCH and IMPORT_NEW read every row from QuickBooks, and
     * IMPORT_NEW / EXCLUDE re-pull the whole QuickBooks supplier list once.
     * Small chunks keep each request well inside the client's 45s timeout
     * and QuickBooks' rate limit.
     */
    public const APPLY_LIMITS = [
        self::ACTION_MATCH => 20,
        self::ACTION_EXCLUDE => 50,
        self::ACTION_IMPORT_NEW => 20,
    ];

    public const APPLY_CHUNK_MAX = 50;

    public const ROW_READY = 'ready';

    public const ROW_NO_CHANGE = 'no_change';

    public const ROW_ERROR = 'error';

    private const MATCH_SHEET = 'Match worksheet';

    private const VENDOR_SHEET = 'SCM vendors';

    private const INSTRUCTIONS_SHEET = 'Instructions';

    private const META_SHEET = 'Meta';

    /** Match worksheet columns, in order: key => header. */
    private const MATCH_COLUMNS = [
        'quickbooks_vendor_id' => 'QB vendor ID',
        'currency' => 'Currency',
        'qb_display_name' => 'QB display name',
        'qb_company_name' => 'QB company name',
        'qb_email' => 'QB email',
        'classification' => 'Classification',
        'suggested_vendor_code' => 'Suggested SCM vendor code',
        'suggested_vendor_name' => 'Suggested SCM vendor name',
        'suggestion_reason' => 'Suggestion reason',
        'action' => 'Action',
        'scm_vendor_code' => 'SCM vendor code',
        'notes' => 'Reason / notes',
    ];

    private const EDITABLE_COLUMNS = ['action', 'scm_vendor_code', 'notes'];

    private const REQUIRED_IMPORT_COLUMNS = ['quickbooks_vendor_id', 'currency', 'action', 'scm_vendor_code', 'notes'];

    private const VENDOR_COLUMNS = [
        'vendor_code' => 'Vendor code',
        'name' => 'Name',
        'email' => 'Email',
        'contact_person' => 'Contact person',
        'contact_person_email' => 'Contact email',
        'phone' => 'Phone',
        'tax_id' => 'Tax ID',
        'status' => 'Status',
        'category' => 'Category',
        'quickbooks_links' => 'Linked QuickBooks vendors',
    ];

    /** Legal-form words ignored when suggesting a supplier by similar name. */
    private const NAME_NOISE_WORDS = [
        'the', 'ltd', 'limited', 'llc', 'llp', 'inc', 'incorporated', 'plc', 'co', 'company', 'corp',
        'corporation', 'nig', 'nigeria', 'and', '&',
    ];

    public function __construct(
        private QuickBooksSupplierService $suppliers,
        private ScmAuditService $audit,
    ) {}

    // ------------------------------------------------------------------
    // Export
    // ------------------------------------------------------------------

    /**
     * @return array{path: string, filename: string, mime: string}
     */
    public function export(string $format, string $filter, ?string $search, User $user): array
    {
        $this->allowLargeWorkbook();
        $linkable = $this->suppliers->linkableSuppliers();
        $realmId = $linkable['realm_id'];
        $vendors = $this->scmVendors();
        $index = $this->vendorIndex($vendors);
        $links = $this->quickBooksLinksByVendor($realmId);

        $rows = collect($linkable['rows'])
            ->filter(fn (array $row) => $filter === 'all'
                ? $row['classification'] !== 'already_linked'
                : $row['classification'] === $filter)
            ->filter(fn (array $row) => $this->matchesSearch($row, $search))
            ->sortBy(fn (array $row) => mb_strtolower((string) ($row['company_name'] ?: $row['display_name'])))
            ->values()
            ->map(fn (array $row) => $this->worksheetRow($row, $vendors, $index));

        $stamp = now()->format('Ymd-His');
        $path = tempnam(sys_get_temp_dir(), 'qb-supplier-workbook-');
        if ($path === false) {
            throw new \RuntimeException('Could not create a temporary file for the export.');
        }

        try {
            if ($format === 'csv') {
                $this->writeCsv($path, $rows);

                return ['path' => $path, 'filename' => "quickbooks-supplier-matching-{$stamp}.csv", 'mime' => 'text/csv; charset=UTF-8'];
            }

            $this->writeXlsx($path, $rows, $vendors, $links, $realmId, $user);
        } catch (\Throwable $exception) {
            @unlink($path);
            throw $exception;
        }

        return [
            'path' => $path,
            'filename' => "quickbooks-supplier-matching-{$stamp}.xlsx",
            'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ];
    }

    /**
     * PhpSpreadsheet keeps every cell in memory: a workbook with 5,000
     * QuickBooks suppliers and 5,000 SCM vendors needs about 100 MB on top of
     * the request. Raise a lower limit for this request only; if the host
     * forbids it, the server's own limit simply stays in place.
     */
    private function allowLargeWorkbook(): void
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ($limit === '' || $limit === '-1') {
            return;
        }
        $bytes = (int) $limit;
        $bytes *= match (strtolower(substr($limit, -1))) {
            'g' => 1024 ** 3,
            'm' => 1024 ** 2,
            'k' => 1024,
            default => 1,
        };
        if ($bytes < 512 * 1024 ** 2) {
            @ini_set('memory_limit', '512M');
        }
    }

    /** @param array<string, mixed> $row */
    private function matchesSearch(array $row, ?string $search): bool
    {
        if ($search === null || trim($search) === '') {
            return true;
        }

        return str_contains(mb_strtolower(implode(' ', [
            (string) ($row['id'] ?? ''),
            (string) ($row['display_name'] ?? ''),
            (string) ($row['company_name'] ?? ''),
            (string) ($row['email'] ?? ''),
            (string) ($row['currency'] ?? ''),
        ])), mb_strtolower(trim($search)));
    }

    /** @return Collection<int, Vendor> */
    private function scmVendors(): Collection
    {
        return Vendor::query()
            ->orderBy('name')
            ->get(['id', 'vendor_id', 'name', 'email', 'contact_person', 'contact_person_email', 'phone', 'tax_id', 'status', 'category'])
            ->keyBy('id');
    }

    public static function vendorCode(Vendor $vendor): string
    {
        $code = trim((string) $vendor->vendor_id);

        return $code !== '' ? $code : '#'.$vendor->id;
    }

    /**
     * @param Collection<int, Vendor> $vendors
     * @return array{email: array<string, list<int>>, name: array<string, list<int>>}
     */
    private function vendorIndex(Collection $vendors): array
    {
        $index = ['email' => [], 'name' => []];
        foreach ($vendors as $vendor) {
            foreach ([$vendor->email, $vendor->contact_person_email] as $email) {
                $email = Vendor::normalizeEmail($email);
                if ($email !== '' && ! in_array($vendor->id, $index['email'][$email] ?? [], true)) {
                    $index['email'][$email][] = $vendor->id;
                }
            }
            $name = $this->comparableName($vendor->name);
            if ($name !== '') {
                $index['name'][$name][] = $vendor->id;
            }
        }

        return $index;
    }

    private function comparableName(?string $name): string
    {
        $normalized = Vendor::normalizeName($name);
        $normalized = (string) preg_replace('/[^\p{L}\p{N}&\s]+/u', ' ', $normalized);
        $words = array_filter(
            preg_split('/\s+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [],
            fn (string $word) => ! in_array($word, self::NAME_NOISE_WORDS, true),
        );

        return implode(' ', $words);
    }

    /** @return array<int, string> vendor id => "NGN: 123, USD: 456 (pending)" */
    private function quickBooksLinksByVendor(string $realmId): array
    {
        return VendorQuickBooksMapping::query()
            ->where('realm_id', $realmId)
            ->orderBy('currency')
            ->get()
            ->groupBy('vendor_id')
            ->map(fn (Collection $mappings) => $mappings->map(fn (VendorQuickBooksMapping $mapping) => $mapping->currency.': '.$mapping->quickbooks_vendor_id
                .($mapping->status === VendorQuickBooksMapping::STATUS_APPROVED ? '' : ' ('.$mapping->status.')'))->implode(', '))
            ->all();
    }

    /**
     * @param array<string, mixed> $row
     * @param Collection<int, Vendor> $vendors
     * @param array{email: array<string, list<int>>, name: array<string, list<int>>} $index
     * @return array<string, string>
     */
    private function worksheetRow(array $row, Collection $vendors, array $index): array
    {
        [$suggested, $reason] = $this->suggestion($row, $vendors, $index);
        $classification = (string) ($row['classification_label'] ?? $row['classification'] ?? '');
        if (! empty($row['classification_explanation']) && ($row['classification'] ?? '') !== 'business_import_candidate') {
            $classification .= ' - '.$row['classification_explanation'];
        }

        return [
            'quickbooks_vendor_id' => (string) $row['id'],
            'currency' => (string) $row['currency'],
            'qb_display_name' => (string) ($row['display_name'] ?? ''),
            'qb_company_name' => (string) ($row['company_name'] ?? ''),
            'qb_email' => (string) ($row['email'] ?? ''),
            'classification' => $classification,
            'suggested_vendor_code' => $suggested ? self::vendorCode($suggested) : '',
            'suggested_vendor_name' => $suggested ? (string) $suggested->name : '',
            'suggestion_reason' => $reason,
            'action' => '',
            // Pre-filled so confirming a suggestion only needs Action = MATCH.
            'scm_vendor_code' => $suggested ? self::vendorCode($suggested) : '',
            'notes' => '',
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param Collection<int, Vendor> $vendors
     * @param array{email: array<string, list<int>>, name: array<string, list<int>>} $index
     * @return array{0: ?Vendor, 1: string}
     */
    private function suggestion(array $row, Collection $vendors, array $index): array
    {
        $codes = fn (array $ids) => collect($ids)->map(fn ($id) => $vendors->get($id))->filter()->map(fn (Vendor $vendor) => self::vendorCode($vendor))->implode(', ');

        if (! empty($row['proposed_vendor_id']) && $vendors->has($row['proposed_vendor_id'])) {
            return [$vendors->get($row['proposed_vendor_id']), 'QuickBooks pull matched on '.str_replace('_', ' ', (string) ($row['match_method'] ?? 'identity'))];
        }
        if (! empty($row['candidate_vendor_ids'])) {
            return [null, 'Several possible SCM vendors: '.$codes($row['candidate_vendor_ids'])];
        }

        $emailIds = $index['email'][Vendor::normalizeEmail($row['email'] ?? null)] ?? [];
        $nameIds = [];
        foreach (array_unique(array_filter([$row['company_name'] ?? null, $row['display_name'] ?? null])) as $name) {
            $nameIds = [...$nameIds, ...($index['name'][$this->comparableName($name)] ?? [])];
        }
        $nameIds = array_values(array_unique($nameIds));
        $candidates = array_values(array_unique([...$emailIds, ...$nameIds]));

        if (count($candidates) === 1) {
            $reason = match (true) {
                $emailIds !== [] && $nameIds !== [] => 'Same email and similar name',
                $emailIds !== [] => 'Same email address',
                default => 'Similar name (ignoring Ltd, Limited, Nigeria and punctuation)',
            };

            return [$vendors->get($candidates[0]), $reason];
        }
        if (count($candidates) > 1) {
            return [null, 'Several possible SCM vendors: '.$codes($candidates)];
        }

        return [null, ''];
    }

    /** @param Collection<int, array<string, string>> $rows */
    private function writeCsv(string $path, Collection $rows): void
    {
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            throw new \RuntimeException('Could not write the CSV export.');
        }
        fwrite($handle, "\xEF\xBB\xBF"); // BOM so Excel reads names with accents correctly.
        fputcsv($handle, array_values(self::MATCH_COLUMNS), ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn (string $value) => $this->csvSafe($value), array_values($row)), ',', '"', '');
        }
        fclose($handle);
    }

    /**
     * Supplier names come from QuickBooks; never let one start a formula when
     * the CSV is opened in a spreadsheet program.
     */
    private function csvSafe(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }

    /**
     * @param Collection<int, array<string, string>> $rows
     * @param Collection<int, Vendor> $vendors
     * @param array<int, string> $links
     */
    private function writeXlsx(string $path, Collection $rows, Collection $vendors, array $links, string $realmId, User $user): void
    {
        $spreadsheet = new Spreadsheet();

        $match = $spreadsheet->getActiveSheet();
        $match->setTitle(self::MATCH_SHEET);
        $this->writeTable($match, self::MATCH_COLUMNS, $rows->all());
        $lastRow = max(2, $rows->count() + 1);
        $columnLetter = fn (string $key) => Coordinate::stringFromColumnIndex(array_search($key, array_keys(self::MATCH_COLUMNS), true) + 1);
        foreach (self::EDITABLE_COLUMNS as $key) {
            $letter = $columnLetter($key);
            $match->getStyle("{$letter}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFDE68A');
            $match->getStyle("{$letter}2:{$letter}{$lastRow}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFFEF9C3');
        }

        // Built directly: getDataValidation() cannot look up one range while another exists.
        $action = new DataValidation();
        $match->setDataValidation($columnLetter('action')."2:{$columnLetter('action')}{$lastRow}", $action);
        $action->setType(DataValidation::TYPE_LIST)
            ->setAllowBlank(true)
            ->setShowDropDown(true)
            ->setShowErrorMessage(true)
            ->setErrorStyle(DataValidation::STYLE_STOP)
            ->setErrorTitle('Unknown action')
            ->setError('Choose MATCH, IMPORT_NEW, EXCLUDE or SKIP.')
            ->setFormula1('"'.implode(',', self::ACTIONS).'"');

        if ($vendors->isNotEmpty()) {
            $code = new DataValidation();
            $match->setDataValidation($columnLetter('scm_vendor_code')."2:{$columnLetter('scm_vendor_code')}{$lastRow}", $code);
            $code->setType(DataValidation::TYPE_LIST)
                ->setAllowBlank(true)
                ->setShowDropDown(true)
                // Warning, not stop: pasting a code that is not in the list is still allowed; the upload checks it.
                ->setShowErrorMessage(true)
                ->setErrorStyle(DataValidation::STYLE_WARNING)
                ->setErrorTitle('Unknown SCM vendor code')
                ->setError('This code is not on the SCM vendors sheet. The upload will reject it unless it exists.')
                ->setFormula1("'".self::VENDOR_SHEET."'!\$A\$2:\$A\$".($vendors->count() + 1));
        }

        $vendorSheet = $spreadsheet->createSheet();
        $vendorSheet->setTitle(self::VENDOR_SHEET);
        $this->writeTable($vendorSheet, self::VENDOR_COLUMNS, $vendors->values()->map(fn (Vendor $vendor) => [
            'vendor_code' => self::vendorCode($vendor),
            'name' => (string) $vendor->name,
            'email' => (string) $vendor->email,
            'contact_person' => (string) $vendor->contact_person,
            'contact_person_email' => (string) $vendor->contact_person_email,
            'phone' => (string) $vendor->phone,
            'tax_id' => (string) $vendor->tax_id,
            'status' => (string) $vendor->status,
            'category' => (string) $vendor->category,
            'quickbooks_links' => $links[$vendor->id] ?? '',
        ])->all());

        $instructions = $spreadsheet->createSheet();
        $instructions->setTitle(self::INSTRUCTIONS_SHEET);
        foreach ($this->instructionLines() as $i => $line) {
            $instructions->getCell([1, $i + 1])->setValueExplicit($line, DataType::TYPE_STRING);
        }
        $instructions->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $instructions->getColumnDimension('A')->setWidth(120);

        $meta = $spreadsheet->createSheet();
        $meta->setTitle(self::META_SHEET);
        foreach ([
            ['format_version', self::FORMAT_VERSION],
            ['realm_id', $realmId],
            ['exported_at', now()->toIso8601String()],
            ['exported_by', (string) $user->id],
        ] as $i => [$key, $value]) {
            $meta->getCell([1, $i + 1])->setValueExplicit($key, DataType::TYPE_STRING);
            $meta->getCell([2, $i + 1])->setValueExplicit($value, DataType::TYPE_STRING);
        }
        $meta->setSheetState(Worksheet::SHEETSTATE_VERYHIDDEN);

        $spreadsheet->setActiveSheetIndex(0);
        (new XlsxWriter($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();
    }

    /**
     * Every value is written as text: QuickBooks data must never become a
     * formula, and IDs must keep leading zeros.
     *
     * @param array<string, string> $columns
     * @param list<array<string, string>> $rows
     */
    private function writeTable(Worksheet $sheet, array $columns, array $rows): void
    {
        $keys = array_keys($columns);
        foreach (array_values($columns) as $i => $label) {
            $sheet->getCell([$i + 1, 1])->setValueExplicit($label, DataType::TYPE_STRING);
        }
        foreach ($rows as $r => $row) {
            foreach ($keys as $c => $key) {
                $value = (string) ($row[$key] ?? '');
                if ($value !== '') {
                    $sheet->getCell([$c + 1, $r + 2])->setValueExplicit($value, DataType::TYPE_STRING);
                }
            }
        }

        $lastColumn = Coordinate::stringFromColumnIndex(count($keys));
        $sheet->getStyle("A1:{$lastColumn}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$lastColumn}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FFE5E7EB');
        $sheet->freezePane('A2');
        $sheet->setAutoFilter("A1:{$lastColumn}".max(2, count($rows) + 1));
        foreach ($keys as $c => $key) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($c + 1))
                ->setWidth(in_array($key, ['classification', 'suggestion_reason', 'notes', 'quickbooks_links'], true) ? 45 : 24);
        }
    }

    /** @return list<string> */
    private function instructionLines(): array
    {
        return [
            'QuickBooks supplier matching workbook',
            '',
            'The "Match worksheet" sheet lists every QuickBooks supplier that is not linked to an SCM supplier yet (one row per QuickBooks supplier and currency).',
            'The "SCM vendors" sheet lists every supplier in SCM, with the QuickBooks suppliers each one is already linked to.',
            '',
            'Fill in only the yellow columns:',
            '  Action           MATCH       link this QuickBooks supplier to an existing SCM supplier (enter its SCM vendor code).',
            '                   IMPORT_NEW  create a new pending SCM supplier from this QuickBooks supplier (only for rows that are eligible for import).',
            '                   EXCLUDE     mark it as not an SCM supplier (enter a reason). QuickBooks is never changed.',
            '                   SKIP / empty  do nothing with this row.',
            '  SCM vendor code  Required for MATCH. Pre-filled with the suggestion when there is one; change it if the suggestion is wrong.',
            '  Reason / notes   Required for EXCLUDE.',
            '',
            'Rules checked on upload:',
            '  - Each QuickBooks supplier can be linked to only one SCM supplier.',
            '  - Each SCM supplier can have only one QuickBooks supplier per currency. A supplier paid in NGN and USD has two QuickBooks rows that both MATCH the same SCM vendor code.',
            '  - If two QuickBooks rows in the same currency are the same supplier (a duplicate in QuickBooks), MATCH one and EXCLUDE the other.',
            '  - A match is refused when the QuickBooks name or email clearly belongs to a different SCM supplier.',
            '',
            'Uploading shows a preview first. Nothing is saved until you choose Apply on the preview, and rows with errors are never applied.',
            'Do not rename the sheets or the column headers. Other columns can be edited, sorted or filtered freely; only the QB vendor ID, Currency and the yellow columns are read back.',
        ];
    }

    // ------------------------------------------------------------------
    // Upload preview
    // ------------------------------------------------------------------

    public function preview(UploadedFile $file, User $user): QuickBooksSupplierImportBatch
    {
        $this->allowLargeWorkbook();
        $extension = strtolower($file->getClientOriginalExtension());
        $parsed = $extension === 'csv' ? $this->readCsv($file->getRealPath()) : $this->readXlsx($file->getRealPath());

        $linkable = $this->suppliers->linkableSuppliers();
        $realmId = $linkable['realm_id'];
        if ($parsed['realm_id'] !== null && $parsed['realm_id'] !== $realmId) {
            throw ValidationException::withMessages([
                'file' => 'This workbook was exported for a different QuickBooks company than the one connected now. Download a new workbook.',
            ]);
        }

        [$rows, $summary] = $this->validateRows($parsed['rows'], $linkable['rows']);

        $batch = QuickBooksSupplierImportBatch::create([
            'realm_id' => $realmId,
            'uploaded_by' => $user->id,
            'file_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'file_sha256' => hash_file('sha256', $file->getRealPath()) ?: '',
            'status' => QuickBooksSupplierImportBatch::STATUS_PREVIEWED,
            'summary' => $summary,
            'rows' => $rows,
        ]);

        $this->audit->record('quickbooks_supplier_workbook_uploaded', 'QuickBooksSupplierImportBatch', $batch->id, $user, 'Uploaded a QuickBooks supplier matching workbook for preview.', [
            'realm_id' => $realmId,
            'file_name' => $batch->file_name,
            'file_sha256' => $batch->file_sha256,
            'summary' => $summary,
        ]);

        return $batch;
    }

    /**
     * @return array{realm_id: ?string, rows: list<array<string, mixed>>}
     */
    private function readXlsx(string $path): array
    {
        try {
            $reader = new XlsxReader();
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($path);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['file' => 'The file could not be read as an Excel workbook (.xlsx).']);
        }

        try {
            $sheet = $spreadsheet->getSheetByName(self::MATCH_SHEET) ?? $spreadsheet->getSheet(0);
            $realmId = null;
            $meta = $spreadsheet->getSheetByName(self::META_SHEET);
            if ($meta !== null) {
                for ($row = 1; $row <= 10; $row++) {
                    if ($this->cellText($meta->getCell([1, $row])) === 'realm_id') {
                        $realmId = $this->cellText($meta->getCell([2, $row])) ?: null;
                    }
                }
            }

            $highestRow = $sheet->getHighestDataRow();
            $highestColumn = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
            $table = [];
            for ($row = 1; $row <= $highestRow; $row++) {
                $values = [];
                for ($column = 1; $column <= $highestColumn; $column++) {
                    $values[] = $sheet->cellExists([$column, $row]) ? $this->cellText($sheet->getCell([$column, $row])) : '';
                }
                $table[] = $values;
            }
        } finally {
            $spreadsheet->disconnectWorksheets();
        }

        return ['realm_id' => $realmId, 'rows' => $this->tableToRows($table)];
    }

    /**
     * Formulas (for example a VLOOKUP that fills in vendor codes) are read
     * as the value Excel last calculated, never evaluated here.
     */
    private function cellText(Cell $cell): string
    {
        $value = $cell->getDataType() === DataType::TYPE_FORMULA
            ? $cell->getOldCalculatedValue()
            : $cell->getValue();
        if ($value instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) {
            $value = $value->getPlainText();
        }
        if (is_float($value) && floor($value) === $value && abs($value) < 1e15) {
            $value = (string) (int) $value;
        }

        return trim((string) $value);
    }

    /**
     * @return array{realm_id: null, rows: list<array<string, mixed>>}
     */
    private function readCsv(string $path): array
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw ValidationException::withMessages(['file' => 'The CSV file could not be read.']);
        }
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }
        if (! mb_check_encoding($contents, 'UTF-8')) {
            $contents = mb_convert_encoding($contents, 'UTF-8', 'Windows-1252');
        }
        $firstLine = strtok($contents, "\n") ?: '';
        // Excel in many locales saves CSV with semicolons.
        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $contents);
        rewind($stream);
        $table = [];
        while (($values = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $table[] = array_map(fn ($value) => trim((string) $value), $values);
        }
        fclose($stream);

        return ['realm_id' => null, 'rows' => $this->tableToRows($table)];
    }

    /**
     * @param list<list<string>> $table
     * @return list<array<string, mixed>>
     */
    private function tableToRows(array $table): array
    {
        $lookup = [];
        foreach (self::MATCH_COLUMNS as $key => $label) {
            $lookup[$this->headerKey($label)] = $key;
            $lookup[$this->headerKey($key)] = $key;
        }

        $headerIndex = null;
        $columns = [];
        foreach (array_slice($table, 0, 10, true) as $i => $values) {
            $found = [];
            foreach ($values as $c => $value) {
                $key = $lookup[$this->headerKey((string) $value)] ?? null;
                if ($key !== null && ! isset($found[$key])) {
                    $found[$key] = $c;
                }
            }
            if (isset($found['quickbooks_vendor_id'])) {
                $headerIndex = $i;
                $columns = $found;
                break;
            }
        }

        $missing = array_diff(self::REQUIRED_IMPORT_COLUMNS, array_keys($columns));
        if ($headerIndex === null || $missing !== []) {
            $labels = array_map(fn (string $key) => self::MATCH_COLUMNS[$key], $headerIndex === null ? self::REQUIRED_IMPORT_COLUMNS : $missing);
            throw ValidationException::withMessages([
                'file' => 'The file is missing these columns: '.implode(', ', $labels).'. Upload the matching workbook downloaded from this page.',
            ]);
        }

        $rows = [];
        foreach (array_slice($table, $headerIndex + 1, null, true) as $i => $values) {
            $row = ['row_number' => $i + 1];
            foreach ($columns as $key => $c) {
                $row[$key] = $this->uncsvSafe((string) ($values[$c] ?? ''));
            }
            if (implode('', array_map(fn ($key) => $row[$key] ?? '', self::REQUIRED_IMPORT_COLUMNS)) === '') {
                continue;
            }
            $rows[] = $row;
        }

        if (count($rows) > self::MAX_ROWS) {
            throw ValidationException::withMessages(['file' => 'The file has more than '.self::MAX_ROWS.' rows. Split it into smaller files.']);
        }

        return $rows;
    }

    private function headerKey(string $value): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($value));
    }

    /** Undo the apostrophe the CSV export adds in front of formula-like text. */
    private function uncsvSafe(string $value): string
    {
        return preg_match("/^'[=+\\-@\\t\\r]/", $value) === 1 ? substr($value, 1) : $value;
    }

    /**
     * @param list<array<string, mixed>> $uploaded
     * @param list<array<string, mixed>> $linkable
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>}
     */
    private function validateRows(array $uploaded, array $linkable): array
    {
        $available = collect($linkable)->keyBy(fn (array $row) => $row['id'].'|'.$row['currency']);
        $currenciesById = collect($linkable)->groupBy('id')->map(fn (Collection $rows) => $rows->pluck('currency')->all());
        // Built with a loop: numeric codes must stay string keys, not be renumbered.
        $vendorsByCode = collect();
        foreach (Vendor::query()->get(['id', 'vendor_id', 'name', 'status', 'quickbooks_vendor_id']) as $vendor) {
            $vendorsByCode->put(mb_strtolower(self::vendorCode($vendor)), $vendor);
            $vendorsByCode->put('#'.$vendor->id, $vendor);
        }

        $skipped = 0;
        $rows = [];
        foreach ($uploaded as $raw) {
            $action = strtoupper((string) preg_replace('/[\s\-]+/', '_', trim((string) $raw['action'])));
            if ($action === '' || $action === self::ACTION_SKIP) {
                $skipped++;
                continue;
            }
            $qbId = trim((string) $raw['quickbooks_vendor_id']);
            $currency = strtoupper(trim((string) $raw['currency']));
            $code = trim((string) $raw['scm_vendor_code']);
            $rows[] = [
                'row_number' => $raw['row_number'],
                'quickbooks_vendor_id' => $qbId,
                'currency' => $currency,
                'quickbooks_name' => null,
                'action' => $action,
                'scm_vendor_code' => $code,
                'vendor_id' => null,
                'vendor_name' => null,
                'notes' => mb_substr(trim((string) $raw['notes']), 0, 1000),
                'notes_too_long' => mb_strlen(trim((string) $raw['notes'])) > 1000,
                'status' => self::ROW_READY,
                'errors' => [],
                'warnings' => [],
                'result' => null,
                'result_message' => null,
            ];
        }

        // Same QuickBooks supplier on several rows.
        $rowsByKey = collect($rows)->groupBy(fn (array $row) => $row['quickbooks_vendor_id'].'|'.$row['currency']);

        foreach ($rows as &$row) {
            $key = $row['quickbooks_vendor_id'].'|'.$row['currency'];
            $source = $available->get($key);
            $row['quickbooks_name'] = $source ? (string) (($source['company_name'] ?? '') ?: ($source['display_name'] ?? '')) : null;

            if (! in_array($row['action'], self::ACTIONS, true)) {
                $row['errors'][] = 'Action must be MATCH, IMPORT_NEW, EXCLUDE or SKIP.';
            }
            if ($row['quickbooks_vendor_id'] === '') {
                $row['errors'][] = 'QB vendor ID is empty.';
            } elseif ($source === null) {
                $otherCurrencies = $currenciesById->get($row['quickbooks_vendor_id']);
                $row['errors'][] = $otherCurrencies
                    ? 'This QuickBooks supplier is not listed for '.($row['currency'] ?: 'an empty currency').'; QuickBooks has it in '.implode(', ', $otherCurrencies).'.'
                    : 'This QuickBooks supplier is not among the unlinked QuickBooks suppliers any more. It may have been linked, deleted or made inactive since the export.';
            }
            $sameKey = $rowsByKey->get($key, collect());
            if ($row['quickbooks_vendor_id'] !== '' && $sameKey->count() > 1) {
                $row['errors'][] = 'This QuickBooks supplier appears on rows '.$sameKey->pluck('row_number')->implode(', ').'. Keep only one of them.';
            }
            if ($row['notes_too_long']) {
                $row['warnings'][] = 'Reason / notes was cut to 1000 characters.';
            }

            if ($row['errors'] === [] && $source !== null) {
                match ($row['action']) {
                    self::ACTION_MATCH => $this->validateMatch($row, $source, $vendorsByCode),
                    self::ACTION_IMPORT_NEW => $this->validateImport($row, $source),
                    self::ACTION_EXCLUDE => $this->validateExclude($row, $source),
                };
            }
            unset($row['notes_too_long']);
        }
        unset($row);

        // An SCM supplier can hold only one QuickBooks supplier per currency.
        $matchesByTarget = collect($rows)
            ->filter(fn (array $row) => $row['action'] === self::ACTION_MATCH && $row['vendor_id'] !== null && $row['errors'] === [])
            ->groupBy(fn (array $row) => $row['vendor_id'].'|'.$row['currency']);
        foreach ($rows as &$row) {
            $group = $matchesByTarget->get($row['vendor_id'].'|'.$row['currency']);
            if ($row['action'] === self::ACTION_MATCH && $group !== null && $group->pluck('quickbooks_vendor_id')->unique()->count() > 1) {
                $row['errors'][] = 'Rows '.$group->pluck('row_number')->implode(', ').' all match SCM vendor '.$row['scm_vendor_code'].' in '.$row['currency']
                    .'. An SCM supplier can have only one QuickBooks supplier per currency: MATCH one and EXCLUDE the others.';
            }
            if ($row['errors'] !== []) {
                $row['status'] = self::ROW_ERROR;
            }
        }
        unset($row);

        $collected = collect($rows);
        $summary = [
            'rows_read' => count($uploaded),
            'skipped' => $skipped,
            'actionable' => count($rows),
            'ready' => $collected->where('status', self::ROW_READY)->count(),
            'no_change' => $collected->where('status', self::ROW_NO_CHANGE)->count(),
            'errors' => $collected->where('status', self::ROW_ERROR)->count(),
            'ready_by_action' => collect(self::ACTIONS)->mapWithKeys(fn (string $action) => [
                $action => $collected->where('status', self::ROW_READY)->where('action', $action)->count(),
            ])->except(self::ACTION_SKIP)->all(),
        ];

        return [$rows, $summary];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $source
     * @param Collection<string, Vendor> $vendorsByCode
     */
    private function validateMatch(array &$row, array $source, Collection $vendorsByCode): void
    {
        if ($row['scm_vendor_code'] === '') {
            $row['errors'][] = 'Enter the SCM vendor code to match this QuickBooks supplier to.';

            return;
        }
        $vendor = $vendorsByCode->get(mb_strtolower($row['scm_vendor_code']));
        if ($vendor === null) {
            $row['errors'][] = 'SCM vendor code '.$row['scm_vendor_code'].' does not exist.';

            return;
        }
        $row['vendor_id'] = $vendor->id;
        $row['vendor_name'] = $vendor->name;

        $check = $this->suppliers->mappingCheck(
            $vendor,
            $row['quickbooks_vendor_id'],
            $row['currency'],
            $source['company_name'] ?? null,
            $source['display_name'] ?? null,
            $source['email'] ?? null,
        );
        if ($check['status'] === 'blocked') {
            $row['errors'][] = $check['message'];

            return;
        }
        if ($check['status'] === 'already_linked') {
            $row['status'] = self::ROW_NO_CHANGE;
            $row['warnings'][] = $check['message'];

            return;
        }

        if (($source['classification'] ?? null) === 'previously_excluded') {
            $row['warnings'][] = 'This supplier was excluded before. Matching it links it anyway.';
        }
        $status = mb_strtolower(trim((string) $vendor->status));
        if ($status !== '' && ! in_array($status, ['active', 'approved'], true)) {
            $row['warnings'][] = 'SCM vendor status is '.$vendor->status.'.';
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $source
     */
    private function validateImport(array &$row, array $source): void
    {
        if ($source['source'] === 'proposed') {
            $row['errors'][] = 'QuickBooks already proposes an existing SCM supplier for this row. Use MATCH with the right SCM vendor code instead.';

            return;
        }
        if ($source['classification'] === 'previously_excluded') {
            $row['errors'][] = 'This supplier is excluded. Restore it on the bulk review screen before importing it.';

            return;
        }
        if (! $source['eligible_import']) {
            $row['errors'][] = 'Not eligible for import ('.$source['classification_label'].'). '
                .($source['classification_explanation'] ? rtrim((string) $source['classification_explanation'], '.').'. ' : '')
                .'Match it to an existing SCM supplier or exclude it.';

            return;
        }
        if ($row['scm_vendor_code'] !== '') {
            $row['warnings'][] = 'SCM vendor code is ignored for IMPORT_NEW; a new pending SCM supplier is created.';
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $source
     */
    private function validateExclude(array &$row, array $source): void
    {
        if ($source['source'] === 'proposed') {
            $row['errors'][] = 'Only unmatched QuickBooks suppliers can be excluded. QuickBooks proposes an SCM supplier for this one: MATCH it, or leave it for review.';

            return;
        }
        if (mb_strlen($row['notes']) < 3) {
            $row['errors'][] = 'Give a reason in Reason / notes (at least 3 characters).';

            return;
        }
        if (! in_array($row['currency'], PurchaseOrderCurrency::SUPPORTED, true)) {
            $row['errors'][] = 'Suppliers in '.($row['currency'] ?: 'no currency').' cannot be excluded: SCM supports '.implode(', ', PurchaseOrderCurrency::SUPPORTED).'. Leave this row empty.';

            return;
        }
        if ($source['classification'] === 'previously_excluded') {
            $row['status'] = self::ROW_NO_CHANGE;
            $row['warnings'][] = 'Already excluded.';
        }
    }

    // ------------------------------------------------------------------
    // Apply
    // ------------------------------------------------------------------

    public function apply(QuickBooksSupplierImportBatch $batch, User $user, int $limit = self::APPLY_CHUNK_MAX): QuickBooksSupplierImportBatch
    {
        $lock = Cache::lock('quickbooks-supplier-import-batch-'.$batch->id, 300);
        if (! $lock->get()) {
            throw new QuickBooksSupplierConflictException(
                'import_batch_busy',
                'This upload is already being applied. Wait for it to finish.',
                'Refresh the preview in a moment.',
                ['batch_id' => $batch->id],
            );
        }

        try {
            $batch->refresh();
            if ($batch->status === QuickBooksSupplierImportBatch::STATUS_APPLIED) {
                return $batch;
            }
            $rows = $batch->rows;
            $chunk = $this->nextChunk($rows, $limit);

            try {
                $this->applyMatches($rows, $chunk, $user);
                $this->applyBulk($rows, $chunk, self::ACTION_IMPORT_NEW, $user);
                $this->applyBulk($rows, $chunk, self::ACTION_EXCLUDE, $user);
            } finally {
                // Keep whatever was applied even if QuickBooks fails part-way.
                $remaining = count(array_filter($rows, fn (array $row) => $row['status'] === self::ROW_READY && $row['result'] === null));
                $batch->rows = $rows;
                $batch->status = $remaining === 0 ? QuickBooksSupplierImportBatch::STATUS_APPLIED : QuickBooksSupplierImportBatch::STATUS_APPLYING;
                $batch->applied_by = $user->id;
                if ($remaining === 0) {
                    $batch->applied_at = now();
                }
                $batch->save();
            }

            $this->audit->record('quickbooks_supplier_workbook_applied', 'QuickBooksSupplierImportBatch', $batch->id, $user, 'Applied rows from a QuickBooks supplier matching workbook.', [
                'realm_id' => $batch->realm_id,
                'rows' => collect($chunk)->map(fn (int $i) => [
                    'row_number' => $rows[$i]['row_number'],
                    'action' => $rows[$i]['action'],
                    'quickbooks_vendor_id' => $rows[$i]['quickbooks_vendor_id'],
                    'currency' => $rows[$i]['currency'],
                    'vendor_id' => $rows[$i]['vendor_id'],
                    'result' => $rows[$i]['result'],
                ])->all(),
            ]);

            return $batch->fresh();
        } finally {
            $lock->release();
        }
    }

    /**
     * The next pending rows of a single action, in the order MATCH, EXCLUDE,
     * IMPORT_NEW.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<int>
     */
    private function nextChunk(array $rows, int $limit): array
    {
        foreach (self::APPLY_LIMITS as $action => $actionLimit) {
            $pending = array_keys(array_filter($rows, fn (array $row) => $row['action'] === $action && $row['status'] === self::ROW_READY && $row['result'] === null));
            if ($pending !== []) {
                return array_slice($pending, 0, max(1, min($limit, $actionLimit)));
            }
        }

        return [];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<int> $chunk
     */
    private function applyMatches(array &$rows, array $chunk, User $user): void
    {
        foreach ($chunk as $i) {
            if ($rows[$i]['action'] !== self::ACTION_MATCH) {
                continue;
            }
            $vendor = Vendor::query()->find($rows[$i]['vendor_id']);
            if ($vendor === null) {
                $rows[$i]['result'] = 'failed';
                $rows[$i]['result_message'] = 'The SCM supplier no longer exists.';
                continue;
            }
            try {
                $mapping = $this->suppliers->approveMapping(
                    $vendor,
                    $rows[$i]['quickbooks_vendor_id'],
                    $rows[$i]['currency'],
                    QuickBooksSupplierService::SPREADSHEET_MATCH_METHOD,
                    (int) $user->id,
                );
                $rows[$i]['result'] = 'matched';
                $rows[$i]['result_message'] = 'Linked to '.self::vendorCode($vendor).'.';
                $rows[$i]['mapping_id'] = $mapping->id;
            } catch (QuickBooksSupplierConflictException $exception) {
                $rows[$i]['result'] = 'failed';
                $rows[$i]['result_message'] = $exception->getMessage();
            } catch (ValidationException $exception) {
                $rows[$i]['result'] = 'failed';
                $rows[$i]['result_message'] = collect($exception->errors())->flatten()->first() ?? $exception->getMessage();
            } catch (QuickBooksException $exception) {
                // QuickBooks itself is failing: stop here, leave this row pending for a retry.
                throw $exception;
            } catch (\Throwable $exception) {
                // Anything else is specific to this row; record it so the batch can still finish.
                report($exception);
                $rows[$i]['result'] = 'failed';
                $rows[$i]['result_message'] = 'Unexpected error while linking this supplier. It was not linked.';
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<int> $chunk
     */
    private function applyBulk(array &$rows, array $chunk, string $action, User $user): void
    {
        $indexes = array_values(array_filter($chunk, fn (int $i) => $rows[$i]['action'] === $action));
        if ($indexes === []) {
            return;
        }

        $records = array_map(fn (int $i) => array_filter([
            'quickbooks_vendor_id' => $rows[$i]['quickbooks_vendor_id'],
            'currency' => $rows[$i]['currency'],
            'reason' => $action === self::ACTION_EXCLUDE ? $rows[$i]['notes'] : null,
        ], fn ($value) => $value !== null), $indexes);

        try {
            $response = $action === self::ACTION_IMPORT_NEW
                ? $this->suppliers->bulkImport($records, (int) $user->id)
                : $this->suppliers->bulkExclude($records, (int) $user->id);
        } catch (QuickBooksException $exception) {
            throw $exception; // Leave the rows pending; applying again retries them.
        } catch (\Throwable $exception) {
            if (! $exception instanceof ValidationException) {
                report($exception);
            }
            $message = $exception instanceof ValidationException
                ? (collect($exception->errors())->flatten()->first() ?? $exception->getMessage())
                : 'Unexpected error while processing these rows. Nothing was changed for them.';
            foreach ($indexes as $i) {
                $rows[$i]['result'] = 'failed';
                $rows[$i]['result_message'] = $message;
            }

            return;
        }
        $results = collect($response['results'])->keyBy(fn (array $result) => $result['quickbooks_vendor_id'].'|'.strtoupper((string) $result['currency']));

        foreach ($indexes as $i) {
            $result = $results->get($rows[$i]['quickbooks_vendor_id'].'|'.$rows[$i]['currency']);
            $rows[$i]['result'] = $result['result'] ?? 'failed';
            $rows[$i]['result_message'] = $result['reason'] ?? match ($rows[$i]['result']) {
                'imported' => 'Created a pending SCM supplier and linked it.',
                'excluded' => 'Excluded from SCM import review.',
                'already_linked' => 'Already linked.',
                default => 'No result was returned for this row.',
            };
            if (isset($result['vendor_id'])) {
                $rows[$i]['vendor_id'] = $result['vendor_id'];
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function present(QuickBooksSupplierImportBatch $batch): array
    {
        $rows = collect($batch->rows);
        $ready = $rows->where('status', self::ROW_READY);

        return [
            'id' => $batch->id,
            'file_name' => $batch->file_name,
            'status' => $batch->status,
            'uploaded_by' => $batch->uploaded_by,
            'created_at' => $batch->created_at?->toIso8601String(),
            'applied_at' => $batch->applied_at?->toIso8601String(),
            'summary' => $batch->summary,
            'progress' => [
                'total' => $ready->count(),
                'applied' => $ready->whereNotNull('result')->count(),
                'remaining' => $ready->whereNull('result')->count(),
                'results' => $ready->whereNotNull('result')->countBy('result')->all(),
            ],
            'rows' => $rows->values()->all(),
        ];
    }
}
