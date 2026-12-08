<?php

namespace Tests\Feature;

use App\Models\QuickBooksSupplierExclusion;
use App\Models\QuickBooksSupplierImportBatch;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorQuickBooksMapping;
use App\Services\QuickBooksPullService;
use App\Services\QuickBooksService;
use App\Services\QuickBooksTokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Tests\TestCase;

class QuickBooksSupplierWorkbookTest extends TestCase
{
    use RefreshDatabase;

    private const REALM = 'realm-workbook-test';

    private Vendor $acme;

    private Vendor $delta;

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.quickbooks.client_id' => 'test-client-id',
            'services.quickbooks.client_secret' => 'test-client-secret',
            'services.quickbooks.encryption_key' => 'base64:'.base64_encode(random_bytes(32)),
            'services.quickbooks.redirect_uri' => 'https://example.test/api/quickbooks/callback',
            'services.quickbooks.environment' => 'production',
            'services.quickbooks.scopes' => 'com.intuit.quickbooks.accounting',
            'services.quickbooks.dry_run' => true,
            'services.quickbooks.writes_enabled' => false,
            'services.quickbooks.minor_version' => 75,
        ]);
        app(QuickBooksTokenService::class)->store([
            'access_token' => 'access',
            'refresh_token' => 'refresh',
            'expires_in' => 3600,
            'x_refresh_token_expires_in' => 100 * 86400,
        ], self::REALM);

        $this->acme = Vendor::create(['vendor_id' => 'V-ACME', 'name' => 'ACME Ltd', 'category' => 'goods', 'email' => 'accounts@acme.example.com', 'status' => 'Active']);
        $this->delta = Vendor::create(['vendor_id' => 'V-DELTA', 'name' => 'Delta Marine Services', 'category' => 'services', 'email' => 'info@delta.example.com', 'status' => 'Active']);
        $this->finance = User::factory()->create(['supply_chain_role' => 'finance']);
    }

    /**
     * @param list<array<string, mixed>> $matched
     * @param list<array<string, mixed>> $unmatched
     */
    private function fakePull(array $matched, array $unmatched): void
    {
        $pull = \Mockery::mock(QuickBooksPullService::class);
        $pull->shouldReceive('pullVendors')->andReturn(['matched' => $matched, 'unmatched' => $unmatched]);
        $this->app->instance(QuickBooksPullService::class, $pull);
    }

    private function defaultPull(): void
    {
        $this->fakePull([], [
            ['id' => 'qb-acme-ngn', 'display_name' => 'Acme Limited', 'company_name' => 'Acme Limited', 'email' => 'billing@acme-qb.example.com', 'currency' => 'NGN'],
            ['id' => 'qb-acme-usd', 'display_name' => 'Acme Limited (USD)', 'company_name' => 'Acme Limited', 'email' => null, 'currency' => 'USD'],
            ['id' => 'qb-acme-dupe', 'display_name' => 'ACME LIMITED.', 'company_name' => null, 'email' => null, 'currency' => 'NGN'],
            ['id' => 'qb-new', 'display_name' => 'Fresh Logistics', 'company_name' => 'Fresh Logistics', 'email' => 'ops@fresh.example.com', 'currency' => 'NGN'],
            ['id' => 'qb-person', 'display_name' => 'John Smith', 'company_name' => 'John Smith', 'email' => 'john@example.com', 'currency' => 'NGN'],
            ['id' => 'qb-formula', 'display_name' => '=HYPERLINK("http://evil.example")', 'company_name' => null, 'email' => null, 'currency' => 'NGN'],
        ]);
    }

    private function exportPath(string $query = ''): string
    {
        $response = $this->getJson('/api/quickbooks/suppliers/reconciliation/workbook'.$query);
        $response->assertOk();

        return $response->baseResponse->getFile()->getPathname();
    }

    /** @return array<string, int> header => column index */
    private function headers(Worksheet $sheet): array
    {
        $headers = [];
        for ($c = 1; $c <= 12; $c++) {
            $headers[(string) $sheet->getCell([$c, 1])->getValue()] = $c;
        }

        return $headers;
    }

    /**
     * Fill the yellow columns the way finance would and save a copy.
     *
     * @param array<string, array{0: string, 1?: string, 2?: string}> $decisions QB vendor ID => [action, SCM vendor code, notes]
     */
    private function filled(string $path, array $decisions): UploadedFile
    {
        $spreadsheet = (new XlsxReader())->load($path);
        $sheet = $spreadsheet->getSheetByName('Match worksheet');
        $h = $this->headers($sheet);
        for ($row = 2; $row <= $sheet->getHighestDataRow(); $row++) {
            $id = (string) $sheet->getCell([$h['QB vendor ID'], $row])->getValue();
            if (! isset($decisions[$id])) {
                continue;
            }
            [$action, $code, $notes] = $decisions[$id] + [1 => null, 2 => null];
            $sheet->getCell([$h['Action'], $row])->setValue($action);
            if ($code !== null) {
                $sheet->getCell([$h['SCM vendor code'], $row])->setValue($code);
            }
            if ($notes !== null) {
                $sheet->getCell([$h['Reason / notes'], $row])->setValue($notes);
            }
        }
        $copy = tempnam(sys_get_temp_dir(), 'filled-').'.xlsx';
        (new XlsxWriter($spreadsheet))->save($copy);

        return new UploadedFile($copy, 'matching.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    /** @return array<string, array<string, mixed>> QB vendor ID => row */
    private function rowsById(array $payload): array
    {
        return collect($payload['data']['rows'])->keyBy('quickbooks_vendor_id')->all();
    }

    public function test_export_lists_unlinked_suppliers_with_suggestions_and_the_scm_vendor_list(): void
    {
        $this->defaultPull();
        Sanctum::actingAs($this->finance);

        $spreadsheet = (new XlsxReader())->load($this->exportPath());

        $this->assertSame(['Match worksheet', 'SCM vendors', 'Instructions', 'Meta'], $spreadsheet->getSheetNames());
        $this->assertSame(Worksheet::SHEETSTATE_VERYHIDDEN, $spreadsheet->getSheetByName('Meta')->getSheetState());
        $this->assertSame(self::REALM, $spreadsheet->getSheetByName('Meta')->getCell('B2')->getValue());

        $sheet = $spreadsheet->getSheetByName('Match worksheet');
        $h = $this->headers($sheet);
        $rows = [];
        for ($row = 2; $row <= $sheet->getHighestDataRow(); $row++) {
            $rows[(string) $sheet->getCell([$h['QB vendor ID'], $row])->getValue()] = $row;
        }
        $this->assertCount(6, $rows);

        // "Acme Limited" in QuickBooks is suggested as "ACME Ltd" in SCM and pre-filled.
        $acmeRow = $rows['qb-acme-ngn'];
        $this->assertSame('V-ACME', $sheet->getCell([$h['Suggested SCM vendor code'], $acmeRow])->getValue());
        $this->assertSame('V-ACME', $sheet->getCell([$h['SCM vendor code'], $acmeRow])->getValue());
        $this->assertNull($sheet->getCell([$h['Action'], $acmeRow])->getValue());

        // A QuickBooks name that looks like a formula is stored as plain text.
        $formula = $sheet->getCell([$h['QB display name'], $rows['qb-formula']]);
        $this->assertSame(DataType::TYPE_STRING, $formula->getDataType());

        $vendors = $spreadsheet->getSheetByName('SCM vendors');
        $this->assertSame('Vendor code', $vendors->getCell('A1')->getValue());
        $this->assertSame(['V-ACME', 'V-DELTA'], [$vendors->getCell('A2')->getValue(), $vendors->getCell('A3')->getValue()]);
    }

    public function test_csv_export_neutralises_formula_like_supplier_names(): void
    {
        $this->defaultPull();
        Sanctum::actingAs($this->finance);

        $csv = file_get_contents($this->exportPath('?format=csv'));

        $this->assertStringStartsWith("\xEF\xBB\xBF\"QB vendor ID\",Currency,", $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
    }

    public function test_upload_previews_every_row_without_saving_anything(): void
    {
        $this->defaultPull();
        Sanctum::actingAs($this->finance);
        $file = $this->filled($this->exportPath(), [
            'qb-acme-ngn' => ['MATCH'],                        // suggestion confirmed
            'qb-acme-usd' => ['MATCH', 'V-ACME'],              // same supplier, other currency: allowed
            'qb-acme-dupe' => ['MATCH', 'V-ACME'],             // duplicate NGN profile for the same SCM supplier
            'qb-new' => ['import new'],                        // eligible business, spelled loosely
            'qb-person' => ['IMPORT_NEW'],                     // person name: not eligible
            'qb-formula' => ['EXCLUDE'],                       // no reason given
        ]);

        $response = $this->post('/api/quickbooks/suppliers/reconciliation/workbook/imports', ['file' => $file], ['Accept' => 'application/json']);

        $response->assertCreated()->assertJsonPath('data.status', 'previewed');
        $rows = $this->rowsById($response->json());
        $this->assertSame('ready', $rows['qb-acme-usd']['status']);
        $this->assertSame('ready', $rows['qb-new']['status']);
        $this->assertSame('IMPORT_NEW', $rows['qb-new']['action']);
        $this->assertSame('error', $rows['qb-acme-ngn']['status']);
        $this->assertSame('error', $rows['qb-acme-dupe']['status']);
        $this->assertStringContainsString('only one QuickBooks supplier per currency', $rows['qb-acme-dupe']['errors'][0]);
        $this->assertStringContainsString('Not eligible for import', $rows['qb-person']['errors'][0]);
        $this->assertStringContainsString('Give a reason', $rows['qb-formula']['errors'][0]);
        $response->assertJsonPath('data.summary.ready', 2)->assertJsonPath('data.summary.errors', 4);

        $this->assertDatabaseCount('vendor_quickbooks_mappings', 0);
        $this->assertDatabaseCount('quickbooks_supplier_exclusions', 0);
    }

    public function test_apply_links_imports_and_excludes_in_chunks_and_records_results(): void
    {
        $this->defaultPull();
        $this->mock(QuickBooksService::class, function ($mock) {
            $mock->shouldReceive('readVendor')->with('qb-acme-ngn')->andReturn(['Id' => 'qb-acme-ngn', 'DisplayName' => 'Acme Limited', 'CompanyName' => 'Acme Limited', 'email' => 'billing@acme-qb.example.com', 'currency' => 'NGN']);
            $mock->shouldReceive('readVendor')->with('qb-acme-usd')->andReturn(['Id' => 'qb-acme-usd', 'DisplayName' => 'Acme Limited (USD)', 'CompanyName' => 'Acme Limited', 'email' => null, 'currency' => 'USD']);
            $mock->shouldReceive('readVendor')->with('qb-new')->andReturn(['Id' => 'qb-new', 'DisplayName' => 'Fresh Logistics', 'CompanyName' => 'Fresh Logistics', 'email' => 'ops@fresh.example.com', 'currency' => 'NGN']);
            $mock->shouldNotReceive('post');
        });
        Sanctum::actingAs($this->finance);
        $file = $this->filled($this->exportPath(), [
            'qb-acme-ngn' => ['MATCH'],
            'qb-acme-usd' => ['MATCH', 'v-acme'], // codes are not case sensitive
            'qb-acme-dupe' => ['EXCLUDE', '', 'Duplicate of qb-acme-ngn in QuickBooks'],
            'qb-new' => ['IMPORT_NEW'],
        ]);
        $batchId = $this->post('/api/quickbooks/suppliers/reconciliation/workbook/imports', ['file' => $file], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.summary.ready', 4)
            ->json('data.id');

        // Each request applies a single action: matches first, then exclusions, then imports.
        $apply = fn (array $body = []) => $this->postJson("/api/quickbooks/suppliers/reconciliation/workbook/imports/{$batchId}/apply", $body)->assertOk();
        $applied = fn ($response) => collect($response->json('data.rows'))->whereNotNull('result')->pluck('action')->countBy()->all();

        $response = $apply(['limit' => 1]);
        $response->assertJsonPath('data.status', 'applying')->assertJsonPath('data.progress.remaining', 3);
        $this->assertSame(['MATCH' => 1], $applied($response));
        $this->assertSame(['MATCH' => 2], $applied($apply()));
        $this->assertSame(['MATCH' => 2, 'EXCLUDE' => 1], $applied($apply()));
        $apply()
            ->assertJsonPath('data.status', 'applied')
            ->assertJsonPath('data.progress.remaining', 0);

        $ngn = VendorQuickBooksMapping::query()->where('quickbooks_vendor_id', 'qb-acme-ngn')->firstOrFail();
        $this->assertSame($this->acme->id, (int) $ngn->vendor_id);
        $this->assertSame(VendorQuickBooksMapping::STATUS_APPROVED, $ngn->status);
        $this->assertSame('spreadsheet', $ngn->match_method);
        $this->assertSame($this->finance->id, (int) $ngn->approved_by);
        $this->assertSame($this->acme->id, (int) VendorQuickBooksMapping::query()->where('quickbooks_vendor_id', 'qb-acme-usd')->value('vendor_id'));
        $this->assertSame('qb-acme-ngn', $this->acme->fresh()->quickbooks_vendor_id);
        $this->assertDatabaseHas('quickbooks_supplier_exclusions', ['quickbooks_vendor_id' => 'qb-acme-dupe', 'status' => 'excluded', 'reason' => 'Duplicate of qb-acme-ngn in QuickBooks']);
        $this->assertTrue(Vendor::query()->where('name', 'Fresh Logistics')->exists());

        $rows = $this->rowsById($this->getJson("/api/quickbooks/suppliers/reconciliation/workbook/imports/{$batchId}")->json());
        $this->assertSame('matched', $rows['qb-acme-ngn']['result']);
        $this->assertSame('excluded', $rows['qb-acme-dupe']['result']);
        $this->assertSame('imported', $rows['qb-new']['result']);

        // Applying again changes nothing.
        $this->postJson("/api/quickbooks/suppliers/reconciliation/workbook/imports/{$batchId}/apply")->assertOk()->assertJsonPath('data.status', 'applied');
        $this->assertSame(3, VendorQuickBooksMapping::query()->count());
    }

    public function test_a_failing_row_is_recorded_and_never_leaves_the_batch_stuck(): void
    {
        $this->fakePull([], [
            ['id' => 'qb-new', 'display_name' => 'Fresh Logistics', 'company_name' => 'Fresh Logistics', 'email' => 'ops@fresh.example.com', 'currency' => 'NGN'],
            ['id' => 'qb-gone', 'display_name' => 'Gone Supplies', 'company_name' => 'Gone Supplies', 'email' => 'gone@example.com', 'currency' => 'NGN'],
            ['id' => 'qb-chf', 'display_name' => 'Swiss Supplies', 'company_name' => 'Swiss Supplies', 'email' => 'swiss@example.com', 'currency' => 'CHF'],
        ]);
        $this->mock(QuickBooksService::class, function ($mock) {
            $mock->shouldReceive('readVendor')->with('qb-new')->andReturn(['Id' => 'qb-new', 'DisplayName' => 'Fresh Logistics', 'CompanyName' => 'Fresh Logistics', 'email' => 'ops@fresh.example.com', 'currency' => 'NGN']);
            $mock->shouldReceive('readVendor')->with('qb-gone')->andReturn(null); // deleted in QuickBooks since the export
        });
        Sanctum::actingAs($this->finance);
        $path = $this->exportPath();

        // Unsupported currencies are caught in the preview, not at apply time.
        $preview = $this->post('/api/quickbooks/suppliers/reconciliation/workbook/imports', ['file' => $this->filled($path, [
            'qb-new' => ['IMPORT_NEW'],
            'qb-gone' => ['IMPORT_NEW'],
            'qb-chf' => ['EXCLUDE', '', 'Old Swiss supplier'],
        ])], ['Accept' => 'application/json'])->assertCreated();
        $this->assertStringContainsString('cannot be excluded', $this->rowsById($preview->json())['qb-chf']['errors'][0]);

        $batchId = $preview->json('data.id');
        $this->postJson("/api/quickbooks/suppliers/reconciliation/workbook/imports/{$batchId}/apply")
            ->assertOk()
            ->assertJsonPath('data.status', 'applied')
            ->assertJsonPath('data.progress.results.imported', 1)
            ->assertJsonPath('data.progress.results.failed', 1);
    }

    public function test_spreadsheet_match_may_resolve_an_ambiguous_identity_only_by_choosing_a_candidate(): void
    {
        $first = Vendor::create(['vendor_id' => 'V-DUP-1', 'name' => 'Duplicate Supplier', 'category' => 'goods', 'email' => 'dup-one@example.com', 'status' => 'Active']);
        $second = Vendor::create(['vendor_id' => 'V-DUP-2', 'name' => 'Duplicate Supplier', 'category' => 'goods', 'email' => 'dup-two@example.com', 'status' => 'Active']);
        $this->fakePull([[
            'scm_vendor_id' => null,
            'scm_vendor_name' => null,
            'quickbooks_vendor_id' => 'qb-ambiguous',
            'quickbooks_name' => 'Duplicate Supplier',
            'quickbooks_company_name' => 'Duplicate Supplier',
            'quickbooks_email' => null,
            'currency' => 'NGN',
            'match_method' => 'name',
            'match_status' => 'review_required',
            'candidate_scm_vendor_ids' => [$first->id, $second->id],
            'conflict' => true,
        ]], []);
        Sanctum::actingAs($this->finance);

        $path = $this->exportPath();
        $sheet = (new XlsxReader())->load($path)->getSheetByName('Match worksheet');
        $h = $this->headers($sheet);
        $this->assertSame('Several possible SCM vendors: V-DUP-1, V-DUP-2', $sheet->getCell([$h['Suggestion reason'], 2])->getValue());

        $pick = $this->post('/api/quickbooks/suppliers/reconciliation/workbook/imports', ['file' => $this->filled($path, ['qb-ambiguous' => ['MATCH', 'V-DUP-2']])], ['Accept' => 'application/json']);
        $this->assertSame('ready', $this->rowsById($pick->json())['qb-ambiguous']['status']);

        $wrong = $this->post('/api/quickbooks/suppliers/reconciliation/workbook/imports', ['file' => $this->filled($path, ['qb-ambiguous' => ['MATCH', 'V-DELTA']])], ['Accept' => 'application/json']);
        $row = $this->rowsById($wrong->json())['qb-ambiguous'];
        $this->assertSame('error', $row['status']);
        $this->assertStringContainsString('Multiple suppliers share the normalized company name', $row['errors'][0]);
    }

    public function test_csv_upload_with_semicolons_is_accepted(): void
    {
        $this->defaultPull();
        Sanctum::actingAs($this->finance);
        $csv = "\xEF\xBB\xBFQB vendor ID;Currency;Action;SCM vendor code;Reason / notes\n"
            ."qb-acme-usd;usd;MATCH;V-ACME;\n"
            ."qb-missing;NGN;MATCH;V-ACME;\n"
            ."qb-new;NGN;;;\n";
        $path = tempnam(sys_get_temp_dir(), 'csv-').'.csv';
        file_put_contents($path, $csv);

        $response = $this->post('/api/quickbooks/suppliers/reconciliation/workbook/imports', ['file' => new UploadedFile($path, 'matching.csv', 'text/csv', null, true)], ['Accept' => 'application/json']);

        $response->assertCreated()->assertJsonPath('data.summary.skipped', 1);
        $rows = $this->rowsById($response->json());
        $this->assertSame('ready', $rows['qb-acme-usd']['status']);
        $this->assertStringContainsString('not among the unlinked QuickBooks suppliers', $rows['qb-missing']['errors'][0]);
    }

    public function test_upload_rejects_a_workbook_from_another_quickbooks_company_and_files_without_the_columns(): void
    {
        $this->defaultPull();
        Sanctum::actingAs($this->finance);
        $path = $this->exportPath();
        $spreadsheet = (new XlsxReader())->load($path);
        $spreadsheet->getSheetByName('Meta')->getCell('B2')->setValueExplicit('another-realm', DataType::TYPE_STRING);
        (new XlsxWriter($spreadsheet))->save($path);

        $this->post('/api/quickbooks/suppliers/reconciliation/workbook/imports', ['file' => new UploadedFile($path, 'old.xlsx', null, null, true)], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);

        $csv = tempnam(sys_get_temp_dir(), 'csv-').'.csv';
        file_put_contents($csv, "Name,Email\nAcme,a@example.com\n");
        $this->post('/api/quickbooks/suppliers/reconciliation/workbook/imports', ['file' => new UploadedFile($csv, 'wrong.csv', 'text/csv', null, true)], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);
        $this->assertSame(0, QuickBooksSupplierImportBatch::query()->count());
    }

    public function test_only_the_uploader_can_apply_and_other_roles_cannot_use_the_workbook(): void
    {
        $this->defaultPull();
        Sanctum::actingAs($this->finance);
        $batchId = $this->post('/api/quickbooks/suppliers/reconciliation/workbook/imports', ['file' => $this->filled($this->exportPath(), ['qb-new' => ['IMPORT_NEW']])], ['Accept' => 'application/json'])
            ->assertCreated()
            ->json('data.id');

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'finance']));
        $this->postJson("/api/quickbooks/suppliers/reconciliation/workbook/imports/{$batchId}/apply")->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'employee']));
        $this->getJson('/api/quickbooks/suppliers/reconciliation/workbook')->assertForbidden();
        $this->assertSame(0, QuickBooksSupplierExclusion::query()->count());
        $this->assertFalse(Vendor::query()->where('name', 'Fresh Logistics')->exists());
    }
}
