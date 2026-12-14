<?php

namespace App\Jobs;

use App\Models\RFQ;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Rfq\RfqDispatchService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Renders each vendor's RFQ PDF and emails it outside the HTTP request
 * (dispatched ->afterResponse()), so "Email vendors" returns immediately
 * even for many vendors. Per-vendor status lands on rfq_vendors.
 */
class SendRfqVendorEmailsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 900;

    /** One-time token: the job never sends the same batch twice. */
    public string $token;

    /**
     * @param  list<int>  $vendorIds
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        public int $rfqPrimaryKey,
        public array $vendorIds,
        public string $kind,
        public ?int $contactUserId = null,
        public array $extra = [],
        public bool $recordAsInvitation = true,
    ) {
        $this->token = (string) Str::uuid();
    }

    public function handle(RfqDispatchService $dispatch): void
    {
        if (! Cache::add("rfq-vendor-emails:{$this->token}", true, now()->addDay())) {
            return;
        }

        $rfq = RFQ::query()->find($this->rfqPrimaryKey);
        if (! $rfq) {
            return;
        }

        $vendors = Vendor::query()->whereIn('id', $this->vendorIds)->get();
        $contact = $this->contactUserId ? User::query()->find($this->contactUserId) : null;

        $dispatch->deliver($rfq, $vendors, $this->kind, $contact, $this->extra, $this->recordAsInvitation);
    }
}
