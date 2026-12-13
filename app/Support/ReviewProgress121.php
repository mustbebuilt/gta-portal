<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\EmployerApprenticeGrant;
use App\Models\LearningTask;
use App\Models\ProgrammeOutcome;
use App\Models\RegisterTrainingRecord;
use App\Models\ReviewSigningAuthority;
use App\Models\SmartAction;
use App\Models\TimetablePlan;
use App\Models\TimetablePlanEntry;
use App\Models\TrainingSession;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Pack 121 Progress Review projections.
 * Read-only, deterministic, shareable summaries — never includes private safeguarding or support notes.
 */
final class ReviewProgress121
{
    public static function employerContext(Apprentice $a): array
    {
        $a->loadMissing(['employerRecord', 'mentor', 'tutor']);

        $workplaceMentors = [];
        foreach (ReviewSigningAuthority::where('apprentice_id', $a->id)->where('active', true)->get() as $authority) {
            if (! ElectronicReviews::authorityValid($authority, $a)) {
                continue;
            }
            $grant = EmployerApprenticeGrant::find($authority->employer_apprentice_grant_id);
            $user = $grant ? User::find($grant->user_id) : null;
            if ($user) {
                $workplaceMentors[] = $user->name;
            }
        }
        $workplaceMentors = array_values(array_unique($workplaceMentors));

        return [
            'employer_name' => $a->employerLabel() ?: 'Not linked',
            'workplace_mentor' => $workplaceMentors ? implode(', ', $workplaceMentors) : 'Not recorded',
            'learning_mentor' => ($a->mentor && StaffDuties::assigned($a->mentor, $a, 'mentor'))
                ? $a->mentor->name
                : ($a->mentor?->name ?? 'Not assigned'),
            'tutor' => $a->tutor?->name ?? 'Not assigned',
        ];
    }

