<?php

namespace Tests\Feature;

use App\Models\MRF;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Drives the real approval endpoints and inspects the mail transport, so a missing
 * notifyMRFApproved() call on any approval path shows up as a missing email.
 */
class MrfApprovalEmailFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_supply_chain_director_approval_emails_the_requester(): void
    {
        $requester = $this->user('requester@example.com', 'employee');
        $mrf = $this->mrf($requester);

        Sanctum::actingAs($this->user('scd@example.com', 'supply_chain_director'));
        $this->postJson("/api/mrfs/{$mrf->mrf_id}/supply-chain-director-approve", [
            'action' => 'approve',
        ])->assertOk();

        $this->assertSame(["MRF Approved - {$mrf->mrf_id}"], $this->subjectsTo($requester->email));
    }

    public function test_high_value_custom_approval_still_emails_the_requester_while_waiting_on_the_director(): void
    {
        $requester = $this->user('requester@example.com', 'employee');
        $mrf = $this->mrf($requester, [
            'contract_type' => 'custom',
            'routed_reason' => 'parallel_first_approval_custom',
            'estimated_cost' => 5_000_000,
        ]);

        Sanctum::actingAs($this->user('scd@example.com', 'supply_chain_director'));
        $this->postJson("/api/mrfs/{$mrf->mrf_id}/supply-chain-director-approve", [
            'action' => 'approve',
        ])->assertOk()
            ->assertJsonPath('data.workflowState', 'lazarus_director_approval');

        $this->assertSame(["MRF Approved - {$mrf->mrf_id}"], $this->subjectsTo($requester->email));
    }

    public function test_executive_approval_emails_the_requester(): void
    {
        $requester = $this->user('requester@example.com', 'employee');
        $mrf = $this->mrf($requester);

        Sanctum::actingAs($this->user('exec@example.com', 'executive'));
        $this->postJson("/api/mrfs/{$mrf->mrf_id}/executive-approve")->assertOk();

        $this->assertSame(["MRF Approved - {$mrf->mrf_id}"], $this->subjectsTo($requester->email));
    }

    public function test_chairman_can_approve_an_executive_raised_mrf_and_the_requester_is_emailed(): void
    {
        $executive = $this->user('exec@example.com', 'executive');
        Sanctum::actingAs($executive);

        $this->postJson('/api/mrfs', [
            'title' => 'Executive request',
            'category' => 'Operations',
            'contractType' => 'emerald',
            'description' => 'Needed for operations',
            'quantity' => '1',
            'estimatedCost' => 250000,
            'justification' => 'Operational need',
            'urgency' => 'Medium',
            'department' => 'Operations',
        ])->assertCreated();

        $mrf = MRF::query()->latest('id')->firstOrFail();
        $this->assertSame('chairman_review', $mrf->workflow_state);

        Sanctum::actingAs($this->user('chairman@example.com', 'chairman'));
        $this->postJson("/api/mrfs/{$mrf->mrf_id}/chairman-approve", ['remarks' => 'Go ahead'])
            ->assertOk()
            ->assertJsonPath('data.workflow_state', 'procurement_review');

        $mrf->refresh();
        $this->assertSame('procurement_review', $mrf->workflow_state);
        $this->assertSame('procurement_review', $mrf->status);
        $this->assertTrue((bool) $mrf->chairman_approved);
        $this->assertNotNull($mrf->procurement_review_started_at);

        $this->assertContains("MRF Approved - {$mrf->mrf_id}", $this->subjectsTo($executive->email));
    }

    public function test_chairman_cannot_approve_an_mrf_that_is_not_waiting_on_the_chairman(): void
    {
        $mrf = $this->mrf($this->user('requester@example.com', 'employee'));

        Sanctum::actingAs($this->user('chairman@example.com', 'chairman'));
        $this->postJson("/api/mrfs/{$mrf->mrf_id}/chairman-approve")
            ->assertStatus(422)
            ->assertJsonPath('code', 'INVALID_STATUS');
    }

    public function test_procurement_approval_succeeds_instead_of_crashing(): void
    {
        $mrf = $this->mrf($this->user('requester@example.com', 'employee'), [
            'contract_type' => 'oando',
            'status' => 'procurement_review',
            'workflow_state' => 'supply_chain_director_approved',
            'current_stage' => 'procurement_review',
        ]);

        Sanctum::actingAs($this->user('pm@example.com', 'procurement_manager'));
        $this->postJson("/api/mrfs/{$mrf->mrf_id}/procurement-approve", ['action' => 'approve'])
            ->assertOk()
            ->assertJsonPath('data.workflowState', 'procurement_approved');
    }

    private function user(string $email, string $role): User
    {
        return User::factory()->create(['email' => $email, 'supply_chain_role' => $role]);
    }

    private function mrf(User $requester, array $attributes = []): MRF
    {
        return MRF::create(array_merge([
            'mrf_id' => 'MRF-FLOW-'.uniqid(),
            'requester_id' => $requester->id,
            'requester_name' => $requester->name,
            'title' => 'Approval flow',
            'category' => 'Operations',
            'description' => 'Approval flow',
            'quantity' => '1',
            'estimated_cost' => 100,
            'justification' => 'Approval flow',
            'date' => now()->toDateString(),
            'status' => 'pending',
            'contract_type' => 'emerald',
            'routed_reason' => 'parallel_first_approval',
            'workflow_state' => 'parallel_first_approval',
            'current_stage' => 'parallel_first_approval',
        ], $attributes));
    }

    /**
     * @return list<string>
     */
    private function subjectsTo(string $email): array
    {
        $subjects = [];
        foreach (Mail::mailer()->getSymfonyTransport()->messages() as $sent) {
            $message = $sent->getOriginalMessage();
            foreach ($message->getTo() as $address) {
                if (strcasecmp($address->getAddress(), $email) === 0) {
                    $subjects[] = $message->getSubject();
                }
            }
        }

        return $subjects;
    }
}
