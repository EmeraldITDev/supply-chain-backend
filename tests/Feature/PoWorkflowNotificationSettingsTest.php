<?php

namespace Tests\Feature;

use App\Mail\PORejectedMail;
use App\Mail\POSignedMail;
use App\Models\MRF;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\WorkflowNotificationService;
use App\Support\PoWorkflowNotificationSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PoWorkflowNotificationSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_supply_chain_director_and_procurement_manager_can_manage_copy_recipients(): void
    {
        $employee = User::factory()->create(['supply_chain_role' => 'employee']);
        Sanctum::actingAs($employee);

        $this->getJson('/api/settings/po-workflow-notifications')->assertForbidden();
        $this->putJson('/api/settings/po-workflow-notifications', [
            'emails' => ['copy@example.com'],
        ])->assertForbidden();

        $director = User::factory()->create(['supply_chain_role' => 'supply_chain_director']);
        Sanctum::actingAs($director);

        $this->putJson('/api/settings/po-workflow-notifications', [
            'emails' => ['Copy@Example.com', ' copy@example.com ', 'second@example.com'],
        ])->assertOk()
            ->assertJsonPath('data.emails', ['copy@example.com', 'second@example.com']);

        $this->getJson('/api/settings/po-workflow-notifications')
            ->assertOk()
            ->assertJsonPath('data.emails', ['copy@example.com', 'second@example.com']);

        $procurementManager = User::factory()->create(['supply_chain_role' => 'procurement_manager']);
        Sanctum::actingAs($procurementManager);
        $this->getJson('/api/settings/po-workflow-notifications')
            ->assertOk()
            ->assertJsonPath('data.emails', ['copy@example.com', 'second@example.com']);
        $this->putJson('/api/settings/po-workflow-notifications', [
            'emails' => ['copy@example.com', 'procurement-copy@example.com'],
        ])->assertOk()
            ->assertJsonPath('data.emails', ['copy@example.com', 'procurement-copy@example.com']);

        $this->assertSame(
            '["copy@example.com","procurement-copy@example.com"]',
            SystemSetting::query()
                ->where('category', 'po_workflow_notifications')
                ->where('key', 'copy_recipients')
                ->value('value'),
        );
    }

    public function test_settings_api_rejects_invalid_addresses(): void
    {
        Sanctum::actingAs(User::factory()->create(['supply_chain_role' => 'admin']));

        $this->putJson('/api/settings/po-workflow-notifications', [
            'emails' => ['valid@example.com', 'not-an-email'],
        ])->assertUnprocessable();

        $this->assertSame([], PoWorkflowNotificationSettings::recipients());
    }

    public function test_signed_and_rejected_mail_send_individual_deduplicated_copies(): void
    {
        Mail::fake();
        config(['scm.po_cc_recipients' => []]);

        $requester = User::factory()->make(['email' => 'requester@example.com']);
        $mrf = new MRF([
            'mrf_id' => 'MRF-PO-COPY-001',
            'formatted_id' => 'MRF-EMERALD-PO-COPY-001',
            'po_number' => 'PO-COPY-001',
            'title' => 'Copy recipients test',
            'requester_name' => $requester->name,
        ]);
        $mrf->setRelation('requester', $requester);

        PoWorkflowNotificationSettings::save([
            'REQUESTER@example.com',
            'copy@example.com',
            'COPY@example.com',
        ]);

        $notifications = app(WorkflowNotificationService::class);
        $notifications->notifyPOSigned($mrf);

        Mail::assertSent(POSignedMail::class, fn (POSignedMail $mail) => $mail->hasTo('requester@example.com'));
        Mail::assertSent(POSignedMail::class, fn (POSignedMail $mail) => $mail->hasTo('copy@example.com'));
        Mail::assertSentCount(3); // requester, copy recipient, and the existing Procurement recipient

        Mail::fake();
        $notifications->notifyPORejected($mrf, 'Please correct the PO total.', [
            'procurement@example.com',
            'REQUESTER@example.com',
        ]);

        Mail::assertSent(PORejectedMail::class, fn (PORejectedMail $mail) => $mail->hasTo('requester@example.com'));
        Mail::assertSent(PORejectedMail::class, fn (PORejectedMail $mail) => $mail->hasTo('procurement@example.com'));
        Mail::assertSent(PORejectedMail::class, fn (PORejectedMail $mail) => $mail->hasTo('copy@example.com'));
        Mail::assertSentCount(3);
    }
}