    /**
     * Circular meter data for Attendance, OTJ to date, Tasks approved, and Maths & English topics.
     * OTJ status: red >= 10% behind, amber smaller shortfall, green on target, neutral when unlinked.
     */
    public static function meters(array $reviewSummary, array $otjPosition, ?array $plan): array
    {
        // 1. Attendance
        $att = $reviewSummary['attendance'] ?? null;
        $attPercent = null;
        $attTone = 'neutral';
        $attDetail = 'No review period set';
        if (is_array($att)) {
            $attended = (int) ($att['attended'] ?? 0);
            $missed = (int) ($att['missed'] ?? 0);
            $unmarked = (int) ($att['unmarked'] ?? 0);
            $marked = $attended + $missed;
            if ($marked > 0) {
                $attPercent = round(100 * $attended / $marked, 1);
                $attTone = $attPercent >= 90 ? 'green' : ($attPercent >= 80 ? 'amber' : 'red');
            }
            $attDetail = $attended.' attended · '.$missed.' missed · '.$unmarked.' unmarked';
        }

        // 2. OTJ to date
        $recordedHours = isset($otjPosition['recorded_minutes'])
            ? round(((float) $otjPosition['recorded_minutes']) / 60, 1)
            : null;
        $plannedDue = isset($otjPosition['planned_due_hours']) && $otjPosition['planned_due_hours'] !== null
            ? (float) $otjPosition['planned_due_hours']
            : null;
        $targetHours = isset($otjPosition['target_hours']) && $otjPosition['target_hours'] !== null
            ? (float) $otjPosition['target_hours']
            : null;
        $otjPercent = null;
        $otjTone = 'neutral';
        $otjStatus = 'Not linked';
        $otjDetail = $recordedHours !== null ? number_format($recordedHours, 1).'h recorded' : 'No OTJ recorded';

        if ($recordedHours !== null && $plannedDue !== null && $plannedDue > 0) {
            $otjPercent = min(100.0, round(100 * $recordedHours / $plannedDue, 1));
            $shortfallPct = 100 * ($plannedDue - $recordedHours) / $plannedDue;
            if ($shortfallPct >= 10.0) {
                $otjTone = 'red';
                $otjStatus = 'Behind by '.number_format($shortfallPct, 0).'%';
            } elseif ($shortfallPct > 0.0) {
                $otjTone = 'amber';
                $otjStatus = 'Slightly behind';
            } else {
                $otjTone = 'green';
                $otjStatus = 'On target';
            }
            $otjDetail = number_format($recordedHours, 1).'h / '.number_format($plannedDue, 1).'h planned to date';
        } elseif ($recordedHours !== null && $targetHours !== null && $targetHours > 0) {
            $otjPercent = min(100.0, round(100 * $recordedHours / $targetHours, 1));
            $otjTone = 'neutral';
            $otjStatus = 'Whole-programme target';
            $otjDetail = number_format($recordedHours, 1).'h / '.number_format($targetHours, 1).'h total target';
        }

        // 3. Tasks approved
        $progress = $reviewSummary['progress'] ?? [];
        $vocational = $progress['Vocational tasks'] ?? $progress['Tasks'] ?? null;
        if (! is_array($vocational)) {
            $vocational = reset($progress) ?: null;
        }
        $taskPercent = null;
        $taskTone = 'neutral';
        $taskDetail = 'No tasks assigned';
        if (is_array($vocational) && ($vocational['total'] ?? 0) > 0) {
            $taskPercent = $vocational['percent'] !== null
                ? (float) $vocational['percent']
                : round(100 * ((int) $vocational['done']) / ((int) $vocational['total']), 1);
            $taskTone = $taskPercent >= 80 ? 'green' : ($taskPercent >= 50 ? 'amber' : 'red');
            $taskDetail = $vocational['done'].' / '.$vocational['total'].' assigned tasks approved';
        }

        // 4. Maths & English topics (kept separate from qualification results)
        $fsDone = 0;
        $fsTotal = 0;
        foreach ($progress as $label => $row) {
            $lower = strtolower((string) $label);
            if (str_contains($lower, 'maths') || str_contains($lower, 'english')) {
                $fsDone += (int) ($row['done'] ?? 0);
                $fsTotal += (int) ($row['total'] ?? 0);
            }
        }
        $fsPercent = null;
        $fsTone = 'neutral';
        $fsDetail = 'No Maths/English topics required';
        if ($fsTotal > 0) {
            $fsPercent = round(100 * $fsDone / $fsTotal, 1);
            $fsTone = $fsPercent >= 80 ? 'green' : ($fsPercent >= 50 ? 'amber' : 'red');
            $fsDetail = $fsDone.' / '.$fsTotal.' topics completed (separate from exam results)';
        }

        return [
            [
                'key' => 'attendance',
                'label' => 'Review attendance',
                'percent' => $attPercent,
                'value_label' => $attPercent !== null ? number_format($attPercent, 0).'%' : '—',
                'tone' => $attTone,
                'status' => $attPercent === null ? 'Not available' : ($attTone === 'green' ? 'Good' : ($attTone === 'amber' ? 'Monitor' : 'Low')),
                'detail' => $attDetail,
            ],
            [
                'key' => 'otj',
                'label' => 'OTJ to date',
                'percent' => $otjPercent,
                'value_label' => $otjPercent !== null ? number_format($otjPercent, 0).'%' : '—',
                'tone' => $otjTone,
                'status' => $otjStatus,
                'detail' => $otjDetail,
            ],
            [
                'key' => 'tasks',
                'label' => 'Tasks approved',
                'percent' => $taskPercent,
                'value_label' => $taskPercent !== null ? number_format($taskPercent, 0).'%' : '—',
                'tone' => $taskTone,
                'status' => $taskPercent === null ? 'Not assigned' : ($taskTone === 'green' ? 'On track' : ($taskTone === 'amber' ? 'In progress' : 'Needs focus')),
                'detail' => $taskDetail,
            ],
            [
                'key' => 'maths_english',
                'label' => 'Maths & English topics',
                'percent' => $fsPercent,
                'value_label' => $fsPercent !== null ? number_format($fsPercent, 0).'%' : '—',
                'tone' => $fsTone,
                'status' => $fsPercent === null ? 'Not required' : ($fsTone === 'green' ? 'On track' : ($fsTone === 'amber' ? 'In progress' : 'Needs focus')),
                'detail' => $fsDetail,
            ],
        ];
    }

