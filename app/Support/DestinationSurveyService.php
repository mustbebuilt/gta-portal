<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\CareersPrompt;
use App\Models\CommunicationDelivery;
use App\Models\DestinationSurveyStage;
use App\Models\PostCompletionAccess;
use App\Models\ProgrammeOutcome;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Patch 08.2 Decision 6 (CN-36, CN-37, QA-09..11):
 * Completion vs early-leaver notices, 12-month read-only portal access tracking,
 * 30-day / 6-month / 12-month destination stages + single 14-day reminder,
 * scoped passwordless random links, global opt-out, and Careers Adviser referrals.
 */
class DestinationSurveyService
{
    public const OUTCOME_COMPLETER = 'completer';

    public const OUTCOME_EARLY_LEAVER = 'early_leaver';

    public const MAIN_ACTIVITIES = [
        'same' => 'Working for my apprenticeship employer',
        'new' => 'Working for a different employer',
        'self' => 'Self-employed',
        'higher' => 'Doing a higher-level apprenticeship',
        'study' => 'In other education or training',
        'seeking' => 'Looking for work',
        'other' => 'Something else',
        'private' => 'Prefer not to say',
    ];

    public const WORK_ACTIVITIES = ['same', 'new', 'self', 'higher'];

    public const STAGES = [
        '30_day' => '30-day update',
        '6_month' => '6-month update',
        '12_month' => '12-month update',
    ];

    /** @return array<string, string> */
    public static function computeStageDates(string $exitDate): array
    {
        $base = CarbonImmutable::parse($exitDate, UkWorkingCalendar::TIMEZONE)->startOfDay();

        return [
            '30_day' => $base->addDays(30)->toDateString(),
            '6_month' => UkWorkingCalendar::addCalendarMonthsSafe($base, 6)->toDateString(),
            '12_month' => UkWorkingCalendar::addCalendarMonthsSafe($base, 12)->toDateString(),
        ];
    }

