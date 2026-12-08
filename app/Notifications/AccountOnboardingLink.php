<?php
namespace App\Notifications;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;
class AccountOnboardingLink extends Notification
{
    public function __construct(public readonly string $purpose, public readonly string $link) {}
    public function via(object $notifiable): array { return ['mail']; }
    public function toMail(object $notifiable): MailMessage
    {
        $invite = $this->purpose === 'invite';
        $staging = app()->environment('staging');
        $prefix = $staging ? 'Staging: ' : '';
        $privacy = 'GTA Privacy Statement: '.\App\Support\PortalPrivacy::STATEMENT_URL;

        if ($this->purpose === 'learner_invite') {
            return (new MailMessage)
                ->subject($prefix.'Set up your GTA Portal apprentice account')
                ->line('Set your own apprentice password using this link within 60 minutes. Opening the link does not change your account.')
                ->action('Set my apprentice password', $this->link)
                ->line($privacy)
                ->line('If you did not expect this invitation, ignore it and contact GTA. Never share your password.')
                ->salutation("Kind regards,\nThe GTA Portal Team");
        }

        if ($this->purpose === 'employer_invite') {
            return (new MailMessage)
                ->subject($prefix.'Set up your GTA Portal employer account')
                ->line('Set your own password for your GTA Portal employer login. This link expires after 60 minutes; workplace authority is confirmed separately by GTA.')
                ->action('Set employer password', $this->link)
                ->line($privacy)
                ->line('If you did not expect this invitation, ignore it and contact GTA.')
                ->salutation("Kind regards,\nThe GTA Portal Team");
        }

        return (new MailMessage)
            ->subject($prefix.($invite ? 'Set up your GTA Portal staff account' : 'Confirm your GTA Portal email address'))
            ->line($invite
                ? 'Set your own password for your GTA Portal staff account. Your assigned role will stay the same. This link expires after 60 minutes.'
                : 'Sign in to your GTA Portal account, then confirm this email address. This link expires after 60 minutes.')
            ->action($invite ? 'Set up staff password' : 'Confirm email address', $this->link)
            ->line($privacy)
            ->line('Opening the link does not change your account. If you did not expect it, ignore it and contact your GTA administrator.')
            ->salutation("Kind regards,\nThe GTA Portal Team");
    }
}
