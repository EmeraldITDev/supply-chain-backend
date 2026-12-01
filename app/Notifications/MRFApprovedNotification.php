<?php

namespace App\Notifications;

use App\Models\MRF;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

class MRFApprovedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    protected MRF $mrf;
    protected string $approverName;
    protected ?string $remarks;

    public function __construct(MRF $mrf, string $approverName, ?string $remarks = null)
    {
        $this->mrf = $mrf;
        $this->approverName = $approverName;
        $this->remarks = $remarks;
    }

    /**
     * Get the notification's delivery channels.
     */
    public function via($notifiable): array
    {
        return $notifiable instanceof AnonymousNotifiable
            ? ['mail']
            : ['mail', 'database'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail($notifiable): MailMessage
    {
        $hasProcurementAccess = method_exists($notifiable, 'scmRole')
            && in_array($notifiable->scmRole(), [
            'procurement',
            'procurement_manager',
            'supply_chain_director',
            'supply_chain',
            'admin'
        ], true);

        // Build URL based on procurement access
        if ($hasProcurementAccess) {
            $mrfUrl = 'https://scm.emeraldcfze.com/procurement';
        } else {
            $mrfUrl = 'https://scm.emeraldcfze.com';
        }

        return (new MailMessage)
            ->subject("MRF Approved - {$this->mrf->mrf_id}")
            ->view('emails.mrf-approved', [
                'mrf' => $this->mrf,
                'approverName' => $this->approverName,
                'remarks' => $this->remarks,
                'mrfUrl' => $mrfUrl,
                'recipientName' => isset($notifiable->name) ? $notifiable->name : 'there',
            ]);
    }

    /**
     * Get the array representation of the notification.
     */
    public function toArray($notifiable): array
    {
        return [
            'type' => 'mrf_approved',
            'title' => 'MRF Approved',
            'message' => "Your Material Requisition Form ({$this->mrf->mrf_id}) has been approved by {$this->approverName}",
            'mrf_id' => $this->mrf->id,
            'mrf_number' => $this->mrf->mrf_id,
            'approver' => $this->approverName,
            'remarks' => $this->remarks,
            'action_url' => "/mrfs/{$this->mrf->mrf_id}",
            'icon' => 'check-circle',
            'color' => 'green',
            'priority' => 'normal',
        ];
    }
}
