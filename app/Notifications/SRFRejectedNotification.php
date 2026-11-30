<?php

namespace App\Notifications;

use App\Models\SRF;
use App\Support\SrfLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells the requester their Service Requisition Form was rejected, and why.
 */
class SRFRejectedNotification extends Notification
{
    use Queueable;

    public function __construct(
        protected SRF $srf,
        protected string $rejectorName,
        protected ?string $reason = null,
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
            ->subject("SRF Rejected - {$number}")
            ->greeting("Hello {$notifiable->name},")
            ->line('Your Service Requisition Form has been rejected.')
            ->line("**SRF Number:** {$number}")
            ->line("**Title:** {$this->srf->title}")
            ->line("**Rejected By:** {$this->rejectorName}")
            ->when($this->reason, fn (MailMessage $mail) => $mail->line("**Reason:** {$this->reason}"))
            ->action('View SRF', SrfLinks::url($this->srf))
            ->line('Please review the reason and raise a new request if it is still needed.');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'srf_rejected',
            'title' => 'SRF Rejected',
            'message' => "Your Service Requisition Form ({$this->number()}) has been rejected by {$this->rejectorName}",
            'srf_id' => $this->srf->id,
            'srf_number' => $this->number(),
            'rejector' => $this->rejectorName,
            'reason' => $this->reason,
            'action_url' => SrfLinks::path($this->srf),
            'icon' => 'x-circle',
            'color' => 'red',
            'priority' => 'high',
        ];
    }

    private function number(): string
    {
        return SrfLinks::number($this->srf);
    }
}
