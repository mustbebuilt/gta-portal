<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\LearningTask;
use App\Models\RolReviewAction;
use App\Models\RolScore;
use App\Models\SupportConcern;
use App\Models\SupportSharedAction71;
use App\Models\User;
use App\Models\WeeklyRetentionCheck;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class RetentionFollowupSignals
{
    /**
     * Compute dated RoL movement between the latest two assessed snapshots.
     *
     * @param  Collection<int, RolScore>  $scoresNewestFirst
     * @return array{latest:?RolScore,previous:?RolScore,delta:?int,direction:string,label:string}
     */
    public static function scoreMovement(Collection $scoresNewestFirst): array
    {
        $assessed = $scoresNewestFirst->filter(fn (RolScore $s) => (bool) $s->assessed && $s->score !== null)->values();
        $latest = $assessed->get(0);
        $previous = $assessed->get(1);

        if (! $latest) {
            return [
                'latest' => $scoresNewestFirst->first(),
                'previous' => null,
                'delta' => null,
                'direction' => 'unassessed',
                'label' => 'Not yet assessed',
            ];
        }

        if (! $previous) {
            return [
                'latest' => $latest,
                'previous' => null,
                'delta' => null,
                'direction' => 'first',
                'label' => $latest->score.'% (initial assessed snapshot on '.$latest->calculated_at?->timezone('Europe/London')->format('j M Y').')',
            ];
        }

        $delta = (int) $latest->score - (int) $previous->score;
        $direction = $delta > 0 ? 'up' : ($delta < 0 ? 'down' : 'unchanged');
        $prevDate = $previous->calculated_at?->timezone('Europe/London')->format('j M Y');
        $deltaText = match ($direction) {
            'up' => 'up +'.$delta.' from '.$previous->score.'% on '.$prevDate,
            'down' => 'down '.$delta.' from '.$previous->score.'% on '.$prevDate,
            default => 'unchanged from '.$previous->score.'% on '.$prevDate,
        };

        return [
            'latest' => $latest,
            'previous' => $previous,
            'delta' => $delta,
            'direction' => $direction,
            'label' => $latest->score.'% ('.$deltaText.')',
        ];
    }

    /**
     * Evaluate non-BRAG operational follow-up signals, including the strict >= 10.0% OTJ gap check,
     * repeated missed deadlines, employer loss, tutor changes, and failed interventions.
     *
     * @param  Collection<int, RolScore>|null  $rolScores
     * @param  Collection<int, SupportSharedAction71>|null  $sharedActions
     * @return array<string, mixed>
     */
    public static function forApprentice(
        Apprentice $apprentice,
        ?Collection $rolScores = null,
        ?RolReviewAction $openRolAction = null,
        ?Collection $sharedActions = null,
        ?Collection $concerns = null
    ): array {
        $todayStr = today()->toDateString();
        $rolScores ??= RolScore::where('apprentice_id', $apprentice->id)
            ->orderByDesc('calculated_at')
            ->orderByDesc('id')
            ->limit(15)
            ->get();
        $movement = self::scoreMovement($rolScores);

        $openRolAction ??= RolReviewAction::where('apprentice_id', $apprentice->id)
            ->where('status', RolReviewAction::STATUS_OPEN)
            ->first();
        $sharedActions ??= SupportSharedAction71::where('apprentice_id', $apprentice->id)
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();
        $concerns ??= SupportConcern::where('apprentice_id', $apprentice->id)
            ->orderByDesc('id')
            ->get();

        // 1. Separate 10.0% OTJ gap warning (9.99% does NOT trigger; 10.00%+ triggers; independent of RoL weights).
        $otjSummary = OtjPosition::forApprentice($apprentice)['summary'];
        $rawRecordedHours = (float) ($otjSummary['recorded_minutes'] ?? 0) / 60.0;
        $otjRecordedHours = round($rawRecordedHours, 2);
        $otjExpectedHours = $otjSummary['progressive_expected_hours'] ?? ($otjSummary['planned_due_hours'] ?? null);
        $otjShortfallPct = ($otjExpectedHours !== null && $otjExpectedHours > 0)
            ? round(max(0.0, ($otjExpectedHours - $rawRecordedHours) / $otjExpectedHours * 100), 2)
            : null;
        $otjGapAlert = $otjShortfallPct !== null && $otjShortfallPct >= 10.0;

        // 2. Attendance concern (< 90% or active weekly consecutive-absence warning)
        $ledger = AttendanceLedger::forIds([$apprentice->id], false);
        $attRows = array_values(array_filter(
            $ledger[$apprentice->id]['rows'] ?? [],
            fn ($r) => $r['date'] <= $todayStr
        ));
        $attReport = AttendanceMath::report($attRows);
        $attPct = $attReport['percent'];
        $activeAttendanceWarning = WeeklyRetentionCheck::where('apprentice_id', $apprentice->id)
            ->whereNull('reviewed_at')
            ->exists();
        $attendanceConcern = ($attPct !== null && $attPct < 90.0) || $activeAttendanceWarning;

        // 3. Repeated missed deadlines (>= 2 overdue released mandatory tasks or >= 2 overdue open support actions)
        $tasks = LearningTask::where('apprentice_id', $apprentice->id)->get();
        $releaseStates = BlockRelease::states($tasks);
        $overdueTaskCount = $tasks->filter(function (LearningTask $t) use ($releaseStates, $todayStr): bool {
            if (($t->template['kind'] ?? 'source-pending') === 'source-pending') {
                return false;
            }
            if (! ($releaseStates[$t->id]['open'] ?? true)) {
                return false;
            }

            return ! in_array($t->status, ['Approved', 'Awaiting marking'], true)
                && $t->due_date !== null
                && $t->due_date->toDateString() < $todayStr;
        })->count();
        $overdueActionCount = $sharedActions
            ->where('state', 'Open')
            ->filter(fn (SupportSharedAction71 $a) => $a->due_date && $a->due_date->toDateString() < $todayStr)
            ->count();
        $repeatedMissedDeadlines = $overdueTaskCount >= 2 || $overdueActionCount >= 2;

        // 4. Employer loss (IM34 open concern or urgent RoL review action)
        $employerLoss = $concerns->contains(fn (SupportConcern $c) => $c->code === 'IM34' && $c->status !== 'Closed')
            || ($openRolAction?->priority === RolReviewAction::PRIORITY_URGENT);

        // 5. Multiple main tutor changes (3+ distinct formally assigned tutors)
        $assignmentEvents = DB::table('assignment_change_events')
            ->where('apprentice_id', $apprentice->id)
            ->orderBy('id')
            ->get(['before_links', 'after_links']);
        $tutorIds = [];
        foreach ($assignmentEvents as $ev) {
            foreach (['before_links', 'after_links'] as $col) {
                $decoded = json_decode((string) ($ev->{$col} ?? ''), true);
                if (! empty($decoded['tutor_id'])) {
                    $tutorIds[(int) $decoded['tutor_id']] = true;
                }
            }
        }
        if ($apprentice->tutor_id) {
            $tutorIds[(int) $apprentice->tutor_id] = true;
        }
        $tutorChangesFlag = count($tutorIds) >= 3;

        // 6. Unsuccessful / failed prior interventions
        $failedInterventionsCount = $sharedActions->filter(
            fn (SupportSharedAction71 $a) => in_array($a->details['impact_rating'] ?? null, ['limited_impact', 'no_improvement'], true)
        )->count();

        $activeFlags = [];
        if ($employerLoss) {
            $activeFlags[] = [
                'issue_key' => 'employer_loss',
                'label' => 'Employer loss recorded (IM34 / urgent Retention review)',
            ];
        }
        if ($otjGapAlert) {
            $activeFlags[] = [
                'issue_key' => 'otj_gap_10pct',
                'label' => 'OTJ shortfall '.number_format($otjShortfallPct, 2).'% (at or above 10% threshold)',
            ];
        }
        if ($attendanceConcern) {
            $activeFlags[] = [
                'issue_key' => 'attendance_concern',
                'label' => $attPct !== null
                    ? 'Attendance concern ('.number_format($attPct, 1).'% recorded)'
                    : 'Consecutive missed training days flagged',
            ];
        }
        if ($repeatedMissedDeadlines) {
            $activeFlags[] = [
                'issue_key' => 'missed_deadlines',
                'label' => 'Repeated missed deadlines ('.$overdueTaskCount.' overdue tasks, '.$overdueActionCount.' overdue actions)',
            ];
        }
        if ($tutorChangesFlag) {
            $activeFlags[] = [
                'issue_key' => 'tutor_changes',
                'label' => 'Multiple main tutor changes ('.count($tutorIds).' distinct tutors)',
            ];
        }
        if ($failedInterventionsCount > 0) {
            $activeFlags[] = [
                'issue_key' => 'failed_interventions',
                'label' => $failedInterventionsCount.' prior intervention(s) rated limited/no improvement',
            ];
        }

        // Reuse existing open work rather than creating duplicate interventions or markers.
        $existingOpenAction = $sharedActions->where('state', 'Open')->first();
        $openRetentionConcern = $concerns->first(
            fn (SupportConcern $c) => $c->status !== 'Closed'
                && SupportRegisterArea::forConcern($c) === SupportRegisterArea::RETENTION
        );

        $nextStep = null;
        if ($openRolAction) {
            $nextStep = 'Review open '.$openRolAction->priority.' Risk of Leaving action (#'.$openRolAction->id.')';
        } elseif ($existingOpenAction) {
            $nextStep = 'Continue open action "'.($existingOpenAction->details['summary'] ?? '#'.$existingOpenAction->id).'" due '.$existingOpenAction->due_date?->format('j M Y');
        } elseif ($openRetentionConcern) {
            $nextStep = 'Review open '.$openRetentionConcern->code.' Retention record';
        } elseif ($activeFlags !== []) {
            $nextStep = 'Open single linked Retention follow-up action';
        } else {
            $nextStep = 'No immediate Retention follow-up indicated';
        }

        return [
            'movement' => $movement,
            'otj_shortfall_pct' => $otjShortfallPct,
            'otj_gap_alert' => $otjGapAlert,
            'attendance_percent' => $attPct !== null ? round((float) $attPct, 1) : null,
            'attendance_concern' => $attendanceConcern,
            'overdue_tasks_count' => $overdueTaskCount,
            'overdue_actions_count' => $overdueActionCount,
            'repeated_missed_deadlines' => $repeatedMissedDeadlines,
            'employer_loss' => $employerLoss,
            'distinct_tutors_count' => count($tutorIds),
            'tutor_changes_flag' => $tutorChangesFlag,
            'failed_interventions_count' => $failedInterventionsCount,
            'flags' => $activeFlags,
            'reusable_open_action_id' => $existingOpenAction?->id,
            'next_step' => $nextStep,
        ];
    }

    /**
     * Link new Retention follow-up work to an existing open issue/action instead of duplicating.
     */
    public static function recordOrReuseIntervention(
        User $actor,
        Apprentice $apprentice,
        string $issueKey,
        string $summary,
        int $ownerId,
        string $dueDate
    ): SupportSharedAction71 {
        abort_unless(SupportAccess::hasRetention($actor, $apprentice), 403);
        $owner = User::whereKey($ownerId)->where('active', true)->first();
        if (! $owner || in_array($owner->role, ['apprentice', 'employer'], true)) {
            throw ValidationException::withMessages(['owner_id' => 'Choose an active staff owner.']);
        }
        $trimmedSummary = trim($summary);
        if ($trimmedSummary === '') {
            throw ValidationException::withMessages(['summary' => 'Enter a summary for the linked follow-up intervention.']);
        }

        return DB::transaction(function () use ($actor, $apprentice, $issueKey, $trimmedSummary, $owner, $dueDate): SupportSharedAction71 {
            $locked = Apprentice::whereKey($apprentice->id)->lockForUpdate()->firstOrFail();
            abort_unless(SupportAccess::hasRetention($actor, $locked), 403);

            $openActions = SupportSharedAction71::where('apprentice_id', $locked->id)
                ->where('state', 'Open')
                ->lockForUpdate()
                ->get();

            $existing = $openActions->first(
                fn (SupportSharedAction71 $a) => ($a->details['issue_key'] ?? null) === $issueKey
            );

            $linkedConcern = SupportConcern::where('apprentice_id', $locked->id)
                ->where('status', '!=', 'Closed')
                ->get()
                ->first(fn (SupportConcern $c) => SupportRegisterArea::forConcern($c) === SupportRegisterArea::RETENTION);

            if ($existing) {
                $details = $existing->details ?? [];
                $details['summary'] = $trimmedSummary;
                $details['issue_key'] = $issueKey;
                $details['lead_team'] = 'marketing';
                $existing->details = $details;
                $existing->owner_id = $owner->id;
                $existing->due_date = $dueDate;
                $existing->support_concern_id ??= $linkedConcern?->id;
                $existing->history = [
                    ...($existing->history ?? []),
                    [
                        'event' => 'intervention_reused_and_updated',
                        'issue_key' => $issueKey,
                        'by' => $actor->id,
                        'at' => now()->toIso8601String(),
                    ],
                ];
                $existing->version++;
                $existing->save();

                return $existing;
            }

            $action = new SupportSharedAction71();
            $action->apprentice_id = $locked->id;
            $action->owner_id = $owner->id;
            $action->created_by = $actor->id;
            $action->support_concern_id = $linkedConcern?->id;
            $action->support_plan_id = null;
            $action->request_uuid = (string) Str::uuid();
            $action->due_date = $dueDate;
            $action->state = 'Open';
            $action->version = 1;
            $action->details = [
                'summary' => $trimmedSummary,
                'issue_key' => $issueKey,
                'lead_team' => 'marketing',
                'outcome' => null,
            ];
            $action->history = [[
                'event' => 'intervention_opened',
                'issue_key' => $issueKey,
                'by' => $actor->id,
                'at' => now()->toIso8601String(),
            ]];
            $action->save();

            return $action;
        });
    }
}
