<?php

namespace Tests\Unit;

use App\Models\MRF;
use App\Models\PoCreationAttestation;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Finance\FinancePackageBuilder;
use App\Services\PoCreationAttestationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PoCreationAttestationServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['finance_ap.vendor_sync_enabled' => false]);
    }

    public function test_first_server_po_creation_gets_one_stable_attestation(): void
    {
        config([
            'finance_ap.enabled' => true,
            'finance_ap.base_url' => 'https://finance-ap.test',
            'finance_ap.api_key' => 'test-key',
            'finance_ap.cutover_date' => '2026-01-01',
            'finance_ap.provenance_activation_at' => '2026-01-01T00:00:00Z',
        ]);

        $mrf = $this->makeMrf();
        $actor = User::factory()->create(['supply_chain_role' => 'procurement_manager']);
        $service = app(PoCreationAttestationService::class);

        $first = $service->recordFirstCreation($mrf, 'PO-NEW-001', $actor, 'server_po_generation', true);
        $retry = $service->recordFirstCreation($mrf, 'PO-NEW-002', $actor, 'server_po_generation', true);

        $this->assertNotNull($first);
        $this->assertSame($first->id, $retry?->id);
        $this->assertSame('PO-NEW-001', $retry?->po_number);
        $this->assertSame(1, PoCreationAttestation::query()->where('mrf_id', $mrf->id)->count());
    }

    public function test_first_valid_uploaded_po_creation_gets_an_attestation(): void
    {
        config([
            'finance_ap.enabled' => true,
            'finance_ap.base_url' => 'https://finance-ap.test',
            'finance_ap.api_key' => 'test-key',
            'finance_ap.cutover_date' => '2026-01-01',
            'finance_ap.provenance_activation_at' => '2026-01-01T00:00:00Z',
        ]);

        $mrf = $this->makeMrf();
        $attestation = app(PoCreationAttestationService::class)->recordFirstCreation(
            $mrf,
            'PO-UPLOADED-001',
            null,
            'server_uploaded_po_creation',
            true,
        );

        $this->assertNotNull($attestation);
        $this->assertSame('server_uploaded_po_creation', $attestation->source);
        $this->assertDatabaseHas('po_creation_attestations', [
            'mrf_id' => $mrf->id,
            'po_number' => 'PO-UPLOADED-001',
        ]);
    }

    public function test_failed_po_creation_does_not_get_an_attestation(): void
    {
        config([
            'finance_ap.enabled' => true,
            'finance_ap.base_url' => 'https://finance-ap.test',
            'finance_ap.api_key' => 'test-key',
            'finance_ap.cutover_date' => '2026-01-01',
            'finance_ap.provenance_activation_at' => '2026-01-01T00:00:00Z',
        ]);

        $mrf = $this->makeMrf();
        $service = app(PoCreationAttestationService::class);

        $this->assertNull($service->recordFirstCreation(
            $mrf,
            'PO-FAILED-001',
            null,
            'server_po_generation',
            false,
        ));
        $this->assertDatabaseMissing('po_creation_attestations', ['mrf_id' => $mrf->id]);
    }

    public function test_pre_activation_po_creation_does_not_get_an_attestation(): void
    {
        config([
            'finance_ap.enabled' => true,
            'finance_ap.base_url' => 'https://finance-ap.test',
            'finance_ap.api_key' => 'test-key',
            'finance_ap.cutover_date' => '2026-01-01',
            'finance_ap.provenance_activation_at' => '2099-01-01T00:00:00Z',
        ]);

        $mrf = $this->makeMrf();
        $service = app(PoCreationAttestationService::class);

        $this->assertNull($service->recordFirstCreation($mrf, 'PO-PRE-ACTIVATION', null, 'server_po_generation', true));
        $this->assertDatabaseMissing('po_creation_attestations', ['mrf_id' => $mrf->id]);
    }

    public function test_unset_activation_boundary_remains_fail_closed(): void
    {
        config([
            'finance_ap.enabled' => true,
            'finance_ap.base_url' => 'https://finance-ap.test',
            'finance_ap.api_key' => 'test-key',
            'finance_ap.cutover_date' => '2026-01-01',
            'finance_ap.provenance_activation_at' => null,
        ]);

        $mrf = $this->makeMrf();

        $this->assertNull(app(PoCreationAttestationService::class)->recordFirstCreation(
            $mrf,
            'PO-NO-ACTIVATION',
            null,
            'server_po_generation',
            true,
        ));
        $this->assertDatabaseMissing('po_creation_attestations', ['mrf_id' => $mrf->id]);
    }

    public function test_historical_or_backfill_paths_do_not_create_attestation(): void
    {
        config([
            'finance_ap.enabled' => true,
            'finance_ap.base_url' => 'https://finance-ap.test',
            'finance_ap.api_key' => 'test-key',
            'finance_ap.cutover_date' => '2026-01-01',
            'finance_ap.provenance_activation_at' => '2026-01-01T00:00:00Z',
        ]);

        $mrf = $this->makeMrf();
        $service = app(PoCreationAttestationService::class);

        $this->assertNull($service->recordFirstCreation($mrf, 'PO-HISTORICAL', null, 'manual_backfill', false));
        $this->assertDatabaseMissing('po_creation_attestations', ['mrf_id' => $mrf->id]);
    }

    public function test_activation_boundary_and_missing_evidence_are_explicit(): void
    {
        config([
            'finance_ap.enabled' => true,
            'finance_ap.base_url' => 'https://finance-ap.test',
            'finance_ap.api_key' => 'test-key',
            'finance_ap.cutover_date' => '2026-01-01',
            'finance_ap.provenance_activation_at' => 'invalid-date',
        ]);

        $mrf = $this->makeMrf();
        $service = app(PoCreationAttestationService::class);
        $this->assertNull($service->recordFirstCreation($mrf, 'PO-NO-BOUNDARY', null, 'server_po_generation', true));

        $builder = app(FinancePackageBuilder::class);
        $reflection = new \ReflectionMethod($builder, 'buildProvenance');
        $reflection->setAccessible(true);
        $provenance = $reflection->invoke($builder, $mrf);

        $this->assertSame('unverified_historical_or_legacy', $provenance['status']);
        $this->assertSame('no_server_recorded_creation_attestation', $provenance['reason']);
    }

    public function test_signed_po_sync_keeps_original_creation_provenance(): void
    {
        config([
            'finance_ap.enabled' => true,
            'finance_ap.base_url' => 'https://finance-ap.test',
            'finance_ap.api_key' => 'test-key',
            'finance_ap.cutover_date' => '2026-01-01',
            'finance_ap.provenance_activation_at' => '2026-01-01T00:00:00Z',
        ]);

        $mrf = $this->makeMrf();
        $service = app(PoCreationAttestationService::class);
        $attestation = $service->recordFirstCreation($mrf, 'PO-SIGNED-001', null, 'server_po_generation', true);

        $mrf->update([
            'po_number' => 'PO-SIGNED-001',
            'signed_po_url' => 'https://example.test/signed.pdf',
            'po_signed_at' => now(),
        ]);

        $builder = app(FinancePackageBuilder::class);
        $reflection = new \ReflectionMethod($builder, 'buildProvenance');
        $reflection->setAccessible(true);
        $provenance = $reflection->invoke($builder, $mrf->fresh());

        $this->assertSame('scm_created_under_active_integration', $provenance['status']);
        $this->assertSame($attestation?->procurement_event_id, $provenance['procurementEventId']);
        $this->assertSame('PO-SIGNED-001', $provenance['createdPoNumber']);
    }

    private function makeMrf(): MRF
    {
        $user = User::factory()->create();
        $vendor = Vendor::create([
            'vendor_id' => 'PROV-'.uniqid(),
            'name' => 'Provenance Test Vendor',
            'category' => 'Services',
            'status' => 'active',
            'email' => 'provenance-vendor@example.test',
        ]);

        return MRF::create([
            'mrf_id' => 'MRF-PROV-'.uniqid(),
            'title' => 'Provenance test PO',
            'category' => 'Goods',
            'urgency' => 'Medium',
            'description' => 'Provenance test',
            'quantity' => '1',
            'estimated_cost' => 1000,
            'justification' => 'Test',
            'requester_id' => $user->id,
            'selected_vendor_id' => $vendor->id,
            'requester_name' => $user->name,
            'department' => 'Procurement',
            'date' => now()->toDateString(),
            'status' => 'procurement',
            'current_stage' => 'procurement',
            'workflow_state' => 'procurement_review',
        ]);
    }
}
