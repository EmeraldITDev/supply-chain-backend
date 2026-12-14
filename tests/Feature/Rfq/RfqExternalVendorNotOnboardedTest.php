<?php

namespace Tests\Feature\Rfq;

use App\Models\MRF;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ManualVendorOnboardingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RfqExternalVendorNotOnboardedTest extends TestCase
{
    use BuildsRfqs;
    use RefreshDatabase;

    public function test_rfq_external_vendor_is_never_onboarded_at_po_generation(): void
    {
        Mail::fake();

        $vendor = $this->vendor([
            'name' => 'Offline Supplies Ltd',
            'onboarding_source' => Vendor::ONBOARDING_SOURCE_RFQ_EXTERNAL,
            // Would otherwise qualify as a manual-PO supplier.
            'notes' => 'Price comparison (manual entry)',
        ]);

        $po = MRF::query()->create([
            'mrf_id' => 'MRF-TEST-'.uniqid(), 'title' => 'RFQ award PO', 'category' => 'Machinery', 'contract_type' => 'emerald',
            'description' => 'x', 'quantity' => '1', 'justification' => 'x', 'requester_id' => $this->pm()->id,
            'requester_name' => 'PM', 'department' => 'Ops', 'date' => now(), 'status' => 'procurement', 'currency' => 'NGN',
            'selected_vendor_id' => $vendor->id,
        ]);

        $resolved = app(ManualVendorOnboardingService::class)->finalizeVendorsForPoGeneration($po);

        $this->assertSame([], $resolved);
        $this->assertTrue($vendor->fresh()->isUnregistered());
        $this->assertFalse(User::query()->where('email', $vendor->email)->exists());
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }
}