    /** @param array<string, mixed> $options */
    public static function recordExitAndSchedule(
        Apprentice $apprentice,
        User $actor,
        string $outcomeGroup,
        string $confirmedExitDate,
        array $options = [],
    ): PostCompletionAccess {
        abort_unless(in_array($actor->role, ['admin', 'ceo'], true), 403);
        if (! in_array($outcomeGroup, [self::OUTCOME_COMPLETER, self::OUTCOME_EARLY_LEAVER], true)) {
            throw ValidationException::withMessages(['outcome_group' => 'Outcome group must be completer or early_leaver.']);
        }
        if (BreakInLearningService::isOnActiveBreak($apprentice)) {
            throw ValidationException::withMessages(['outcome_group' => 'A Break in Learning is not an exit. Confirm return or close the break before recording completion or leaving.']);
        }

        $exitDay = CarbonImmutable::parse($confirmedExitDate, UkWorkingCalendar::TIMEZONE)->startOfDay();
        $contactAgreed = array_key_exists('contact_agreed', $options) ? (bool) $options['contact_agreed'] : true;
        $certificateDetails = filled($options['certificate_arrangements'] ?? null)
            ? trim((string) $options['certificate_arrangements'])
            : null;
        $readOnlyUntil = $outcomeGroup === self::OUTCOME_COMPLETER
            ? UkWorkingCalendar::addCalendarMonthsSafe($exitDay, 12)->toDateString()
            : null;

        $access = DB::transaction(function () use (
            $apprentice,
            $actor,
            $outcomeGroup,
            $exitDay,
            $readOnlyUntil,
            $certificateDetails,
            $contactAgreed
        ): PostCompletionAccess {
            $record = PostCompletionAccess::updateOrCreate(
                ['apprentice_id' => $apprentice->id],
                [
                    'user_id' => $apprentice->user_id,
                    'outcome_group' => $outcomeGroup,
                    'confirmed_exit_date' => $exitDay->toDateString(),
                    'read_only_until' => $readOnlyUntil,
                    'certificate_arrangements' => $certificateDetails,
                    'contact_agreed' => $contactAgreed,
                    'recorded_by' => $actor->id,
                ]
            );

            $outcome = ProgrammeOutcome::where('apprentice_id', $apprentice->id)->lockForUpdate()->first();
            $ctx = is_array($outcome?->context) ? $outcome->context : [];
            $ctx['status'] = $outcomeGroup === self::OUTCOME_COMPLETER ? 'Completed' : 'Withdrawn';
            $ctx['endDate'] = $exitDay->toDateString();
            if ($outcomeGroup === self::OUTCOME_COMPLETER) {
                $ctx['achievement'] = 'Achieved';
                $ctx['achievementDate'] = $exitDay->toDateString();
            }
            $ctx['sourceRef'] = $ctx['sourceRef'] ?? ('EXIT-'.$apprentice->id);

            ProgrammeOutcome::updateOrCreate(
                ['apprentice_id' => $apprentice->id],
                ['version' => ((int) ($outcome?->version ?? 0)) + 1, 'context' => $ctx]
            );

            // Cancel any pending routine training prompts immediately upon confirmed exit.
            if ($apprentice->user_id) {
                CommunicationDelivery::where('recipient_user_id', $apprentice->user_id)
                    ->whereIn('event_code', ['CN-08', 'CN-12', 'CN-15', 'CN-16', 'CN-20', 'CN-23', 'CN-28', 'CN-32'])
                    ->whereIn('status', ['queued', 'held'])
                    ->update(['status' => 'cancelled', 'failure_reason' => 'programme_ended']);
            }

            $stageDates = self::computeStageDates($exitDay->toDateString());
            foreach ($stageDates as $stageKey => $dueDate) {
                DestinationSurveyStage::firstOrCreate(
                    ['apprentice_id' => $apprentice->id, 'stage' => $stageKey],
                    [
                        'outcome_group' => $outcomeGroup,
                        'due_date' => $dueDate,
                        'status' => ($contactAgreed && $record->destination_opt_out_at === null) ? 'scheduled' : 'suppressed',
                        'delivery_state' => ($contactAgreed && $record->destination_opt_out_at === null) ? 'pending' : 'suppressed',
                    ]
                );
            }

            return $record->fresh();
        });

        self::sendExitNotices($apprentice, $access, $actor);

        return $access;
    }

    /** Generate a 64-char base62 URL-safe token; only SHA-256 hash is persisted. */
    public static function issueToken(DestinationSurveyStage $stage, ?CarbonInterface $now = null): string
    {
        $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
        $plain = '';
        $bytes = random_bytes(64);
        for ($i = 0; $i < 64; $i++) {
            $plain .= $alphabet[ord($bytes[$i]) % 62];
        }

        $expires = UkWorkingCalendar::toUk($now ?? now())->addDays(60);
        $stage->update([
            'token_hash' => hash('sha256', $plain),
            'token_expires_at' => $expires,
            'token_version' => ((int) $stage->token_version) + 1,
        ]);

        return $plain;
    }

