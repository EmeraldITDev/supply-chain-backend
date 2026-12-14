<?php

namespace Tests\Feature\Rfq;

use App\Models\Quotation;
use App\Models\RFQ;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RfqQuotationTest extends TestCase
{
    use BuildsRfqs;
    use RefreshDatabase;

    private function issuedRfq(): array
    {
        Mail::fake();
        [$rfq, $vendors] = $this->createApprovedRfq();
        Sanctum::actingAs($this->pm());
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/issue")->assertOk();

        return [$rfq->fresh(), $vendors];
    }

    private function portalUser(Vendor $vendor): User
    {
        return User::factory()->create([
            'supply_chain_role' => 'vendor',
            'vendor_id' => $vendor->id,
            'email' => 'portal-'.$vendor->id.'@example.com',
        ]);
    }

    public function test_vendor_sees_only_their_lines_and_submits_partial_quote(): void
    {
        [$rfq, $vendors] = $this->issuedRfq();
        [$lineA, $lineB] = $rfq->items()->get()->all();

        Sanctum::actingAs($this->portalUser($vendors[0]));
        $this->getJson('/api/vendors/rfqs')->assertOk()
            ->assertJsonPath('data.0.rfqType', 'multi_line')
            ->assertJsonPath('data.0.canQuote', true);

        $this->getJson("/api/vendors/rfq-requests/{$rfq->rfq_id}")->assertOk()
            ->assertJsonCount(2, 'data.lines');

        // Wrong currency rejected
        $this->postJson("/api/vendors/rfq-requests/{$rfq->rfq_id}/quotation", [
            'validUntil' => now()->addDays(30)->toDateString(),
            'lines' => [['rfqItemId' => $lineB->id, 'unitPrice' => 100, 'currency' => 'NGN']],
        ])->assertStatus(422);

        // Same line twice rejected
        $this->postJson("/api/vendors/rfq-requests/{$rfq->rfq_id}/quotation", [
            'validUntil' => now()->addDays(30)->toDateString(),
            'lines' => [
                ['rfqItemId' => $lineA->id, 'unitPrice' => 1500],
                ['rfqItemId' => $lineA->id, 'unitPrice' => 1200],
            ],
        ])->assertStatus(422);
        $this->assertSame(0, Quotation::query()->where('rfq_id', $rfq->id)->count());

        // Partial quote: line A priced, line B not quoting
        $this->postJson("/api/vendors/rfq-requests/{$rfq->rfq_id}/quotation", [
            'validUntil' => now()->addDays(30)->toDateString(),
            'lines' => [
                ['rfqItemId' => $lineA->id, 'unitPrice' => 1500, 'vatRate' => 7.5, 'leadTimeDays' => 14, 'remarks' => 'OEM'],
                ['rfqItemId' => $lineB->id, 'notQuoting' => true],
            ],
        ])->assertOk()
            ->assertJsonPath('data.hasSubmittedQuote', true)
            ->assertJsonPath('data.myQuotation.items.0.subtotal', 15000)
            ->assertJsonPath('data.myQuotation.items.0.vatAmount', 1125)
            ->assertJsonPath('data.myQuotation.items.0.total', 16125)
            ->assertJsonCount(1, 'data.myQuotation.items');

        // Revise before deadline → still one quotation
        $this->postJson("/api/vendors/rfq-requests/{$rfq->rfq_id}/quotation", [
            'validUntil' => now()->addDays(30)->toDateString(),
            'lines' => [
                ['rfqItemId' => $lineA->id, 'unitPrice' => 1400, 'vatRate' => 7.5],
                ['rfqItemId' => $lineB->id, 'unitPrice' => 900, 'vatRate' => 0],
            ],
        ])->assertOk()->assertJsonCount(2, 'data.myQuotation.items');
        $this->assertSame(1, Quotation::query()->where('rfq_id', $rfq->id)->count());

        // Legacy endpoints refuse multi-line RFQs
        $this->postJson("/api/rfqs/{$rfq->rfq_id}/submit-quotation", [])->assertStatus(409);
    }

    public function test_portal_closed_after_deadline_and_decline(): void
    {
        [$rfq, $vendors] = $this->issuedRfq();
        $line = $rfq->items()->first();

        Sanctum::actingAs($this->portalUser($vendors[1]));
        $this->postJson("/api/vendors/rfq-requests/{$rfq->rfq_id}/decline", ['reason' => 'Out of stock'])->assertOk()
            ->assertJsonPath('data.canDecline', false);

        $dispatch = collect($rfq->fresh()->vendors()->get())->firstWhere('id', $vendors[1]->id);
        $this->assertNotNull($dispatch->pivot->declined_at);

        RFQ::query()->whereKey($rfq->id)->update(['quotation_deadline_at' => now()->subMinute()]);
        Sanctum::actingAs($this->portalUser($vendors[0]));
        $this->postJson("/api/vendors/rfq-requests/{$rfq->rfq_id}/quotation", [
            'validUntil' => now()->addDays(30)->toDateString(),
            'lines' => [['rfqItemId' => $line->id, 'unitPrice' => 10]],
        ])->assertStatus(409);
    }

    public function test_offline_quote_marked_late_with_reason(): void
    {
        [$rfq, $vendors] = $this->issuedRfq();
        $external = $this->vendor(['onboarding_source' => Vendor::ONBOARDING_SOURCE_RFQ_EXTERNAL]);
        $line = $rfq->items()->first();

        $pm = $this->pm();
        Sanctum::actingAs($pm);
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/add-vendors", [
            'vendor_ids' => [$external->vendor_id],
            'rfq_item_ids' => [$line->id],
        ])->assertOk();

        // On time
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/offline-quotations", [
            'vendorId' => $external->vendor_id,
            'lines' => [['rfqItemId' => $line->id, 'unitPrice' => 1200, 'vatRate' => 7.5, 'leadTimeDays' => 10]],
        ])->assertOk();
        $q = Quotation::query()->where('vendor_id', $external->id)->first();
        $this->assertSame('offline', $q->source);
        $this->assertFalse($q->is_late);
        $this->assertSame($pm->id, $q->recorded_by);

        // After deadline: reason required, then flagged late
        RFQ::query()->whereKey($rfq->id)->update(['quotation_deadline_at' => now()->subHour()]);
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/offline-quotations", [
            'vendorId' => $vendors[0]->vendor_id,
            'lines' => [['rfqItemId' => $line->id, 'unitPrice' => 1100]],
        ])->assertStatus(422);

        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/offline-quotations", [
            'vendorId' => $vendors[0]->vendor_id,
            'lateReason' => 'Emailed before deadline, spam folder',
            'lines' => [['rfqItemId' => $line->id, 'unitPrice' => 1100]],
        ])->assertOk();

        $quotes = collect($this->getJson("/api/rfq-requests/{$rfq->rfq_id}")->json('data.quotations'));
        $late = $quotes->firstWhere('vendor.vendorId', $vendors[0]->vendor_id);
        $this->assertTrue($late['isLate']);
        $this->assertTrue($late['items'][0]['isCheapest']);
        $this->assertTrue($quotes->firstWhere('vendor.vendorId', $external->vendor_id)['vendor']['isUnregistered']);
    }
}
