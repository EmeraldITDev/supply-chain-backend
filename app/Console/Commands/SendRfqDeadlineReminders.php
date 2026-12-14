<?php

namespace App\Console\Commands;

use App\Services\Rfq\RfqDispatchService;
use Illuminate\Console\Command;

/**
 * Multi-line RFQs: 48h / 24h quotation reminders to vendors who have not
 * quoted or declined, and a one-time "ready to evaluate" alert to PM/SCD
 * once the deadline passes. Additive only — never changes RFQ state.
 */
class SendRfqDeadlineReminders extends Command
{
    protected $signature = 'rfq:send-deadline-reminders';

    protected $description = 'Send multi-line RFQ quotation reminders and deadline-reached alerts';

    public function handle(RfqDispatchService $dispatch): int
    {
        $reminders = $dispatch->sendDueReminders();
        $reached = $dispatch->notifyDeadlinesReached();

        $this->info("Vendor reminders sent: {$reminders}; deadline alerts: {$reached}");

        return self::SUCCESS;
    }
}
