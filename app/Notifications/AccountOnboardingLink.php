<?php

namespace App\Notifications;

use App\Support\PortalPrivacy;
use App\Support\PortalTerms;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AccountOnboardingLink extends Notification
{
    public function __construct(
        public readonly string $purpose,
        public readonly string $link,
        public readonly ?CarbonInterface $expiresAt = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $privacyUrl = PortalPrivacy::statementUrl();
        $privacyLine = PortalPrivacy::STATEMENT_LABEL.': '.$privacyUrl;
        $greeting = self::greetingFor($notifiable);
        $localExpiry = ($this->expiresAt ?? now()->addMinutes(60))->copy()->timezone('Europe/London');
        $expiryTime = $localExpiry->format('H:i');
        $expiryDate = $localExpiry->format('j F Y');
        $expiryLine = "Your setup link expires at {$expiryTime} on {$expiryDate} (UK time). If it has expired, call GTA on ".PortalPrivacy::SUPPORT_PHONE.' and ask for a new link. If you weren’t expecting this email, leave the link unopened and call us on the same number.';
        $termsAvailable = PortalTerms::current() !== null;
        $termsAndPrivacyLine = $termsAvailable
            ? 'You’ll see the GTA Portal Terms of Use when you first sign in. The GTA Privacy Statement explains how we use your personal information.'
            : 'The GTA Privacy Statement explains how we use your personal information.';

        if ($this->purpose === 'verify') {
            return (new MailMessage)
                ->subject('Confirm your GTA Portal email address')
                ->greeting($greeting)
                ->line('Sign in to your GTA Portal account, then confirm this email address.')
                ->action('Confirm email address', $this->link)
                ->line("Your confirmation link expires at {$expiryTime} on {$expiryDate} (UK time). If it has expired, sign in and request a new link or call GTA on ".PortalPrivacy::SUPPORT_PHONE.'. If you weren’t expecting this email, leave the link unopened and call us on the same number.')
                ->line($privacyLine)
                ->salutation('GTA Portal Team');
        }

        [$subject, $intro] = self::copyFor($this->purpose, (string) ($notifiable->role ?? ''));

        return (new MailMessage)
            ->subject($subject)
            ->greeting($greeting)
            ->line($intro)
            ->action('Set up your account', $this->link)
            ->line($expiryLine)
            ->line($termsAndPrivacyLine)
            ->line($privacyLine)
            ->salutation('GTA Portal Team');
    }

    /**
     * Resolve the approved Patch 05.6 role-specific subject and opening line.
     *
     * @return array{0: string, 1: string}
     */
    public static function copyFor(string $purpose, string $role): array
    {
        if ($purpose === 'learner_invite' || $role === 'apprentice') {
            return [
                'Set up your GTA Apprentice Portal account',
                'Welcome to the GTA Portal. You can use it to see what training is planned, submit work and check your progress.',
            ];
        }

        if ($purpose === 'employer_invite' || $role === 'employer') {
            return [
                'Set up your GTA Employer Portal account',
                'GTA has invited you to use the portal as an employer representative. You can use it to see the progress information GTA shares for apprentices linked to your account and take part in their reviews.',
            ];
        }

        return match ($role) {
            'tutor', 'functional_skills_tutor' => [
                'Set up your GTA Tutor Portal account',
                'Welcome to the GTA Portal. You can use it to see your assigned apprentices and groups, complete registers, mark work and prepare progress reviews.',
            ],
            'mentor' => [
                'Set up your GTA Workplace Mentor Portal account',
                'GTA has invited you to use the portal as a workplace mentor. You can use it to see the information GTA shares for the apprentices you mentor and contribute to their training and reviews.',
            ],
            'manager', 'ceo' => [
                'Set up your GTA Manager Portal account',
                'Welcome to the GTA Portal. You can use it to see activity, outstanding actions and reports for your area of responsibility.',
            ],
            'admin' => [
                'Set up your GTA Administrator Portal account',
                'Welcome to the GTA Portal. You can use it to manage apprentice setup, staff and employer links, and other administration assigned to your role. Follow any additional security checks shown during setup.',
            ],
            default => [
                'Set up your GTA Portal account',
                'Welcome to the GTA Portal. You can use it to access the tools and records assigned to your role.',
            ],
        };
    }

    private static function greetingFor(object $notifiable): string
    {
        $name = trim((string) ($notifiable->name ?? ''));
        if ($name === '') {
            return 'Hi there,';
        }
        $first = preg_split('/\s+/u', $name)[0] ?? '';

        return $first !== '' ? 'Hi '.$first.',' : 'Hi there,';
    }
}
