<?php

namespace App\Notifications;

use App\Models\SRF;
use App\Support\SrfLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the requester their Service Requisition Form was approved.
 */
class SRFApprovedNotification extends Notification
{
    use Queueable;

    public function __construct(
        protected SRF $srf,
        protected string $approverName,
        protected ?string $remarks = null,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $number = $this->number();

        return (new MailMessage)
            ->subject("SRF Approved - {$number}")
            ->view('emails.srf-approved', [
                'srf' => $this->srf,
                'approverName' => $this->approverName,
                'remarks' => $this->remarks,
                'srfUrl' => SrfLinks::url($this->srf),
                'recipientName' => $notifiable->name,
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'srf_approved',
            'title' => 'SRF Approved',
            'message' => "Your Service Requisition Form ({$this->number()}) has been approved by {$this->approverName}",
            'srf_id' => $this->srf->id,
            'srf_number' => $this->number(),
            'approver' => $this->approverName,
            'remarks' => $this->remarks,
            'action_url' => SrfLinks::path($this->srf),
            'icon' => 'check-circle',
            'color' => 'green',
            'priority' => 'normal',
        ];
    }

    private function number(): string
    {
        return SrfLinks::number($this->srf);
    }
}
