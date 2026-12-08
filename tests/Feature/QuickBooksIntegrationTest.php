<?php

namespace Tests\Feature;

use App\Exceptions\QuickBooksException;
use App\Http\Controllers\Api\QuickBooksController;
use App\Models\AuditLog;
use App\Models\MRF;
use App\Models\MRFItem;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorQuickBooksMapping;
use App\Models\QuickBooksVendorCreationRequest;
use App\Models\QuickBooksSupplierExclusion;
use App\Services\QuickBooksPayloadValidator;
use App\Services\QuickBooksService;
use App\Services\QuickBooksTokenService;
use App\Services\WorkflowStateService;
use App\Support\QuickBooksRoles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class QuickBooksIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private string $plainAccess = 'plain-access-token-value';

    private string $plainRefresh = 'plain-refresh-token-value';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.quickbooks.client_id' => 'test-client-id',
            'services.quickbooks.client_secret' => 'test-client-secret',
            'services.quickbooks.encryption_key' => 'base64:'.base64_encode(random_bytes(32)),
            'services.quickbooks.redirect_uri' => 'https://supply-chain-backend-hwh6.onrender.com/api/quickbooks/callback',
            'services.quickbooks.environment' => 'production',
            'services.quickbooks.scopes' => 'com.intuit.quickbooks.accounting',
            'services.quickbooks.dry_run' => true,
            'services.quickbooks.writes_enabled' => false,
            'services.quickbooks.default_item_id' => '88',
            'services.quickbooks.default_expense_account_id' => null,
            'services.quickbooks.ap_account_id' => null,
            'services.quickbooks.minor_version' => 75,
            'services.frontend_url' => 'https://scm.emeraldcfze.com',
        ]);
    }

    public function test_tokens_are_stored_as_ciphertext_and_refresh_expiry_covers_100_days(): void
    {
        app(QuickBooksTokenService::class)->store([
            'access_token' => $this->plainAccess,
            'refresh_token' => $this->plainRefresh,
            'expires_in' => 3600,
            'x_refresh_token_expires_in' => 100 * 86400,
        ], 'realm-should-not-leak');

        $storedAccess = SystemSetting::query()->where('key', QuickBooksTokenService::ACCESS_TOKEN)->value('value');
        $storedRefresh = SystemSetting::query()->where('key', QuickBooksTokenService::REFRESH_TOKEN)->value('value');
        $storedRealm = SystemSetting::query()->where('key', QuickBooksTokenService::REALM_ID)->value('value');

        $this->assertIsString($storedAccess);
        $this->assertStringNotContainsString($this->plainAccess, $storedAccess);
        $this->assertStringNotContainsString($this->plainRefresh, (string) $storedRefresh);
        $this->assertStringNotContainsString('realm-should-not-leak', (string) $storedRealm);
        $this->assertFalse(app(QuickBooksTokenService::class)->isRefreshTokenExpired());

        SystemSetting::query()->where('key', QuickBooksTokenService::REFRESH_EXPIRES_AT)->update([
            'value' => now()->subDays(101)->toIso8601String(),
        ]);
        $this->assertTrue(app(QuickBooksTokenService::class)->isRefreshTokenExpired());

        SystemSetting::query()->where('key', QuickBooksTokenService::ACCESS_EXPIRES_AT)->update([
            'value' => now()->addMinutes(4)->toIso8601String(),
        ]);
        $this->assertTrue(app(QuickBooksTokenService::class)->isAccessTokenExpired());

        SystemSetting::query()->where('key', QuickBooksTokenService::ACCESS_EXPIRES_AT)->update([
            'value' => now()->addMinutes(10)->toIso8601String(),
        ]);
        $this->assertFalse(app(QuickBooksTokenService::class)->isAccessTokenExpired());
    }

    public function test_status_endpoint_does_not_leak_secrets(): void
    {
        config([
            'services.quickbooks.default_item_id' => null,
            'services.quickbooks.default_expense_account_id' => null,
        ]);
        $this->storeConnection();
        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'admin']));

        $response = $this->getJson('/api/quickbooks/status');

        $response->assertOk();
        $this->assertSame(
            ['connected', 'needs_reconnect', 'connected_at', 'access_token_expires_at', 'refresh_token_expires_at', 'dry_run', 'writes_enabled', 'default_line_ref_configured'],
            array_keys($response->json('data'))
        );
        $encoded = json_encode($response->json());
        $this->assertStringNotContainsString($this->plainAccess, (string) $encoded);
        $this->assertStringNotContainsString($this->plainRefresh, (string) $encoded);
        $this->assertStringNotContainsString('realm-should-not-leak', (string) $encoded);
        $this->assertStringNotContainsString('test-client-secret', (string) $encoded);
        $this->assertFalse($response->json('data.default_line_ref_configured'));
    }

    public function test_status_reports_when_a_default_line_reference_is_configured(): void
    {
        config(['services.quickbooks.default_item_id' => '88']);
        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'procurement']));

        $this->getJson('/api/quickbooks/status')
            ->assertOk()
            ->assertJsonPath('data.default_line_ref_configured', true)
            ->assertJsonMissingPath('data.realm_id');
    }

    public function test_inspect_accounts_items_returns_trimmed_rows_for_connection_roles(): void
    {
        $this->storeConnection();
        $this->fakeHttp(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, '/query')) {
                $params = [];
                parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
                $query = (string) ($params['query'] ?? '');
                if (str_contains($query, "AccountType = 'Expense'")) {
                    return Http::response([
                        'QueryResponse' => ['Account' => [
                            'Id' => '41',
                            'Name' => 'Office',
                            'AccountType' => 'Expense',
                            'AcctNum' => 'SHOULD_NOT_LEAK',
                        ]],
                    ]);
                }
                if (str_contains($query, 'Accounts Payable')) {
                    return Http::response(['QueryResponse' => ['Account' => []]]);
                }
                if (str_contains($query, 'from Item')) {
                    return Http::response([
                        'QueryResponse' => ['Item' => [
                            'Id' => '88',
                            'Name' => 'Services',
                            'Type' => 'Service',
                            'Description' => 'SHOULD_NOT_LEAK',
                        ]],
                    ]);
                }
            }

            return $this->discoveryResponse($request);
        });

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'procurement_manager']));
        $response = $this->getJson('/api/quickbooks/inspect/accounts-items');
        $response->assertOk()
            ->assertJsonPath('data.accounts.0.Id', '41')
            ->assertJsonPath('data.accounts.0.Name', 'Office')
            ->assertJsonPath('data.accounts.0.AccountType', 'Expense')
            ->assertJsonPath('data.items.0.Id', '88')
            ->assertJsonPath('data.items.0.Type', 'Service');
        $encoded = json_encode($response->json());
        $this->assertStringNotContainsString('SHOULD_NOT_LEAK', (string) $encoded);
        $this->assertStringNotContainsString($this->plainAccess, (string) $encoded);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    public function test_connection_management_roles_are_allowed_and_others_are_forbidden(): void
    {
        $this->storeConnection();
        $this->fakeHttp(function (Request $request) {
            if (str_contains($request->url(), 'tokens/revoke')) {
                return Http::response('', 200);
            }
            if (str_contains($request->url(), '/query')) {
                return Http::response(['QueryResponse' => [
                    'Vendor' => [['Id' => '1', 'DisplayName' => 'V']],
                    'PurchaseOrder' => [['Id' => '2', 'DocNumber' => '1']],
                    'Account' => [['Id' => '3', 'Name' => 'Expense', 'AccountType' => 'Expense']],
                    'Item' => [['Id' => '4', 'Name' => 'Service', 'Type' => 'Service']],
                ]]);
            }

            return $this->discoveryResponse($request);
        });

        $allowed = QuickBooksRoles::CONNECTION_ROLES;
        $denied = ['procurement', 'logistics_manager', 'finance', 'employee'];
        $endpoints = [
            ['POST', '/api/quickbooks/connect'],
            ['POST', '/api/quickbooks/disconnect'],
            ['GET', '/api/quickbooks/inspect/accounts-items'],
            ['GET', '/api/quickbooks/inspect/vendors'],
            ['GET', '/api/quickbooks/inspect/purchase-orders'],
        ];

        foreach ($allowed as $role) {
            Sanctum::actingAs(User::factory()->create(['supply_chain_role' => $role]));
            foreach ($endpoints as [$method, $uri]) {
                if (! str_contains($uri, '/connect')) {
                    $this->storeConnection();
                }
                $response = $this->json($method, $uri);
                $this->assertSame(
                    200,
                    $response->status(),
                    "Expected 200 for {$role} on {$method} {$uri}, got {$response->status()}",
                );
            }
        }

        foreach ($denied as $role) {
            Sanctum::actingAs(User::factory()->create(['supply_chain_role' => $role]));
            foreach ($endpoints as [$method, $uri]) {
                $this->json($method, $uri)->assertForbidden();
            }
        }
    }

    public function test_disconnect_endpoint_writes_audit_entry_and_revokes_at_intuit(): void
    {
        $this->storeConnection();
        $this->fakeHttp(function (Request $request) {
            if (str_contains($request->url(), 'tokens/revoke')) {
                return Http::response('', 200);
            }

            return $this->discoveryResponse($request);
        });

        $user = User::factory()->create(['supply_chain_role' => 'procurement_manager']);
        Sanctum::actingAs($user);

        $this->postJson('/api/quickbooks/disconnect')->assertOk();

        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_contains($request->url(), 'tokens/revoke'));
        $this->assertSame(0, SystemSetting::query()->where('category', SystemSetting::CATEGORY_QUICKBOOKS)->count());

        $audit = AuditLog::query()->where('action', 'quickbooks_disconnect')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame($user->id, $audit->actor_id);
        $this->assertSame('procurement_manager', $audit->payload['role'] ?? null);
        $this->assertSame('quickbooks_disconnect', $audit->payload['action'] ?? null);
        $this->assertArrayHasKey('timestamp', $audit->payload ?? []);
        $encoded = json_encode($audit->toArray());
        $this->assertStringNotContainsString($this->plainAccess, (string) $encoded);
        $this->assertStringNotContainsString($this->plainRefresh, (string) $encoded);
        $this->assertStringNotContainsString('realm-should-not-leak', (string) $encoded);
    }

    public function test_mrf_and_vendor_responses_include_quickbooks_fields(): void
    {
        $mrf = $this->makeSignedPo();
        $mrf->quickbooks_po_id = 'PO-9';
        $mrf->quickbooks_sync_status = 'Open';
        $mrf->quickbooks_synced_at = now();
        $mrf->save();
        $mrf->selectedVendor->quickbooks_vendor_id = 'V-77';
        $mrf->selectedVendor->save();

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'procurement_manager']));

        $this->getJson('/api/mrfs/'.$mrf->formatted_id.'?for_po=1')
            ->assertOk()
            ->assertJsonPath('quickbooks_po_id', 'PO-9')
            ->assertJsonPath('quickbooks_sync_status', 'Open')
            ->assertJsonPath('signed_po_url', 'https://s3.example/signed.pdf');

        $listRow = $mrf->fresh()->toListApiArray();
        $this->assertSame('PO-9', $listRow['quickbooks_po_id']);
        $this->assertSame('Open', $listRow['quickbooks_sync_status']);
        $this->assertNotEmpty($listRow['quickbooks_synced_at']);
        $this->assertSame('https://s3.example/signed.pdf', $listRow['signed_po_url']);

        $this->getJson('/api/vendors?dropdown=1&search='.$mrf->selectedVendor->vendor_id)
            ->assertOk()
            ->assertJsonPath('data.0.quickbooks_vendor_id', 'V-77');
    }

    public function test_callback_always_redirects_and_has_no_auth_middleware(): void
    {
        $route = collect(app('router')->getRoutes())->first(function ($route) {
            return $route->uri() === 'api/quickbooks/callback';
        });
        $this->assertNotNull($route);
        $this->assertFalse(collect($route->gatherMiddleware())->contains(fn ($middleware) => str_contains((string) $middleware, 'auth')));

        $invalid = $this->get('/api/quickbooks/callback?code=LEAKED_CODE&state=short&realmId=1');
        $invalid->assertStatus(302)
            ->assertRedirect('https://scm.emeraldcfze.com/settings?tab=integrations&error=invalid_state')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $cacheControl = (string) $invalid->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('no-cache', $cacheControl);
        $this->assertStringNotContainsString('LEAKED_CODE', (string) $invalid->headers->get('Location'));
        $state = str_repeat('b', 40);
        Cache::put('qb_oauth_state_'.$state, ['issued_at' => 1], now()->addMinutes(10));
        $this->get('/api/quickbooks/callback?error=access_denied&state='.$state.'&code=LEAKED_CODE')
            ->assertStatus(302)
            ->assertRedirect('https://scm.emeraldcfze.com/settings?tab=integrations&error=access_denied');

        $state = str_repeat('c', 40);
        Cache::put('qb_oauth_state_'.$state, ['issued_at' => 1], now()->addMinutes(10));
        $this->get('/api/quickbooks/callback?state='.$state.'&realmId=123')
            ->assertStatus(302)
            ->assertRedirect('https://scm.emeraldcfze.com/settings?tab=integrations&error=token_exchange_failed');

        $this->fakeDiscovery();
        $this->fakeHttp(function (Request $request) {
            if (str_contains($request->url(), 'tokens/bearer')) {
                return Http::response(['error' => 'invalid_grant'], 400);
            }

            return $this->discoveryResponse($request);
        });
        $state = str_repeat('d', 40);
        Cache::put('qb_oauth_state_'.$state, ['issued_at' => 1], now()->addMinutes(10));
        $this->get('/api/quickbooks/callback?code=auth-code&state='.$state.'&realmId=12345')
            ->assertStatus(302)
            ->assertRedirect('https://scm.emeraldcfze.com/settings?tab=integrations&error=token_exchange_failed');
        $this->assertNull(SystemSetting::query()->where('key', QuickBooksTokenService::ACCESS_TOKEN)->value('value'));

        $this->fakeHttp(function (Request $request) {
            if (str_contains($request->url(), 'tokens/bearer')) {
                return Http::response([
                    'access_token' => $this->plainAccess,
                    'refresh_token' => $this->plainRefresh,
                    'expires_in' => 3600,
                    'x_refresh_token_expires_in' => 8640000,
                ]);
            }

            return $this->discoveryResponse($request);
        });
        $state = str_repeat('e', 40);
        Cache::put('qb_oauth_state_'.$state, ['issued_at' => 1], now()->addMinutes(10));
        $success = $this->get('/api/quickbooks/callback?code=auth-code&state='.$state.'&realmId=12345');
        $success->assertStatus(302)
            ->assertRedirect('https://scm.emeraldcfze.com/settings?tab=integrations&quickbooks=connected');
        $this->assertStringNotContainsString('auth-code', (string) $success->headers->get('Location'));
        $stored = (string) SystemSetting::query()->where('key', QuickBooksTokenService::ACCESS_TOKEN)->value('value');
        $this->assertNotSame($this->plainAccess, $stored);
        $this->assertStringNotContainsString($this->plainAccess, $stored);
    }

    public function test_refresh_runs_once_when_a_completed_refresh_is_already_stored(): void
    {
        $this->storeConnection(60);
        $calls = 0;
        $this->fakeHttp(function (Request $request) use (&$calls) {
            if ($request->method() === 'POST' && str_contains($request->url(), 'tokens/bearer')) {
                $calls++;

                return Http::response([
                    'access_token' => 'rotated-access',
                    'refresh_token' => 'rotated-refresh',
                    'expires_in' => 3600,
                    'x_refresh_token_expires_in' => 8640000,
                ]);
            }

            return $this->discoveryResponse($request);
        });

        $tokens = app(QuickBooksTokenService::class);
        $tokens->refresh(false);
        $tokens->refresh(false);

        $this->assertSame(1, $calls);
        $this->assertSame('rotated-refresh', $this->decrypted(QuickBooksTokenService::REFRESH_TOKEN));
    }

    public function test_unauthorized_query_refreshes_once_and_retries_once(): void
    {
        $this->storeConnection(3600);
        $refreshed = false;
        $refreshCalls = 0;
        $this->fakeHttp(function (Request $request) use (&$refreshed, &$refreshCalls) {
            if ($request->method() === 'POST' && str_contains($request->url(), 'tokens/bearer')) {
                $refreshCalls++;
                $refreshed = true;

                return Http::response([
                    'access_token' => 'rotated-access',
                    'refresh_token' => 'rotated-refresh',
                    'expires_in' => 3600,
                    'x_refresh_token_expires_in' => 8640000,
                ]);
            }
            if (str_contains($request->url(), 'quickbooks.api.intuit.com')) {
                if (! $refreshed) {
                    return Http::response([
                        'Fault' => ['Error' => [['code' => '3200', 'Message' => 'SECRET_SHOULD_NOT_BE_LOGGED']]],
                    ], 401, ['intuit_tid' => 'tid-401']);
                }

                return Http::response(['QueryResponse' => []], 200, ['intuit_tid' => 'tid-ok']);
            }

            return $this->discoveryResponse($request);
        });

        app(QuickBooksService::class)->get('/query', [
            'query' => 'select * from CompanyInfo',
            'operation' => 'update',
        ]);
        app(QuickBooksService::class)->get('/query', ['query' => 'select * from CompanyInfo']);

        $this->assertSame(1, $refreshCalls);
        $urls = collect(Http::recorded())
            ->map(fn ($pair) => $pair[0]->url())
            ->filter(fn ($url) => str_contains($url, 'quickbooks.api.intuit.com'))
            ->values();
        $this->assertGreaterThan(0, $urls->count());
        foreach ($urls as $url) {
            $this->assertSame(1, substr_count($url, '?'));
        }
        $this->assertStringContainsString('operation=update', $urls->first());
        $this->assertStringContainsString('minorversion=75', $urls->first());
    }

    public function test_disconnect_revokes_and_still_deletes_rows_when_revocation_fails(): void
    {
        $this->storeConnection();
        $this->fakeHttp(function (Request $request) {
            if (str_contains($request->url(), 'tokens/revoke')) {
                return Http::response('', 200);
            }

            return $this->discoveryResponse($request);
        });

        app(QuickBooksTokenService::class)->disconnect(app(\App\Services\QuickBooksDiscoveryService::class));

        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && str_contains($request->url(), 'tokens/revoke'));
        $this->assertSame(0, SystemSetting::query()->where('category', SystemSetting::CATEGORY_QUICKBOOKS)->count());

        $this->storeConnection();
        $logged = $this->captureLogs();
        $this->fakeHttp(function (Request $request) {
            if (str_contains($request->url(), 'tokens/revoke')) {
                return Http::response('SECRET_REVOKE_BODY', 500);
            }

            return $this->discoveryResponse($request);
        });
        app(QuickBooksTokenService::class)->disconnect(app(\App\Services\QuickBooksDiscoveryService::class));

        $this->assertSame(0, SystemSetting::query()->where('category', SystemSetting::CATEGORY_QUICKBOOKS)->count());
        $this->assertTrue(collect($logged)->contains(function (MessageLogged $log) {
            $encoded = (string) json_encode($log->context);

            return $log->message === 'QuickBooks request failed'
                && ! str_contains($encoded, $this->plainRefresh)
                && ! str_contains($encoded, 'SECRET_REVOKE_BODY');
        }));
    }

    public function test_post_is_blocked_while_dry_run_or_writes_are_disabled(): void
    {
        $this->fakeHttp();

        config(['services.quickbooks.dry_run' => true, 'services.quickbooks.writes_enabled' => true]);
        try {
            app(QuickBooksService::class)->post('/purchaseorder', ['Line' => [['Description' => 'SECRET_LINE']]]);
            $this->fail('Dry run allowed a POST.');
        } catch (QuickBooksException $e) {
            $this->assertSame(409, $e->status);
        }

        config(['services.quickbooks.dry_run' => false, 'services.quickbooks.writes_enabled' => false]);
        try {
            app(QuickBooksService::class)->post('/purchaseorder', ['Line' => [['Description' => 'SECRET_LINE']]]);
            $this->fail('Disabled writes allowed a POST.');
        } catch (QuickBooksException $e) {
            $this->assertSame(409, $e->status);
        }

        Http::assertNothingSent();
    }

    public function test_sync_requires_a_verified_vendor_mapping_and_never_creates_one(): void
    {
        $mrf = $this->makeSignedPo();
        $this->storeConnection();
        $this->mock(QuickBooksService::class, function ($mock) {
            $mock->shouldNotReceive('findVendorByName');
            $mock->shouldNotReceive('createVendor');
        });

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'procurement_manager']));
        $this->postJson('/api/quickbooks/sync-po/'.$mrf->id)
            ->assertStatus(422)
            ->assertJsonPath('code', 'QB_VENDOR_MAPPING_REQUIRED')
            ->assertJsonPath('data.blocked_reason', 'vendor_mapping_required');

        $this->assertNull($mrf->fresh()->quickbooks_po_id);
    }

    public function test_sync_blocks_a_quickbooks_vendor_with_the_wrong_currency(): void
    {
        $mrf = $this->makeSignedPo();
        $this->storeConnection();
        VendorQuickBooksMapping::create([
            'vendor_id' => $mrf->selectedVendor->id,
            'realm_id' => 'realm-should-not-leak',
            'currency' => 'NGN',
            'quickbooks_vendor_id' => '77',
            'status' => VendorQuickBooksMapping::STATUS_APPROVED,
            'match_method' => 'email',
        ]);
        $this->mock(QuickBooksService::class, function ($mock) {
            $mock->shouldReceive('readVendor')->once()->andReturn([
                'Id' => '77',
                'DisplayName' => 'Acme',
                'currency' => 'USD',
            ]);
            $mock->shouldNotReceive('post');
        });

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'procurement_manager']));
        $this->postJson('/api/quickbooks/sync-po/'.$mrf->id)
            ->assertStatus(422)
            ->assertJsonPath('code', 'QB_VENDOR_CURRENCY_MISMATCH')
            ->assertJsonPath('data.blocked_reason', 'vendor_currency_mismatch');
    }

    public function test_sync_requires_currency_mapping_for_gbp_and_eur(): void
    {
        foreach (['GBP', 'EUR'] as $currency) {
            $mrf = $this->makeSignedPo();
            $mrf->update(['currency' => $currency]);
            $this->storeConnection();
            $this->mock(QuickBooksService::class, function ($mock) {
                $mock->shouldNotReceive('findVendorByName');
                $mock->shouldNotReceive('readVendor');
                $mock->shouldNotReceive('post');
            });

            Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'procurement_manager']));
            $this->postJson('/api/quickbooks/sync-po/'.$mrf->id)
                ->assertStatus(422)
                ->assertJsonPath('code', 'QB_VENDOR_MAPPING_REQUIRED')
                ->assertJsonPath('data.blocked_reason', 'vendor_mapping_required');
        }
    }

    public function test_sync_accepts_a_verified_vendor_currency_in_dry_run_without_posting(): void
    {
        $mrf = $this->makeSignedPo();
        $this->storeConnection();
        VendorQuickBooksMapping::create([
            'vendor_id' => $mrf->selectedVendor->id,
            'realm_id' => 'realm-should-not-leak',
            'currency' => 'NGN',
            'quickbooks_vendor_id' => '77',
            'status' => VendorQuickBooksMapping::STATUS_APPROVED,
            'match_method' => 'email',
        ]);
        $this->mock(QuickBooksService::class, function ($mock) {
            $mock->shouldReceive('readVendor')->once()->andReturn([
                'Id' => '77',
                'DisplayName' => 'Acme',
                'currency' => 'NGN',
            ]);
            $mock->shouldReceive('accountingContext')->once()->andReturn([
                'home_currency' => 'NGN',
                'multi_currency' => false,
                'ap_accounts' => [],
            ]);
            $mock->shouldReceive('findPurchaseOrderByDocNumber')->once()->andReturnNull();
            $mock->shouldNotReceive('post');
        });
        $this->mock(QuickBooksPayloadValidator::class, function ($mock) {
            $mock->shouldReceive('validate')->once()->andReturn([
                'passed' => true,
                'results' => [],
                'assumptions' => [],
            ]);
        });

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'procurement_manager']));
        $this->postJson('/api/quickbooks/sync-po/'.$mrf->id)
            ->assertOk()
            ->assertJsonPath('data.passed', true)
            ->assertJsonPath('dry_run', true);
    }

    public function test_supplier_mapping_approval_supports_each_currency_and_blocks_duplicate_profiles(): void
    {
        $this->storeConnection();
        $vendor = Vendor::create([
            'vendor_id' => 'V-MULTI',
            'name' => 'Multi Currency Supplier',
            'category' => 'goods',
            'email' => 'multi@example.com',
            'status' => 'Active',
        ]);
        $this->mock(QuickBooksService::class, function ($mock) {
            // Four mappings are verified in QuickBooks; the duplicate is refused before any QuickBooks read.
            $mock->shouldReceive('readVendor')->times(4)->andReturnUsing(function (string $id) {
                return ['Id' => $id, 'DisplayName' => 'Multi Currency Supplier', 'currency' => match ($id) {
                    'ngn-1' => 'NGN',
                    'usd-1' => 'USD',
                    'gbp-1' => 'GBP',
                    'eur-1' => 'EUR',
                    default => 'NGN',
                }];
            });
            $mock->shouldNotReceive('post');
        });

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'finance']));
        foreach ([['NGN', 'ngn-1'], ['USD', 'usd-1'], ['GBP', 'gbp-1'], ['EUR', 'eur-1']] as [$currency, $id]) {
            $this->postJson('/api/quickbooks/suppliers/mappings', [
                'vendor_id' => $vendor->id,
                'quickbooks_vendor_id' => $id,
                'currency' => $currency,
                'match_method' => 'email',
            ])->assertCreated();
        }

        $otherVendor = Vendor::create([
            'vendor_id' => 'V-OTHER',
            'name' => 'Other Supplier',
            'category' => 'goods',
            'email' => 'other@example.com',
            'status' => 'Active',
        ]);
        $this->postJson('/api/quickbooks/suppliers/mappings', [
            'vendor_id' => $otherVendor->id,
            'quickbooks_vendor_id' => 'ngn-1',
            'currency' => 'NGN',
            'match_method' => 'name',
        ])->assertStatus(409)
            ->assertJsonPath('code', 'QB_SUPPLIER_IDENTITY_CONFLICT')
            ->assertJsonPath('conflict_type', 'quickbooks_vendor_already_mapped')
            ->assertJsonPath('conflict.conflicting_vendor_id', $vendor->id);

        $this->assertSame(4, VendorQuickBooksMapping::query()->where('vendor_id', $vendor->id)->count());
        $this->assertSame(0, VendorQuickBooksMapping::query()->where('vendor_id', $otherVendor->id)->count());
    }

    public function test_supplier_mapping_approval_uses_company_name_when_display_name_differs(): void
    {
        $this->storeConnection();
        $vendor = Vendor::create([
            'vendor_id' => 'V-COMPANY-NAME',
            'name' => 'Acme Holdings',
            'category' => 'goods',
            'email' => 'acme@example.com',
            'status' => 'Active',
        ]);
        $this->mock(QuickBooksService::class, function ($mock) {
            $mock->shouldReceive('readVendor')->once()->andReturn([
                'Id' => 'company-name-1',
                'DisplayName' => 'Acme Holdings - Lagos',
                'CompanyName' => 'Acme Holdings',
                'email' => 'acme@example.com',
                'currency' => 'NGN',
            ]);
            $mock->shouldNotReceive('post');
        });

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'finance']));
        $this->postJson('/api/quickbooks/suppliers/mappings', [
            'vendor_id' => $vendor->id,
            'quickbooks_vendor_id' => 'company-name-1',
            'currency' => 'NGN',
            'match_method' => 'email_and_name',
        ])->assertCreated();
    }

    public function test_supplier_mapping_approval_returns_structured_legacy_conflict(): void
    {
        $this->storeConnection();
        $vendor = Vendor::create([
            'vendor_id' => 'V-LEGACY-CONFLICT',
            'name' => 'Legacy Supplier',
            'category' => 'goods',
            'email' => 'legacy@example.com',
            'status' => 'Active',
            'quickbooks_vendor_id' => 'legacy-qb-1',
        ]);
        $this->mock(QuickBooksService::class)->shouldNotReceive('readVendor');

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'finance']));
        $this->postJson('/api/quickbooks/suppliers/mappings', [
            'vendor_id' => $vendor->id,
            'quickbooks_vendor_id' => 'proposed-qb-1',
            'currency' => 'NGN',
            'match_method' => 'manual',
        ])->assertStatus(409)
            ->assertJsonPath('code', 'QB_SUPPLIER_IDENTITY_CONFLICT')
            ->assertJsonPath('conflict_type', 'legacy_vendor_id_conflict')
            ->assertJsonPath('conflict.legacy_quickbooks_vendor_id', 'legacy-qb-1')
            ->assertJsonPath('conflict.proposed_quickbooks_vendor_id', 'proposed-qb-1');
    }

    public function test_supplier_mapping_approval_returns_structured_mapping_conflicts(): void
    {
        $this->storeConnection();
        $vendor = Vendor::create([
            'vendor_id' => 'V-MAPPING-CONFLICT',
            'name' => 'Mapping Supplier',
            'category' => 'goods',
            'email' => 'mapping@example.com',
            'status' => 'Active',
        ]);
        $otherVendor = Vendor::create([
            'vendor_id' => 'V-OTHER-MAPPING',
            'name' => 'Other Mapping Supplier',
            'category' => 'goods',
            'email' => 'other-mapping@example.com',
            'status' => 'Active',
        ]);
        VendorQuickBooksMapping::create([
            'vendor_id' => $otherVendor->id,
            'realm_id' => 'realm-should-not-leak',
            'currency' => 'NGN',
            'quickbooks_vendor_id' => 'shared-qb-1',
            'status' => VendorQuickBooksMapping::STATUS_APPROVED,
            'match_method' => 'email',
        ]);
        $this->mock(QuickBooksService::class)->shouldNotReceive('readVendor');

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'finance']));
        $this->postJson('/api/quickbooks/suppliers/mappings', [
            'vendor_id' => $vendor->id,
            'quickbooks_vendor_id' => 'shared-qb-1',
            'currency' => 'NGN',
            'match_method' => 'manual',
        ])->assertStatus(409)
            ->assertJsonPath('conflict_type', 'quickbooks_vendor_already_mapped')
            ->assertJsonPath('conflict.conflicting_vendor_id', $otherVendor->id);

        VendorQuickBooksMapping::create([
            'vendor_id' => $vendor->id,
            'realm_id' => 'realm-should-not-leak',
            'currency' => 'USD',
            'quickbooks_vendor_id' => 'existing-qb-1',
            'status' => VendorQuickBooksMapping::STATUS_APPROVED,
            'match_method' => 'email',
        ]);
        $this->postJson('/api/quickbooks/suppliers/mappings', [
            'vendor_id' => $vendor->id,
            'quickbooks_vendor_id' => 'proposed-qb-2',
            'currency' => 'USD',
            'match_method' => 'manual',
        ])->assertStatus(409)
            ->assertJsonPath('conflict_type', 'supplier_currency_mapping_exists')
            ->assertJsonPath('conflict.existing_quickbooks_vendor_id', 'existing-qb-1');
    }

    public function test_supplier_mapping_approval_returns_structured_ambiguous_identity_conflict(): void
    {
        $this->storeConnection();
        $first = Vendor::create([
            'vendor_id' => 'V-DUPLICATE-1',
            'name' => 'Duplicate Supplier',
            'category' => 'goods',
            'email' => 'duplicate-one@example.com',
            'status' => 'Active',
        ]);
        $second = Vendor::create([
            'vendor_id' => 'V-DUPLICATE-2',
            'name' => 'Duplicate Supplier',
            'category' => 'goods',
            'email' => 'duplicate-two@example.com',
            'status' => 'Active',
        ]);
        $this->mock(QuickBooksService::class, function ($mock) {
            $mock->shouldReceive('readVendor')->once()->andReturn([
                'Id' => 'ambiguous-qb-1',
                'DisplayName' => 'Duplicate Supplier',
                'CompanyName' => 'Duplicate Supplier',
                'email' => null,
                'currency' => 'NGN',
            ]);
        });

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'finance']));
        $this->postJson('/api/quickbooks/suppliers/mappings', [
            'vendor_id' => $first->id,
            'quickbooks_vendor_id' => 'ambiguous-qb-1',
            'currency' => 'NGN',
            'match_method' => 'name',
        ])->assertStatus(409)
            ->assertJsonPath('conflict_type', 'identity_ambiguous')
            ->assertJsonPath('conflict.identity_reason', 'multiple_name_matches')
            ->assertJsonPath('conflict.candidate_vendor_ids.0', $first->id)
            ->assertJsonPath('conflict.candidate_vendor_ids.1', $second->id);
    }

    public function test_repeated_approval_of_identical_mapping_is_idempotent(): void
    {
        $this->storeConnection();
        $vendor = Vendor::create([
            'vendor_id' => 'V-IDEMPOTENT',
            'name' => 'Idempotent Supplier',
            'category' => 'goods',
            'email' => 'idempotent@example.com',
            'status' => 'Active',
        ]);
        $actor = User::factory()->create(['supply_chain_role' => 'finance']);
        $mapping = VendorQuickBooksMapping::create([
            'vendor_id' => $vendor->id,
            'realm_id' => 'realm-should-not-leak',
            'currency' => 'USD',
            'quickbooks_vendor_id' => 'idempotent-qb-1',
            'status' => VendorQuickBooksMapping::STATUS_APPROVED,
            'match_method' => 'email',
            'approved_by' => $actor->id,
            'approved_at' => now()->subMinute(),
        ]);
        $this->mock(QuickBooksService::class)->shouldNotReceive('readVendor');

        Sanctum::actingAs($actor);
        $response = $this->postJson('/api/quickbooks/suppliers/mappings', [
            'vendor_id' => $vendor->id,
            'quickbooks_vendor_id' => 'idempotent-qb-1',
            'currency' => 'USD',
            'match_method' => 'email',
        ])->assertCreated();

        $this->assertSame($mapping->id, $response->json('data.id'));
        $this->assertSame(1, VendorQuickBooksMapping::query()->where('vendor_id', $vendor->id)->count());
    }

    public function test_supplier_import_is_pending_and_does_not_write_to_quickbooks(): void
    {
        $this->storeConnection();
        $this->mock(QuickBooksService::class, function ($mock) {
            $mock->shouldReceive('readVendor')->once()->andReturn([
                'Id' => 'import-1',
                'DisplayName' => 'Imported Supplier',
                'currency' => 'USD',
            ]);
            $mock->shouldNotReceive('post');
        });

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'finance']));
        $response = $this->postJson('/api/quickbooks/suppliers/import', [
            'quickbooks_vendor_id' => 'import-1',
            'currency' => 'USD',
        ])->assertCreated();

        $vendor = Vendor::query()->where('name', 'Imported Supplier')->firstOrFail();
        $this->assertSame('Pending', $vendor->status);
        $this->assertSame('quickbooks_import', $vendor->onboarding_source);
        $this->assertSame('pending', $response->json('data.mapping.status'));
        $this->assertSame(1, VendorQuickBooksMapping::query()->where('vendor_id', $vendor->id)->count());
    }

    public function test_reconciliation_preview_reports_ambiguous_supplier_matches(): void
    {
        $this->storeConnection();
        $pull = \Mockery::mock(\App\Services\QuickBooksPullService::class);
        $pull->shouldReceive('pullVendors')->once()->andReturn([
            'matched' => [[
                'quickbooks_vendor_id' => 'ambiguous-1',
                'quickbooks_name' => 'ECM Transport Services',
                'quickbooks_email' => 'new@example.com',
                'currency' => 'NGN',
                'match_status' => 'review_required',
                'candidate_scm_vendor_ids' => [1, 2],
            ]],
            'unmatched' => [],
        ]);
        $this->app->instance(\App\Services\QuickBooksPullService::class, $pull);

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'finance']));
        $this->getJson('/api/quickbooks/suppliers/reconciliation')
            ->assertOk()
            ->assertJsonPath('data.matched.0.match_status', 'review_required')
            ->assertJsonPath('data.matched.0.mapping_status', null);
    }

    public function test_supplier_mapping_approval_handles_a_quickbooks_supplier_without_email(): void
    {
        $this->storeConnection();
        $vendor = Vendor::create([
            'vendor_id' => 'V-NO-EMAIL',
            'name' => 'No Email Supplier',
            'category' => 'goods',
            'email' => 'local@example.com',
            'status' => 'Active',
        ]);
        $this->mock(QuickBooksService::class, function ($mock) {
            $mock->shouldReceive('readVendor')->once()->with('no-email-1')->andReturn([
                'Id' => 'no-email-1',
                'DisplayName' => 'No Email Supplier',
                'currency' => 'NGN',
            ]);
            $mock->shouldNotReceive('post');
        });

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'finance']));
        $this->postJson('/api/quickbooks/suppliers/mappings', [
            'vendor_id' => $vendor->id,
            'quickbooks_vendor_id' => 'no-email-1',
            'currency' => 'NGN',
            'match_method' => 'name',
        ])->assertCreated()
            ->assertJsonPath('data.quickbooks_vendor_id', 'no-email-1');

        $this->assertDatabaseHas('vendor_quickbooks_mappings', [
            'vendor_id' => $vendor->id,
            'quickbooks_vendor_id' => 'no-email-1',
            'currency' => 'NGN',
        ]);
    }

    public function test_bulk_supplier_preview_classifies_candidates_and_possible_duplicates(): void
    {
        $this->storeConnection();
        Vendor::create([
            'vendor_id' => 'V-EXISTING-BULK',
            'name' => 'Existing Bulk Supplier',
            'category' => 'goods',
            'email' => 'existing-bulk@example.com',
            'status' => 'Active',
        ]);
        $pull = \Mockery::mock(\App\Services\QuickBooksPullService::class);
        $pull->shouldReceive('pullVendors')->once()->andReturn([
            'matched' => [],
            'unmatched' => [
                ['id' => 'bulk-business', 'display_name' => 'New Business Limited', 'company_name' => 'New Business Limited', 'email' => 'new-business@example.com', 'currency' => 'USD'],
                ['id' => 'bulk-duplicate', 'display_name' => 'Existing Bulk Supplier', 'company_name' => 'Existing Bulk Supplier', 'email' => 'different@example.com', 'currency' => 'NGN'],
            ],
        ]);
        $this->app->instance(\App\Services\QuickBooksPullService::class, $pull);

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'finance']));
        $this->getJson('/api/quickbooks/suppliers/reconciliation/bulk-preview?per_page=50')
            ->assertOk()
            ->assertJsonPath('data.items.0.classification', 'business_import_candidate')
            ->assertJsonPath('data.items.1.classification', 'possible_duplicate');
    }

    public function test_bulk_supplier_preview_only_flags_person_like_names_as_individuals(): void
    {
        $this->storeConnection();
        $pull = \Mockery::mock(\App\Services\QuickBooksPullService::class);
        $pull->shouldReceive('pullVendors')->once()->andReturn([
            'matched' => [],
            'unmatched' => [
                ['id' => 'person-1', 'display_name' => 'John Smith', 'company_name' => 'John Smith', 'email' => 'john@example.com', 'currency' => 'USD'],
                ['id' => 'person-2', 'display_name' => 'Adaeze Okafor', 'company_name' => 'Adaeze Okafor', 'email' => 'adaeze@example.com', 'currency' => 'NGN'],
                ['id' => 'biz-1', 'display_name' => 'Acme Logistics', 'company_name' => 'Acme Logistics', 'email' => 'ops@acme.example.com', 'currency' => 'USD'],
                ['id' => 'biz-2', 'display_name' => 'Delta Oil Suppliers', 'company_name' => 'Delta Oil Suppliers', 'email' => 'sales@delta.example.com', 'currency' => 'NGN'],
                ['id' => 'biz-3', 'display_name' => 'Okafor and Sons', 'company_name' => 'Okafor and Sons', 'email' => 'info@okafor.example.com', 'currency' => 'NGN'],
                ['id' => 'person-3', 'display_name' => 'Tyra Banks', 'company_name' => 'Tyra Banks', 'email' => 'tyra@example.com', 'currency' => 'USD'],
                ['id' => 'person-4', 'display_name' => 'Ọlá Adébáyọ̀', 'company_name' => 'Ọlá Adébáyọ̀', 'email' => 'ola@example.com', 'currency' => 'NGN'],
                ['id' => 'person-5', 'display_name' => 'Tunde Bakare Jr.', 'company_name' => 'Tunde Bakare Jr.', 'email' => 'tunde@example.com', 'currency' => 'NGN'],
                ['id' => 'biz-4', 'display_name' => 'Total Energies', 'company_name' => 'Total Energies', 'email' => 'sales@total.example.com', 'currency' => 'USD'],
                ['id' => 'biz-5', 'display_name' => 'Acme Ltd.', 'company_name' => 'Acme Ltd.', 'email' => 'sales@acme-ltd.example.com', 'currency' => 'USD'],
            ],
        ]);
        $this->app->instance(\App\Services\QuickBooksPullService::class, $pull);

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'finance']));
        $items = collect($this->getJson('/api/quickbooks/suppliers/reconciliation/bulk-preview?per_page=50')
            ->assertOk()
            ->json('data.items'))->pluck('classification', 'id');

        $this->assertSame('likely_individual', $items['person-1']);
        $this->assertSame('likely_individual', $items['person-2']);
        $this->assertSame('business_import_candidate', $items['biz-1']);
        $this->assertSame('business_import_candidate', $items['biz-2']);
        $this->assertSame('business_import_candidate', $items['biz-3']);
        $this->assertSame('likely_individual', $items['person-3'], 'Surnames that are also trade words must not pass as businesses.');
        $this->assertSame('likely_individual', $items['person-4'], 'Names with diacritics must be checked as person names.');
        $this->assertSame('likely_individual', $items['person-5']);
        $this->assertSame('business_import_candidate', $items['biz-4']);
        $this->assertSame('business_import_candidate', $items['biz-5']);
    }

    public function test_bulk_import_returns_mixed_results_and_retries_are_safe(): void
    {
        $this->storeConnection();
        $pull = \Mockery::mock(\App\Services\QuickBooksPullService::class);
        $pull->shouldReceive('pullVendors')->once()->andReturn([
            'matched' => [],
            'unmatched' => [
                ['id' => 'bulk-import-1', 'display_name' => 'Bulk Import Supplier', 'company_name' => 'Bulk Import Supplier', 'email' => 'bulk-import@example.com', 'currency' => 'USD'],
                ['id' => 'bulk-import-duplicate', 'display_name' => 'Missing Evidence', 'company_name' => null, 'email' => null, 'currency' => 'USD'],
            ],
        ]);
        $this->app->instance(\App\Services\QuickBooksPullService::class, $pull);
        $this->mock(QuickBooksService::class, function ($mock) {
            $mock->shouldReceive('readVendor')->once()->with('bulk-import-1')->andReturn([
                'Id' => 'bulk-import-1', 'DisplayName' => 'Bulk Import Supplier', 'currency' => 'USD',
            ]);
            $mock->shouldNotReceive('post');
        });

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'finance']));
        $payload = ['records' => [
            ['quickbooks_vendor_id' => 'bulk-import-1', 'currency' => 'USD'],
            ['quickbooks_vendor_id' => 'bulk-import-duplicate', 'currency' => 'USD'],
        ]];
        $this->postJson('/api/quickbooks/suppliers/bulk-import', $payload)
            ->assertStatus(207)
            ->assertJsonPath('data.results.0.result', 'imported')
            ->assertJsonPath('data.results.1.result', 'skipped');
        $this->assertDatabaseCount('vendor_quickbooks_mappings', 1);
    }

    public function test_bulk_import_rejects_missing_or_invalid_email_even_when_selected(): void
    {
        $this->storeConnection();
        $pull = \Mockery::mock(\App\Services\QuickBooksPullService::class);
        $pull->shouldReceive('pullVendors')->once()->andReturn([
            'matched' => [],
            'unmatched' => [
                ['id' => 'bulk-no-email', 'display_name' => 'No Email Business Limited', 'company_name' => 'No Email Business Limited', 'email' => null, 'currency' => 'USD'],
                ['id' => 'bulk-invalid-email', 'display_name' => 'Invalid Email Business Limited', 'company_name' => 'Invalid Email Business Limited', 'email' => 'not-an-email', 'currency' => 'USD'],
            ],
        ]);
        $this->app->instance(\App\Services\QuickBooksPullService::class, $pull);
        $this->mock(QuickBooksService::class, function ($mock) {
            $mock->shouldNotReceive('readVendor');
            $mock->shouldNotReceive('post');
        });

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'finance']));
        $this->postJson('/api/quickbooks/suppliers/bulk-import', ['records' => [
            ['quickbooks_vendor_id' => 'bulk-no-email', 'currency' => 'USD'],
            ['quickbooks_vendor_id' => 'bulk-invalid-email', 'currency' => 'USD', 'manual_override' => true, 'justification' => 'Reviewed manually'],
        ]])->assertStatus(207)
            ->assertJsonPath('data.results.0.result', 'skipped')
            ->assertJsonPath('data.results.1.result', 'skipped');

        $this->assertDatabaseMissing('vendors', ['name' => 'No Email Business Limited']);
        $this->assertDatabaseMissing('vendors', ['name' => 'Invalid Email Business Limited']);
    }

    public function test_bulk_exclusion_is_idempotent_and_can_be_restored(): void
    {
        $this->storeConnection();
        $pull = \Mockery::mock(\App\Services\QuickBooksPullService::class);
        $pull->shouldReceive('pullVendors')->twice()->andReturn([
            'matched' => [],
            'unmatched' => [['id' => 'excluded-1', 'display_name' => 'Excluded Supplier', 'company_name' => 'Excluded Supplier', 'email' => 'excluded@example.com', 'currency' => 'EUR']],
        ]);
        $this->app->instance(\App\Services\QuickBooksPullService::class, $pull);
        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'finance']));
        $payload = ['records' => [['quickbooks_vendor_id' => 'excluded-1', 'currency' => 'EUR', 'reason' => 'Manual review required']]];

        $this->postJson('/api/quickbooks/suppliers/bulk-exclude', $payload)->assertStatus(207);
        $this->postJson('/api/quickbooks/suppliers/bulk-exclude', $payload)->assertStatus(207);
        $this->assertDatabaseCount('quickbooks_supplier_exclusions', 1);
        $exclusionId = QuickBooksSupplierExclusion::query()->value('id');
        $this->postJson('/api/quickbooks/suppliers/bulk-restore-exclusions', ['exclusion_ids' => [$exclusionId]])
            ->assertStatus(207)
            ->assertJsonPath('data.results.0.result', 'restored');
        $this->assertDatabaseHas('quickbooks_supplier_exclusions', ['id' => $exclusionId, 'status' => 'restored']);
    }

    public function test_vendor_creation_requires_approval_and_never_posts_to_quickbooks(): void
    {
        $this->storeConnection();
        $vendor = Vendor::create([
            'vendor_id' => 'V-CREATE',
            'name' => 'Approved Supplier',
            'category' => 'goods',
            'email' => 'approved@example.com',
            'status' => 'Active',
            'profile_completed' => true,
        ]);
        $this->mock(QuickBooksService::class, function ($mock) {
            $mock->shouldReceive('findVendorByName')->once()->andReturnNull();
            $mock->shouldNotReceive('post');
        });

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'finance']));
        $first = $this->postJson('/api/quickbooks/suppliers/'.$vendor->id.'/vendor-creation-requests', ['currency' => 'EUR'])
            ->assertCreated();
        $second = $this->postJson('/api/quickbooks/suppliers/'.$vendor->id.'/vendor-creation-requests', ['currency' => 'EUR'])
            ->assertCreated();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $request = QuickBooksVendorCreationRequest::query()->findOrFail($first->json('data.id'));
        $this->postJson('/api/quickbooks/suppliers/vendor-creation-requests/'.$request->id.'/approve', [
            'decision_notes' => 'Finance reviewed supplier documentation.',
        ])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertDatabaseCount('quickbooks_vendor_creation_requests', 1);
    }

    public function test_enabled_post_uses_a_single_query_string(): void
    {
        $this->storeConnection();
        config(['services.quickbooks.dry_run' => false, 'services.quickbooks.writes_enabled' => true]);
        $this->fakeHttp(fn () => Http::response(['PurchaseOrder' => ['Id' => '9']], 200, ['intuit_tid' => 'tid']));

        app(QuickBooksService::class)->post('/purchaseorder', ['PrivateNote' => 'SCM'], ['operation' => 'update']);

        Http::assertSent(function (Request $request) {
            return $request->method() === 'POST'
                && substr_count($request->url(), '?') === 1
                && str_contains($request->url(), 'operation=update')
                && str_contains($request->url(), 'minorversion=75')
                && ! str_contains($request->url(), '?operation=update?');
        });
    }

    public function test_logs_do_not_contain_quickbooks_payloads(): void
    {
        $this->storeConnection();
        $logged = $this->captureLogs();
        $this->fakeHttp(fn () => Http::response([
            'Fault' => ['Error' => [['code' => '6240', 'Message' => 'SECRET_VENDOR_NAME', 'Detail' => 'SECRET_PAYLOAD']]],
            'Line' => [['Description' => 'SECRET_LINE_ITEM']],
        ], 400, ['intuit_tid' => 'TID123']));

        try {
            app(QuickBooksService::class)->get('/query', ['query' => "select * from Vendor where DisplayName = 'SECRET_VENDOR_NAME'"]);
            $this->fail('The failed query should have thrown.');
        } catch (QuickBooksException $e) {
            $this->assertSame('6240', $e->faultCode);
            $this->assertStringNotContainsString('SECRET_VENDOR_NAME', $e->getMessage());
        }

        $this->assertTrue(collect($logged)->contains(function (MessageLogged $log) {
            $encoded = (string) json_encode($log->context);

            return $log->message === 'QuickBooks request failed'
                && ($log->context['fault_code'] ?? null) === '6240'
                && ($log->context['intuit_tid'] ?? null) === 'TID123'
                && ($log->context['http_status'] ?? null) === 400
                && ! str_contains($encoded, 'SECRET_VENDOR_NAME')
                && ! str_contains($encoded, 'SECRET_PAYLOAD')
                && ! str_contains($encoded, 'SECRET_LINE_ITEM')
                && ! str_contains($encoded, 'DisplayName');
        }));
    }

    public function test_dry_run_sync_does_not_post_or_write_the_purchase_order(): void
    {
        $this->storeConnection();
        $mrf = $this->makeSignedPo();
        VendorQuickBooksMapping::create([
            'vendor_id' => $mrf->selectedVendor->id,
            'realm_id' => 'realm-should-not-leak',
            'currency' => 'NGN',
            'quickbooks_vendor_id' => '77',
            'status' => VendorQuickBooksMapping::STATUS_APPROVED,
            'match_method' => 'email',
        ]);
        $this->fakeHttp(function (Request $request) {
            if ($request->method() === 'POST') {
                return Http::response(['posted' => true], 500);
            }
            $url = $request->url();
            if (! str_contains($url, 'quickbooks.api.intuit.com')) {
                return Http::response([], 200);
            }
            if (str_contains($url, '/preferences')) {
                return Http::response([
                    'Preferences' => [
                        'CurrencyPrefs' => [
                            'HomeCurrency' => ['value' => 'NGN'],
                            'MultiCurrencyEnabled' => false,
                        ],
                    ],
                ]);
            }
            if (str_contains($url, '/item/')) {
                return Http::response(['Item' => ['Id' => '88']]);
            }
            if (str_contains($url, '/vendor/')) {
                return Http::response(['Vendor' => ['Id' => '77', 'CurrencyRef' => ['value' => 'NGN']]]);
            }
            if (str_contains($url, '/query')) {
                $params = [];
                parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
                $query = (string) ($params['query'] ?? '');
                if (str_contains($query, 'Accounts Payable')) {
                    return Http::response([
                        'QueryResponse' => ['Account' => ['Id' => '33', 'Name' => 'AP', 'AccountType' => 'Accounts Payable']],
                    ]);
                }
                if (str_contains($query, 'from Vendor')) {
                    return Http::response([
                        'QueryResponse' => ['Vendor' => ['Id' => '77', 'DisplayName' => 'Acme']],
                    ]);
                }

                return Http::response(['QueryResponse' => []]);
            }

            return Http::response([], 404);
        });

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'procurement_manager']));
        $response = $this->postJson('/api/quickbooks/sync-po/'.$mrf->id);

        $response->assertOk()
            ->assertJsonPath('dry_run', true)
            ->assertJsonPath('data.passed', true)
            ->assertJsonMissingPath('data.payload')
            ->assertJsonMissingPath('payload');
        $this->assertNull($mrf->fresh()->quickbooks_po_id);
        Http::assertNotSent(function (Request $request) {
            return $request->method() === 'POST' && str_contains($request->url(), 'quickbooks.api.intuit.com');
        });
        foreach (Http::recorded() as [$request]) {
            if (str_contains($request->url(), 'quickbooks.api.intuit.com')) {
                $this->assertSame(1, substr_count($request->url(), '?'));
            }
        }
    }

    public function test_callback_route_is_public_and_connect_uses_connection_roles(): void
    {
        $this->fakeDiscovery();
        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'employee']));
        $this->postJson('/api/quickbooks/connect')->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'supply_chain_director']));
        $response = $this->postJson('/api/quickbooks/connect');
        $response->assertOk();
        $url = (string) $response->json('data.authorization_url');
        $this->assertStringContainsString('client_id=test-client-id', $url);
        $this->assertStringNotContainsString('test-client-secret', $url);
        $this->assertStringNotContainsString('client_secret', $url);
    }

    private function storeConnection(int $expiresIn = 3600): void
    {
        app(QuickBooksTokenService::class)->store([
            'access_token' => $this->plainAccess,
            'refresh_token' => $this->plainRefresh,
            'expires_in' => $expiresIn,
            'x_refresh_token_expires_in' => 100 * 86400,
        ], 'realm-should-not-leak');
    }

    private function decrypted(string $key): string
    {
        $status = app(QuickBooksTokenService::class);
        $method = new \ReflectionMethod($status, 'secret');
        $method->setAccessible(true);

        return (string) $method->invoke($status, $key);
    }

    private function fakeHttp(?\Closure $callback = null): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake($callback);
    }

    private function fakeDiscovery(): void
    {
        $this->fakeHttp(fn (Request $request) => $this->discoveryResponse($request));
    }

    private function captureLogs(): Collection
    {
        $logged = collect();
        Log::listen(function (MessageLogged $event) use ($logged) {
            $logged->push($event);
        });

        return $logged;
    }

    private function discoveryResponse(Request $request): mixed
    {
        if (str_contains($request->url(), '.well-known/')) {
            return Http::response([
                'authorization_endpoint' => 'https://appcenter.intuit.com/connect/oauth2',
                'token_endpoint' => 'https://oauth.platform.intuit.com/oauth2/v1/tokens/bearer',
                'revocation_endpoint' => 'https://developer.api.intuit.com/v2/oauth2/tokens/revoke',
            ]);
        }

        return Http::response([], 404);
    }

    private function makeSignedPo(): MRF
    {
        $user = User::factory()->create(['supply_chain_role' => 'procurement_manager']);
        $vendor = Vendor::create([
            'vendor_id' => 'V'.substr(uniqid(), -6),
            'name' => 'Acme',
            'category' => 'goods',
            'email' => uniqid('acme').'@example.com',
            'status' => 'Active',
        ]);

        $mrf = MRF::create([
            'mrf_id' => 'MRF-QB-'.uniqid(),
            'formatted_id' => 'MRF-QB-'.uniqid(),
            'title' => 'Pipes',
            'category' => 'goods',
            'description' => 'Pipes',
            'quantity' => '2',
            'estimated_cost' => 1000,
            'po_value' => 1000,
            'currency' => 'NGN',
            'justification' => 'Needed',
            'requester_id' => $user->id,
            'requester_name' => 'Tester',
            'date' => now()->toDateString(),
            'status' => 'signed',
            'workflow_state' => WorkflowStateService::STATE_PO_SIGNED,
            'current_stage' => 'finance',
            'po_number' => 'PO-ACME-0001',
            'unsigned_po_url' => 'https://s3.example/unsigned.pdf',
            'signed_po_url' => 'https://s3.example/signed.pdf',
            'po_signed_at' => now(),
            'selected_vendor_id' => $vendor->id,
        ]);

        MRFItem::create([
            'mrf_id' => $mrf->id,
            'item_name' => 'Pipe',
            'quantity' => 2,
            'unit' => 'unit',
            'unit_price' => 500,
            'total_price' => 1000,
        ]);

        return $mrf->fresh(['items', 'selectedVendor']);
    }
}
