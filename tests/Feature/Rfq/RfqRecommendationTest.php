<?php

namespace Tests\Feature\Rfq;

use App\Models\MRF;
use App\Models\MRFItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RfqRecommendationTest extends TestCase
{
    use BuildsRfqs;
    use RefreshDatabase;

    public function test_recommendations_are_explained_and_ranked(): void
    {
        $rfq = $this->createSubmittedRfq();

        // Supplied the filter before on a PO + matching category → strong
        $supplier = $this->vendor(['name' => 'Filtration Experts', 'category' => 'Machinery,Maintenance', 'rating' => 4.5, 'completed_orders' => 10, 'on_time_deliveries' => 9]);
        $po = MRF::query()->create([
            'mrf_id' => 'MRF-TEST-'.uniqid(), 'title' => 'Filters', 'category' => 'Machinery', 'contract_type' => 'emerald',
            'description' => 'x', 'quantity' => '1', 'justification' => 'x', 'requester_id' => $this->pm()->id,
            'requester_name' => 'PM', 'department' => 'Ops', 'date' => now(), 'status' => 'procurement', 'currency' => 'NGN',
            'selected_vendor_id' => $supplier->id,
        ]);
        DB::table('m_r_f_s')->where('id', $po->id)->update(['po_number' => 'EMR-PO-0123']);
        MRFItem::create(['mrf_id' => $po->id, 'item_name' => 'Air intake filter G4', 'quantity' => 20, 'unit' => 'pcs']);

        // Category only → possible / good on one line
        $categoryOnly = $this->vendor(['name' => 'General Machinery Co', 'category' => 'Machinery']);
        // Unrelated, inactive
        $this->vendor(['name' => 'Inactive Filters', 'category' => 'Machinery', 'status' => 'Inactive']);

        Sanctum::actingAs($this->pm());
        $recs = collect($this->getJson("/api/rfq-requests/{$rfq->rfq_id}/vendor-recommendations")->assertOk()->json('data'));

        $this->assertSame($supplier->vendor_id, $recs->first()['vendor']['vendorId']);
        $this->assertSame('strong', $recs->first()['level']);
        $this->assertSame(2, $recs->first()['coverage']);
        $texts = collect($recs->first()['reasons'])->pluck('text')->implode(' | ');
        $this->assertStringContainsString("Supplied 'Air intake filter G4' on PO EMR-PO-0123", $texts);
        $this->assertStringContainsString('% on time', $texts);

        $this->assertNotNull($recs->firstWhere('vendor.vendorId', $categoryOnly->vendor_id));
        $this->assertNull($recs->firstWhere('vendor.name', 'Inactive Filters'));

        // Creator cannot see recommendations
        Sanctum::actingAs($rfq->creator);
        $this->getJson("/api/rfq-requests/{$rfq->rfq_id}/vendor-recommendations")->assertForbidden();
    }
}