    /** @return array{initial_sent: int, reminded: int, suppressed: int, issued_tokens: array<int, string>} */
    public static function processDueStages(?CarbonInterface $now = null): array
    {
        $ukNow = UkWorkingCalendar::toUk($now ?? now());
        $today = $ukNow->toDateString();
        $stats = ['initial_sent' => 0, 'reminded' => 0, 'suppressed' => 0, 'issued_tokens' => []];

        // 1. Initial 30d / 6m / 12m stage invitations
        $initialStages = DestinationSurveyStage::with('apprentice')
            ->where('status', 'scheduled')
            ->whereDate('due_date', '<=', $today)
            ->orderBy('id')
            ->get();

        foreach ($initialStages as $stage) {
            $apprentice = $stage->apprentice;
            $access = PostCompletionAccess::where('apprentice_id', $stage->apprentice_id)->first();
            if (! $apprentice || ! $access || ! $access->contact_agreed || $access->destination_opt_out_at !== null || BreakInLearningService::isOnActiveBreak($apprentice)) {
                $stage->update([
                    'status' => $access?->destination_opt_out_at ? 'opted_out' : 'suppressed',
                    'delivery_state' => 'suppressed',
                ]);
                $stats['suppressed']++;
                continue;
            }

            $recipient = $apprentice->user_id ? User::find($apprentice->user_id) : null;
            if (! $recipient || ! $recipient->active || AccountLifecycle::blocked($recipient) || ! filled($recipient->email)) {
                $stage->update(['status' => 'failed', 'delivery_state' => 'failed']);
                continue;
            }

            $token = self::issueToken($stage, $ukNow);
            $url = route('destination-update.show', $token);
            $intro = $stage->outcome_group === self::OUTCOME_COMPLETER
                ? 'Share a one-minute destination update since completing your apprenticeship with GTA.'
                : 'We would like to hear how things are going since leaving GTA. You can also ask our Careers Adviser for support.';

            $delivery = CommunicationDispatcher::queue(
                'CN-37',
                'completion_destination',
                'destination_survey_stage',
                $stage->id,
                $stage->token_version,
                $recipient,
                $stage->stage.'_initial',
                'email',
                [
                    'subject' => 'What are you doing now? ('.self::STAGES[$stage->stage].')',
                    'action_url' => $url,
                    'payload' => [
                        'lines' => [$intro, 'No login is needed and your answers help GTA support future apprentices and offer careers advice if you want it.'],
                        'action_label' => 'Complete one-minute update',
                    ],
                ]
            );
            $dispatched = CommunicationDispatcher::dispatch($delivery);

            $stage->update([
                'status' => 'sent',
                'delivery_state' => match ($dispatched->status) {
                    'provider_accepted', 'acknowledged' => 'delivered',
                    'failed' => 'failed',
                    'suppressed' => 'suppressed',
                    default => 'attempted',
                },
                'sent_at' => $ukNow,
                'reminder_due_date' => $ukNow->addDays(14)->toDateString(),
            ]);
            $stats['initial_sent']++;
            $stats['issued_tokens'][$stage->id] = $token;
        }

        // 2. Single 14-day reminder per unanswered stage (never sends a second reminder)
        $reminderStages = DestinationSurveyStage::with('apprentice')
            ->where('status', 'sent')
            ->whereNull('reminder_sent_at')
            ->whereNull('responded_at')
            ->whereDate('reminder_due_date', '<=', $today)
            ->orderBy('id')
            ->get();

        foreach ($reminderStages as $stage) {
            $apprentice = $stage->apprentice;
            $access = PostCompletionAccess::where('apprentice_id', $stage->apprentice_id)->first();
            if (! $apprentice || ! $access || ! $access->contact_agreed || $access->destination_opt_out_at !== null) {
                $stage->update(['status' => 'opted_out', 'delivery_state' => 'suppressed']);
                $stats['suppressed']++;
                continue;
            }

            $recipient = $apprentice->user_id ? User::find($apprentice->user_id) : null;
            if (! $recipient || ! $recipient->active || AccountLifecycle::blocked($recipient) || ! filled($recipient->email)) {
                continue;
            }

            // Issue fresh token (automatically invalidating superseded initial link).
            $token = self::issueToken($stage, $ukNow);
            $url = route('destination-update.show', $token);

            $delivery = CommunicationDispatcher::queue(
                'CN-37',
                'completion_destination',
                'destination_survey_stage',
                $stage->id,
                $stage->token_version,
                $recipient,
                $stage->stage.'_reminder_14d',
                'email',
                [
                    'subject' => 'Reminder: one-minute GTA destination update',
                    'action_url' => $url,
                    'payload' => [
                        'lines' => ['Just a quick reminder to share what you are doing now (takes under one minute, no sign-in needed).'],
                        'action_label' => 'Send my update',
                    ],
                ]
            );
            CommunicationDispatcher::dispatch($delivery);

            $stage->update([
                'status' => 'reminded',
                'reminder_sent_at' => $ukNow,
            ]);
            $stats['reminded']++;
            $stats['issued_tokens'][$stage->id] = $token;
        }

        return $stats;
    }

