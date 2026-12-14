<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Vendor-facing emails for multi-line RFQs (invitation, reminder, deadline
 * extension, award). Sent synchronously so the per-vendor RFQ PDF can be
 * attached and the dispatch status recorded accurately.
 */
class RfqVendorMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $templateData
     */
    public function __construct(
        public string $subjectLine,
        public array $templateData,
        public ?string $pdfBytes = null,
        public ?string $pdfName = null,
        public ?string $replyToEmail = null,
        public ?string $replyToName = null,
    ) {
    }

    public function build(): self
    {
        $mail = $this->subject($this->subjectLine)
            ->view('emails.rfq-vendor')
            ->with($this->templateData);

        if ($this->replyToEmail) {
            $mail->replyTo($this->replyToEmail, $this->replyToName);
        }

        if ($this->pdfBytes !== null && $this->pdfBytes !== '') {
            $mail->attachData($this->pdfBytes, $this->pdfName ?: 'rfq.pdf', ['mime' => 'application/pdf']);
        }

        return $mail;
    }
}
