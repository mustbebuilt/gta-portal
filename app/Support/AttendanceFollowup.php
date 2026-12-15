<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\CommunicationDelivery;
use App\Models\RolReviewAction;
use App\Models\SupportCapability;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\WeeklyRetentionCheck;
use Illuminate\Support\Facades\DB;

final class AttendanceFollowup
{
    public static function syncAfterRegisterSave(TrainingSession $session, User $actor): void
    {
        $roster = RegisterFollowup::roster($session);
        if (! $roster['shape'] || $roster['ids'] === []) {
            return;
        }

        $apprentices = Apprentice::whereIn('id', $roster['ids'])->orderBy('id')->get()->keyBy('id');
        if ($apprentices->isEmpty()) {
            return;
        }

        $marks = $session->marks()->whereIn('apprentice_id', $apprentices->keys()->all())->get()->keyBy('apprentice_id');
        $ledgers = AttendanceLedger::forIds($apprentices->keys()->all(), false);
        $monday = WeeklyRetention::monday()->toDateString();

        $retentionCapUserIds = SupportCapability::whereIn('duty', ['retention', 'member', 'lead'])->pluck('user_id')->all();
        $retentionUsers = User::where('active', true)
            ->where(function ($q) use ($retentionCapUserIds): void {
                $q->whereIn('role', ['inclusion_lead', 'inclusion_member']);
                if ($retentionCapUserIds !== []) {
                    $q->orWhereIn('id', $retentionCapUserIds);
                }
            })
            ->orderBy('id')
            ->get();

        foreach ($apprentices as $apprentice) {
            if (LifecycleCommunicationEvents::isRoutineSuspended($apprentice)) {
                continue;
            }

            $mark = $marks->get($apprentice->id);

            // CN-12: Unexplained absence alert when marked A; cancel queued/unacknowledged alerts if mark is corrected away from A.
            if ($mark && $mark->code !== 'A') {
                CommunicationDispatcher::cancelPendingForSource('attendance_absence_'.$apprentice->id, $session->id, $actor->id, 'attendance_mark_corrected');
                self::cancelUnacknowledgedSameDayFollowup($apprentice, $session, $actor);
            }
            if ($mark && in_array($mark->code, ['O', 'T'], true)) {
                CommunicationDispatcher::cancelPendingForSource('kept_at_work_issue', $apprentice->id, $actor->id, 'attendance_recovered');
            }

            if ($mark && $mark->code === 'A') {
                self::dispatchUnexplainedAbsence($apprentice, $session, $actor);
            }

            if (! $mark || ! in_array($mark->code, ['A', 'W', 'S'], true)) {
                continue;
            }

            $rows = $ledgers[$apprentice->id]['rows'] ?? [];
            $consecutiveMissed = AttendanceMath::consecutiveMissedDays($rows);
            $keptAtWork = AttendanceMath::repeatedKeptAtWork($rows);

            if ($consecutiveMissed === [] && $keptAtWork < 2) {
                continue;
            }

            $reasons = [];
            if ($consecutiveMissed !== []) {
                $dates = array_column($consecutiveMissed, 'date');
                $reasons[] = 'Two consecutive missed training days ('.implode(' and ', $dates).')';
            }
            if ($keptAtWork >= 2) {
                $reasons[] = 'Repeated Kept at work entries ('.$keptAtWork.' sessions)';
            }
            $reasonText = implode('; ', $reasons);

            $openAction = null;
            DB::transaction(function () use ($apprentice, $actor, $monday, $consecutiveMissed, $keptAtWork, $reasonText, $retentionUsers, &$openAction): void {
                $openAction = RolReviewAction::where('apprentice_id', $apprentice->id)
                    ->where('status', RolReviewAction::STATUS_OPEN)
                    ->lockForUpdate()
                    ->first();

                if ($openAction) {
                    $history = is_array($openAction->history) ? $openAction->history : [];
                    $history[] = [
                        'event' => 'attendance_followup_reused',
                        'at' => now()->toIso8601String(),
                        'by' => $actor->id,
                        'reason' => $reasonText,
                    ];
                    $openAction->trigger_reason = $reasonText;
                    $openAction->last_triggered_at = now();
                    $openAction->version++;
                    $openAction->history = $history;
                    $openAction->save();
                } else {
                    $openAction = RolReviewAction::create([
                        'apprentice_id' => $apprentice->id,
                        'concern_key' => 'attendance_followup',
                        'status' => RolReviewAction::STATUS_OPEN,
                        'priority' => RolReviewAction::PRIORITY_HIGH,
                        'trigger_reason' => $reasonText,
                        'opened_at' => now(),
                        'last_triggered_at' => now(),
                        'version' => 1,
                        'history' => [[
                            'event' => 'attendance_followup_opened',
                            'at' => now()->toIso8601String(),
                            'by' => $actor->id,
                            'reason' => $reasonText,
                        ]],
                    ]);
                }

                $check = WeeklyRetentionCheck::where('apprentice_id', $apprentice->id)
                    ->where('week_of', $monday)
                    ->lockForUpdate()
                    ->first();

                $evidence = is_array($check?->evidence) ? $check->evidence : [];
                $evidence['attendance'] = $consecutiveMissed ?: ($evidence['attendance'] ?? []);
                $evidence['kept_at_work_count'] = $keptAtWork;
                $evidence['checks'] = array_values(array_unique([...($evidence['checks'] ?? []), $reasonText]));

                if ($check) {
                    $check->evidence = $evidence;
                    $check->save();
                } else {
                    $check = WeeklyRetentionCheck::create([
                        'apprentice_id' => $apprentice->id,
                        'week_of' => $monday,
                        'evidence' => $evidence,
                    ]);
                }

                // Notify assigned Tutor and authorised Retention team members idempotently
                $recipientIds = [];
                if ($apprentice->tutor_id) {
                    $tutor = User::whereKey($apprentice->tutor_id)->where('active', true)->first();
                    if ($tutor && LearningAccess::tutor($tutor, $apprentice)) {
                        $recipientIds[$tutor->id] = $tutor->id;
                    }
                }
                foreach ($retentionUsers as $retUser) {
                    if (SupportAccess::hasRetention($retUser, $apprentice)) {
                        $recipientIds[$retUser->id] = $retUser->id;
                    }
                }

                foreach ($recipientIds as $uid) {
                    $check->reminders()->firstOrCreate(['user_id' => $uid]);
                }
            });

            if ($consecutiveMissed !== [] && $openAction instanceof RolReviewAction) {
                self::dispatchRepeatedAbsence($apprentice, $openAction, $consecutiveMissed, $retentionUsers, $actor);
            }

            if ($keptAtWork >= 2 && $mark->code === 'W') {
                self::dispatchKeptAtWorkContact($apprentice, $session, $keptAtWork, $retentionUsers, $actor);
            }
        }
    }

