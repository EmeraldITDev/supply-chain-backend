<?php

namespace Tests\Feature\Rfq;

use App\Models\RFQ;
use App\Models\User;
use App\Services\Rfq\RfqPdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RfqDocumentFieldsTest extends TestCase
{
    use BuildsRfqs;
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function templatePayload(array $overrides = []): array
    {
        $payload = $this->rfqPayload([
            'incoterm' => 'FCA',
            'quoteValidityDays' => 70,
            'requesterPhone' => '+234 809 456 1430',
            'customFields' => [
                ['label' => 'Drawing No.', 'value' => 'SOK 4413774'],
                ['label' => 'Inspection', 'value' => ''],
            ],
            'lineCustomColumns' => ['Model', 'Major Equipment'],
            'termsAndConditions' => "1. Quote in the line currency.\n2. Net 30 days.",
            ...$overrides,
        ]);
        $payload['lines'][0]['partNumber'] = '4404091127';
        $payload['lines'][0]['customValues'] = ['Model' => '20X1599/60', 'Major Equipment' => 'GTG 12/3/4', 'Unknown' => 'ignored'];

        return $payload;
    }

    public function test_meta_offers_incoterms_and_default_terms(): void
    {
        Sanctum::actingAs($this->creator());
        $this->getJson('/api/rfq-requests/meta')->assertOk()
            ->assertJsonPath('data.incoterms.1.value', 'FCA')
            ->assertJsonPath('data.limits.lineCustomColumns', 8)
            ->assertJsonPath('data.access.canCreate', true);

        $terms = $this->getJson('/api/rfq-requests/meta')->json('data.defaultTermsAndConditions');
        $this->assertStringStartsWith('1. ', $terms);
        $this->assertStringContainsString("\n14. All supplies must be in adherence to the specification.", $terms);
    }

    public function test_template_fields_are_saved_and_presented(): void
    {
        Sanctum::actingAs($this->creator());
        $res = $this->postJson('/api/rfq-requests', $this->templatePayload())->assertCreated();

        $res->assertJsonPath('data.incoterm', 'FCA')
            ->assertJsonPath('data.quoteValidityDays', 70)
            ->assertJsonPath('data.requester.phone', '+234 809 456 1430')
            ->assertJsonCount(2, 'data.customFields')
            ->assertJsonPath('data.customFields.0.label', 'Drawing No.')
            ->assertJsonPath('data.customFields.1.value', '')
            ->assertJsonPath('data.lineCustomColumns', ['Model', 'Major Equipment'])
            ->assertJsonPath('data.lines.0.partNumber', '4404091127')
            ->assertJsonPath('data.lines.0.customValues', ['Model' => '20X1599/60', 'Major Equipment' => 'GTG 12/3/4'])
            ->assertJsonPath('data.lines.1.partNumber', null);

        // Lines with no custom values serialise as an object, not a list.
        $this->assertStringContainsString('"customValues":{}', $res->getContent());
    }

    public function test_template_field_validation(): void
    {
        Sanctum::actingAs($this->creator());
        $this->postJson('/api/rfq-requests', $this->templatePayload(['incoterm' => 'XYZ']))
            ->assertStatus(422)->assertJsonValidationErrors(['incoterm'], 'errors');
        $this->postJson('/api/rfq-requests', $this->templatePayload(['lineCustomColumns' => ['Model', 'model']]))
            ->assertStatus(422);
        $this->postJson('/api/rfq-requests', $this->templatePayload(['customFields' => [['label' => '', 'value' => 'orphan']]]))
            ->assertStatus(422)->assertJsonValidationErrors(['customFields.0.label'], 'errors');
        $this->postJson('/api/rfq-requests', $this->templatePayload(['quoteValidityDays' => 0]))
            ->assertStatus(422)->assertJsonValidationErrors(['quoteValidityDays'], 'errors');
    }

    public function test_reviewer_rfq_is_approved_on_submit_then_needs_vendors_before_email(): void
    {
        Mail::fake();
        $pm = $this->pm();
        Sanctum::actingAs($pm);

        $id = $this->postJson('/api/rfq-requests', [...$this->templatePayload(), 'submit' => true])
            ->assertCreated()
            ->assertJsonPath('data.state', 'approved')
            ->assertJsonPath('data.permissions.canAssignVendors', true)
            ->assertJsonPath('data.permissions.canIssue', true)
            ->json('data.id');

        $rfq = RFQ::query()->where('rfq_id', $id)->firstOrFail();
        $this->assertSame($pm->id, (int) $rfq->approved_by);
        $this->assertSame(['submitted', 'approved'], $rfq->revisions()->orderBy('id')->pluck('action')->all());

        [$lineA, $lineB] = $rfq->items()->get()->all();
        $vendor = $this->vendor();

        // Only one line has a vendor → emailing is refused
        $this->putJson("/api/rfq-requests/{$id}/vendor-assignments", ['lines' => [
            ['rfq_item_id' => $lineA->id, 'vendor_ids' => [$vendor->vendor_id]],
        ]])->assertOk();
        $this->postJson("/api/rfq-requests/{$id}/issue")->assertStatus(422);

        $this->putJson("/api/rfq-requests/{$id}/vendor-assignments", ['lines' => [
            ['rfq_item_id' => $lineB->id, 'vendor_ids' => [$vendor->vendor_id]],
        ]])->assertOk();
        $this->postJson("/api/rfq-requests/{$id}/issue")->assertOk()->assertJsonPath('data.state', 'issued');

        // After issue, assignments are locked (use add-vendors instead)
        $this->putJson("/api/rfq-requests/{$id}/vendor-assignments", ['lines' => [
            ['rfq_item_id' => $lineB->id, 'vendor_ids' => []],
        ]])->assertStatus(409);
    }

    public function test_procurement_officer_rfq_still_goes_to_review(): void
    {
        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'procurement_officer']));
        $this->postJson('/api/rfq-requests', [...$this->rfqPayload(), 'submit' => true])
            ->assertCreated()
            ->assertJsonPath('data.state', 'pending_review')
            ->assertJsonPath('data.permissions.canAssignVendors', false);
    }

    public function test_vendor_pdf_follows_template(): void
    {
        Sanctum::actingAs($this->creator());
        $id = $this->postJson('/api/rfq-requests', $this->templatePayload())->assertCreated()->json('data.id');
        $rfq = RFQ::query()->where('rfq_id', $id)->firstOrFail();
        $vendor = $this->vendor(['name' => 'Rugby Power Ltd']);
        $rfq->items()->get()->each(fn ($item) => \App\Models\RfqItemVendor::create(['rfq_item_id' => $item->id, 'vendor_id' => $vendor->id]));

        $service = app(RfqPdfService::class);
        $viewData = (fn () => $this->viewData($rfq->fresh(), $vendor, null))->call($service);
        $html = view('pdf.rfq-vendor', $viewData)->render();

        foreach (['REQUEST FOR', 'INCOTERM', 'FCA', '70 days', 'Drawing No.', 'SOK 4413774', 'Item Ref/Part No.', '4404091127',
            'Major Equipment', 'GTG 12/3/4', 'RFQ Terms and Conditions', 'Net 30 days.', 'Requester;', '+234 809 456 1430', 'Signature'] as $needle) {
            $this->assertStringContainsString($needle, $html, "PDF HTML is missing '{$needle}'");
        }
        $this->assertStringNotContainsString('1. Quote', $html, 'Term numbers should come from the list, not the text');

        $this->assertStringStartsWith('%PDF', $service->render($rfq->fresh(), $vendor));
    }
}
