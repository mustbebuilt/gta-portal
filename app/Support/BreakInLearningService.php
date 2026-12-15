<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ApprenticeBreak;
use App\Models\CommunicationDelivery;
use App\Models\ProgrammeOutcome;
use App\Models\TrainingSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Patch 08.2 Decision 5 (CN-31, QA-08):
 * Break in Learning recording (encrypted restricted reason omitted from external notices),
 * suspension of routine prompts, 10 / 5 / 2 working-day pre-return prompts and conflict flagging,
 * and Admin-only confirmed restart with missed learning summary & suggested revised end date.
 */
class BreakInLearningService
{
    public const REPLY_CHOICES = [
        'confirm_planned' => 'Confirm return as planned',
        'request_revised_date' => 'Request a revised return date',
        'request_discussion' => 'Request a discussion with GTA',
    ];

    public static function isOnActiveBreak(Apprentice|int $apprentice): bool
    {
        $id = $apprentice instanceof Apprentice ? $apprentice->id : $apprentice;

        if (Schema::hasTable('apprentice_breaks')
            && ApprenticeBreak::where('apprentice_id', $id)->where('status', 'active')->exists()) {
            return true;
        }

        $outcome = ProgrammeOutcome::where('apprentice_id', $id)->first();

        return ($outcome?->context['status'] ?? null) === 'Break in learning';
    }

    /** @param array<string, mixed> $data */
    public static function recordBreak(Apprentice $apprentice, User $actor, array $data): ApprenticeBreak
    {
        abort_unless(in_array($actor->role, ['admin', 'ceo'], true), 403);

        $startDate = trim((string) ($data['start_date'] ?? ''));
        $expectedReturn = filled($data['expected_return_date'] ?? null) ? trim((string) $data['expected_return_date']) : null;
        $nextContact = filled($data['next_contact_date'] ?? null) ? trim((string) $data['next_contact_date']) : null;
        $reason = trim((string) ($data['restricted_reason'] ?? ''));

        if ($startDate === '' || $reason === '') {
            throw ValidationException::withMessages(['restricted_reason' => 'Record break start date and restricted reason.']);
        }
        if ($expectedReturn === null && $nextContact === null) {
            throw ValidationException::withMessages(['next_contact_date' => 'Provide an expected return date or a next contact date when return is unknown.']);
        }
        if (ApprenticeBreak::where('apprentice_id', $apprentice->id)->where('status', 'active')->exists()) {
            throw ValidationException::withMessages(['start_date' => 'An active Break in Learning record already exists for this apprentice.']);
        }

        $break = DB::transaction(function () use ($apprentice, $actor, $data, $startDate, $expectedReturn, $nextContact, $reason): ApprenticeBreak {
            $ownerId = filled($data['owner_user_id'] ?? null) ? (int) $data['owner_user_id'] : $actor->id;
            $anchor = $expectedReturn ?? $nextContact;

            $created = ApprenticeBreak::create([
                'apprentice_id' => $apprentice->id,
                'recorded_by' => $actor->id,
                'owner_user_id' => $ownerId,
                'start_date' => $startDate,
                'expected_return_date' => $expectedReturn,
                'next_contact_date' => $nextContact,
                'restricted_reason' => $reason,
                'status' => 'active',
                'prompt_anchor_date' => $anchor,
                'version' => 1,
            ]);

            $outcome = ProgrammeOutcome::where('apprentice_id', $apprentice->id)->first();
            $ctx = is_array($outcome?->context) ? $outcome->context : [];
            $events = is_array($ctx['break_events'] ?? null) ? $ctx['break_events'] : [];
            $events[] = ['break_id' => $created->id, 'start_date' => $startDate, 'return_date' => null];
            $ctx['status'] = 'Break in learning';
            $ctx['breakStartDate'] = $startDate;
            $ctx['break_events'] = $events;
            $ctx['sourceRef'] = $ctx['sourceRef'] ?? ('BREAK-'.$created->id);

            ProgrammeOutcome::updateOrCreate(
                ['apprentice_id' => $apprentice->id],
                ['version' => ((int) ($outcome?->version ?? 0)) + 1, 'context' => $ctx]
            );

            self::cancelRoutinePromptsForApprentice($apprentice, $actor->id, 'break_in_learning_started');

            return $created;
        });

        self::sendBreakRecordedNotices($apprentice, $break, $actor);

        return $break->fresh();
    }