    private static function dispatchUnexplainedAbsence(Apprentice $apprentice, TrainingSession $session, User $actor): void
    {
        $sourceType = 'attendance_absence_'.$apprentice->id;
        $dateLabel = $session->session_date->format('j F Y');

        if ($apprentice->user_id && ($learner = User::find($apprentice->user_id))) {
            foreach (['portal', 'email'] as $ch) {
                $d = CommunicationDispatcher::queue(
                    'CN-12',
                    'lifecycle_events',
                    $sourceType,
                    $session->id,
                    1,
                    $learner,
                    'unexplained_absence',
                    $ch,
                    [
                        'subject' => 'Unexplained training absence on '.$dateLabel,
                        'action_url' => route('attendance.apprentice', $apprentice),
                        'actor_user_id' => $actor->id,
                        'payload' => ['lines' => ['You were recorded as absent without prior explanation for '.$session->name.' on '.$dateLabel.'. Please contact your Tutor or call '.config('communications.help_phone', '01302 832831').'.']],
                    ]
                );
                if ($ch === 'portal') {
                    CommunicationDispatcher::dispatch($d);
                }
            }
        }

        if ($apprentice->tutor_id && ($tutor = User::find($apprentice->tutor_id))) {
            $sameDay = UkWorkingCalendar::toUk(now());
            $td = CommunicationDispatcher::queue(
                'CN-12',
                'lifecycle_events',
                $sourceType,
                $session->id,
                1,
                $tutor,
                'tutor_same_day_followup',
                'portal',
                [
                    'subject' => 'Same-day follow-up: unexplained absence for '.$apprentice->first_name.' '.$apprentice->last_name,
                    'action_url' => route('attendance.show', $session),
                    'scheduled_for' => $sameDay,
                    'actor_user_id' => $actor->id,
                    'payload' => ['lines' => ['Confirmed unexplained absence on '.$dateLabel.'. Complete same-day Tutor follow-up if unresolved.']],
                ]
            );
            CommunicationDispatcher::dispatch($td);
        }
    }

