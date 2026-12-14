<?php

namespace App\Mail;

use App\Models\CommunicationDelivery;
use App\Support\PortalPrivacy;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PortalCommunicationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly CommunicationDelivery $delivery) {}

    public function envelope(): Envelope
    {
        $fromAddress = (string) config('mail.from.address', 'noreply@example.test');
        $fromName = (string) config('communications.from_name', 'GTA Apprentice Portal');

        return new Envelope(
            from: new Address($fromAddress, $fromName),
            subject: (string) ($this->delivery->subject ?: 'GTA Apprentice Portal update'),
        );
    }

    public function content(): Content
    {
        $payload = $this->delivery->payload ?? [];
        $recipientName = trim((string) ($payload['recipient_first_name'] ?? 'there'));

        return new Content(
            view: 'emails.portal-communication',
            text: 'emails.portal-communication-text',
            with: [
                'delivery' => $this->delivery,
                'recipientFirstName' => $recipientName !== '' ? $recipientName : 'there',
                'bodyLines' => is_array($payload['lines'] ?? null) ? $payload['lines'] : [(string) ($payload['body'] ?? '')],
                'actionLabel' => (string) ($payload['action_label'] ?? 'Open my GTA Portal'),
                'actionUrl' => $this->delivery->action_url,
                'secondaryNote' => $payload['secondary_note'] ?? null,
                'helpPhone' => (string) config('communications.help_phone', PortalPrivacy::SUPPORT_PHONE),
                'privacyLabel' => PortalPrivacy::STATEMENT_LABEL,
                'privacyUrl' => PortalPrivacy::statementUrl(),
            ],
        );
    }
}
