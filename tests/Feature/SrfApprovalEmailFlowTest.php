<?php

namespace Tests\Feature;

use App\Models\SRF;
use App\Models\User;
use App\Notifications\SRFApprovedNotification;
use App\Notifications\SRFPendingProcurementNotification;
use App\Notifications\SRFRejectedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/**
 * Drives the real SRF endpoints and inspects the mail transport, so the email each
 * person receives at submission, approval and rejection is asserted end to end.
 */
class SrfApprovalEmailFlowTest extends TestCase
{
    use RefreshDatabase;

    private User $requester;
    private User $director;
    private User $procurementManager;
    private User $procurementOfficer;
    private User $logisticsManager;

    protected function setUp(): void
    {
        parent::setUp();

        config(['scm.logistics_notification_cc_emails' => ['logistics-cc@example.com']]);

        $this->requester = User::factory()->create([
            'email' => 'requester@example.com',
            'supply_chain_role' => 'employee',
            'designated_requisition_creator' => true,
        ]);
        $this->director = $this->user('scd@example.com', 'supply_chain_director');
        $this->procurementManager = $this->user('pm@example.com', 'procurement_manager');
        $this->procurementOfficer = $this->user('buyer@example.com', 'procurement');
        $this->logisticsManager = $this->user('logistics@example.com', 'logistics_manager');
    }

    public function test_submission_emails_the_director_and_the_logistics_copy_list(): void
    {
        $srf = $this->submit();

        $this->assertSame(["New SRF Submitted - {$srf->srf_id}"], $this->subjectsTo('scd@example.com'));
        $this->assertSame(["New SRF Submitted - {$srf->srf_id}"], $this->subjectsTo('logistics-cc@example.com'));
        $this->assertSame([], $this->subjectsTo('requester@example.com'));
    }

    public function test_approval_emails_the_requester_and_hands_off_to_procurement(): void
    {
        $srf = $this->submit();
        $number = $srf->formatted_id ?: $srf->srf_id;

        Sanctum::actingAs($this->director);
        $this->postJson("/api/srfs/{$srf->srf_id}/supply-chain-director-approve", ['remarks' => 'Proceed'])
            ->assertOk();

        $this->assertSame('procurement', $srf->fresh()->current_stage);

        $this->assertSame(["SRF Approved - {$number}"], $this->subjectsTo('requester@example.com'));
        $this->assertSame(["SRF Ready for Procurement - {$number}"], $this->subjectsTo('pm@example.com'));
        $this->assertSame(["SRF Ready for Procurement - {$number}"], $this->subjectsTo('buyer@example.com'));
        $this->assertContains("SRF Ready for Procurement - {$number}", $this->subjectsTo('logistics-cc@example.com'));
        $approvalBody = $this->bodyTo('requester@example.com');
        $this->assertStringContainsString('Emerald Industrial CFZE', $approvalBody);
        $this->assertStringContainsString('View SRF Details', $approvalBody);
        $this->assertStringContainsString('Approved By:', $approvalBody);

        // Approval no longer re-sends "New SRF Submitted" to logistics or the director.
        $this->assertSame([], $this->subjectsTo('logistics@example.com'));
        $this->assertSame(["New SRF Submitted - {$srf->srf_id}"], $this->subjectsTo('scd@example.com'));

        $this->assertSame(1, $this->inApp($this->requester, SRFApprovedNotification::class));
        $this->assertSame(1, $this->inApp($this->procurementManager, SRFPendingProcurementNotification::class));
        $this->assertSame(1, $this->inApp($this->procurementOfficer, SRFPendingProcurementNotification::class));
    }

    public function test_rejection_emails_the_requester_with_the_reason(): void
    {
        $srf = $this->submit();
        $number = $srf->formatted_id ?: $srf->srf_id;

        Sanctum::actingAs($this->director);
        $this->postJson("/api/srfs/{$srf->srf_id}/supply-chain-director-reject", [
            'reason' => 'Quote the vendor first',
        ])->assertOk();

        $this->assertSame('rejected', $srf->fresh()->current_stage);
        $this->assertSame(["SRF Rejected - {$number}"], $this->subjectsTo('requester@example.com'));
        $this->assertStringContainsString('Quote the vendor first', $this->bodyTo('requester@example.com'));

        $this->assertSame([], $this->subjectsTo('pm@example.com'));
        $this->assertSame(1, $this->inApp($this->requester, SRFRejectedNotification::class));
    }

    public function test_fleet_srf_approval_does_not_email_the_approving_director_again(): void
    {
        $srf = SRF::create([
            'srf_id' => 'SRF-2026-900',
            'title' => 'Fleet maintenance',
            'description' => 'Brake service',
            'service_type' => 'Maintenance',
            'justification' => 'Due',
            'urgency' => 'Medium',
            'duration' => '1 day',
            'requester_id' => $this->requester->id,
            'requester_name' => $this->requester->name,
            'status' => 'Pending',
            'current_stage' => 'supply_chain_director_review',
            'origin' => 'fleet_dashboard',
            'date' => now()->toDateString(),
        ]);

        Sanctum::actingAs($this->director);
        $this->postJson("/api/srfs/{$srf->srf_id}/supply-chain-director-approve")->assertOk();

        $this->assertSame([], $this->subjectsTo('scd@example.com'));
        $this->assertSame(['SRF Approved - SRF-2026-900'], $this->subjectsTo('requester@example.com'));
        $this->assertSame(['SRF Ready for Procurement - SRF-2026-900'], $this->subjectsTo('pm@example.com'));
    }

