<?php

namespace Tests\Feature\Rfq;

use App\Mail\RfqVendorMail;
use App\Models\RFQ;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RfqDispatchTest extends TestCase
{
    use BuildsRfqs;
    use RefreshDatabase;

    public function test_issue_sends_one_email_per_vendor_with_only_their_lines(): void
    {
        Mail::fake();

        $rfq = $this->createSubmittedRfq();
        [$lineA, $lineB] = $rfq->items()->get()->all();
        $both = $this->vendor(['name' => 'Both Lines Ltd']);
        $onlyB = $this->vendor(['name' => 'Service Only Ltd']);

        $pm = $this->pm();
        Sanctum::actingAs($pm);
        $this->putJson("/api/rfq-requests/{$rfq->rfq_id}/vendor-assignments", ['lines' => [
            ['rfq_item_id' => $lineA->id, 'vendor_ids' => [$both->vendor_id]],
            ['rfq_item_id' => $lineB->id, 'vendor_ids' => [$both->vendor_id, $onlyB->vendor_id]],
        ]])->assertOk();
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/approve")->assertOk();

        // Vendors must not see the RFQ before it is emailed
        $this->assertSame(0, $rfq->vendors()->count());

        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/issue")
            ->assertOk()
            ->assertJsonPath('data.state', 'issued')
            ->assertJsonPath('dispatch.queued', 2)
            ->assertJsonPath('data.permissions.canAward', true);

        Mail::assertSent(RfqVendorMail::class, 2);
        Mail::assertSent(RfqVendorMail::class, function (RfqVendorMail $mail) use ($both, $pm) {
            return $mail->hasTo($both->email)
                && count($mail->templateData['lines']) === 2
                && $mail->pdfBytes !== null
                && str_starts_with($mail->pdfBytes, '%PDF')
                && $mail->replyToEmail === $pm->email;
        });
        Mail::assertSent(RfqVendorMail::class, function (RfqVendorMail $mail) use ($onlyB) {
            return $mail->hasTo($onlyB->email)
                && count($mail->templateData['lines']) === 1
                && $mail->templateData['lines'][0]['itemName'] === 'Filter house cleaning';
        });

        $dispatch = collect($this->getJson("/api/rfq-requests/{$rfq->rfq_id}")->json('data.dispatches'));
        $this->assertTrue($dispatch->every(fn ($d) => $d['emailStatus'] === 'sent' && $d['sendCount'] === 1));
    }

    public function test_issue_requires_new_deadline_when_passed(): void
    {
        Mail::fake();
        [$rfq] = $this->createApprovedRfq();
        $rfq->update(['quotation_deadline_at' => now()->subHour()]);

        Sanctum::actingAs($this->scd());
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/issue")->assertStatus(422);
        Mail::assertNothingSent();

        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/issue", ['deadline' => now()->addDays(3)->toIso8601String()])
            ->assertOk()
            ->assertJsonPath('data.state', 'issued');
    }

    public function test_resend_and_add_vendor_only_email_target(): void
    {
        Mail::fake();
        [$rfq, $vendors] = $this->createApprovedRfq();
        $pm = $this->pm();
        Sanctum::actingAs($pm);
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/issue")->assertOk();
        Mail::assertSent(RfqVendorMail::class, 2);

        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/vendors/{$vendors[0]->vendor_id}/resend")->assertOk();
        Mail::assertSent(RfqVendorMail::class, 3);

        $late = $this->vendor(['name' => 'Late Addition Ltd']);
        $firstLine = $rfq->items()->first();
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/add-vendors", [
            'vendor_ids' => [$late->vendor_id],
            'rfq_item_ids' => [$firstLine->id],
        ])->assertOk()->assertJsonPath('dispatch.queued', 1);

        Mail::assertSent(RfqVendorMail::class, 4);
        Mail::assertSent(RfqVendorMail::class, fn (RfqVendorMail $m) => $m->hasTo($late->email) && count($m->templateData['lines']) === 1);

        $line = collect($this->getJson("/api/rfq-requests/{$rfq->rfq_id}")->json('data.lines'))->firstWhere('id', $firstLine->id);
        $added = collect($line['vendors'])->firstWhere('vendorId', $late->vendor_id);
        $this->assertTrue($added['addedAfterIssue']);
    }

    public function test_extend_deadline_notifies_vendors_and_reminders_fire_once(): void
    {
        Mail::fake();
        [$rfq] = $this->createApprovedRfq();
        Sanctum::actingAs($this->scd());
        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/issue")->assertOk();

        $this->postJson("/api/rfq-requests/{$rfq->rfq_id}/extend-deadline", [
            'deadline' => now()->addDays(10)->toIso8601String(),
            'reason' => 'Vendors requested more time',
        ])->assertOk();
        Mail::assertSent(RfqVendorMail::class, fn (RfqVendorMail $m) => str_starts_with($m->subjectLine, 'Deadline extended'));

        // Vendors invited inside the 24h window already have a fresh email: no reminder.
        RFQ::query()->whereKey($rfq->id)->update(['quotation_deadline_at' => now()->addHours(20)]);
        $this->artisan('rfq:send-deadline-reminders')->assertSuccessful();
        $this->assertSame(0, Mail::sent(RfqVendorMail::class, fn (RfqVendorMail $m) => str_starts_with($m->subjectLine, 'Reminder'))->count());

        // Invited days ago → reminder goes out once, even if the job runs twice.
        \Illuminate\Support\Facades\DB::table('rfq_vendors')->where('rfq_id', $rfq->id)
            ->update(['sent_at' => now()->subDays(3), 'last_sent_at' => now()->subDays(3)]);
        $this->artisan('rfq:send-deadline-reminders')->assertSuccessful();
        $this->artisan('rfq:send-deadline-reminders')->assertSuccessful();
        Mail::assertSent(RfqVendorMail::class, fn (RfqVendorMail $m) => str_starts_with($m->subjectLine, 'Reminder'));
        $this->assertSame(2, Mail::sent(RfqVendorMail::class, fn (RfqVendorMail $m) => str_starts_with($m->subjectLine, 'Reminder'))->count());

        // Deadline passes → one alert, rfq stamped
        RFQ::query()->whereKey($rfq->id)->update(['quotation_deadline_at' => now()->subMinute()]);
        $this->artisan('rfq:send-deadline-reminders')->assertSuccessful();
        $this->assertNotNull($rfq->fresh()->deadline_notified_at);
    }

    public function test_vendor_pdf_preview(): void
    {
        [$rfq, $vendors] = $this->createApprovedRfq();
        Sanctum::actingAs($this->pm());
        $response = $this->get("/api/rfq-requests/{$rfq->rfq_id}/vendors/{$vendors[0]->vendor_id}/pdf");
        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
    }
}