    /**
     * Shareable apprenticeship journey summary (blocks 1–10 + Gateway + EPA).
     * Excludes safeguarding, incident, and private support records.
     */
    public static function journey(Apprentice $a, Collection $tasks, ?array $plan): array
    {
        $outcome = ProgrammeOutcome::where('apprentice_id', $a->id)->first();
        $achieved = $outcome && ($outcome->context['status'] ?? null) === 'Achieved';
        $gatewayRecorded = $outcome && filled($outcome->context['gateway_date'] ?? null);

        $blocks = [];
        $byBlock = $tasks->groupBy('block');
        $completedBlocks = 0;
        $currentBlock = null;

        for ($n = 1; $n <= 10; $n++) {
            $rows = $byBlock->get($n, collect());
            $assigned = $rows->count();
            $approved = $rows->where('status', 'Approved')->count();
            $complete = $assigned > 0 && $approved === $assigned;
            if ($complete) {
                $completedBlocks++;
            } elseif ($currentBlock === null && $assigned > 0) {
                $currentBlock = $n;
            }
            $blocks[] = [
                'number' => $n,
                'allocated' => $assigned,
                'approved' => $approved,
                'complete' => $complete,
            ];
        }

        $blocks[] = ['number' => 11, 'allocated' => 1, 'approved' => $gatewayRecorded ? 1 : 0, 'complete' => $gatewayRecorded || $achieved];
        $blocks[] = ['number' => 12, 'allocated' => 1, 'approved' => $achieved ? 1 : 0, 'complete' => $achieved];

        $composed = ApprenticeRoadmap67::compose($blocks, [], today()->toDateString(), $achieved);
        $countsByBlock = collect($blocks)->keyBy('number');

        $stops = array_map(static function (array $stop) use ($countsByBlock): array {
            $meta = $countsByBlock->get($stop['number'], ['allocated' => 0, 'approved' => 0]);

            return [
                'number' => $stop['number'],
                'title' => $stop['title'],
                'complete' => $stop['complete'],
                'current' => $stop['current'],
                'status' => $stop['status'],
                'approved' => (int) ($meta['approved'] ?? 0),
                'assigned' => (int) ($meta['allocated'] ?? 0),
            ];
        }, $composed['stops']);

        $approvedTasks = $tasks->where('status', 'Approved')->count();
        $assignedTasks = $tasks->count();

        return [
            'position' => $composed['position'],
            'completed_blocks' => $completedBlocks,
            'current_block' => $currentBlock,
            'approved_tasks' => $approvedTasks,
            'remaining_tasks' => max(0, $assignedTasks - $approvedTasks),
            'gateway_status' => $gatewayRecorded ? 'Gateway recorded' : ($achieved ? 'Completed' : 'Separate confirmation required'),
            'epa_status' => $achieved ? 'Programme achievement recorded' : 'Separate confirmation required',
            'stops' => $stops,
        ];
    }

