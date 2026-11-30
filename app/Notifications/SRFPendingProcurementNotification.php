<?php

namespace App\Notifications;

use App\Models\SRF;
use App\Support\SrfLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells Procurement that an SRF has cleared Supply Chain Director approval and
 * is now theirs to action. Also sent by email alone to the logistics copy list.
 */
class SRFPendingProcurementNotification extends Notification
{
    use Queueable;

    public function __construct(
        protected SRF $srf,
        protected string $approverName,
    ) {
    }

    public function via(object $notifiable): array
    {
        // Copy-list addresses have no user account, so no in-app notification.
        return $notifiable instanceof AnonymousNotifiable ? ['mail'] : ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->srf->loadMissing('requester');
        $number = $this->number();
        $greeting = $notifiable instanceof AnonymousNotifiable ? 'Hello,' : "Hello {$notifiable->name},";

        return (new MailMessage)
            ->subject("SRF Ready for Procurement - {$number}")
            ->greeting($greeting)
            ->line('A Service Requisition Form has been approved by the Supply Chain Director and is ready for Procurement.')
            ->line("**SRF Number:** {$number}")
            ->line("**Title:** {$this->srf->title}")
            ->line('**Requested By:** '.($this->srf->requester?->name ?? $this->srf->requester_name ?? 'Unknown'))
            ->line("**Approved By:** {$this->approverName}")
            ->action('View SRF', SrfLinks::url($this->srf));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'srf_pending_procurement',
            'title' => 'SRF Ready for Procurement',
            'message' => "Service Requisition Form {$this->number()} was approved by {$this->approverName} and is ready for Procurement.",
            'srf_id' => $this->srf->id,
            'srf_number' => $this->number(),
            'approver' => $this->approverName,
            'action_url' => SrfLinks::path($this->srf),
            'icon' => 'document',
            'color' => 'blue',
            'priority' => 'normal',
        ];
    }

    private function number(): string
    {
        return SrfLinks::number($this->srf);
    }
}
