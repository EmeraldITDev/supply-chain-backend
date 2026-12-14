<?php

namespace Tests\Feature\Rfq;

use App\Models\RFQ;
use App\Models\User;
use App\Models\Vendor;
use Laravel\Sanctum\Sanctum;

trait BuildsRfqs
{
    protected function creator(array $attrs = []): User
    {
        return User::factory()->create([
            'supply_chain_role' => 'employee',
            'department' => 'Operations',
            'designated_requisition_creator' => true,
            ...$attrs,
        ]);
    }

    protected function pm(): User
    {
        return User::factory()->create(['supply_chain_role' => 'procurement_manager']);
    }

    protected function scd(): User
    {
        return User::factory()->create(['supply_chain_role' => 'supply_chain_director']);
    }

    protected function vendor(array $attrs = []): Vendor
    {
        static $n = 0;
        $n++;

        return Vendor::create([
            'vendor_id' => 'V-TEST-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT).'-'.uniqid(),
            'name' => $attrs['name'] ?? "Vendor {$n} Ltd",
            'category' => $attrs['category'] ?? 'Machinery',
            'status' => 'Active',
            'email' => $attrs['email'] ?? "vendor{$n}-".uniqid().'@example.com',
            'rating' => 0,
            'total_orders' => 0,
            ...$attrs,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function rfqPayload(array $overrides = []): array
    {
        return [
            'title' => 'Turbine filtration spares',
            'description' => 'Quarterly spares',
            'contractType' => 'emerald',
            'quotationDeadline' => now()->addDays(7)->toIso8601String(),
            'paymentTerms' => '30 days after delivery',
            'lines' => [
                [
                    'lineType' => 'material',
                    'category' => 'Machinery',
                    'itemName' => 'Air intake filter CLASS G4',
                    'quantity' => 10,
                    'unit' => 'pcs',
                    'currency' => 'NGN',
                ],
                [
                    'lineType' => 'service',
                    'category' => 'Maintenance',
                    'itemName' => 'Filter house cleaning',
                    'quantity' => 1,
                    'unit' => 'job',
                    'currency' => 'USD',
                ],
            ],
            ...$overrides,
        ];
    }

    protected function createSubmittedRfq(?User $creator = null): RFQ
    {
        $creator ??= $this->creator();
        Sanctum::actingAs($creator);
        $id = $this->postJson('/api/rfq-requests', [...$this->rfqPayload(), 'submit' => true])
            ->assertCreated()
            ->json('data.id');

        return RFQ::query()->where('rfq_id', $id)->firstOrFail();
    }

    /**
     * Submitted → vendors assigned → approved. Returns [rfq, vendors[]].
     *
     * @return array{0: RFQ, 1: list<Vendor>}
     */
    protected function createApprovedRfq(?User $reviewer = null, int $vendorCount = 2): array
    {
        $rfq = $this->createSubmittedRfq();
        $vendors = [];
        for ($i = 0; $i < $vendorCount; $i++) {
            $vendors[] = $this->vendor();
        }

        $reviewer ??= $this->pm();
        Sanctum::actingAs($reviewer);
        $lines = $rfq->items()->get()->map(fn ($item) => [
            'rfq_item_id' => $item->id,
            'vendor_ids' => collect($vendors)->pluck('vendor_id')->all(),
        ])->all();
        $this->putJson("/api/rfq-requests/{$rfq->rfq_id}/vendor-assignments", ['lines' => $lines])->assertOk();
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/approve")->assertOk();

        return [$rfq->fresh(), $vendors];
    }
}