    /** Pure read-only lookup; opening the link NEVER submits or alters responses. */
    public static function findByValidToken(string $plainToken, ?CarbonInterface $now = null): ?DestinationSurveyStage
    {
        if (! preg_match('/^[A-Za-z0-9]{64}$/', $plainToken)) {
            return null;
        }

        $stage = DestinationSurveyStage::with('apprentice')
            ->where('token_hash', hash('sha256', $plainToken))
            ->first();

        if (! $stage || in_array($stage->status, ['opted_out', 'suppressed', 'declined'], true)) {
            return null;
        }

        $ukNow = UkWorkingCalendar::toUk($now ?? now());
        if (! $stage->token_expires_at || $ukNow->gt(UkWorkingCalendar::toUk($stage->token_expires_at))) {
            return null;
        }

        $access = PostCompletionAccess::where('apprentice_id', $stage->apprentice_id)->first();
        if ($access && $access->destination_opt_out_at !== null) {
            return null;
        }

        return $stage;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{already_responded: bool, stage: DestinationSurveyStage, careers_prompt: ?CareersPrompt}
     */
    public static function submit(DestinationSurveyStage $stage, array $data, ?CarbonInterface $now = null): array
    {
        $ukNow = UkWorkingCalendar::toUk($now ?? now());

        return DB::transaction(function () use ($stage, $data, $ukNow): array {
            $locked = DestinationSurveyStage::whereKey($stage->id)->lockForUpdate()->firstOrFail();

            // Safe replay/retry: never overwrite prior answers or create duplicate Careers referrals.
            if ($locked->status === 'responded') {
                return [
                    'already_responded' => true,
                    'stage' => $locked,
                    'careers_prompt' => $locked->careersPrompt,
                ];
            }

            $mainActivity = trim((string) ($data['now'] ?? ''));
            if (! array_key_exists($mainActivity, self::MAIN_ACTIVITIES)) {
                throw ValidationException::withMessages(['now' => 'Choose your current main activity.']);
            }

            $isWork = in_array($mainActivity, self::WORK_ACTIVITIES, true);
            $industry = $data['industry'] ?? null;
            // Strictly discard hidden/stale work-related inputs when main activity is not employed/higher apprenticeship.
            $inMotor = $isWork && in_array($industry, ['yes', 'no'], true) ? ($industry === 'yes') : null;
            $promoted = $isWork ? (bool) ($data['promoted'] ?? false) : false;

            $preferNotToSay = $mainActivity === 'private';
            $wantsAdvice = (bool) ($data['wants_careers_advice'] ?? false);
            $wantsTraining = (bool) ($data['wants_further_training'] ?? false);

            $needsCareers = $mainActivity === 'seeking' || $wantsAdvice || $wantsTraining;
            $prompt = null;

            if ($needsCareers) {
                $apprentice = Apprentice::findOrFail($locked->apprentice_id);
                $prompt = CareersPrompt::where('apprentice_id', $apprentice->id)
                    ->where('prompt_kind', 'destination_support')
                    ->whereNull('closed_at')
                    ->orderBy('id')
                    ->first();

                if (! $prompt) {
                    $recipientId = self::resolveCareersRecipientId($apprentice);
                    if ($recipientId) {
                        $seq = CareersPrompt::where('apprentice_id', $apprentice->id)
                            ->where('prompt_kind', 'destination_support')
                            ->count() + 1;
                        $prompt = CareersPrompt::create([
                            'apprentice_id' => $apprentice->id,
                            'recipient_id' => $recipientId,
                            'block' => 12,
                            'prompt_kind' => 'destination_support',
                            'start_date' => $ukNow->toDateString(),
                            'plan_hash' => 'destination-'.$locked->stage,
                            'source_key' => hash('sha256', 'destination-support|'.$apprentice->id.'|open-'.$seq),
                        ]);

                        if ($adviser = User::find($recipientId)) {
                            $d = CommunicationDispatcher::queue(
                                'CN-37',
                                'completion_destination',
                                'careers_prompt',
                                $prompt->id,
                                1,
                                $adviser,
                                'careers_destination_referral',
                                'portal',
                                [
                                    'subject' => 'Careers follow-up requested via destination update: '.$apprentice->first_name.' '.$apprentice->last_name,
                                    'action_url' => route('careers.index', $apprentice->id),
                                    'payload' => [
                                        'lines' => [
                                            'Stage '.(self::STAGES[$locked->stage] ?? $locked->stage).' response flagged Careers Adviser follow-up ('.self::MAIN_ACTIVITIES[$mainActivity].').',
                                        ],
                                    ],
                                ]
                            );
                            CommunicationDispatcher::dispatch($d);
                        }
                    }
                }
            }

            CommunicationDispatcher::cancelPendingForSource('destination_survey_stage', $locked->id, null, 'survey_responded');

            $locked->update([
                'status' => 'responded',
                'responded_at' => $ukNow,
                'main_activity' => $mainActivity,
                'in_motor_industry' => $inMotor,
                'promoted' => $promoted,
                'wants_careers_advice' => $wantsAdvice,
                'wants_further_training' => $wantsTraining,
                'prefer_not_to_say' => $preferNotToSay,
                'careers_prompt_id' => $prompt?->id,
            ]);

            return [
                'already_responded' => false,
                'stage' => $locked->fresh(),
                'careers_prompt' => $prompt,
            ];
        });
    }

    public static function optOut(DestinationSurveyStage $stage, ?CarbonInterface $now = null): void
    {
        $ukNow = UkWorkingCalendar::toUk($now ?? now());

        DB::transaction(function () use ($stage, $ukNow): void {
            PostCompletionAccess::where('apprentice_id', $stage->apprentice_id)
                ->update(['destination_opt_out_at' => $ukNow, 'contact_agreed' => false]);

            $locked = DestinationSurveyStage::whereKey($stage->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'responded') {
                $locked->update(['status' => 'declined', 'delivery_state' => 'declined']);
            }

            $others = DestinationSurveyStage::where('apprentice_id', $stage->apprentice_id)
                ->where('id', '!=', $locked->id)
                ->whereIn('status', ['scheduled', 'sent', 'reminded'])
                ->get();

            foreach ($others as $other) {
                $other->update(['status' => 'opted_out', 'delivery_state' => 'suppressed']);
                CommunicationDispatcher::cancelPendingForSource('destination_survey_stage', $other->id, null, 'destination_opted_out');
            }

            CommunicationDispatcher::cancelPendingForSource('destination_survey_stage', $locked->id, null, 'destination_declined');
        });
    }

    private static function sendExitNotices(Apprentice $apprentice, PostCompletionAccess $access, User $actor): void
    {
        $learner = $apprentice->user_id ? User::find($apprentice->user_id) : null;
        $exitDateLabel = $access->confirmed_exit_date->format('j F Y');
        $helpPhone = config('communications.help_phone', '01302 832831');

        if ($access->outcome_group === self::OUTCOME_COMPLETER) {
            if ($learner) {
                $certText = $access->certificate_arrangements
                    ? 'Certificate arrangements: '.$access->certificate_arrangements.'.'
                    : 'Your GTA Administration team will confirm certificate dispatch details with you shortly.';
                foreach (['portal', 'email'] as $ch) {
                    $d = CommunicationDispatcher::queue(
                        'CN-36',
                        'completion_destination',
                        'post_completion_access',
                        $access->id,
                        1,
                        $learner,
                        'completer_congratulations',
                        $ch,
                        [
                            'subject' => 'Congratulations on completing your apprenticeship at GTA',
                            'action_url' => route('home.index'),
                            'actor_user_id' => $actor->id,
                            'payload' => [
                                'lines' => [
                                    'Congratulations on your confirmed apprenticeship completion on '.$exitDateLabel.'.',
                                    $certText,
                                    'You retain 12 months of read-only portal access to your training record, reviews, achievements, certificates, and careers resources. Questions? Call '.$helpPhone.'.',
                                ],
                            ],
                        ]
                    );
                    CommunicationDispatcher::dispatch($d);
                }
            }

            foreach (LifecycleCommunicationEvents::authorisedEmployerUsers($apprentice) as $emp) {
                foreach (['portal', 'email'] as $ch) {
                    $d = CommunicationDispatcher::queue(
                        'CN-36',
                        'completion_destination',
                        'post_completion_access',
                        $access->id,
                        1,
                        $emp,
                        'completer_employer_notice',
                        $ch,
                        [
                            'subject' => 'Apprenticeship completion confirmed: '.$apprentice->first_name.' '.$apprentice->last_name,
                            'action_url' => route('home.index'),
                            'actor_user_id' => $actor->id,
                            'payload' => [
                                'lines' => [
                                    $apprentice->first_name.' '.$apprentice->last_name.' successfully completed their apprenticeship on '.$exitDateLabel.'. Thank you for supporting their workplace training.',
                                ],
                            ],
                        ]
                    );
                    CommunicationDispatcher::dispatch($d);
                }
            }

            if (! filled($access->certificate_arrangements)) {
                foreach (CommunicationDispatcher::selectStaffRecipients(
                    User::where('active', true)->where('role', 'admin')->orderBy('id')->get()
                ) as $admin) {
                    $ad = CommunicationDispatcher::queue(
                        'CN-36',
                        'completion_destination',
                        'post_completion_access',
                        $access->id,
                        1,
                        $admin,
                        'missing_certificate_details',
                        'portal',
                        [
                            'subject' => 'Missing certificate arrangements for completer '.$apprentice->first_name.' '.$apprentice->last_name,
                            'action_url' => route('apprentices.show', $apprentice->id),
                            'actor_user_id' => $actor->id,
                            'payload' => ['lines' => ['Add verified certificate dispatch arrangements for this completed apprentice.']],
                        ]
                    );
                    CommunicationDispatcher::dispatch($ad);
                }
            }
        } else {
            // Early leaver: supportive careers wording without congratulations and without private exit reason.
            if ($learner) {
                foreach (['portal', 'email'] as $ch) {
                    $d = CommunicationDispatcher::queue(
                        'CN-36',
                        'completion_destination',
                        'post_completion_access',
                        $access->id,
                        1,
                        $learner,
                        'early_leaver_support',
                        $ch,
                        [
                            'subject' => 'Your next steps and GTA careers support',
                            'action_url' => route('privacy.public'),
                            'actor_user_id' => $actor->id,
                            'payload' => [
                                'lines' => [
                                    'Following your programme end on '.$exitDateLabel.', GTA’s Careers team remains available to help with your next steps in training or employment.',
                                    'Routine training notifications have stopped. Contact GTA Careers support on '.$helpPhone.' whenever you would like confidential advice.',
                                ],
                            ],
                        ]
                    );
                    CommunicationDispatcher::dispatch($d);
                }
            }
        }
    }

    private static function resolveCareersRecipientId(Apprentice $apprentice): ?int
    {
        if ($apprentice->careers_adviser_id) {
            $adviser = User::whereKey($apprentice->careers_adviser_id)->where('active', true)->first();
            if ($adviser) {
                return $adviser->id;
            }
        }

        $fallbackCandidates = User::where('active', true)
            ->whereIn('role', ['careers_adviser', 'admin'])
            ->orderByRaw("CASE WHEN role = 'careers_adviser' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->get();
        $fallback = CommunicationDispatcher::selectStaffRecipients($fallbackCandidates, single: true)[0] ?? null;

        return $fallback?->id;
    }
}