    public function test_a_copy_list_address_that_is_also_a_procurement_user_gets_one_email(): void
    {
        config(['scm.logistics_notification_cc_emails' => ['PM@example.com']]);
        $srf = $this->submit();
        $number = $srf->formatted_id ?: $srf->srf_id;

        Sanctum::actingAs($this->director);
        $this->postJson("/api/srfs/{$srf->srf_id}/supply-chain-director-approve")->assertOk();

        $this->assertSame(
            ["SRF Ready for Procurement - {$number}"],
            array_values(array_filter(
                $this->subjectsTo('pm@example.com'),
                fn (string $subject) => str_starts_with($subject, 'SRF Ready'),
            )),
        );
    }

    public function test_rejecting_twice_is_refused_and_emails_the_requester_once(): void
    {
        $srf = $this->submit();

        Sanctum::actingAs($this->director);
        $this->postJson("/api/srfs/{$srf->srf_id}/supply-chain-director-reject", ['reason' => 'Missing quote'])
            ->assertOk();
        $this->postJson("/api/srfs/{$srf->srf_id}/supply-chain-director-reject", ['reason' => 'Missing quote'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'INVALID_STAGE');

        $this->assertCount(1, $this->subjectsTo('requester@example.com'));
        $this->assertSame(1, $this->inApp($this->requester, SRFRejectedNotification::class));
    }

    public function test_an_srf_already_with_procurement_cannot_be_rejected(): void
    {
        $srf = $this->submit();

        Sanctum::actingAs($this->director);
        $this->postJson("/api/srfs/{$srf->srf_id}/supply-chain-director-approve")->assertOk();
        $this->postJson("/api/srfs/{$srf->srf_id}/supply-chain-director-reject", ['reason' => 'Changed my mind'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'INVALID_STAGE')
            ->assertJsonPath('currentStage', 'procurement');

        $fresh = $srf->fresh();
        $this->assertSame('procurement', $fresh->current_stage);
        $this->assertNull($fresh->rejection_reason);
        $this->assertSame(0, $this->inApp($this->requester, SRFRejectedNotification::class));
    }

    public function test_notifications_and_emails_link_to_the_srf_page(): void
    {
        config(['services.frontend_url' => 'https://scm.example.com/']);
        $srf = $this->submit();
        $number = $srf->formatted_id ?: $srf->srf_id;

        Sanctum::actingAs($this->director);
        $this->postJson("/api/srfs/{$srf->srf_id}/supply-chain-director-approve")->assertOk();

        $requesterLink = $this->requester->notifications()
            ->where('type', SRFApprovedNotification::class)->first()->data['action_url'];
        $procurementLink = $this->procurementManager->notifications()
            ->where('type', SRFPendingProcurementNotification::class)->first()->data['action_url'];

        $this->assertSame("/srfs/{$number}", $requesterLink);
        $this->assertSame("/srfs/{$number}", $procurementLink);
        $this->assertStringContainsString("https://scm.example.com/srfs/{$number}", $this->bodyTo('requester@example.com'));
        $this->assertStringContainsString("https://scm.example.com/srfs/{$number}", $this->bodyTo('pm@example.com'));
    }

    public function test_the_srf_page_loads_for_its_requester_but_not_other_staff(): void
    {
        $srf = $this->submit();
        $number = $srf->formatted_id ?: $srf->srf_id;

        Sanctum::actingAs($this->requester);
        $this->getJson('/api/srfs/'.rawurlencode($number))
            ->assertOk()
            ->assertJsonPath('title', 'Generator repair');

        Sanctum::actingAs($this->user('someone-else@example.com', 'employee'));
        $this->getJson('/api/srfs/'.rawurlencode($number))->assertForbidden();
    }

    private function submit(): SRF
    {
        Sanctum::actingAs($this->requester);

        $this->postJson('/api/srfs', [
            'title' => 'Generator repair',
            'description' => 'Repair the site generator',
            'serviceType' => 'Maintenance',
            'justification' => 'Generator is down',
            'urgency' => 'Medium',
            'estimatedCost' => 50000,
            'duration' => '2 days',
            'department' => 'Operations',
        ])->assertCreated();

        return SRF::query()->latest('id')->firstOrFail();
    }

    private function user(string $email, string $role): User
    {
        return User::factory()->create(['email' => $email, 'supply_chain_role' => $role]);
    }

    private function inApp(User $user, string $notification): int
    {
        return $user->notifications()->where('type', $notification)->count();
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

    /**
     * @return list<string>
     */
    private function subjectsTo(string $email): array
    {
        return array_map(fn (Email $message) => (string) $message->getSubject(), $this->messagesTo($email));
    }

    private function bodyTo(string $email): string
    {
        return implode("\n", array_map(
            fn (Email $message) => (string) ($message->getHtmlBody() ?? $message->getTextBody()),
            $this->messagesTo($email),
        ));
    }
}
