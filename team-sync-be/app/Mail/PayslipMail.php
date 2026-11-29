<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PayslipMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public string $encodedPdf;

    public function __construct(
        public string $recipientName,
        public string $salaryMonth,
        public string $filename,
        string $pdfContent,
    ) {
        $this->encodedPdf = base64_encode($pdfContent);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Payslip '.$this->salaryMonth,
        );
    }

    public function content(): Content
    {
        $body = sprintf(
            '<p>Hello %s,</p><p>Your payslip for <strong>%s</strong> is attached to this email.</p><p>Regards,<br>Team Sync HRIS</p>',
            e($this->recipientName),
            e($this->salaryMonth)
        );

        return new Content(
            htmlString: $body,
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(
                fn (): string => base64_decode($this->encodedPdf),
                $this->filename,
            )->withMime('application/pdf'),
        ];
    }
}