    /**
     * Training delivered in the review period from submitted registers (including Pack 120 Scheme of Work),
     * attendance marks (distinguishing unmarked from absence), catch-up flags, and once-per-period Maths/English/ED&P summary.
     */
    public static function deliveredTraining(Apprentice $a, ?string $from, ?string $to): array
    {
        if (! filled($from) || ! filled($to)) {
            return [
                'sessions' => [],
                'catch_up_count' => 0,
                'period_summary' => ['maths' => [], 'english' => [], 'edp' => []],
            ];
        }

        $sessions = TrainingSession::with(['marks' => fn ($q) => $q->where('apprentice_id', $a->id)])
            ->where(fn ($q) => $q->whereJsonContains('members', $a->id)->orWhereJsonContains('members', (string) $a->id))
            ->where('state', '!=', 'Cancelled')
            ->whereDate('session_date', '>=', $from)
            ->whereDate('session_date', '<=', $to)
            ->orderBy('session_date')
            ->orderBy('id')
            ->get();

        $records = $sessions->isEmpty()
            ? collect()
            : RegisterTrainingRecord::whereIn('training_session_id', $sessions->modelKeys())->get()->keyBy('training_session_id');

        $rows = [];
        $catchUpCount = 0;
        $maths = [];
        $english = [];
        $edp = [];

        foreach ($sessions as $session) {
            $mark = $session->marks->first();
            $code = $mark?->code;
            $attendanceState = match (true) {
                in_array($code, ['O', 'T'], true) => 'attended',
                $code === null || $code === '' => 'unmarked',
                default => 'missed',
            };
            $attendanceLabel = match ($attendanceState) {
                'attended' => 'Attended ('.$code.')',
                'unmarked' => 'Unmarked',
                'missed' => 'Absent ('.$code.')',
            };

            $record = $records->get($session->id);
            $details = is_array($record?->details) ? $record->details : [];
            $sow = is_array($details['scheme_of_work'] ?? null) ? $details['scheme_of_work'] : null;

            $summary = RegisterTraining::sessionSummary($session, $record, $a->id);
            $topicLabel = $summary['topic_label'];
            $outcomeLabel = $summary['delivery_status'];
            $sessionContext = $summary['session_context'];

            $hasContent = $summary['subjects_label'] !== null || $sow !== null || filled($session->delivered_learning);
            $catchUp = $attendanceState === 'missed' && $hasContent;
            if ($catchUp) {
                $catchUpCount++;
            }

            if ($attendanceState === 'attended') {
                foreach ($details['items'] ?? [] as $item) {
                    $label = trim((string) ($item['label'] ?? ''));
                    if ($label === '') {
                        continue;
                    }
                    $area = $item['area'] ?? '';
                    if ($area === 'functional_skills') {
                        if (! str_starts_with($label, 'Maths — ') && str_contains(strtolower($label), 'english')) {
                            $english[$label] = true;
                        } else {
                            $maths[$label] = true;
                        }
                    } elseif ($area === 'themes') {
                        $edp[$label] = true;
                    }
                }
                if (! empty($sow['edp_prompt'])) {
                    $edp[trim((string) $sow['edp_prompt'])] = true;
                }
            }

            $rows[] = [
                'session_id' => $session->id,
                'date' => $session->session_date->toDateString(),
                'name' => $session->name,
                'session_context' => $sessionContext,
                'attendance_state' => $attendanceState,
                'attendance_label' => $attendanceLabel,
                'sow_block' => $sow['block'] ?? null,
                'sow_week' => $sow['week'] ?? null,
                'sow_subject' => $sow['subject'] ?? null,
                'topic_label' => $topicLabel,
                'outcome_label' => $outcomeLabel,
                'reason' => $summary['reason'] ?? ($sow['reason'] ?? null),
                'catch_up_needed' => $catchUp,
            ];
        }

        return [
            'sessions' => $rows,
            'catch_up_count' => $catchUpCount,
            'period_summary' => [
                'maths' => array_keys($maths),
                'english' => array_keys($english),
                'edp' => array_keys($edp),
            ],
        ];
    }

