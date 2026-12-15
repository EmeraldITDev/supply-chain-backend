<?php

namespace Tests\Feature;

use App\Models\MRF;
use App\Models\Quotation;
use App\Models\RFQ;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PoDeletionRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function mrf(User $requester, array $overrides = []): MRF
    {
        return MRF::create(array_merge([
            'mrf_id' => 'MRF-DELETE-'.uniqid(),
            'title' => 'PO deletion regression',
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
            'po_number' => 'PO-DELETE-'.uniqid(),
            'unsigned_po_url' => null,
            'signed_po_url' => null,
            'po_version' => 3,
        ], $overrides));
    }

    public function test_procurement_manager_and_supply_chain_director_can_delete_and_reset_po(): void
    {
        Mail::fake();

        foreach (['procurement_manager', 'supply_chain_director'] as $role) {
            $actor = User::factory()->create(['supply_chain_role' => $role]);
            $mrf = $this->mrf($actor);

            Sanctum::actingAs($actor);
            $this->deleteJson("/api/mrfs/{$mrf->mrf_id}/po")
                ->assertOk()
                ->assertJsonPath('data.status', 'procurement')
                ->assertJsonPath('data.current_stage', 'procurement');

            $this->assertDatabaseHas('m_r_f_s', [
                'id' => $mrf->id,
                'po_number' => null,
                'po_version' => 1,
                'status' => 'procurement',
                'current_stage' => 'procurement',
                'workflow_state' => 'vendor_selected',
            ]);
        }
    }

    public function test_admin_flag_and_admin_role_are_both_supported(): void
    {
        Mail::fake();

        foreach ([
            ['supply_chain_role' => 'employee', 'is_admin' => true],
            ['supply_chain_role' => 'admin', 'is_admin' => false],
        ] as $attributes) {
            $actor = User::factory()->create($attributes);
            $mrf = $this->mrf($actor, ['status' => 'completed', 'current_stage' => 'finance']);

            Sanctum::actingAs($actor);
            $this->deleteJson("/api/mrfs/{$mrf->mrf_id}/po")
                ->assertOk()
                ->assertJsonPath('data.status', 'procurement')
                ->assertJsonPath('data.current_stage', 'procurement');
        }
    }

    public function test_unauthorized_users_and_mrfs_without_a_po_remain_protected(): void
    {
        $unauthorized = User::factory()->create(['supply_chain_role' => 'finance']);
        $mrf = $this->mrf($unauthorized);

        Sanctum::actingAs($unauthorized);
        $this->deleteJson("/api/mrfs/{$mrf->mrf_id}/po")
            ->assertForbidden();
        $this->assertSame('supply_chain', $mrf->fresh()->status);

        $authorized = User::factory()->create(['supply_chain_role' => 'procurement_manager']);
        $withoutPo = $this->mrf($authorized, ['po_number' => null]);
        Sanctum::actingAs($authorized);
        $this->deleteJson("/api/mrfs/{$withoutPo->mrf_id}/po")
            ->assertStatus(422)
            ->assertJsonPath('code', 'NO_PO');
        $this->assertSame('supply_chain', $withoutPo->fresh()->status);
    }

    public function test_rfq_quotation_and_vendor_records_are_preserved(): void
    {
        Mail::fake();
        $actor = User::factory()->create(['supply_chain_role' => 'procurement_manager']);
        $vendor = Vendor::create([
            'vendor_id' => 'V-DELETE-'.uniqid(),
            'name' => 'Preserved Vendor',
            'category' => 'Equipment',
            'status' => 'Active',
            'email' => 'preserved-'.uniqid().'@example.com',
        ]);
        $rfq = RFQ::create([
            'rfq_id' => 'RFQ-DELETE-'.uniqid(),
            'title' => 'Preserved RFQ',
            'description' => 'Linked RFQ',
            'quantity' => '1',
            'estimated_cost' => 1000,
            'deadline' => now()->addDay()->toDateString(),
            'created_by' => $actor->id,
            'status' => 'Open',
        ]);
        $quotation = Quotation::create([
            'quotation_id' => 'QUO-DELETE-'.uniqid(),
            'rfq_id' => $rfq->id,
            'vendor_id' => $vendor->id,
            'vendor_name' => $vendor->name,
            'price' => 1000,
            'delivery_date' => now()->addDays(3)->toDateString(),
            'status' => 'Pending',
        ]);
        $mrf = $this->mrf($actor, [
            'source_rfq_id' => $rfq->id,
            'selected_vendor_id' => $vendor->id,
        ]);

        Sanctum::actingAs($actor);
        $this->deleteJson("/api/mrfs/{$mrf->mrf_id}/po")->assertOk();

        $this->assertDatabaseHas('r_f_q_s', ['id' => $rfq->id]);
        $this->assertDatabaseHas('quotations', ['id' => $quotation->id]);
        $this->assertDatabaseHas('vendors', ['id' => $vendor->id]);
    }

    public function test_failed_mrf_update_rolls_back_without_changing_linked_procurement_records(): void
    {
        Mail::fake();
        $actor = User::factory()->create(['supply_chain_role' => 'procurement_manager']);
        $vendor = Vendor::create([
            'vendor_id' => 'V-ROLLBACK-'.uniqid(),
            'name' => 'Rollback Vendor',
            'category' => 'Equipment',
            'status' => 'Active',
            'email' => 'rollback-'.uniqid().'@example.com',
        ]);
        $mrf = $this->mrf($actor, ['selected_vendor_id' => $vendor->id]);
        $original = $mrf->fresh()->only(['po_number', 'status', 'current_stage', 'workflow_state', 'po_version']);

        Event::listen('eloquent.updating: '.MRF::class, static function (): void {
            throw new \RuntimeException('Injected database-update failure');
        });

        Sanctum::actingAs($actor);
        $this->deleteJson("/api/mrfs/{$mrf->mrf_id}/po")
            ->assertStatus(500)
            ->assertJsonPath('code', 'UPDATE_FAILED');

        $this->assertSame($original, $mrf->fresh()->only(array_keys($original)));
        $this->assertDatabaseHas('vendors', ['id' => $vendor->id]);
    }
}