    /** @param array<string, mixed> $data */
    public static function updateReturnPlan(ApprenticeBreak $break, User $actor, array $data): ApprenticeBreak
    {
        abort_unless(in_array($actor->role, ['admin', 'ceo'], true), 403);
        if ($break->status !== 'active') {
            throw ValidationException::withMessages(['status' => 'Only an active break can have its return schedule amended.']);
        }

        $expectedReturn = array_key_exists('expected_return_date', $data)
            ? (filled($data['expected_return_date']) ? trim((string) $data['expected_return_date']) : null)
            : $break->expected_return_date?->toDateString();
        $nextContact = array_key_exists('next_contact_date', $data)
            ? (filled($data['next_contact_date']) ? trim((string) $data['next_contact_date']) : null)
            : $break->next_contact_date?->toDateString();

        if ($expectedReturn === null && $nextContact === null) {
            throw ValidationException::withMessages(['next_contact_date' => 'Provide either an expected return date or a next contact date.']);
        }

        $anchor = $expectedReturn ?? $nextContact;
        $dateChanged = $anchor !== $break->prompt_anchor_date?->toDateString()
            || $expectedReturn !== $break->expected_return_date?->toDateString();

        if ($dateChanged) {
            CommunicationDispatcher::cancelPendingForSource('apprentice_break', $break->id, $actor->id, 'return_date_amended');
        }

        $break->update([
            'expected_return_date' => $expectedReturn,
            'next_contact_date' => $nextContact,
            'prompt_anchor_date' => $anchor,
            'prompt_10d_sent_at' => $dateChanged ? null : $break->prompt_10d_sent_at,
            'prompt_5d_sent_at' => $dateChanged ? null : $break->prompt_5d_sent_at,
            'alert_2d_sent_at' => $dateChanged ? null : $break->alert_2d_sent_at,
            'conflict_resolved_at' => ! empty($data['resolve_conflict']) ? now() : $break->conflict_resolved_at,
            'version' => ((int) $break->version) + 1,
        ]);

        return $break->fresh();
    }

