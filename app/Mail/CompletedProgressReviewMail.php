<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class CompletedProgressReviewMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly string $recipientFirstName,
        public readonly string $apprenticeFullName,
        public readonly string $pdfFilename,
        private readonly string $pdfBytes,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Completed apprentice progress review for '.$this->apprenticeFullName,
        );
    }

    public function content(): Content
    {
        return new Content(
            text: 'emails.completed-progress-review',
            with: [
                'recipientFirstName' => $this->recipientFirstName,
                'apprenticeFullName' => $this->apprenticeFullName,
            ],
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn (): string => $this->pdfBytes, $this->pdfFilename)
                ->withMime('application/pdf'),
        ];
    }
}
