<?php

namespace App\Notifications;

use App\Models\RFQ;
use App\Support\RfqLinks;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * In-app (and optionally email) notification for multi-line RFQ workflow events.
 */
class RfqWorkflowNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly RFQ $rfq,
        private readonly string $event,
        private readonly string $title,
        private readonly string $message,
        private readonly bool $withMail = false,
        private readonly string $priority = 'normal',
    ) {
    }

    public function via($notifiable): array
    {
        return $this->withMail && ! empty($notifiable->email) ? ['database', 'mail'] : ['database'];
    }

    public function toArray($notifiable): array
    {
        $key = $this->rfq->formatted_id ?: $this->rfq->rfq_id;

        return [
            'type' => $this->event,
            'title' => $this->title,
            'message' => $this->message,
            'rfq_id' => $this->rfq->id,
            'rfq_number' => $key,
            'action_url' => '/rfq-requests/'.$this->rfq->rfq_id,
            'icon' => 'clipboard-list',
            'color' => 'blue',
            'priority' => $this->priority,
        ];
    }

    public function toMail($notifiable): MailMessage
    {
        $url = RfqLinks::workspace($this->rfq);

        return (new MailMessage)
            ->subject($this->title.' — '.($this->rfq->formatted_id ?: $this->rfq->rfq_id))
            ->greeting('Hello '.($notifiable->name ?? ''))
            ->line($this->message)
            ->action('Open RFQ', $url);
    }
}