    /**
     * Next 10 assigned Scheme of Work weeks mapped against future published timetable entries or planned sessions.
     */
    public static function upcomingTeaching(Apprentice $a, ?string $afterDate): array
    {
        $a->loadMissing('groupRecord');
        $catalogue = SchemeOfWork120::catalogue($a->groupRecord, [$a]);
        $weeks = $catalogue['weeks'];
        if (! $weeks) {
            return [
                'programme_label' => $catalogue['label'],
                'weeks' => [],
                'scheduled_count' => 0,
                'tbc_count' => 0,
                'has_gap' => true,
            ];
        }

        $cutoff = filled($afterDate) ? $afterDate : today()->toDateString();
        $completed = $a->tutor_group_id
            ? array_flip(SchemeOfWork120::completedWeekIds((int) $a->tutor_group_id, through: $cutoff))
            : [];
        $remaining = array_values(array_filter($weeks, static fn (array $w): bool => ! isset($completed[$w['id']])));
        $nextTen = array_slice($remaining, 0, 10);

        // Gather future dates from planned TrainingSessions + published TimetablePlanEntries
        $futureDates = [];
        $confirmedWeeks = [];
        $usesMappedWeeks = isset($weeks[0]['planned_otj_minutes']);
        $plannedSessions = TrainingSession::where(fn ($q) => $q->whereJsonContains('members', $a->id)->orWhereJsonContains('members', (string) $a->id))
            ->where('state', '!=', 'Cancelled')
            ->whereDate('session_date', '>', $cutoff)
            ->orderBy('session_date')
            ->limit(25)
            ->get(['session_date', 'name', 'history']);

        foreach ($plannedSessions as $s) {
            $d = $s->session_date->toDateString();
            $slot = ['date' => $d, 'source' => $s->name ?: 'Planned session'];
            $futureDates[$d] ??= $slot;
            foreach ($s->planned_subjects as $subject) {
                $confirmedWeeks[$subject['subjectId']] ??= $slot;
            }
        }

        if (! $usesMappedWeeks && $a->tutor_group_id) {
            $publishedPlanIds = TimetablePlan::where('state', 'Published')->pluck('id');
            if ($publishedPlanIds->isNotEmpty()) {
                $entries = TimetablePlanEntry::whereIn('plan_id', $publishedPlanIds)
                    ->where('group_id', $a->tutor_group_id)
                    ->whereDate('work_date', '>', $cutoff)
                    ->orderBy('work_date')
                    ->limit(25)
                    ->get(['work_date']);
                foreach ($entries as $entry) {
                    $d = $entry->work_date->toDateString();
                    $futureDates[$d] ??= ['date' => $d, 'source' => 'Published timetable'];
                }
            }
        }

        ksort($futureDates);
        $orderedDates = array_values($futureDates);

        $mapped = [];
        $scheduledCount = 0;
        $tbcCount = 0;
        foreach ($nextTen as $index => $week) {
            $slot = $usesMappedWeeks ? ($confirmedWeeks[$week['id']] ?? null) : ($orderedDates[$index] ?? null);
            if ($slot !== null) {
                $scheduledCount++;
            } else {
                $tbcCount++;
            }
            $mapped[] = [
                'id' => $week['id'],
                'block' => $week['block'],
                'week' => $week['week'],
                'session' => $week['session'] ?? null,
                'subject' => $week['subject'],
                'description' => $week['description'],
                'confirmed_date' => $slot['date'] ?? null,
                'date_source' => $slot['source'] ?? null,
            ];
        }

        return [
            'programme_label' => $catalogue['label'],
            'weeks' => $mapped,
            'scheduled_count' => $scheduledCount,
            'tbc_count' => $tbcCount,
            'has_gap' => $tbcCount > 0 || count($mapped) < 10,
        ];
    }

    /**
     * Unfinished block tasks overdue or due within 10 weeks that do not already have a linked SMART action.
     */
    public static function suggestedTaskTargets(Collection $tasks, Collection $existingActions, ?string $meetingDate, ?Apprentice $apprentice = null): array
    {
        $cutoff = Carbon::parse(filled($meetingDate) ? $meetingDate : today()->toDateString())
            ->addDays(70)
            ->toDateString();
        $today = today()->toDateString();

        $linkedTaskIds = $existingActions
            ->flatMap(static fn (SmartAction $action) => $action->allLinkedTaskIds())
            ->filter()
            ->map(static fn ($id) => (int) $id)
            ->flip()
            ->all();

        $plan = $apprentice ? DeliveryPlan::approved($apprentice) : null;

        return $tasks
            ->filter(static fn (LearningTask $task): bool => $task->status !== 'Approved'
                && $task->due_date !== null
                && $task->due_date->toDateString() <= $cutoff
                && ! isset($linkedTaskIds[$task->id]))
            ->sortBy(static fn (LearningTask $task) => [$task->due_date->toDateString(), $task->id])
            ->values()
            ->map(static fn (LearningTask $task): array => [
                'id' => $task->id,
                'reference' => $task->reference,
                'title' => $task->title,
                'block' => $task->block,
                'block_label' => $apprentice ? BlockTitleResolver::format($apprentice, (int) $task->block, $plan) : 'Block '.$task->block,
                'status' => $task->status,
                'due_date' => $task->due_date->toDateString(),
                'overdue' => $task->due_date->toDateString() < $today,
            ])
            ->all();
    }
}