    private static function cancelUnacknowledgedSameDayFollowup(Apprentice $apprentice, TrainingSession $session, User $actor): void
    {
        $rows = CommunicationDelivery::where('source_type', 'attendance_absence_'.$apprentice->id)
            ->where('source_id', $session->id)
            ->where('event_code', 'CN-12')
            ->where('stage', 'tutor_same_day_followup')
            ->whereNull('acknowledged_at')
            ->whereIn('status', ['queued', 'held', 'provider_accepted'])
            ->get();

        foreach ($rows as $row) {
            $row->update(['status' => 'cancelled', 'failure_reason' => 'attendance_mark_corrected']);
            CommunicationDispatcher::recordEvent($row, 'cancelled', $actor->id, 'attendance_mark_corrected');
        }
    }

    /** @param array<int, array<string, mixed>> $consecutiveMissed */
    private static function dispatchRepeatedAbsence(
        Apprentice $apprentice,
        RolReviewAction $action,
        array $consecutiveMissed,
        $retentionUsers,
        User $actor,
    ): void {
        $dates = array_column($consecutiveMissed, 'date');
        $pairStage = 'pair_'.substr(implode('_', $dates), 0, 34);
        $recipients = [];

        if ($apprentice->tutor_id && ($tutor = User::find($apprentice->tutor_id))) {
            $recipients[$tutor->id] = $tutor;
        }
        foreach ($retentionUsers as $retUser) {
            if (SupportAccess::hasRetention($retUser, $apprentice)) {
                $recipients[$retUser->id] = $retUser;
            }
        }

        $hasAllocatedOwner = $action->support_concern_id !== null
            || collect($action->history ?? [])->contains(fn ($h) => ($h['event'] ?? null) === 'owner_allocated');

        $leads = [];
        $leadIds = [];
        if (! $hasAllocatedOwner) {
            $leads = CommunicationDispatcher::selectStaffRecipients(
                $retentionUsers->filter(fn (User $u) => SupportAccess::lead($u, $apprentice))
            );
            if ($leads === []) {
                $leads = CommunicationDispatcher::selectStaffRecipients(
                    User::where('active', true)->whereIn('role', ['inclusion_lead', 'admin'])->orderBy('id')->get(),
                    single: true
                );
            }
            $leadIds = array_map(static fn (User $lead): int => $lead->id, $leads);
        }

        // Remove duplicate CN-13 alerts when a lead receives the same-day unallocated escalation.
        foreach (CommunicationDispatcher::selectStaffRecipients(array_values($recipients)) as $user) {
            if (in_array($user->id, $leadIds, true)) {
                continue;
            }
            $d = CommunicationDispatcher::queue(
                'CN-13',
                'lifecycle_events',
                'rol_review_action',
                $action->id,
                1,
                $user,
                $pairStage,
                'portal',
                [
                    'subject' => 'Repeated absence alert: '.$apprentice->first_name.' '.$apprentice->last_name,
                    'action_url' => route('support.index', $apprentice),
                    'actor_user_id' => $actor->id,
                    'payload' => ['lines' => ['Two consecutive scheduled training days missed ('.implode(' and ', $dates).'). Existing action #'.$action->id.' reused.']],
                ]
            );
            CommunicationDispatcher::dispatch($d);
        }

        if ($leads !== []) {
            $escalationStage = substr('unalloc_'.$pairStage, 0, 40);
            foreach ($leads as $lead) {
                $ed = CommunicationDispatcher::queue(
                    'CN-13',
                    'lifecycle_events',
                    'rol_review_action',
                    $action->id,
                    1,
                    $lead,
                    $escalationStage,
                    'portal',
                    [
                        'subject' => 'Same-day escalation: unallocated repeated absence for '.$apprentice->first_name.' '.$apprentice->last_name,
                        'action_url' => route('support.worklist', ['register' => 'retention']),
                        'actor_user_id' => $actor->id,
                        'payload' => ['lines' => ['Action #'.$action->id.' has no allocated Retention owner after two consecutive missed training days.']],
                    ]
                );
                CommunicationDispatcher::dispatch($ed);
            }
        }
    }

