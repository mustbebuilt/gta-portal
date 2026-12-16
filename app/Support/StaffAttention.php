<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ElectronicReviewPacket;
use App\Models\EmployerPortalAction;
use App\Models\LearningTask;
use App\Models\ProgrammeOutcome;
use App\Models\ProgressReviewDraft;
use App\Models\SmartAction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class StaffAttention
{
    public const VIEWS = ['all', 'overdue', 'today', 'followup', 'checks'];

    public const REASONS = ['all', 'attendance', 'task', 'marking', 'action', 'review', 'progress', 'help', 'achievement', 'programme', 'employer'];

    public const RANK = ['overdue' => 0, 'today' => 1, 'followup' => 2, 'checks' => 3];

    public static function allowed(User $u): bool
    {
        return ReviewReminders::allowed($u);
    }

    public static function people(User $u)
    {
        abort_unless(self::allowed($u), 403);
        $q = Apprentice::select('id', 'reference', 'first_name', 'last_name', 'tutor_id', 'mentor_id', 'start_date', 'programme_id');
        if (! LearningAccess::manager($u)) {
            $delegatedIds = StaffDelegationService::delegatedApprenticeIds($u);
            $q->where(function ($q) use ($u, $delegatedIds): void {
                $q->whereRaw('1=0');
                if ($u->role === 'tutor') {
                    $q->orWhere('tutor_id', $u->id);
                    if ($delegatedIds !== []) {
                        $q->orWhereIn('id', $delegatedIds);
                    }
                }if (StaffDuties::has($u, 'mentor')) {
                    $q->orWhere('mentor_id', $u->id);
                }
            });
        }

        return $q->orderBy('id')->get();
    }

    public static function for(User $u): array
    {
        $people = self::people($u);
        $ids = $people->pluck('id');
        $isManager = LearningAccess::manager($u);
        $actorBlocked = AccountLifecycle::blocked($u);
        $delegatedSet = $isManager ? [] : array_flip(StaffDelegationService::delegatedApprenticeIds($u));
        $isTutorFor = static fn (Apprentice $a): bool => $u->active && $u->role === 'tutor' && ($a->tutor_id === $u->id || isset($delegatedSet[$a->id]));

        $training = $people->filter(fn ($a) => $isManager || $isTutorFor($a))->pluck('id');
        $trainingIds = $training->all();

        // Read compact indexed covering columns (template_kind, template_catalogue_id) so MySQL never scans ~13k template JSON blobs.
        $taskRows = $trainingIds === []
            ? collect()
            : DB::table('learning_tasks')
                ->whereIn('apprentice_id', $trainingIds)
                ->orderBy('id')
                ->get(['id', 'apprentice_id', 'reference', 'block', 'status', 'due_date', 'submitted_at', 'template_kind', 'template_catalogue_id']);

        $missingKindIds = [];
        foreach ($taskRows as $row) {
            if ($row->template_kind === null) {
                $missingKindIds[] = (int) $row->id;
            }
        }
        if ($missingKindIds !== []) {
            $fallbacks = LearningTask::whereIn('id', $missingKindIds)
                ->whereNotNull('template')
                ->get(['id', 'template->kind as template_kind', 'template->catalogueId as template_catalogue_id'])
                ->keyBy('id');
            foreach ($taskRows as $row) {
                if ($row->template_kind === null && ($fb = $fallbacks->get((int) $row->id))) {
                    $row->template_kind = $fb->template_kind;
                    $row->template_catalogue_id = $fb->template_catalogue_id;
                }
            }
        }

        $taskStatusById = [];
        $tasks = $taskRows->map(function (object $row) use (&$taskStatusById): object {
            $row->id = (int) $row->id;
            $row->apprentice_id = (int) $row->apprentice_id;
            $row->block = (int) $row->block;
            $taskStatusById[$row->id] = $row->status;

            return $row;
        })->groupBy('apprentice_id');

        $actions = SmartAction::whereIn('apprentice_id', $trainingIds)->whereNull('learning_task_id')->orderBy('id')->get()->groupBy('apprentice_id');
        $outcomes = ProgrammeOutcome::whereIn('apprentice_id', $ids)->get()->keyBy('apprentice_id');
        // Private requests and their counts never enter this combined view.
        $entries = ApprenticeExperience::queue($u)->where('kind', '!=', 'help_private')->where('state', 'New')->orderBy('id')->get(['id', 'apprentice_id', 'kind', 'created_at'])->groupBy('apprentice_id');
        $reviewDrafts = ProgressReviewDraft::whereIn('apprentice_id', $ids)->where('state', 'Draft')
            ->orderByDesc('updated_at')->orderByDesc('id')->get(['id', 'apprentice_id'])->groupBy('apprentice_id')->map->first();
        $rows = [];
        $employerReplies = EmployerPortalAction::whereIn('apprentice_id', $trainingIds)->where('state', 'Responded')->get(['id', 'apprentice_id', 'responded_at'])->groupBy('apprentice_id');

        $todayStr = today()->toDateString();
        $sub14Str = today()->subDays(14)->toDateString();
        $sub30Str = today()->subDays(30)->toDateString();
        $now = now();
        $tz = config('app.timezone');

        $trainingSet = array_flip($trainingIds);
        $activeIds = [];
        $activeTrainingIds = [];
        $dueTasks = collect();
        $approvedCheckIds = [];
        foreach ($people as $a) {
            $context = $outcomes->get($a->id)?->context ?? [];
            $known = in_array($context['status'] ?? null, ['Active', 'Break in learning', 'Completed', 'Withdrawn', 'Transferred'], true) && filled($context['sourceRef'] ?? null);
            if ($known && $context['status'] === 'Active') {
                $activeIds[] = $a->id;
                if (isset($trainingSet[$a->id])) {
                    $activeTrainingIds[] = $a->id;
                    $own = $tasks->get($a->id, collect());
                    $approvedCount = 0;
                    foreach ($own as $task) {
                        if ($task->status === 'Approved') {
                            $approvedCount++;
                        }
                        if ($task->status !== 'Awaiting marking'
                            && (in_array($task->status, ['Draft', 'Referred'], true) || $task->status === 'Source required')
                            && ($task->template_kind ?? 'source-pending') !== 'source-pending'
                            && $task->due_date !== null
                            && substr((string) $task->due_date, 0, 10) <= $todayStr) {
                            $model = new LearningTask;
                            $model->forceFill([
                                'id' => $task->id,
                                'apprentice_id' => $task->apprentice_id,
                                'reference' => $task->reference,
                                'block' => $task->block,
                                'status' => $task->status,
                                'due_date' => $task->due_date,
                                'submitted_at' => $task->submitted_at,
                            ]);
                            $template = [];
                            if ($task->template_kind !== null) {
                                $template['kind'] = $task->template_kind;
                            }
                            if ($task->template_catalogue_id !== null) {
                                $template['catalogueId'] = $task->template_catalogue_id;
                            }
                            $model->setAttribute('template', $template);
                            $dueTasks->put($task->id, $model);
                        }
                    }
                    if ($approvedCount > 0 && $approvedCount < $own->count()) {
                        $approvedCheckIds[] = $a->id;
                    }
                }
            }
        }
        $reviewDueByApprentice = SignedReviews::nextDueByApprentice($activeIds);
        $blockReleases = BlockRelease::states($dueTasks->values());
        $approvedSummary = [];
        if ($approvedCheckIds !== []) {
            if (DB::connection()->getDriverName() === 'mysql') {
                $approvedRows = DB::table('learning_tasks')
                    ->whereIn('apprentice_id', $approvedCheckIds)
                    ->where('status', 'Approved')
                    ->orderBy('id')
                    ->get([
                        'apprentice_id',
                        DB::raw("CASE WHEN submissions IS NULL OR JSON_LENGTH(submissions) = 0 THEN NULL ELSE JSON_UNQUOTE(JSON_EXTRACT(submissions, CONCAT('$[', JSON_LENGTH(submissions) - 1, '].decision.date'))) END as last_decision_date"),
                    ]);
                foreach ($approvedRows as $t) {
                    $aid = (int) $t->apprentice_id;
                    $approvedSummary[$aid] ??= ['dates' => [], 'unknown' => false];
                    $date = $t->last_decision_date;
                    if (! StaffTrainingRecords::validDate($date)) {
                        $approvedSummary[$aid]['unknown'] = true;
                    } else {
                        $approvedSummary[$aid]['dates'][] = $date;
                    }
                }
            } else {
                foreach (DB::table('learning_tasks')->whereIn('apprentice_id', $approvedCheckIds)->where('status', 'Approved')->orderBy('id')->cursor(['apprentice_id', 'submissions']) as $t) {
                    $aid = (int) $t->apprentice_id;
                    $decoded = is_string($t->submissions) ? json_decode($t->submissions, true) : $t->submissions;
                    $last = is_array($decoded) && $decoded !== [] ? end($decoded) : null;
                    $date = is_array($last) ? ($last['decision']['date'] ?? null) : null;
                    $approvedSummary[$aid] ??= ['dates' => [], 'unknown' => false];
                    if (! StaffTrainingRecords::validDate($date)) {
                        $approvedSummary[$aid]['unknown'] = true;
                    } else {
                        $approvedSummary[$aid]['dates'][] = $date;
                    }
                }
            }
        }
        $attendanceByApprentice = StaffTrainingRecords::attendanceForMany(
            $activeTrainingIds,
            today()->subWeeks(6)->startOfWeek()->toDateString(),
            $todayStr
        );
        $pendingSignaturesByApprentice = ElectronicReviewPacket::whereIn('apprentice_id', $ids)
            ->where('state', 'Released')
            ->whereHas('signers', fn ($q) => $q->where('user_id', $u->id)->where('state', 'Pending'))
            ->get(['id', 'apprentice_id', 'expires_on'])
            ->groupBy('apprentice_id');

        $workCounts = [
            'awaiting_marking' => 0,
            'overdue_marking' => 0,
            'overdue_marking_percent' => 0,
            'marking_people' => 0,
            'registers_due' => 0,
            'reviews_due' => 0,
            'signatures_due' => 0,
            'actions_due' => 0,
            'interventions_due' => 0,
        ];
        $markingPeopleIds = [];

        foreach ($people as $a) {
            $reasons = [];
            $add = function (string $kind, string $bucket, string $text, ?string $date, string $url) use (&$reasons): void {
                $reasons[] = ['kind' => $kind, 'bucket' => $bucket, 'text' => $text, 'date' => $date, 'url' => $url];
            };
            $context = $outcomes->get($a->id)?->context ?? [];
            $known = in_array($context['status'] ?? null, ['Active', 'Break in learning', 'Completed', 'Withdrawn', 'Transferred'], true) && filled($context['sourceRef'] ?? null);
            $active = $known && $context['status'] === 'Active';
            $reviewUrl = ($draft = $reviewDrafts->get($a->id))
                ? route('reviews.edit', [$a, $draft]) : route('reviews.create', $a);
            if (! $known) {
                $mayOpenCloseDown = ! $actorBlocked && ($isManager || ($a->programme_id && $isTutorFor($a)));
                $programmeUrl = $mayOpenCloseDown
                    ? route('apprentices.close-down', $a)
                    : route('apprentices.show', $a);
                $add('programme', 'checks', 'Programme status/source needs checking', null, $programmeUrl);
            }
            if ($active) {
                $due = $reviewDueByApprentice[$a->id] ?? null;
                if (! $due) {
                    $add('review', 'checks', 'Completed-review history needs checking; no reliable due reference', null, $reviewUrl);
                } elseif ($due <= $todayStr) {
                    $workCounts['reviews_due']++;
                    $add('review', $due < $todayStr ? 'overdue' : 'today', 'Review due reference from latest checked signed copy', $due, $reviewUrl);
                }
            }
            foreach ($pendingSignaturesByApprentice->get($a->id, collect()) as $packet) {
                $workCounts['signatures_due']++;
                $expires = $packet->expires_on?->toDateString();
                $bucket = $expires && $expires < $todayStr ? 'overdue' : 'today';
                $add('review', $bucket, 'Review signature awaiting your sign-off', $expires, route('electronic-reviews.show', $packet));
            }
            $trainingOpenForMarking = isset($trainingSet[$a->id])
                && ! in_array($context['status'] ?? null, ['Break in learning', 'Completed', 'Withdrawn', 'Transferred'], true);
            if ($trainingOpenForMarking) {
                foreach ($tasks->get($a->id, collect()) as $task) {
                    if ($task->status !== 'Awaiting marking') {
                        continue;
                    }
                    $workCounts['awaiting_marking']++;
                    $markingPeopleIds[$a->id] = true;
                    $submittedAt = $task->submitted_at ? CarbonImmutable::parse($task->submitted_at, $tz) : null;
                    if (! $submittedAt || $submittedAt->gt($now)) {
                        $add('marking', 'checks', 'Submission date needs checking: '.$task->reference, null, route('tasks.show', $task->id));
                    } elseif ($now->gt($submittedAt->addDays(7))) {
                        $workCounts['overdue_marking']++;
                        $add('marking', 'overdue', 'Tutor marking past seven-day reference: '.$task->reference, $submittedAt->addDays(7)->toDateString(), route('tasks.show', $task->id));
                    } elseif ($submittedAt->addDays(7)->toDateString() === $todayStr) {
                        $add('marking', 'today', 'Tutor marking reaches seven-day reference today: '.$task->reference, $todayStr, route('tasks.show', $task->id));
                    } else {
                        $add('marking', 'followup', 'Tutor marking awaiting decision: '.$task->reference, $submittedAt->addDays(7)->toDateString(), route('tasks.show', $task->id));
                    }
                }
            }
            if ($active && isset($trainingSet[$a->id])) {
                $own = $tasks->get($a->id, collect());
                $approvedTasksInOwn = 0;
                foreach ($own as $task) {
                    if ($task->status === 'Approved') {
                        $approvedTasksInOwn++;

                        continue;
                    }
                    if ($task->status === 'Awaiting marking') {
                        continue;
                    }
                    if (! in_array($task->status, ['Draft', 'Referred', 'Source required'], true)) {
                        continue;
                    }
                    if (($task->template_kind ?? 'source-pending') === 'source-pending') {
                        $add('task', 'checks', 'Task source not loaded: '.$task->reference, null, route('tasks.show', $task->id));

                        continue;
                    }
                    if ($task->due_date === null) {
                        $add('task', 'checks', 'Task deadline not recorded: '.$task->reference, null, route('tasks.show', $task->id));

                        continue;
                    }
                    $dueDateStr = substr((string) $task->due_date, 0, 10);
                    if ($dueDateStr <= $todayStr) {
                        $dueModel = $dueTasks->get($task->id);
                        $state = TaskAvailability::for($dueModel, $blockReleases[$task->id] ?? null);
                        $add('task', ! $state['available'] ? 'checks' : ($dueDateStr < $todayStr ? 'overdue' : 'today'), (! $state['available'] ? $state['label'].'; check the plan: ' : 'Task due: ').$task->reference, $dueDateStr, route('tasks.show', $task->id));
                    }
                }
                foreach ($actions->get($a->id, collect()) as $x) {
                    $status = self::smartActionStatus($x, $taskStatusById);
                    if (! in_array($status, ['To do', 'With tutor'], true)) {
                        continue;
                    }$date = $x->deadline()?->toDateString();
                    if (! $date || $date <= $todayStr) {
                        $workCounts['actions_due']++;
                        $add('action', ! $date ? 'checks' : ($date < $todayStr ? 'overdue' : 'today'), 'Agreed action: '.$x->title, $date, route('actions.index', $a).'#action-'.$x->id);
                    }
                }
                $sessions = $attendanceByApprentice[$a->id] ?? [];
                $report = StaffTrainingRecords::report($sessions);
                $pair = collect($report['pairs'])->last();
                $attendanceUrl = route('attendance.index');
                if ($pair) {
                    $workCounts['interventions_due']++;
                    $add('attendance', 'overdue', 'Recorded non-attendance in two consecutive completed weeks (holiday/sickness/kept-at-work included)', $pair['to'], $attendanceUrl);
                } else {
                    foreach ($sessions as $s) {
                        if ($s['ended'] && $s['state'] !== 'Cancelled' && $s['date'] >= $sub14Str && in_array($s['code'], ['A', 'H', 'S', 'W'], true)) {
                            $workCounts['interventions_due']++;
                            $add('attendance', 'followup', 'Recorded missed session: '.AttendanceMath::CODES[$s['code']], $s['date'], $attendanceUrl);
                        }
                    }
                }
                foreach ($sessions as $s) {
                    if ($s['state'] !== 'Cancelled' && (! $s['valid'] || ($s['ended'] && ! $s['code']))) {
                        $workCounts['registers_due']++;
                        $add('attendance', 'checks', 'The saved register or apprentice list needs checking; not assumed absence.', $s['date'], $attendanceUrl);
                    }
                }
                if ($own->isNotEmpty() && $approvedTasksInOwn < $own->count()) {
                    $dates = $approvedSummary[$a->id]['dates'] ?? [];
                    $unknown = $approvedSummary[$a->id]['unknown'] ?? false;
                    if ($unknown || ! $a->start_date || $a->start_date->toDateString() > $todayStr) {
                        $add('progress', 'checks', 'Task-approval/start dates need checking before a progress-gap flag', null, route('learning.index', $a));
                    } else {
                        $last = $dates ? max($dates) : $a->start_date->toDateString();
                        if ($last <= $sub30Str) {
                            $add('progress', 'followup', 'No dated task approval for at least 30 days; check actual progress', $last, route('learning.index', $a));
                        }
                    }
                }
            }
            foreach ($entries->get($a->id, collect()) as $e) {
                $achievement = $e->kind === 'achievement';
                $add($achievement ? 'achievement' : 'help', 'followup', $achievement ? 'Workplace achievement awaiting check' : 'Help request awaiting first staff response', $e->created_at->toDateString(), route('experience.index', ['filter' => 'all']).'#entry-'.$e->id);
            }
            foreach ($employerReplies->get($a->id, collect()) as $reply) {
                $add('employer', 'followup', 'Employer reply awaiting staff check', $reply->responded_at?->toDateString(), route('employer-actions.staff', $a).'#employer-action-'.$reply->id);
            }
            if (! $reasons) {
                continue;
            }
            usort($reasons, fn ($x, $y) => [self::RANK[$x['bucket']], $x['date'] ?? '9999', $x['kind'], $x['text']] <=> [self::RANK[$y['bucket']], $y['date'] ?? '9999', $y['kind'], $y['text']]);
            $rows[] = ['apprentice' => $a, 'reasons' => $reasons, 'bucket' => $reasons[0]['bucket']];
        }
        usort($rows, fn ($x, $y) => [self::RANK[$x['bucket']], $x['reasons'][0]['date'] ?? '9999', $x['apprentice']->reference, $x['apprentice']->id] <=> [self::RANK[$y['bucket']], $y['reasons'][0]['date'] ?? '9999', $y['apprentice']->reference, $y['apprentice']->id]);
        $workCounts['marking_people'] = count($markingPeopleIds);
        $workCounts['overdue_marking_percent'] = $workCounts['awaiting_marking'] > 0
            ? (int) round(100 * $workCounts['overdue_marking'] / $workCounts['awaiting_marking'])
            : 0;
        $counts = ['all' => count($rows)];
        foreach (array_keys(self::RANK) as $bucket) {
            $counts[$bucket] = count(array_filter($rows, fn ($row) => collect($row['reasons'])->contains('bucket', $bucket)));
        }

        return ['rows' => collect($rows), 'counts' => $counts, 'work_counts' => $workCounts, 'scope_count' => $people->count()];
    }

    /**
     * Resolve SmartAction::currentStatus() using preloaded task statuses without N+1 queries.
     *
     * @param  array<int, string>  $taskStatusById
     */
    private static function smartActionStatus(SmartAction $action, array $taskStatusById): string
    {
        if ($action->status === 'Closed' || $action->closed_without_achievement_at !== null) {
            return 'Closed';
        }

        $linkedIds = $action->allLinkedTaskIds();
        if (count($linkedIds) > 1 || ! empty($action->linked_task_ids)) {
            $allPresent = true;
            $statuses = [];
            foreach ($linkedIds as $tid) {
                if (! array_key_exists($tid, $taskStatusById)) {
                    $allPresent = false;
                    break;
                }
                $statuses[] = $taskStatusById[$tid];
            }
            if (! $allPresent) {
                return $action->currentStatus();
            }
            if ($linkedIds !== [] && collect($statuses)->every(fn (string $s) => $s === 'Approved')) {
                return 'Completed';
            }
            if (in_array('Awaiting marking', $statuses, true)) {
                return 'With tutor';
            }

            return 'To do';
        }

        return $action->status;
    }
}
