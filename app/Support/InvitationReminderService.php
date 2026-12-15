<?php

namespace App\Support;

use App\Models\InvitationTracking;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class InvitationReminderService
{
    /**
     * Process 24h & day 3 access reminders and working-day 5 Admin escalations (CN-01 / CN-02).
     * Strictly anchored to original_invited_at and suppresses expired/activated/revoked links.
     *
     * @return array{reminded_24h: int, reminded_day3: int, escalated_day5: int, suppressed_expired: int}
     */
    public static function process(): array
    {
        if (! Schema::hasTable('invitation_tracking') || ! Schema::hasTable('communication_deliveries')) {
            return ['reminded_24h' => 0, 'reminded_day3' => 0, 'escalated_day5' => 0, 'suppressed_expired' => 0];
        }

        $stats = ['reminded_24h' => 0, 'reminded_day3' => 0, 'escalated_day5' => 0, 'suppressed_expired' => 0];
        $now = UkWorkingCalendar::toUk(now());

        $trackings = InvitationTracking::with('user')
            ->whereIn('delivery_status', ['sent', 'failed'])
            ->orderBy('id')
            ->get();

        foreach ($trackings as $tracking) {
            $user = $tracking->user;
            if (! $user || ! $user->active || $user->email_verified_at !== null || AccountLifecycle::blocked($user)) {
                if ($user && $user->email_verified_at !== null) {
                    $tracking->update(['delivery_status' => 'activated']);
                }
                continue;
            }

            $token = DB::table('account_onboarding_tokens')
                ->where('user_id', $user->id)
                ->where('purpose', $tracking->purpose)
                ->first();

            if (! $token) {
                $tracking->update(['delivery_status' => 'revoked']);
                continue;
            }

            $anchor = $tracking->original_invited_at ? UkWorkingCalendar::toUk($tracking->original_invited_at) : UkWorkingCalendar::toUk($token->created_at);
            $expiresAt = UkWorkingCalendar::toUk($token->expires_at);
            $tokenValid = $now->lt($expiresAt);

            if (! $tokenValid) {
                // Never email an expired activation link (CN-01 / CN-02). Still escalate to Admin on working day 5.
                $stats['suppressed_expired']++;
            } else {
                $hoursElapsed = $anchor->diffInHours($now, false);
                $daysElapsed = $anchor->copy()->startOfDay()->diffInDays($now->copy()->startOfDay(), false);

                if ($hoursElapsed >= 24 && $tracking->reminder_24h_sent_at === null) {
                    $delivery = self::queueInviteReminder($user, $tracking, 'reminder_24h', $expiresAt);
                    CommunicationDispatcher::dispatch($delivery, fn () => ! $user->fresh()->email_verified_at && now()->lt($token->expires_at));
                    $tracking->update(['reminder_24h_sent_at' => now()]);
                    $stats['reminded_24h']++;
                }

                if ($daysElapsed >= 3 && $tracking->reminder_day3_sent_at === null) {
                    $delivery = self::queueInviteReminder($user, $tracking, 'reminder_day3', $expiresAt);
                    CommunicationDispatcher::dispatch($delivery, fn () => ! $user->fresh()->email_verified_at && now()->lt($token->expires_at));
                    $tracking->update(['reminder_day3_sent_at' => now()]);
                    $stats['reminded_day3']++;
                }
            }

            if (UkWorkingCalendar::workingDaysBetween($anchor, $now) >= 5 && $tracking->escalated_day5_at === null) {
                $admins = CommunicationDispatcher::selectStaffRecipients(
                    User::where('active', true)->whereIn('role', ['admin', 'ceo'])->orderBy('id')->get()
                );
                foreach ($admins as $admin) {
                    $esc = CommunicationDispatcher::queue(
                        'CN-01',
                        'access_reminders',
                        'invitation_tracking',
                        $tracking->id,
                        1,
                        $admin,
                        'escalation_day5_user_'.$user->id,
                        'portal',
                        [
                            'subject' => 'Onboarding invitation still pending after 5 working days',
                            'action_url' => route('onboarding.index', ['state' => 'unverified'], false),
                            'payload' => [
                                'recipient_first_name' => strtok(trim($admin->name), ' ') ?: 'Admin',
                                'target_user_id' => $user->id,
                                'target_role' => $user->role,
                                'purpose' => $tracking->purpose,
                                'status' => $tokenValid ? 'Expired check pending' : 'Expired link',
                            ],
                        ]
                    );
                    CommunicationDispatcher::dispatch($esc);
                }
                $tracking->update(['escalated_day5_at' => now()]);
                $stats['escalated_day5']++;
            }
        }

        return $stats;
    }

    private static function queueInviteReminder(User $user, InvitationTracking $tracking, string $stage, $expiresAt)
    {
        $first = strtok(trim((string) $user->name), ' ') ?: 'there';
        $expiryStr = $expiresAt->format('H:i \o\n j F Y').' UK time';
        $recoveryUrl = route('password.request');

        return CommunicationDispatcher::queue(
            'CN-01',
            'access_reminders',
            'invitation_tracking',
            $tracking->id,
            max(1, (int) $tracking->resend_count + 1),
            $user,
            $stage,
            'email',
            [
                'subject' => 'Reminder: set up your GTA Portal account',
                'action_url' => $recoveryUrl,
                'payload' => [
                    'recipient_first_name' => $first,
                    'lines' => [
                        'Your GTA Portal invitation is waiting to be activated before '.$expiryStr.'.',
                        'For your security we never resend an old expired link. Use your original valid invitation email or call GTA on '.config('communications.help_phone', '01302 832831').' for a fresh link.',
                    ],
                    'action_label' => 'Request a new link',
                    'secondary_note' => 'GTA Privacy Statement: '.PortalPrivacy::statementUrl(),
                ],
            ]
        );
    }
}