    /** @return array{checked: int, sent_10d: int, sent_5d: int, alerts_2d: int} */
    public static function processPreReturnChecks(?CarbonInterface $now = null): array
    {
        $ukNow = UkWorkingCalendar::toUk($now ?? now());
        $today = $ukNow->startOfDay();
        $stats = ['checked' => 0, 'sent_10d' => 0, 'sent_5d' => 0, 'alerts_2d' => 0];

        $breaks = ApprenticeBreak::with('apprentice')
            ->where('status', 'active')
            ->whereNotNull('prompt_anchor_date')
            ->orderBy('id')
            ->get();

        foreach ($breaks as $break) {
            $apprentice = $break->apprentice;
            if (! $apprentice) {
                continue;
            }
            $stats['checked']++;
            $anchor = UkWorkingCalendar::toUk($break->prompt_anchor_date)->startOfDay();
            $wd = UkWorkingCalendar::workingDaysBetween($today, $anchor);

            $employers = LifecycleCommunicationEvents::authorisedEmployerUsers($apprentice);
            $hasEmployer = $employers !== [];
            $learnerConfirmed = $break->apprentice_reply === 'confirm_planned';
            $employerConfirmed = ! $hasEmployer || $break->employer_reply === 'confirm_planned';
            $versionTag = 'v'.$break->version;
            $returnUrl = route('breaks.show', $apprentice->id);

            if ($wd <= 2) {
                if ($break->prompt_10d_sent_at === null) {
                    // Short-notice <= 2 working days: send ONLY current actionable confirmation once.
                    self::sendReturnCheckToPendingParties($break, $apprentice, $employers, 'confirm_current_'.$versionTag, $returnUrl);
                    $break->update(['prompt_10d_sent_at' => $ukNow, 'prompt_5d_sent_at' => $ukNow]);
                    $stats['sent_10d']++;
                }

                if ($break->alert_2d_sent_at === null && (! $learnerConfirmed || ! $employerConfirmed || ($break->conflict_flagged_at && ! $break->conflict_resolved_at))) {
                    foreach (self::unresolvedAlertRecipients($apprentice, $break) as $staff) {
                        $d = CommunicationDispatcher::queue(
                            'CN-31',
                            'breaks_return',
                            'apprentice_break',
                            $break->id,
                            $break->version,
                            $staff,
                            'unresolved_2wd_'.$versionTag,
                            'portal',
                            [
                                'subject' => 'Action needed: unconfirmed break return ('.$apprentice->first_name.' '.$apprentice->last_name.')',
                                'action_url' => $returnUrl,
                                'payload' => ['lines' => ['Return check date '.$anchor->format('j F Y').' is within 2 working days without resolved learner and employer confirmation.']],
                            ]
                        );
                        CommunicationDispatcher::dispatch($d);
                    }
                    $break->update(['alert_2d_sent_at' => $ukNow]);
                    $stats['alerts_2d']++;
                }
            } elseif ($wd <= 5) {
                if ($break->prompt_10d_sent_at === null) {
                    // Short-notice 3..5 working days: send current request once and mark 5wd/10wd satisfied.
                    self::sendReturnCheckToPendingParties($break, $apprentice, $employers, 'confirm_current_'.$versionTag, $returnUrl);
                    $break->update(['prompt_10d_sent_at' => $ukNow, 'prompt_5d_sent_at' => $ukNow]);
                    $stats['sent_5d']++;
                } elseif ($break->prompt_5d_sent_at === null) {
                    self::sendReturnCheckToPendingParties($break, $apprentice, $employers, 'reminder_5wd_'.$versionTag, $returnUrl);
                    $break->update(['prompt_5d_sent_at' => $ukNow]);
                    $stats['sent_5d']++;
                }
            } elseif ($wd <= 10 && $break->prompt_10d_sent_at === null) {
                self::sendReturnCheckToPendingParties($break, $apprentice, $employers, 'confirm_10wd_'.$versionTag, $returnUrl);
                $break->update(['prompt_10d_sent_at' => $ukNow]);
                $stats['sent_10d']++;
            }
        }

        return $stats;
    }

    public static function recordReply(
        ApprenticeBreak $break,
        User $responder,
        string $choice,
        ?string $proposedDate = null,
    ): ApprenticeBreak {
        if ($break->status !== 'active') {
            throw ValidationException::withMessages(['choice' => 'Training has already resumed or this break is closed.']);
        }
        if (! array_key_exists($choice, self::REPLY_CHOICES)) {
            throw ValidationException::withMessages(['choice' => 'Choose a valid return confirmation option.']);
        }
        if ($choice === 'request_revised_date' && ! filled($proposedDate)) {
            throw ValidationException::withMessages(['proposed_date' => 'Provide your requested revised return date.']);
        }

        $apprentice = $break->apprentice()->firstOrFail();
        $isLearner = $apprentice->user_id && (int) $apprentice->user_id === (int) $responder->id;
        $isEmployer = collect(LifecycleCommunicationEvents::authorisedEmployerUsers($apprentice))
            ->contains(fn (User $u) => (int) $u->id === (int) $responder->id);
        abort_unless($isLearner || $isEmployer, 403);

        $dateVal = $choice === 'request_revised_date' && filled($proposedDate) ? trim((string) $proposedDate) : null;

        if ($isLearner) {
            $break->apprentice_reply = $choice;
            $break->apprentice_proposed_date = $dateVal;
            $break->apprentice_replied_at = now();
        } else {
            $break->employer_reply = $choice;
            $break->employer_proposed_date = $dateVal;
            $break->employer_replied_at = now();
        }

        $hasDisagreement = ($break->apprentice_reply && $break->employer_reply)
            && ($break->apprentice_reply !== $break->employer_reply
                || $break->apprentice_proposed_date?->toDateString() !== $break->employer_proposed_date?->toDateString());
        $needsAdminReview = in_array($choice, ['request_revised_date', 'request_discussion'], true) || $hasDisagreement;

        if ($needsAdminReview) {
            $break->conflict_flagged_at = $break->conflict_flagged_at ?? now();
            $break->conflict_resolved_at = null;
        }
        $break->save();

        if ($needsAdminReview) {
            foreach (self::adminAndOwnerRecipients($break) as $staff) {
                $d = CommunicationDispatcher::queue(
                    'CN-31',
                    'breaks_return',
                    'apprentice_break',
                    $break->id,
                    $break->version,
                    $staff,
                    'reply_conflict_'.($isLearner ? 'learner' : 'employer'),
                    'portal',
                    [
                        'subject' => 'Admin resolution needed: break return reply for '.$apprentice->first_name.' '.$apprentice->last_name,
                        'action_url' => route('breaks.show', $apprentice->id),
                        'payload' => ['lines' => ['Return reply recorded ('.self::REPLY_CHOICES[$choice].'). Only Admin confirming actual return restarts training.']],
                    ]
                );
                CommunicationDispatcher::dispatch($d);
            }
        }

        return $break->fresh();
    }

