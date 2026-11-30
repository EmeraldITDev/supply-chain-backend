<?php

namespace Tests\Feature;

use App\Models\SRF;
use App\Models\User;
use App\Notifications\SRFApprovedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class ResendSrfApprovedEmailTest extends TestCase
{
    use RefreshDatabase;

    private User $requester;
    private User $director;

    protected function setUp(): void
    {
        parent::setUp();

        config(['scm.logistics_notification_cc_emails' => []]);
        $this->requester = User::factory()->create(['email' => 'requester@example.com', 'supply_chain_role' => 'employee']);
        $this->director = User::factory()->create([
            'name' => 'Dana Director',
            'email' => 'scd@example.com',
            'supply_chain_role' => 'supply_chain_director',
        ]);
    }

    public function test_it_resends_the_approval_email_for_an_approved_srf(): void
    {
        $srf = $this->srf('procurement', 'Go ahead with vendor A');

        $this->artisan('srf:resend-approved-email', ['srf_id' => $srf->formatted_id])
            ->assertSuccessful();

        $messages = $this->messagesTo('requester@example.com');
        $this->assertCount(1, $messages);
        $this->assertSame('SRF Approved - SRF-EMERALD-SC-OTH-2026-054', $messages[0]->getSubject());
        $this->assertStringContainsString('Dana Director', $messages[0]->getHtmlBody());
        $this->assertStringContainsString('Go ahead with vendor A', $messages[0]->getHtmlBody());
        $this->assertSame(1, $this->requester->notifications()->where('type', SRFApprovedNotification::class)->count());
        $this->assertSame([], $this->messagesTo('pm@example.com'));
    }

    public function test_dry_run_sends_nothing(): void
    {
        $srf = $this->srf('procurement');

        $this->artisan('srf:resend-approved-email', ['srf_id' => $srf->srf_id, '--dry-run' => true])
            ->assertSuccessful();

        $this->assertSame([], $this->messagesTo('requester@example.com'));
    }

    public function test_it_refuses_an_srf_still_awaiting_the_director(): void
    {
        $srf = $this->srf('supply_chain_director_review', null, withApproval: false);

        $this->artisan('srf:resend-approved-email', ['srf_id' => $srf->srf_id])->assertFailed();

        $this->assertSame([], $this->messagesTo('requester@example.com'));
    }

    public function test_it_refuses_a_rejected_srf(): void
    {
        $srf = $this->srf('rejected');

        $this->artisan('srf:resend-approved-email', ['srf_id' => $srf->srf_id])->assertFailed();

        $this->assertSame([], $this->messagesTo('requester@example.com'));
    }

    public function test_procurement_option_also_sends_the_hand_off(): void
    {
        User::factory()->create(['email' => 'pm@example.com', 'supply_chain_role' => 'procurement_manager']);
        $srf = $this->srf('procurement');

        $this->artisan('srf:resend-approved-email', ['srf_id' => $srf->srf_id, '--procurement' => true])
            ->assertSuccessful();

        $this->assertCount(1, $this->messagesTo('requester@example.com'));
        $this->assertSame(
            ['SRF Ready for Procurement - SRF-EMERALD-SC-OTH-2026-054'],
            array_map(fn (Email $m) => $m->getSubject(), $this->messagesTo('pm@example.com')),
        );
    }

    public function test_director_can_resend_the_approval_email_from_the_app(): void
    {
        $srf = $this->srf('procurement');
        Sanctum::actingAs($this->director);

        $this->postJson("/api/srfs/{$srf->formatted_id}/resend-approval-email")
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.recipient', 'requester@example.com');

        $this->assertSame(
            ['SRF Approved - SRF-EMERALD-SC-OTH-2026-054'],
            array_map(fn (Email $m) => $m->getSubject(), $this->messagesTo('requester@example.com')),
        );
    }

    public function test_admin_and_procurement_manager_can_resend_but_other_roles_cannot(): void
    {
        $srf = $this->srf('procurement');

        foreach (['employee', 'procurement', 'executive', 'logistics_manager'] as $role) {
            Sanctum::actingAs(User::factory()->create(['supply_chain_role' => $role]));
            $this->postJson("/api/srfs/{$srf->srf_id}/resend-approval-email")->assertForbidden();
        }
        $this->assertSame([], $this->messagesTo('requester@example.com'));

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'admin']));
        $this->postJson("/api/srfs/{$srf->srf_id}/resend-approval-email")->assertOk();
        $this->assertCount(1, $this->messagesTo('requester@example.com'));

        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'procurement_manager']));
        $this->postJson("/api/srfs/{$srf->srf_id}/resend-approval-email")
            ->assertOk()
            ->assertJsonPath('data.recipient', 'requester@example.com');
        $this->assertCount(2, $this->messagesTo('requester@example.com'));
    }

    public function test_endpoint_refuses_srfs_that_are_not_approved(): void
    {
        Sanctum::actingAs($this->director);

        $pending = $this->srf('supply_chain_director_review', null, withApproval: false);
        $this->postJson("/api/srfs/{$pending->srf_id}/resend-approval-email")
            ->assertStatus(422)
            ->assertJsonPath('code', 'CANNOT_RESEND');

        $pending->delete();
        $rejected = $this->srf('rejected');
        $this->postJson("/api/srfs/{$rejected->srf_id}/resend-approval-email")
            ->assertStatus(422)
            ->assertJsonPath('code', 'CANNOT_RESEND');

        $this->assertSame([], $this->messagesTo('requester@example.com'));
    }

    private function srf(string $stage, ?string $note = null, bool $withApproval = true): SRF
    {
        $history = [['stage' => 'created', 'actor_id' => $this->requester->id, 'actor_name' => $this->requester->name]];
        if ($withApproval) {
            $history[] = [
                'stage' => 'supply_chain_director_approved',
                'actor_id' => $this->director->id,
                'actor_name' => $this->director->name,
                'at' => now()->toIso8601String(),
                'note' => $note ?? 'Approved by Supply Chain Director.',
            ];
        }

        return SRF::create([
            'srf_id' => 'SRF-2026-054',
            'formatted_id' => 'SRF-EMERALD-SC-OTH-2026-054',
            'title' => 'Equipment installation',
            'description' => 'Install equipment',
            'service_type' => 'other',
            'justification' => 'Needed',
            'urgency' => 'Medium',
            'duration' => '1 week',
            'requester_id' => $this->requester->id,
            'requester_name' => $this->requester->name,
            'status' => $stage === 'rejected' ? 'Rejected' : 'Pending',
            'current_stage' => $stage,
            'approval_history' => $history,
            'date' => now()->toDateString(),
        ]);
    }

    /**
     * @return list<Email>
     */
    private function messagesTo(string $email): array
    {
        $messages = [];
        foreach (Mail::mailer()->getSymfonyTransport()->messages() as $sent) {
            $message = $sent->getOriginalMessage();
            foreach ($message->getTo() as $address) {
                if (strcasecmp($address->getAddress(), $email) === 0) {
                    $messages[] = $message;
                }
            }
        }

        return $messages;
    }
}
