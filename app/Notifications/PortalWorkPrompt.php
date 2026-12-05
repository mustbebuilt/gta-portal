<?php
namespace App\Notifications;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;
class PortalWorkPrompt extends Notification
{
    public function __construct(public readonly string $origin) {}
    public function via(object $notifiable): array { return ['mail']; }
    public function toMail(object $notifiable): MailMessage
    {
        $prefix = app()->environment('staging') ? 'Staging: ' : '';

        return (new MailMessage)->subject($prefix.'GTA Portal reminder')->greeting('GTA Portal reminder')
            ->line('Please sign in to the GTA Portal to check your current worklists.')
            ->action('Sign in to GTA Portal', rtrim($this->origin,'/').'/login')
            ->line('Work may have changed since this prompt was prepared. Check the portal for the current position.');
    }
}