    public static function confirmActualReturn(ApprenticeBreak $break, User $actor, string $actualReturnDate): ApprenticeBreak
    {
        abort_unless(in_array($actor->role, ['admin', 'ceo'], true), 403);

        $locked = DB::transaction(function () use ($break, $actor, $actualReturnDate): array {
            $b = ApprenticeBreak::whereKey($break->id)->lockForUpdate()->firstOrFail();
            if ($b->status === 'returned') {
                return ['break' => $b, 'newly_restarted' => false];
            }

            $apprentice = Apprentice::whereKey($b->apprentice_id)->lockForUpdate()->firstOrFail();
            $returnDay = CarbonImmutable::parse($actualReturnDate, UkWorkingCalendar::TIMEZONE)->startOfDay();
            $startDay = UkWorkingCalendar::toUk($b->start_date)->startOfDay();
            $breakDays = max(0, (int) round($startDay->diffInDays($returnDay, false)));

            $missedSessions = $apprentice->tutor_group_id
                ? TrainingSession::where('tutor_group_id', $apprentice->tutor_group_id)
                    ->where('state', '!=', 'Cancelled')
                    ->whereDate('session_date', '>=', $startDay->toDateString())
                    ->whereDate('session_date', '<', $returnDay->toDateString())
                    ->orderBy('session_date')
                    ->get(['id', 'name', 'session_date'])
                    ->map(fn (TrainingSession $s) => [
                        'id' => $s->id,
                        'name' => $s->name,
                        'date' => $s->session_date->toDateString(),
                    ])
                    ->values()
                    ->all()
                : [];

            // Suggest revised planned end date WITHOUT altering the formal agreed planned_end_date.
            $suggestedEnd = $apprentice->planned_end_date
                ? $apprentice->planned_end_date->copy()->addDays($breakDays)->toDateString()
                : null;

            CommunicationDispatcher::cancelPendingForSource('apprentice_break', $b->id, $actor->id, 'break_returned');

            $b->update([
                'status' => 'returned',
                'actual_return_date' => $returnDay->toDateString(),
                'missed_learning_summary' => $missedSessions,
                'suggested_revised_end_date' => $suggestedEnd,
                'restarted_by' => $actor->id,
                'restarted_at' => now(),
                'version' => ((int) $b->version) + 1,
            ]);

            $outcome = ProgrammeOutcome::where('apprentice_id', $apprentice->id)->lockForUpdate()->first();
            $ctx = is_array($outcome?->context) ? $outcome->context : [];
            $events = is_array($ctx['break_events'] ?? null) ? $ctx['break_events'] : [];
            $updated = false;
            foreach ($events as &$ev) {
                if (($ev['break_id'] ?? null) === $b->id || (($ev['start_date'] ?? null) === $startDay->toDateString() && empty($ev['return_date']))) {
                    $ev['return_date'] = $returnDay->toDateString();
                    $updated = true;
                }
            }
            unset($ev);
            if (! $updated) {
                $events[] = ['break_id' => $b->id, 'start_date' => $startDay->toDateString(), 'return_date' => $returnDay->toDateString()];
            }
            $ctx['status'] = 'Active';
            $ctx['returnDate'] = $returnDay->toDateString();
            $ctx['break_events'] = $events;
            $ctx['sourceRef'] = $ctx['sourceRef'] ?? ('BREAK-'.$b->id);

            ProgrammeOutcome::updateOrCreate(
                ['apprentice_id' => $apprentice->id],
                ['version' => ((int) ($outcome?->version ?? 0)) + 1, 'context' => $ctx]
            );

            return ['break' => $b->fresh(), 'newly_restarted' => true, 'apprentice' => $apprentice];
        });

        if ($locked['newly_restarted']) {
            /** @var ApprenticeBreak $b */
            $b = $locked['break'];
            /** @var Apprentice $apprentice */
            $apprentice = $locked['apprentice'];
            self::sendReturnConfirmedNotices($apprentice, $b, $actor);
        }

        return $locked['break'];
    }

