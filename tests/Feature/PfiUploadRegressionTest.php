<?php

namespace Tests\Feature;

use App\Models\MRF;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use App\Models\ProcurementDocument;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class PfiUploadRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function mrf(User $requester, array $overrides = []): MRF
    {
        $attributes = array_merge([
            'mrf_id' => 'MRF-PFI-'.uniqid(),
            'title' => 'PFI upload regression',
            'category' => 'Equipment',
            'urgency' => 'Medium',
            'description' => 'Regression test MRF',
            'quantity' => '1',
            'estimated_cost' => 1000,
            'justification' => 'Regression coverage',
            'requester_id' => $requester->id,
            'requester_name' => $requester->name,
            'department' => 'Operations',
            'date' => now()->toDateString(),
            'status' => 'supply_chain',
            'current_stage' => 'supply_chain',
            'workflow_state' => 'po_generated',
            'po_number' => 'PO-PFIVENDOR-'.uniqid(),
            'unsigned_po_url' => null,
            'signed_po_url' => null,
            'po_version' => 3,
        ], $overrides);

        if (filled($attributes['po_number']) && empty($attributes['selected_vendor_id'])) {
            $attributes['selected_vendor_id'] = Vendor::create([
                'vendor_id' => 'V-PFI-'.uniqid(),
                'name' => 'Pfi Vendor',
                'category' => 'Equipment',
                'status' => 'Active',
                'email' => 'delete-'.uniqid().'@example.com',
            ])->id;
        }

        if (filled($attributes['po_number']) && filled($attributes['selected_vendor_id'])) {
            $vendor = Vendor::query()->findOrFail($attributes['selected_vendor_id']);
            $attributes['po_number'] = 'PO-'.strtoupper(Str::slug($vendor->name, '')).'-'.uniqid();
        }

        return MRF::create($attributes);
    }

    private function endpoint(): string
    {
        Mail::fake();
        Config::set('filesystems.documents_disk', 'public');
        Storage::fake('public');
        $actor = User::factory()->create(['supply_chain_role' => 'procurement_manager']);
        Sanctum::actingAs($actor);
        return '/api/mrfs/'.$this->mrf($actor)->mrf_id.'/procurement-documents';
    }

    private function pfi(): array
    {
        return ['type' => 'pfi', 'file' => UploadedFile::fake()->create('Invoice Samsung.pdf', 604, 'application/pdf')];
    }

    public function test_generated_po_accepts_flat_and_nested_pfi_before_delivery(): void
    {
        $url = $this->endpoint();
        foreach ([$this->pfi(), ['documents' => [$this->pfi()]]] as $body) {
            $this->post($url, $body, ['Accept' => 'application/json'])
                ->assertCreated()->assertJsonPath('data.documents.0.type', 'pfi');
        }
        $rows = ProcurementDocument::where('type', 'pfi')->orderBy('version')->get();
        $this->assertCount(2, $rows);
        $this->assertFalse($rows[0]->is_active);
        $this->assertTrue($rows[1]->is_active);
        $this->assertNotSame($rows[0]->file_path, $rows[1]->file_path);
        Storage::disk('public')->assertExists($rows->pluck('file_path')->all());
        $this->getJson($url)->assertOk()->assertJsonFragment(['type' => 'pfi']);
    }

    public function test_failed_replacement_preserves_active_pfi_and_removes_new_file(): void
    {
        $url = $this->endpoint();
        $this->post($url, $this->pfi())->assertCreated();
        $old = ProcurementDocument::where('type', 'pfi')->firstOrFail();
        Event::listen('eloquent.creating: '.ProcurementDocument::class, static function () {
            throw new \RuntimeException('injected private SQL error');
        });
        $this->post($url, $this->pfi())->assertStatus(422)->assertDontSee('injected private SQL error');
        $this->assertTrue($old->fresh()->is_active);
        $this->assertSame([$old->file_path], Storage::disk('public')->allFiles());
    }

    public function test_invalid_and_unauthorized_uploads_preserve_registry(): void
    {
        $url = $this->endpoint();
        $this->post($url, ['type' => 'pfi'])->assertStatus(422);
        $this->post($url, ['type' => 'vendor_invoice'] + $this->pfi())->assertStatus(422);
        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'employee']));
        $this->post($url, $this->pfi())->assertStatus(422)->assertJsonPath('data.failed.0.type', 'pfi');
        $this->assertDatabaseCount('procurement_documents', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }
}
