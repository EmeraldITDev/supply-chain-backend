<?php

namespace Tests\Feature\Rfq;

use App\Models\MRF;
use App\Models\Vendor;
use App\Services\FinanceAp\VendorInvoiceGateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class VendorInvoiceOnBehalfTest extends TestCase
{
    use BuildsRfqs;
    use RefreshDatabase;

    private function poFor(Vendor $vendor): MRF
    {
        return MRF::query()->create([
            'mrf_id' => 'MRF-TEST-'.uniqid(),
            'title' => 'PO', 'category' => 'Machinery', 'contract_type' => 'emerald',
            'description' => 'x', 'quantity' => '1', 'justification' => 'x',
            'requester_id' => $this->pm()->id, 'requester_name' => 'PM', 'department' => 'Ops',
            'date' => now(), 'status' => 'procurement', 'currency' => 'NGN',
            'selected_vendor_id' => $vendor->id,
        ]);
    }

    private function openGate(bool $open): void
    {
        $gate = Mockery::mock(VendorInvoiceGateService::class);
        $gate->shouldReceive('canSubmitInvoice')->andReturn($open);
        $gate->shouldReceive('status')->andReturn([
            'canSubmit' => $open,
            'reason' => $open ? 'Open after GRN' : 'Waiting for delivery confirmation and GRN before vendor invoice submission.',
            'gateType' => 'delivery',
            'usesFinanceAp' => true,
        ]);
        $this->app->instance(VendorInvoiceGateService::class, $gate);
    }

    public function test_only_unregistered_vendors_and_reviewers(): void
    {
        $this->openGate(true);
        $registered = $this->poFor($this->vendor());
        $external = $this->poFor($this->vendor(['onboarding_source' => Vendor::ONBOARDING_SOURCE_RFQ_EXTERNAL]));

        Sanctum::actingAs($this->creator());
        $this->getJson("/api/mrfs/{$external->mrf_id}/vendor-invoice/on-behalf")->assertForbidden();

        Sanctum::actingAs($this->pm());
        $this->getJson("/api/mrfs/{$registered->mrf_id}/vendor-invoice/on-behalf")->assertOk()->assertJsonPath('data.eligible', false);
        $this->post("/api/mrfs/{$registered->mrf_id}/vendor-invoice/on-behalf", [
            'invoice' => UploadedFile::fake()->create('inv.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('code', 'VENDOR_REGISTERED');
    }

    public function test_gate_closed_blocks_upload(): void
    {
        $external = $this->poFor($this->vendor(['onboarding_source' => Vendor::ONBOARDING_SOURCE_RFQ_EXTERNAL]));
        Sanctum::actingAs($this->scd());
        $this->openGate(false);

        $this->getJson("/api/mrfs/{$external->mrf_id}/vendor-invoice/on-behalf")->assertOk()
            ->assertJsonPath('data.eligible', true)
            ->assertJsonPath('data.canSubmit', false);
        $this->post("/api/mrfs/{$external->mrf_id}/vendor-invoice/on-behalf", [
            'invoice' => UploadedFile::fake()->create('inv.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_gate_open_upload_is_recorded_on_behalf(): void
    {
        Storage::fake(config('filesystems.documents_disk', 's3'));
        $external = $this->poFor($this->vendor(['onboarding_source' => Vendor::ONBOARDING_SOURCE_RFQ_EXTERNAL]));
        Sanctum::actingAs($this->scd());
        $this->openGate(true);

        $this->post("/api/mrfs/{$external->mrf_id}/vendor-invoice/on-behalf", [
            'invoice' => UploadedFile::fake()->create('inv.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.submitted', true);

        $this->assertDatabaseHas('audit_logs', ['action' => 'vendor_invoice_uploaded_on_behalf']);
    }
}