    private static function sendBreakRecordedNotices(Apprentice $apprentice, ApprenticeBreak $break, User $actor): void
    {
        $returnText = $break->expected_return_date
            ? 'Expected return date: '.$break->expected_return_date->format('j F Y').'.'
            : 'Next contact check date: '.$break->next_contact_date->format('j F Y').'.';

        if ($apprentice->user_id && ($learner = User::find($apprentice->user_id))) {
            foreach (['portal', 'email'] as $ch) {
                $d = CommunicationDispatcher::queue(
                    'CN-31',
                    'breaks_return',
                    'apprentice_break',
                    $break->id,
                    1,
                    $learner,
                    'break_recorded_learner',
                    $ch,
                    [
                        'subject' => 'Break in learning recorded from '.$break->start_date->format('j F Y'),
                        'action_url' => route('breaks.show', $apprentice->id),
                        'actor_user_id' => $actor->id,
                        'payload' => [
                            'lines' => [
                                'Your Break in Learning starts on '.$break->start_date->format('j F Y').'. '.$returnText,
                                'Routine training and assessment prompts are paused during your break. Confidential Support contact and resources remain available.',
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
                    'CN-31',
                    'breaks_return',
                    'apprentice_break',
                    $break->id,
                    1,
                    $emp,
                    'break_recorded_employer',
                    $ch,
                    [
                        'subject' => 'Break in learning update for '.$apprentice->first_name.' '.$apprentice->last_name,
                        'action_url' => route('breaks.show', $apprentice->id),
                        'actor_user_id' => $actor->id,
                        'payload' => [
                            'lines' => [
                                $apprentice->first_name.' '.$apprentice->last_name.' is on a Break in Learning from '.$break->start_date->format('j F Y').'. '.$returnText,
                                'GTA will check return readiness before scheduled training resumes.',
                            ],
                        ],
                    ]
                );
                CommunicationDispatcher::dispatch($d);
            }
        }
    }

    /** @param list<User> $employers */
    private static function sendReturnCheckToPendingParties(
        ApprenticeBreak $break,
        Apprentice $apprentice,
        array $employers,
        string $stage,
        string $actionUrl,
    ): void {
        $anchorStr = $break->prompt_anchor_date->format('j F Y');
        $lines = [
            'Break check ahead of '.$anchorStr.'.',
            'Choose: Confirm return as planned, Request a revised return date, or Request a discussion with GTA.',
        ];

        if ($break->apprentice_reply === null && $apprentice->user_id && ($learner = User::find($apprentice->user_id))) {
            foreach (['portal', 'email'] as $ch) {
                $d = CommunicationDispatcher::queue('CN-31', 'breaks_return', 'apprentice_break', $break->id, $break->version, $learner, $stage.'_learner', $ch, [
                    'subject' => 'Please confirm your planned return ('.$anchorStr.')',
                    'action_url' => $actionUrl,
                    'payload' => ['lines' => $lines],
                ]);
                CommunicationDispatcher::dispatch($d);
            }
        }

        if ($break->employer_reply === null) {
            foreach ($employers as $emp) {
                foreach (['portal', 'email'] as $ch) {
                    $d = CommunicationDispatcher::queue('CN-31', 'breaks_return', 'apprentice_break', $break->id, $break->version, $emp, $stage.'_employer', $ch, [
                        'subject' => 'Confirm planned return for '.$apprentice->first_name.' '.$apprentice->last_name.' ('.$anchorStr.')',
                        'action_url' => $actionUrl,
                        'payload' => ['lines' => $lines],
                    ]);
                    CommunicationDispatcher::dispatch($d);
                }
            }
        }
    }

    private static function sendReturnConfirmedNotices(Apprentice $apprentice, ApprenticeBreak $break, User $actor): void
    {
        $missedCount = count($break->missed_learning_summary ?? []);
        $dateLabel = $break->actual_return_date->format('j F Y');
        $suggestedText = $break->suggested_revised_end_date
            ? 'Suggested revised planned end date: '.$break->suggested_revised_end_date->format('j F Y').' (agreed dates stay preserved until formally amended).'
            : 'Agreed delivery dates stay preserved until formally amended.';

        if ($apprentice->tutor_id && ($tutor = User::find($apprentice->tutor_id))) {
            foreach (['portal', 'email'] as $ch) {
                $d = CommunicationDispatcher::queue(
                    'CN-31',
                    'breaks_return',
                    'apprentice_break',
                    $break->id,
                    $break->version,
                    $tutor,
                    'return_confirmed_tutor',
                    $ch,
                    [
                        'subject' => 'Break return confirmed: '.$apprentice->first_name.' '.$apprentice->last_name,
                        'action_url' => route('breaks.show', $apprentice->id),
                        'actor_user_id' => $actor->id,
                        'payload' => [
                            'lines' => [
                                'Administration confirmed return to training on '.$dateLabel.'.',
                                "Missed scheduled sessions identified during break: {$missedCount}. {$suggestedText}",
                            ],
                        ],
                    ]
                );
                CommunicationDispatcher::dispatch($d);
            }
        }

        $recipients = array_filter([
            $apprentice->user_id ? User::find($apprentice->user_id) : null,
            ...LifecycleCommunicationEvents::authorisedEmployerUsers($apprentice),
        ]);

        foreach ($recipients as $user) {
            foreach (['portal', 'email'] as $ch) {
                $d = CommunicationDispatcher::queue(
                    'CN-31',
                    'breaks_return',
                    'apprentice_break',
                    $break->id,
                    $break->version,
                    $user,
                    'return_confirmed_party',
                    $ch,
                    [
                        'subject' => 'Training resumed from '.$dateLabel,
                        'action_url' => route('home.index'),
                        'actor_user_id' => $actor->id,
                        'payload' => ['lines' => ['Return to training from '.$dateLabel.' is now confirmed by GTA Administration.']],
                    ]
                );
                CommunicationDispatcher::dispatch($d);
            }
        }
    }

    private static function cancelRoutinePromptsForApprentice(Apprentice $apprentice, int $actorId, string $reason): void
    {
        if ($apprentice->user_id) {
            CommunicationDelivery::where('recipient_user_id', $apprentice->user_id)
                ->whereIn('event_code', ['CN-08', 'CN-12', 'CN-15', 'CN-16', 'CN-20', 'CN-23', 'CN-28', 'CN-32'])
                ->whereIn('status', ['queued', 'held'])
                ->update(['status' => 'cancelled', 'failure_reason' => $reason]);
        }

        CommunicationDispatcher::cancelPendingForSource('otj_shortfall', $apprentice->id, $actorId, $reason);
        CommunicationDispatcher::cancelPendingForSource('review_due_unbooked', $apprentice->id, $actorId, $reason);
    }

    /** @return list<User> */
    private static function unresolvedAlertRecipients(Apprentice $apprentice, ApprenticeBreak $break): array
    {
        $users = [];
        foreach (self::adminAndOwnerRecipients($break) as $u) {
            $users[$u->id] = $u;
        }
        if ($apprentice->tutor_id && ($t = User::find($apprentice->tutor_id)) && $t->active) {
            $users[$t->id] = $t;
        }

        return array_values($users);
    }

    /** @return list<User> */
    private static function adminAndOwnerRecipients(ApprenticeBreak $break): array
    {
        $users = [];
        if ($break->owner_user_id && ($owner = User::find($break->owner_user_id)) && $owner->active) {
            $users[$owner->id] = $owner;
        }
        foreach (CommunicationDispatcher::selectStaffRecipients(
            User::where('active', true)->where('role', 'admin')->orderBy('id')->get()
        ) as $admin) {
            $users[$admin->id] = $admin;
        }

        return CommunicationDispatcher::selectStaffRecipients(array_values($users));
    }
}