    private static function dispatchKeptAtWorkContact(
        Apprentice $apprentice,
        TrainingSession $session,
        int $keptAtWorkCount,
        $retentionUsers,
        User $actor,
    ): void {
        $alreadyContacted = CommunicationDelivery::where('event_code', 'CN-14')
            ->where('source_type', 'kept_at_work_issue')
            ->where('source_id', $apprentice->id)
            ->where('stage', 'employer_release_contact')
            ->exists();

        if ($apprentice->tutor_id && ($tutor = User::find($apprentice->tutor_id))) {
            foreach (['portal', 'email'] as $ch) {
                $d = CommunicationDispatcher::queue(
                    'CN-14',
                    'lifecycle_events',
                    'kept_at_work_issue',
                    $apprentice->id,
                    1,
                    $tutor,
                    'tutor_review_kept_at_work',
                    $ch,
                    [
                        'subject' => 'Repeated Kept at work entries for '.$apprentice->first_name.' '.$apprentice->last_name,
                        'action_url' => route('attendance.apprentice', $apprentice),
                        'actor_user_id' => $actor->id,
                        'payload' => ['lines' => ["{$keptAtWorkCount} Kept at work entries recorded. Contact the employer release lead and check next attendance."]],
                    ]
                );
                if ($ch === 'portal') {
                    CommunicationDispatcher::dispatch($d);
                }
            }
        }

        foreach (LifecycleCommunicationEvents::authorisedEmployerUsers($apprentice) as $emp) {
            foreach (['portal', 'email'] as $ch) {
                $d = CommunicationDispatcher::queue(
                    'CN-14',
                    'lifecycle_events',
                    'kept_at_work_issue',
                    $apprentice->id,
                    1,
                    $emp,
                    'employer_release_contact',
                    $ch,
                    [
                        'subject' => 'Training release required for '.$apprentice->first_name.' '.$apprentice->last_name,
                        'action_url' => route('home.index'),
                        'actor_user_id' => $actor->id,
                        'payload' => ['lines' => ['Multiple training sessions were missed due to workplace retention (Kept at work). Please confirm release arrangements for upcoming scheduled GTA sessions.']],
                    ]
                );
                if ($ch === 'portal') {
                    CommunicationDispatcher::dispatch($d);
                }
            }
        }

        if ($alreadyContacted) {
            $allowedRet = CommunicationDispatcher::selectStaffRecipients(
                collect($retentionUsers)->filter(fn (User $u) => SupportAccess::hasRetention($u, $apprentice))
            );
            foreach ($allowedRet as $retUser) {
                $d = CommunicationDispatcher::queue(
                    'CN-14',
                    'lifecycle_events',
                    'kept_at_work_issue',
                    $apprentice->id,
                    max(1, $session->id),
                    $retUser,
                    'continued_disruption_retention',
                    'portal',
                    [
                        'subject' => 'Continued Kept at work disruption: '.$apprentice->first_name.' '.$apprentice->last_name,
                        'action_url' => route('support.index', [$apprentice, 'register' => 'retention']),
                        'actor_user_id' => $actor->id,
                        'payload' => ['lines' => ['Further Kept at work entry recorded after employer release contact; referred for Retention review.']],
                    ]
                );
                CommunicationDispatcher::dispatch($d);
            }
        }
    }
}
