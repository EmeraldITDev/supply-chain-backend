<?php

namespace Tests\Feature\Rfq;

use App\Mail\RfqVendorMail;
use App\Models\MRF;
use App\Models\RFQ;
use App\Models\RfqAward;
use App\Models\Vendor;
use App\Services\ManualVendorOnboardingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RfqAwardTest extends TestCase
{
    use BuildsRfqs;
    use RefreshDatabase;

    /**
     * Issued RFQ (material NGN line + service USD line) with offline quotes from
     * two vendors: cheapVendor is cheaper on both lines.
     *
     * @return array{RFQ, Vendor, Vendor}
     */
    private function quotedRfq(): array
    {
        Mail::fake();
        [$rfq, [$cheap, $pricey]] = $this->createApprovedRfq();
        $pm = $this->pm();
        Sanctum::actingAs($pm);
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/issue")->assertOk();
        [$material, $service] = $rfq->items()->get()->all();

        foreach ([[$cheap, 100, 50], [$pricey, 120, 80]] as [$vendor, $mPrice, $sPrice]) {
            $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/offline-quotations", [
                'vendorId' => $vendor->vendor_id,
                'lines' => [
                    ['rfqItemId' => $material->id, 'unitPrice' => $mPrice, 'vatRate' => 7.5, 'leadTimeDays' => 7],
                    ['rfqItemId' => $service->id, 'unitPrice' => $sPrice, 'vatRate' => 0, 'leadTimeDays' => 3],
                ],
            ])->assertOk();
        }

        return [$rfq->fresh(), $cheap, $pricey];
    }

    private function quoteItemId(RFQ $rfq, Vendor $vendor, int $rfqItemId): int
    {
        return (int) $rfq->quotations()->where('vendor_id', $vendor->id)->firstOrFail()
            ->items()->where('rfq_item_id', $rfqItemId)->value('id');
    }

    public function test_pm_award_needs_reason_when_not_cheapest_and_scd_approval_creates_two_pos(): void
    {
        [$rfq, $cheap, $pricey] = $this->quotedRfq();
        [$material, $service] = $rfq->items()->get()->all();

        Sanctum::actingAs($this->pm());
        // Pricier vendor on material without reason → 422
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/awards", ['lines' => [
            ['rfqItemId' => $material->id, 'quotationItemId' => $this->quoteItemId($rfq, $pricey, $material->id)],
            ['rfqItemId' => $service->id, 'quotationItemId' => $this->quoteItemId($rfq, $cheap, $service->id)],
        ]])->assertStatus(422)->assertJsonValidationErrors(['lines.0.reason'], 'errors');

        // Missing a line → 422
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/awards", ['lines' => [
            ['rfqItemId' => $material->id, 'quotationItemId' => $this->quoteItemId($rfq, $cheap, $material->id)],
        ]])->assertStatus(422);

        // Cheapest vendor wins both lines → pending SCD approval, no POs yet
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/awards", ['lines' => [
            ['rfqItemId' => $material->id, 'quotationItemId' => $this->quoteItemId($rfq, $cheap, $material->id)],
            ['rfqItemId' => $service->id, 'quotationItemId' => $this->quoteItemId($rfq, $cheap, $service->id)],
        ]])->assertOk()
            ->assertJsonPath('data.state', 'award_pending_approval')
            ->assertJsonPath('purchaseOrdersCreated', 0);
        $this->assertSame(0, MRF::query()->where('source_rfq_id', $rfq->id)->count());

        // PM cannot approve own award
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/awards/approve")->assertForbidden();

        Sanctum::actingAs($this->scd());
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/awards/approve")
            ->assertOk()
            ->assertJsonPath('data.state', 'po_created')
            ->assertJsonPath('purchaseOrdersCreated', 2);

        // Same vendor, Material (NGN) + Service (USD) → two POs: goods/NGN and services/USD
        $pos = MRF::query()->where('source_rfq_id', $rfq->id)->with('items')->get();
        $this->assertCount(2, $pos);
        $goods = $pos->firstWhere('po_type', 'goods');
        $services = $pos->firstWhere('po_type', 'services');
        $this->assertSame('NGN', $goods->currency);
        $this->assertSame('USD', $services->currency);
        $this->assertSame($cheap->id, (int) $goods->selected_vendor_id);
        $this->assertSame('po_generated', $goods->source);
        $this->assertCount(1, $goods->items);
        $this->assertEquals(100, (float) $goods->items->first()->unit_price);
        $this->assertEquals(7.5, (float) $goods->items->first()->tax_rate);
        $this->assertEquals(1075.0, (float) $goods->po_value); // 10 × 100 + 7.5% VAT
        $this->assertSame($rfq->created_by, (int) $goods->requester_id);

        $this->assertSame(2, RfqAward::query()->where('rfq_id', $rfq->id)->where('status', 'approved')->whereNotNull('mrf_id')->count());
        $this->assertSame('Rejected', $rfq->quotations()->where('vendor_id', $pricey->id)->value('status'));
        Mail::assertSent(RfqVendorMail::class, fn (RfqVendorMail $m) => $m->hasTo($cheap->email) && str_starts_with($m->subjectLine, 'Award notification'));
    }

    public function test_scd_award_is_final_and_split_award_with_no_award(): void
    {
        [$rfq, $cheap, $pricey] = $this->quotedRfq();
        [$material, $service] = $rfq->items()->get()->all();

        Sanctum::actingAs($this->scd());
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/awards", ['lines' => [
            ['rfqItemId' => $material->id, 'quotationItemId' => $this->quoteItemId($rfq, $pricey, $material->id), 'reason' => 'Faster delivery and OEM certified'],
            ['rfqItemId' => $service->id, 'noAward' => true, 'reason' => 'Will be done in-house'],
        ]])->assertOk()
            ->assertJsonPath('data.state', 'po_created')
            ->assertJsonPath('purchaseOrdersCreated', 1)
            ->assertJsonPath('data.lines.1.awardStatus', 'no_award');

        $award = RfqAward::query()->where('rfq_id', $rfq->id)->first();
        $this->assertFalse($award->is_cheapest);
        $this->assertSame($pricey->id, (int) MRF::query()->where('source_rfq_id', $rfq->id)->value('selected_vendor_id'));
    }

    public function test_scd_can_reject_pm_award(): void
    {
        [$rfq, $cheap] = $this->quotedRfq();
        [$material, $service] = $rfq->items()->get()->all();

        Sanctum::actingAs($this->pm());
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/awards", ['lines' => [
            ['rfqItemId' => $material->id, 'quotationItemId' => $this->quoteItemId($rfq, $cheap, $material->id)],
            ['rfqItemId' => $service->id, 'quotationItemId' => $this->quoteItemId($rfq, $cheap, $service->id)],
        ]])->assertOk();

        Sanctum::actingAs($this->scd());
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/awards/reject", ['reason' => 'Check warranty terms first'])
            ->assertOk()
            ->assertJsonPath('data.state', 'issued')
            ->assertJsonPath('data.awardRejectionReason', 'Check warranty terms first')
            ->assertJsonCount(0, 'data.awards');
    }

    public function test_external_vendor_po_never_triggers_onboarding(): void
    {
        $vendor = $this->vendor(['onboarding_source' => Vendor::ONBOARDING_SOURCE_RFQ_EXTERNAL]);
        $mrf = MRF::query()->create([
            'mrf_id' => 'MRF-TEST-'.uniqid(),
            'title' => 'PO', 'category' => 'Machinery', 'contract_type' => 'emerald',
            'description' => 'x', 'quantity' => '1', 'justification' => 'x',
            'requester_id' => $this->pm()->id, 'requester_name' => 'PM', 'department' => 'Ops',
            'date' => now(), 'status' => 'procurement', 'currency' => 'NGN',
            'selected_vendor_id' => $vendor->id,
        ]);

        $result = app(ManualVendorOnboardingService::class)->finalizeVendorsForPoGeneration($mrf);
        $this->assertNull(\App\Models\User::query()->where('vendor_id', $vendor->id)->first());
        $this->assertNull($vendor->fresh()->onboarding_email_sent_at);
        $this->assertIsArray($result);
    }
}
