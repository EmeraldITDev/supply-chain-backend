<?php

namespace Tests\Feature\Rfq;

use App\Models\RFQ;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RfqLifecycleTest extends TestCase
{
    use BuildsRfqs;
    use RefreshDatabase;

    public function test_only_designated_creators_and_procurement_can_create(): void
    {
        Sanctum::actingAs($this->creator(['designated_requisition_creator' => false]));
        $this->postJson('/api/rfq-requests', $this->rfqPayload())->assertForbidden();

        foreach (['executive', 'finance'] as $role) {
            Sanctum::actingAs(User::factory()->create(['supply_chain_role' => $role]));
            $this->postJson('/api/rfq-requests', $this->rfqPayload())->assertForbidden();
        }

        foreach ([$this->pm(), $this->scd(), User::factory()->create(['supply_chain_role' => 'procurement_officer'])] as $procurement) {
            Sanctum::actingAs($procurement);
            $this->postJson('/api/rfq-requests', $this->rfqPayload())->assertCreated();
        }

        $creator = $this->creator();
        Sanctum::actingAs($creator);
        $response = $this->postJson('/api/rfq-requests', $this->rfqPayload())->assertCreated();

        $response->assertJsonPath('data.state', 'draft')
            ->assertJsonPath('data.department', 'Operations')
            ->assertJsonPath('data.lineCount', 2)
            ->assertJsonPath('data.lines.0.lineType', 'material')
            ->assertJsonPath('data.lines.1.currency', 'USD')
            ->assertJsonPath('data.permissions.canSubmit', true);

        $rfq = RFQ::query()->where('rfq_id', $response->json('data.id'))->first();
        $this->assertSame(RFQ::TYPE_MULTI_LINE, $rfq->rfq_type);
        $this->assertNull($rfq->mrf_id);
    }

    public function test_validation_rejects_bad_lines(): void
    {
        Sanctum::actingAs($this->creator());
        $payload = $this->rfqPayload();
        $payload['lines'][0]['currency'] = 'JPY';
        $payload['lines'][1]['category'] = 'Not a category';
        $payload['quotationDeadline'] = now()->subDay()->toIso8601String();

        $this->postJson('/api/rfq-requests', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['lines.0.currency', 'lines.1.category', 'quotationDeadline'], 'errors');
    }

    public function test_review_reject_edit_resubmit_approve(): void
    {
        $creator = $this->creator();
        $rfq = $this->createSubmittedRfq($creator);
        $this->assertSame(RFQ::STATE_PENDING_REVIEW, $rfq->workflow_state);

        // Creator cannot edit while pending review
        Sanctum::actingAs($creator);
        $this->putJson("/api/rfq-requests/{$rfq->rfq_id}", $this->rfqPayload())->assertStatus(409);

        // PM rejects without reason → 422, with reason → rejected
        $pm = $this->pm();
        Sanctum::actingAs($pm);
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/reject", [])->assertStatus(422);
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/reject", ['reason' => 'Specs are missing'])
            ->assertOk()
            ->assertJsonPath('data.state', 'rejected')
            ->assertJsonPath('data.rejectionReason', 'Specs are missing');

        // Creator edits and resubmits → version 2
        Sanctum::actingAs($creator);
        $payload = $this->rfqPayload(['title' => 'Turbine filtration spares (rev)']);
        $payload['lines'][0]['specifications'] = 'Size 592x592x48';
        $this->putJson("/api/rfq-requests/{$rfq->rfq_id}", [...$payload, 'submit' => true])
            ->assertOk()
            ->assertJsonPath('data.state', 'pending_review')
            ->assertJsonPath('data.version', 2);

        // Approve fails until every line has a vendor
        $scd = $this->scd();
        Sanctum::actingAs($scd);
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/approve")->assertStatus(422);

        $vendor = $this->vendor();
        $rfq->refresh();
        $lines = $rfq->items()->get()->map(fn ($i) => ['rfq_item_id' => $i->id, 'vendor_ids' => [$vendor->vendor_id]])->all();
        $this->putJson("/api/rfq-requests/{$rfq->rfq_id}/vendor-assignments", ['lines' => $lines])->assertOk()
            ->assertJsonPath('data.lines.0.vendors.0.vendorId', $vendor->vendor_id);

        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/approve")
            ->assertOk()
            ->assertJsonPath('data.state', 'approved')
            ->assertJsonPath('data.permissions.canIssue', true);

        // History: submitted v1, rejected v1, submitted v2, approved v2
        $actions = $rfq->revisions()->get()->map(fn ($r) => $r->action.':'.$r->version)->all();
        $this->assertSame(['submitted:1', 'rejected:1', 'submitted:2', 'approved:2'], $actions);

        // No edits after approval
        Sanctum::actingAs($creator);
        $this->putJson("/api/rfq-requests/{$rfq->rfq_id}", $this->rfqPayload())->assertStatus(409);
    }

    public function test_only_reviewers_assign_vendors_and_approve(): void
    {
        $creator = $this->creator();
        $rfq = $this->createSubmittedRfq($creator);

        Sanctum::actingAs($creator);
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/approve")->assertForbidden();

        Sanctum::actingAs($this->creator(['department' => 'Finance']));
        $this->getJson("/api/rfq-requests/{$rfq->rfq_id}")->assertForbidden();
    }

    public function test_external_vendor_is_created_unregistered_and_deduplicated(): void
    {
        Sanctum::actingAs($this->pm());

        $created = $this->postJson('/api/rfq-requests/external-vendors', [
            'name' => 'Acme Filters',
            'email' => 'sales@acme-filters.test',
            'phone' => '+2348000000000',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'created')
            ->assertJsonPath('data.vendor.isUnregistered', true);

        $vendor = Vendor::query()->where('vendor_id', $created->json('data.vendor.vendorId'))->first();
        $this->assertSame(Vendor::ONBOARDING_SOURCE_RFQ_EXTERNAL, $vendor->onboarding_source);

        $this->postJson('/api/rfq-requests/external-vendors', [
            'name' => 'Acme Filters',
            'email' => 'SALES@acme-filters.test',
        ])->assertOk()
            ->assertJsonPath('data.status', 'matched')
            ->assertJsonPath('data.vendor.vendorId', $vendor->vendor_id);

        $this->assertSame(1, Vendor::query()->where('email', 'sales@acme-filters.test')->count());
    }

    public function test_list_is_scoped_for_creators(): void
    {
        $creatorA = $this->creator();
        $this->createSubmittedRfq($creatorA);
        $this->createSubmittedRfq($this->creator(['department' => 'Finance']));

        Sanctum::actingAs($creatorA);
        $this->getJson('/api/rfq-requests')->assertOk()->assertJsonPath('meta.total', 1);

        Sanctum::actingAs($this->pm());
        $this->getJson('/api/rfq-requests?tab=pending_review')->assertOk()->assertJsonPath('meta.total', 2);
    }
}
