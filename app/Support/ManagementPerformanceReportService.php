<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ApprenticeBragRecognition;
use App\Models\ApprenticeStretchAssignment;
use App\Models\Employer;
use App\Models\LearningBlockControl;
use App\Models\LearningTask;
use App\Models\ManagementReportCommentary;
use App\Models\ProgrammeOutcome;
use App\Models\RolScore;
use App\Models\SavedReportFilter;
use App\Models\SupportConcern;
use App\Models\SupportPlan;
use App\Models\TutorGroup;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class ManagementPerformanceReportService
{
    public const AREAS = [
        'apprentices' => '1. Apprentices & Cohort',
        'attendance' => '2. Attendance',
        'progress' => '3. Progress & BRAG',
        'achievement' => '4. Achievement & Early Leavers',
        'support_retention' => '5. Support & Retention',
        'quality_delivery' => '6. Quality & Delivery',
    ];

    /**
     * Authorise caller live against current user status and Centre Manager grants.
     *
     * @return array{provider_wide:bool, groups:?array<int,int>, areas:array<int,string>, can_edit_targets:bool, can_comment:bool, scope_label:string}
     */
    public static function authorise(User $user): array
    {
        if (LearningAccess::manager($user) && ! AccountLifecycle::blocked($user)) {
            return [
                'provider_wide' => true,
                'groups' => null,
                'areas' => ['coordination', 'training', 'attendance', 'reviews'],
                'can_edit_targets' => true,
                'can_comment' => true,
                'scope_label' => 'Provider-wide authorised management scope',
            ];
        }

        $policy = CentreManagerAccess::policy($user);
        abort_unless($policy !== null, 403, 'You do not hold current permission to open management performance reporting.');

        return [
            'provider_wide' => false,
            'groups' => array_values(array_map('intval', $policy['groups'] ?? [])),
            'areas' => $policy['areas'] ?? [],
            'can_edit_targets' => false,
            'can_comment' => false,
            'scope_label' => 'Centre Manager scoped groups only',
        ];
    }

    /**
     * Validate request or saved favourite filters against live authorisation scope.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public static function validateAndScopeFilters(User $user, array $raw, ?array $auth = null): array
    {
        $auth ??= self::authorise($user);

        $validated = Validator::make($raw, [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'group' => ['nullable', 'integer', 'min:1'],
            'programme' => ['nullable', 'string', 'max:180'],
            'tutor' => ['nullable', 'integer', 'min:1'],
            'employer' => ['nullable', 'integer', 'min:1'],
            'apprentice' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::in(['Active', 'Break in learning', 'Completed', 'Withdrawn', 'Transferred', 'Unknown'])],
            'brag' => ['nullable', Rule::in(['Blue', 'Green', 'Amber', 'Red', 'Grey', 'Unknown'])],
            'risk' => ['nullable', Rule::in(['High', 'Medium', 'Low', 'Not scored'])],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ])->validate();

        $from = $validated['from'] ?? today()->subWeeks(11)->startOfWeek()->toDateString();
        $to = $validated['to'] ?? today()->toDateString();
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        $groupId = isset($validated['group']) ? (int) $validated['group'] : null;
        $apprenticeId = isset($validated['apprentice']) ? (int) $validated['apprentice'] : null;

        if (! $auth['provider_wide']) {
            $allowedGroups = $auth['groups'] ?? [];
            if ($groupId !== null && ! in_array($groupId, $allowedGroups, true)) {
                abort(403, 'This group is outside your current Centre Manager scope.');
            }
            if ($apprenticeId !== null) {
                $inScope = Apprentice::whereKey($apprenticeId)
                    ->whereIn('tutor_group_id', $allowedGroups ?: [-1])
                    ->exists();
                abort_unless($inScope, 403, 'This apprentice is outside your current Centre Manager scope.');
            }
        }

        return [
            'from' => $from,
            'to' => $to,
            'year' => isset($validated['year']) ? (int) $validated['year'] : null,
            'group' => $groupId,
            'programme' => isset($validated['programme']) && trim((string) $validated['programme']) !== ''
                ? trim((string) $validated['programme'])
                : null,
            'tutor' => isset($validated['tutor']) ? (int) $validated['tutor'] : null,
            'employer' => isset($validated['employer']) ? (int) $validated['employer'] : null,
            'apprentice' => $apprenticeId,
            'status' => $validated['status'] ?? null,
            'brag' => $validated['brag'] ?? null,
            'risk' => $validated['risk'] ?? null,
            'page' => max(1, (int) ($validated['page'] ?? 1)),
        ];
    }

    /**
     * Build the C1 Management & Performance Report for screen or export.
     *
     * @param  array<string, mixed>  $rawFilters
     * @return array<string, mixed>
     */
    public static function build(User $user, array $rawFilters = [], int $perPage = 200): array
    {
        $auth = self::authorise($user);
        $filters = self::validateAndScopeFilters($user, $rawFilters, $auth);
        $targets = ReportTargetsService::all();

        $query = Apprentice::query()
            ->with([
                'programmeRecord:id,name,standard_code,version,level',
                'groupRecord:id,name',
                'tutor:id,name',
                'employerRecord:id,name',
            ])
            ->orderBy('id');

        if (! $auth['provider_wide']) {
            $query->whereIn('tutor_group_id', $auth['groups'] ?: [-1]);
        }
        if ($filters['year'] !== null) {
            $query->whereDate('start_date', '>=', $filters['year'].'-01-01')
                ->whereDate('start_date', '<=', $filters['year'].'-12-31');
        }
        if ($filters['group'] !== null) {
            $query->where('tutor_group_id', $filters['group']);
        }
        if ($filters['tutor'] !== null) {
            $query->where('tutor_id', $filters['tutor']);
        }
        if ($filters['employer'] !== null) {
            $query->where('employer_id', $filters['employer']);
        }
        if ($filters['apprentice'] !== null) {
            $query->whereKey($filters['apprentice']);
        }

        $people = $query->get();
        $ids = $people->pluck('id')->all();

        $allRows = [];
        $registersCompleted = 0;
        $registersMarkedComplete = 0;
        $registersUnmarked = 0;

        if ($ids !== []) {
            ReportRead85::run($people, function () use (
                $people,
                $ids,
                $filters,
                $targets,
                &$allRows,
                &$registersCompleted,
                &$registersMarkedComplete,
                &$registersUnmarked
            ): void {
                $ledger = AttendanceLedger::forIds($ids, false);
                $tasksByApprentice = DB::table('learning_tasks')
                    ->whereIn('apprentice_id', $ids)
                    ->get(['id', 'apprentice_id', 'block', 'reference', 'status', 'due_date', 'submitted_at', 'template_kind', 'template_catalogue_id', 'submissions'])
                    ->groupBy('apprentice_id');
                $blockControlsByApprentice = Schema::hasTable('learning_block_controls')
                    ? LearningBlockControl::whereIn('apprentice_id', $ids)->get()->keyBy('apprentice_id')
                    : collect();
                $enabledControlIds = $blockControlsByApprentice->filter(fn ($c) => (bool) $c->enabled)->keys()->all();
                $blockReleaseStates = $enabledControlIds !== []
                    ? BlockRelease::states(LearningTask::whereIn('apprentice_id', $enabledControlIds)->get())
                    : [];
                $completedTopicCounts = DB::table('training_topics')
                    ->whereIn('apprentice_id', $ids)
                    ->where('status', 'Completed')
                    ->where('planned_hours', '>', 0)
                    ->selectRaw('apprentice_id, COUNT(*) as total')
                    ->groupBy('apprentice_id')
                    ->pluck('total', 'apprentice_id');
                $approvedAchievementCounts = DB::table('apprentice_experience_entries')
                    ->whereIn('apprentice_id', $ids)
                    ->where('kind', 'achievement')
                    ->where('state', 'Approved')
                    ->selectRaw('apprentice_id, COUNT(*) as total')
                    ->groupBy('apprentice_id')
                    ->pluck('total', 'apprentice_id');
                $recognitionsByApprentice = Schema::hasTable('apprentice_brag_recognitions')
                    ? ApprenticeBragRecognition::whereIn('apprentice_id', $ids)
                        ->orderByDesc('effective_date')
                        ->orderByDesc('id')
                        ->get(['id', 'apprentice_id', 'rating', 'previous_rating', 'source', 'milestone_preserved', 'is_current', 'effective_date'])
                        ->groupBy('apprentice_id')
                    : collect();
                $stretchByApprentice = Schema::hasTable('apprentice_stretch_assignments')
                    ? ApprenticeStretchAssignment::whereIn('apprentice_id', $ids)
                        ->get(['id', 'apprentice_id', 'status'])
                        ->groupBy('apprentice_id')
                    : collect();
                $outcomes = ProgrammeOutcome::whereIn('apprentice_id', $ids)->get()->keyBy('apprentice_id');
                $reviewCycles = SignedReviews::cyclesSummaryByApprentice($ids);
                $activePlans = SupportPlan::whereIn('apprentice_id', $ids)
                    ->where('status', 'Active')
                    ->get(['id', 'apprentice_id'])
                    ->groupBy('apprentice_id');
                $openConcerns = SupportConcern::whereIn('apprentice_id', $ids)
                    ->where('status', '!=', 'Closed')
                    ->get(['id', 'apprentice_id'])
                    ->groupBy('apprentice_id');

                $latestRol = [];
                foreach (RolScore::whereIn('apprentice_id', $ids)
                    ->orderByDesc('calculated_at')
                    ->orderByDesc('id')
                    ->get(['id', 'apprentice_id', 'assessed', 'band']) as $score) {
                    if (! isset($latestRol[$score->apprentice_id])) {
                        $latestRol[$score->apprentice_id] = $score;
                    }
                }

                // Measure completed training session registers in the period for quality & delivery on-time indicator.
                $allowedLookup = array_flip($ids);
                $nowLocal = now(config('app.timezone'))->format('Y-m-d H:i:s');
                $sessions = DB::table('training_sessions')
                    ->whereDate('session_date', '>=', $filters['from'])
                    ->whereDate('session_date', '<=', $filters['to'])
                    ->where('state', '!=', 'Cancelled')
                    ->get(['id', 'session_date', 'end_time', 'members']);

                $endedScopedIds = [];
                $scopedRosterCounts = [];
                foreach ($sessions as $s) {
                    $dateStr = substr((string) $s->session_date, 0, 10);
                    $endTime = strlen((string) $s->end_time) === 5 ? $s->end_time.':00' : (string) $s->end_time;
                    if ($dateStr.' '.$endTime > $nowLocal) {
                        continue;
                    }
                    $rawMembers = is_string($s->members) ? json_decode($s->members, true) : $s->members;
                    if (! is_array($rawMembers)) {
                        continue;
                    }
                    $matched = [];
                    foreach ($rawMembers as $member) {
                        $mid = (int) $member;
                        if ($mid > 0 && isset($allowedLookup[$mid])) {
                            $matched[$mid] = true;
                        }
                    }
                    if ($matched !== []) {
                        $endedScopedIds[] = (int) $s->id;
                        $scopedRosterCounts[(int) $s->id] = array_keys($matched);
                    }
                }

                $marksBySession = [];
                if ($endedScopedIds !== []) {
                    foreach (array_chunk($endedScopedIds, 500) as $chunk) {
                        foreach (DB::table('attendance_marks')
                            ->whereIn('training_session_id', $chunk)
                            ->whereIn('apprentice_id', $ids)
                            ->whereNotNull('code')
                            ->get(['training_session_id', 'apprentice_id']) as $m) {
                            $marksBySession[(int) $m->training_session_id][(int) $m->apprentice_id] = true;
                        }
                    }
                }

                foreach ($scopedRosterCounts as $sid => $rosterIds) {
                    $registersCompleted++;
                    $marked = $marksBySession[$sid] ?? [];
                    $allMarked = true;
                    foreach ($rosterIds as $aid) {
                        if (! isset($marked[$aid])) {
                            $allMarked = false;
                            break;
                        }
                    }
                    if ($allMarked) {
                        $registersMarkedComplete++;
                    } else {
                        $registersUnmarked++;
                    }
                }

                $todayStr = today()->toDateString();
                $overdueCutoff = now()->subDays(7);
                $otjFlagThreshold = (float) ($targets['otj_behind_plan_flag']['target'] ?? 10.0);
                $attAmberFloor = (float) ($targets['attendance_rate']['amber_floor'] ?? 80.0);
                $attTarget = (float) ($targets['attendance_rate']['target'] ?? 90.0);

                foreach ($people as $a) {
                    $programmeLabel = $a->programmeLabel() ?? 'Programme not recorded';
                    if ($filters['programme'] !== null && $programmeLabel !== $filters['programme']) {
                        continue;
                    }

                    $outcomeRow = $outcomes->get($a->id);
                    $ctx = is_array($outcomeRow?->context) ? $outcomeRow->context : [];
                    $parsedOutcome = CohortInsights::outcome($a, $ctx);
                    $rawStatus = $ctx['status'] ?? ($parsedOutcome['status'] ?? 'Unknown');
                    $statusNorm = in_array($rawStatus, ['Active', 'Break in learning', 'Completed', 'Withdrawn', 'Transferred'], true)
                        ? $rawStatus
                        : 'Unknown';

                    $hasOutcomeDate = CohortInsights::validDate($ctx['endDate'] ?? null)
                        || CohortInsights::validDate($ctx['achievementDate'] ?? null);
                    $isOutcomeUndated = in_array($statusNorm, ['Completed', 'Withdrawn', 'Transferred'], true) && ! $hasOutcomeDate;
                    $outcomeEventDate = match ($statusNorm) {
                        'Withdrawn', 'Transferred' => CohortInsights::validDate($ctx['endDate'] ?? null) ? (string) $ctx['endDate'] : null,
                        'Completed' => CohortInsights::validDate($ctx['achievementDate'] ?? null) ? (string) $ctx['achievementDate'] : null,
                        default => null,
                    };
                    $outcomeInPeriod = $outcomeEventDate !== null
                        && $outcomeEventDate >= $filters['from']
                        && $outcomeEventDate <= $filters['to'];
                    $outcomeNeedsCheck = (bool) ($parsedOutcome['needs_check'] ?? false);
                    $withdrawalTiming = $statusNorm === 'Withdrawn'
                        ? RetentionAnalysis::withdrawalTiming($a, $ctx)
                        : null;

                    $attRows = array_values(array_filter(
                        $ledger[$a->id]['rows'] ?? [],
                        fn ($row) => $row['date'] >= $filters['from'] && $row['date'] <= $filters['to']
                    ));
                    $attReport = AttendanceMath::report($attRows);

                    $otj = OtjPosition::forApprentice($a)['summary'];
                    $otjRecordedHours = round((float) ($otj['recorded_minutes'] ?? 0) / 60, 2);
                    $otjDueHours = $otj['progressive_expected_hours'] ?? ($otj['planned_due_hours'] ?? null);
                    $otjShortfallPct = ($otjDueHours !== null && $otjDueHours > 0)
                        ? round(max(0.0, ($otjDueHours - $otjRecordedHours) / $otjDueHours * 100), 1)
                        : null;
                    $otjBehindFlag = $otjShortfallPct !== null && $otjShortfallPct >= $otjFlagThreshold;

                    $tasks = $tasksByApprentice->get($a->id, collect());
                    $knownTasks = $tasks->filter(fn ($t) => ($t->template_kind ?? 'source-pending') !== 'source-pending');
                    $controlEnabled = (bool) ($blockControlsByApprentice->get($a->id)?->enabled ?? false);
                    $releasedTasks = $controlEnabled
                        ? $knownTasks->filter(fn ($t) => $blockReleaseStates[$t->id]['open'] ?? true)
                        : $knownTasks;

                    $approvedCount = $releasedTasks->where('status', 'Approved')->count();
                    $awaitingTasks = $releasedTasks->where('status', 'Awaiting marking');
                    $awaitingCount = $awaitingTasks->count();
                    $overdueMarkingCount = $awaitingTasks->filter(
                        fn ($t) => $t->submitted_at !== null && \Carbon\Carbon::parse($t->submitted_at)->lt($overdueCutoff)
                    )->count();
                    $dueReleasedCount = 0;
                    $overdueReleasedUnsubmittedCount = 0;
                    $taskAssessedCount = 0;
                    foreach ($releasedTasks as $t) {
                        $dueStr = $t->due_date !== null ? substr((string) $t->due_date, 0, 10) : null;
                        if ($dueStr !== null && $dueStr <= $todayStr) {
                            $dueReleasedCount++;
                            if (! in_array($t->status, ['Approved', 'Awaiting marking'], true) && $dueStr < $todayStr) {
                                $overdueReleasedUnsubmittedCount++;
                            }
                        }
                        if ($t->status === 'Approved') {
                            $taskAssessedCount++;
                        } elseif (filled($t->submissions)) {
                            $subs = is_string($t->submissions) ? json_decode($t->submissions, true) : $t->submissions;
                            if (is_array($subs) && collect($subs)->contains(fn ($s) => filled($s['decision'] ?? null))) {
                                $taskAssessedCount++;
                            }
                        }
                    }

                    $appStretch = $stretchByApprentice->get($a->id, collect());
                    $stretchOfferedCount = $appStretch->count();
                    $stretchAcceptedCount = $appStretch->whereIn('status', ['Accepted', 'Submitted', 'Completed'])->count();
                    $stretchDeclinedCount = $appStretch->where('status', 'Declined')->count();
                    $stretchSubmittedCount = $appStretch->whereIn('status', ['Submitted', 'Completed'])->count();
                    $stretchCompletedCount = $appStretch->where('status', 'Completed')->count();

                    // Optional stretch stays outside core/mandatory assessment counts.
                    $assessedCount = $taskAssessedCount
                        + (int) ($completedTopicCounts[$a->id] ?? 0)
                        + (int) ($approvedAchievementCounts[$a->id] ?? 0);

                    $cycle = $reviewCycles[$a->id] ?? ['next_due' => null, 'status' => 'History to check'];
                    $reviewDue = $cycle['next_due'] ?? null;
                    $reviewOverdue = $reviewDue !== null && $reviewDue < $todayStr && $statusNorm === 'Active';

                    $rol = $latestRol[$a->id] ?? null;
                    $riskBand = 'Not scored';
                    if ($rol && $rol->assessed) {
                        $riskBand = match ($rol->band) {
                            RolScore::BAND_PRIORITY => 'High',
                            RolScore::BAND_REVIEW => 'Medium',
                            RolScore::BAND_LOW => 'Low',
                            default => 'Not scored',
                        };
                    }

                    $appRecognitions = $recognitionsByApprentice->get($a->id, collect());
                    $currentRec = $appRecognitions->firstWhere('is_current', true);
                    $preservedBlueCount = $appRecognitions
                        ->filter(fn ($r) => $r->milestone_preserved && $r->rating === 'Blue')
                        ->count();

                    // Attendance warnings, risk scores and work awaiting Tutor marking stay separate from BRAG.
                    if ($statusNorm === 'Unknown' || ($attReport['percent'] === null && $releasedTasks->isEmpty() && $otjDueHours === null && $assessedCount === 0 && ! $reviewOverdue)) {
                        $baseBrag = 'Unknown';
                    } elseif (
                        $overdueReleasedUnsubmittedCount > 0
                        || $otjBehindFlag
                        || $reviewOverdue
                    ) {
                        $baseBrag = 'Red';
                    } elseif (
                        $dueReleasedCount > 0 && ($approvedCount + $awaitingCount) < $dueReleasedCount
                    ) {
                        $baseBrag = 'Amber';
                    } elseif ($assessedCount === 0) {
                        $baseBrag = 'Grey';
                    } else {
                        // Blue always requires Tutor confirmation; unconfirmed on-track learners stay Green.
                        $baseBrag = 'Green';
                    }

                    $blueSuspended = $currentRec?->rating === 'Blue' && $baseBrag !== 'Green';
                    $brag = ($currentRec && $currentRec->source !== 'revisit_deferred' && ! $blueSuspended)
                        ? $currentRec->rating
                        : $baseBrag;

                    $bragMovement = 'unchanged';
                    if ($currentRec?->previous_rating !== null) {
                        $rankMap = ['Unknown' => 0, 'Grey' => 0, 'Red' => 1, 'Amber' => 2, 'Green' => 3, 'Blue' => 4];
                        $prevRank = $rankMap[$currentRec->previous_rating] ?? 0;
                        $currRank = $rankMap[$brag] ?? 0;
                        $bragMovement = $currRank > $prevRank ? 'improved' : ($currRank < $prevRank ? 'declined' : 'unchanged');
                    }

                    if ($filters['status'] !== null && $statusNorm !== $filters['status']) {
                        continue;
                    }
                    if ($filters['brag'] !== null && $brag !== $filters['brag']) {
                        continue;
                    }
                    if ($filters['risk'] !== null && $riskBand !== $filters['risk']) {
                        continue;
                    }

                    $lastEpaAttempt = is_array($ctx['epa_attempts'] ?? null) ? collect($ctx['epa_attempts'])->last() : null;
                    $resolvedGrade = $ctx['epa_grade']
                        ?? ($ctx['grade'] ?? ($ctx['epa_closure']['grade'] ?? (is_array($lastEpaAttempt) ? ($lastEpaAttempt['result'] ?? null) : null)));
                    $resolvedAttempts = is_array($ctx['epa_attempts'] ?? null)
                        ? count($ctx['epa_attempts'])
                        : (is_numeric($ctx['epa_attempts'] ?? null) ? (int) $ctx['epa_attempts'] : null);

                    $allRows[] = [
                        'id' => $a->id,
                        'reference' => $a->reference,
                        'name' => $a->first_name.' '.$a->last_name,
                        'group_id' => $a->tutor_group_id,
                        'group' => $a->groupRecord?->name ?? 'Unassigned group',
                        'programme' => $programmeLabel,
                        'tutor' => $a->tutor?->name ?? 'Tutor not assigned',
                        'employer' => $a->employerLabel() ?? 'Employer not recorded',
                        'status' => $statusNorm,
                        'achievement' => $parsedOutcome['achievement'] ?? ($ctx['achievement'] ?? 'Unknown'),
                        'epa_grade' => is_string($resolvedGrade) && trim($resolvedGrade) !== '' ? trim($resolvedGrade) : null,
                        'epa_attempts' => $resolvedAttempts,
                        'outcome_undated' => $isOutcomeUndated,
                        'brag' => $brag,
                        'brag_movement' => $bragMovement,
                        'preserved_blue_milestones' => $preservedBlueCount,
                        'stretch_offered_count' => $stretchOfferedCount,
                        'stretch_accepted_count' => $stretchAcceptedCount,
                        'stretch_declined_count' => $stretchDeclinedCount,
                        'stretch_submitted_count' => $stretchSubmittedCount,
                        'stretch_completed_count' => $stretchCompletedCount,
                        'risk' => $riskBand,
                        'attendance_attended' => (int) $attReport['attended'],
                        'attendance_expected' => (int) $attReport['expected'],
                        'attendance_unmarked' => (int) $attReport['unmarked'],
                        'attendance_percent' => $attReport['percent'] === null ? null : round((float) $attReport['percent'], 1),
                        'otj_recorded_hours' => $otjRecordedHours,
                        'otj_due_hours' => $otjDueHours,
                        'otj_shortfall_pct' => $otjShortfallPct,
                        'otj_behind_flag' => $otjBehindFlag,
                        'tasks_approved' => $approvedCount,
                        'tasks_allocated' => $knownTasks->count(),
                        'tasks_awaiting' => $awaitingCount,
                        'tasks_overdue' => $overdueMarkingCount,
                        'outcome_event_date' => $outcomeEventDate,
                        'outcome_in_period' => $outcomeInPeriod,
                        'outcome_needs_check' => $outcomeNeedsCheck,
                        'withdrawal_timing' => $withdrawalTiming,
                        'review_due' => $reviewDue,
                        'review_overdue' => $reviewOverdue,
                        'active_support_plans' => $activePlans->get($a->id, collect())->count(),
                        'open_concerns' => $openConcerns->get($a->id, collect())->count(),
                        'url' => route('apprentices.show', $a),
                    ];
                }
            });
        }

        // Compute 6 headline area summaries across ALL filtered rows ($allRows).
        $overallCount = count($allRows);
        $statusCounts = [
            'Active' => 0,
            'Break in learning' => 0,
            'Completed' => 0,
            'Withdrawn' => 0,
            'Transferred' => 0,
            'Unknown' => 0,
        ];
        $bragCounts = ['Blue' => 0, 'Green' => 0, 'Amber' => 0, 'Red' => 0, 'Grey' => 0, 'Unknown' => 0];
        $riskCounts = ['High' => 0, 'Medium' => 0, 'Low' => 0, 'Not scored' => 0];
        $wave7MovementSummary = ['improved' => 0, 'unchanged' => 0, 'declined' => 0, 'preserved_blue_milestones' => 0];
        $wave7Dimensions = ['tutor' => [], 'programme' => [], 'group' => [], 'employer' => []];
        $stretchSummary = ['offered' => 0, 'accepted' => 0, 'declined' => 0, 'submitted' => 0, 'completed' => 0, 'green_without_offer' => 0, 'green_total' => 0];
        $epaBragBuckets = [];
        foreach (['Blue (current or preserved milestone)', 'Green', 'Amber / Red', 'Grey / Unknown'] as $tierLabel) {
            $epaBragBuckets[$tierLabel] = ['label' => $tierLabel, 'apprentices' => 0, 'epa_recorded' => 0, 'pass' => 0, 'merit' => 0, 'distinction' => 0, 'achieved' => 0, 'stretch_completed' => 0];
        }
        $epaStretchBuckets = [];
        foreach (['Completed optional stretch', 'Accepted / Submitted (not yet completed)', 'Declined / Not offered'] as $stLabel) {
            $epaStretchBuckets[$stLabel] = ['label' => $stLabel, 'apprentices' => 0, 'epa_recorded' => 0, 'pass' => 0, 'merit' => 0, 'distinction' => 0, 'achieved' => 0];
        }

        $attAttended = 0;
        $attExpected = 0;
        $attUnmarked = 0;
        $otjBehindCount = 0;
        $achieversCount = 0;
        $earlyLeaversCount = 0;
        $otherWithdrawalsCount = 0;
        $transferredCount = 0;
        $outcomeChecksCount = 0;
        $undatedOutcomesCount = 0;
        $activeSupportPlansTotal = 0;
        $openConcernsTotal = 0;
        $awaitingTotal = 0;
        $overdueMarkingTotal = 0;
        $reviewEligibleCount = 0;
        $reviewKnownCount = 0;
        $reviewUnknownCount = 0;
        $reviewExcludedCount = 0;
        $reviewOverdueCount = 0;

        foreach ($allRows as $r) {
            $statusCounts[$r['status']] = ($statusCounts[$r['status']] ?? 0) + 1;
            $bragCounts[$r['brag']] = ($bragCounts[$r['brag']] ?? 0) + 1;
            $riskCounts[$r['risk']] = ($riskCounts[$r['risk']] ?? 0) + 1;

            if ($r['brag_movement'] === 'improved') {
                $wave7MovementSummary['improved']++;
            } elseif ($r['brag_movement'] === 'declined') {
                $wave7MovementSummary['declined']++;
            } else {
                $wave7MovementSummary['unchanged']++;
            }
            $wave7MovementSummary['preserved_blue_milestones'] += $r['preserved_blue_milestones'];

            foreach (['tutor', 'programme', 'group', 'employer'] as $dimKey) {
                $dimLabel = (string) ($r[$dimKey] ?? 'Unknown');
                if (! isset($wave7Dimensions[$dimKey][$dimLabel])) {
                    $wave7Dimensions[$dimKey][$dimLabel] = [
                        'label' => $dimLabel,
                        'total' => 0,
                        'brag_counts' => ['Blue' => 0, 'Green' => 0, 'Amber' => 0, 'Red' => 0, 'Grey' => 0, 'Unknown' => 0],
                        'improved' => 0,
                        'declined' => 0,
                        'preserved_blue' => 0,
                    ];
                }
                $wave7Dimensions[$dimKey][$dimLabel]['total']++;
                $wave7Dimensions[$dimKey][$dimLabel]['brag_counts'][$r['brag']] = ($wave7Dimensions[$dimKey][$dimLabel]['brag_counts'][$r['brag']] ?? 0) + 1;
                if ($r['brag_movement'] === 'improved') {
                    $wave7Dimensions[$dimKey][$dimLabel]['improved']++;
                } elseif ($r['brag_movement'] === 'declined') {
                    $wave7Dimensions[$dimKey][$dimLabel]['declined']++;
                }
                $wave7Dimensions[$dimKey][$dimLabel]['preserved_blue'] += $r['preserved_blue_milestones'];
            }

            $stretchSummary['offered'] += $r['stretch_offered_count'];
            $stretchSummary['accepted'] += $r['stretch_accepted_count'];
            $stretchSummary['declined'] += $r['stretch_declined_count'];
            $stretchSummary['submitted'] += $r['stretch_submitted_count'];
            $stretchSummary['completed'] += $r['stretch_completed_count'];
            if ($r['brag'] === 'Green') {
                $stretchSummary['green_total']++;
                if ($r['stretch_offered_count'] === 0) {
                    $stretchSummary['green_without_offer']++;
                }
            }

            $tierKey = ($r['brag'] === 'Blue' || $r['preserved_blue_milestones'] > 0)
                ? 'Blue (current or preserved milestone)'
                : ($r['brag'] === 'Green'
                    ? 'Green'
                    : (in_array($r['brag'], ['Amber', 'Red'], true) ? 'Amber / Red' : 'Grey / Unknown'));
            $epaBragBuckets[$tierKey]['apprentices']++;
            if ($r['stretch_completed_count'] > 0) {
                $epaBragBuckets[$tierKey]['stretch_completed']++;
            }

            $stKey = $r['stretch_completed_count'] > 0
                ? 'Completed optional stretch'
                : ($r['stretch_accepted_count'] > 0 ? 'Accepted / Submitted (not yet completed)' : 'Declined / Not offered');
            $epaStretchBuckets[$stKey]['apprentices']++;

            $gradeNorm = strtolower((string) ($r['epa_grade'] ?? ''));
            $isEpaRecorded = $gradeNorm !== '' || $r['epa_attempts'] !== null || $r['achievement'] === 'Achieved' || $r['status'] === 'Completed';
            if ($isEpaRecorded) {
                $epaBragBuckets[$tierKey]['epa_recorded']++;
                $epaStretchBuckets[$stKey]['epa_recorded']++;
                if (str_contains($gradeNorm, 'distinction')) {
                    $epaBragBuckets[$tierKey]['distinction']++;
                    $epaStretchBuckets[$stKey]['distinction']++;
                } elseif (str_contains($gradeNorm, 'merit')) {
                    $epaBragBuckets[$tierKey]['merit']++;
                    $epaStretchBuckets[$stKey]['merit']++;
                } elseif (str_contains($gradeNorm, 'pass')) {
                    $epaBragBuckets[$tierKey]['pass']++;
                    $epaStretchBuckets[$stKey]['pass']++;
                }
                if ($r['achievement'] === 'Achieved' || $r['status'] === 'Completed') {
                    $epaBragBuckets[$tierKey]['achieved']++;
                    $epaStretchBuckets[$stKey]['achieved']++;
                }
            }

            $attAttended += $r['attendance_attended'];
            $attExpected += $r['attendance_expected'];
            $attUnmarked += $r['attendance_unmarked'];
            if ($r['otj_behind_flag']) {
                $otjBehindCount++;
            }
            if ($r['status'] === 'Completed') {
                if ($r['outcome_event_date'] === null) {
                    // Undated completed record: include in counts-only fallback (trend_available becomes false via undatedOutcomesCount).
                    if ($r['achievement'] === 'Achieved' || $r['achievement'] === 'Unknown') {
                        $achieversCount++;
                    } else {
                        $outcomeChecksCount++;
                    }
                } elseif ($r['outcome_in_period']) {
                    if ($r['achievement'] === 'Achieved' && ! $r['outcome_needs_check']) {
                        $achieversCount++;
                    } else {
                        $outcomeChecksCount++;
                    }
                }
            } elseif ($r['status'] === 'Withdrawn') {
                if ($r['outcome_event_date'] === null) {
                    // Undated withdrawal: include in counts-only fallback (trend_available becomes false via undatedOutcomesCount).
                    $earlyLeaversCount++;
                } elseif ($r['outcome_in_period']) {
                    if ($r['withdrawal_timing'] === 'Early leaver') {
                        $earlyLeaversCount++;
                    } elseif ($r['withdrawal_timing'] === 'Withdrawn on or after planned end') {
                        $otherWithdrawalsCount++;
                    } else {
                        $outcomeChecksCount++;
                    }
                }
            } elseif ($r['status'] === 'Transferred' && ($r['outcome_event_date'] === null || $r['outcome_in_period'])) {
                $transferredCount++;
            }
            if ($r['outcome_undated']) {
                $undatedOutcomesCount++;
            }
            $activeSupportPlansTotal += $r['active_support_plans'];
            $openConcernsTotal += $r['open_concerns'];
            $awaitingTotal += $r['tasks_awaiting'];
            $overdueMarkingTotal += $r['tasks_overdue'];
            if ($r['status'] === 'Active') {
                $reviewEligibleCount++;
                if ($r['review_due'] !== null) {
                    $reviewKnownCount++;
                    if ($r['review_overdue']) {
                        $reviewOverdueCount++;
                    }
                } else {
                    $reviewUnknownCount++;
                }
            } else {
                $reviewExcludedCount++;
            }
        }

        // Attendance summary: cleanly distinguish "No scheduled sessions" vs genuine 0.0% vs unmarked.
        $attendanceTotalRecords = $attExpected + $attUnmarked;
        if ($attendanceTotalRecords === 0) {
            $attendancePct = null;
            $attendanceDisplay = 'No scheduled sessions';
            $attendanceNote = 'No completed scheduled sessions fall inside '.$filters['from'].' to '.$filters['to'].'. Unknown/unscheduled is not zero.';
        } elseif ($attUnmarked > 0 && $attExpected === $attUnmarked) {
            // None marked yet at all
            $attendancePct = null;
            $attendanceDisplay = 'Withheld — '.$attUnmarked.' unmarked';
            $attendanceNote = $attUnmarked.' expected apprentice-session record(s) remain unmarked. Unmarked sessions are held separately from absence and from task marking.';
        } elseif ($attUnmarked > 0) {
            $attendancePct = null;
            $attendanceDisplay = 'Withheld — '.$attUnmarked.' unmarked';
            $attendanceNote = $attUnmarked.' unmarked apprentice-session record(s) exist alongside '.$attAttended.' attended of '.($attExpected - $attUnmarked).' marked sessions. Complete unmarked registers before calculating a final rate.';
        } else {
            $attendancePct = round(100 * $attAttended / $attExpected, 1);
            $attendanceDisplay = number_format($attendancePct, 1).'%';
            $attendanceNote = $attAttended.' attended of '.$attExpected.' marked expected apprentice-session record(s); 0 unmarked.';
        }

        $evaluableBrag = $bragCounts['Blue'] + $bragCounts['Green'] + $bragCounts['Amber'] + $bragCounts['Red'];
        $onTrackPct = $evaluableBrag > 0
            ? round(100 * ($bragCounts['Blue'] + $bragCounts['Green']) / $evaluableBrag, 1)
            : null;

        $reviewsOnTimePct = ($reviewEligibleCount > 0 && $reviewUnknownCount === 0 && $reviewKnownCount > 0)
            ? round(100 * ($reviewKnownCount - $reviewOverdueCount) / $reviewKnownCount, 1)
            : null;
        $reviewsDenominatorNote = $reviewEligibleCount === 0
            ? 'No eligible active apprentices in scope ('.$reviewExcludedCount.' non-active excluded).'
            : ($reviewUnknownCount > 0
                ? 'Withheld — '.$reviewKnownCount.' known of '.$reviewEligibleCount.' active ('.$reviewUnknownCount.' history to check, '.$reviewExcludedCount.' non-active excluded).'
                : $reviewKnownCount.' known of '.$reviewEligibleCount.' active ('.$reviewExcludedCount.' non-active excluded).');
        $marking7dPct = $awaitingTotal > 0
            ? round(100 * max(0, $awaitingTotal - $overdueMarkingTotal) / $awaitingTotal, 1)
            : 100.0;
        $registersOnTimePct = $registersCompleted > 0
            ? round(100 * $registersMarkedComplete / $registersCompleted, 1)
            : null;

        // Trend comparison withheld whenever outcome dates are missing or unverified.
        $outcomeTotal = $achieversCount + $earlyLeaversCount;
        $trendAvailable = $outcomeTotal > 0 && $undatedOutcomesCount === 0;
        $achievementNote = $trendAvailable
            ? 'All '.$outcomeTotal.' outcome record(s) carry verified effective dates.'
            : 'Counts only — outcome dates are incomplete or missing for reliable trend comparison; no false trend percentage inferred.';

        // Distinct workload count avoids double counting overdue as separate from awaiting!
        $distinctWorkloadItems = $awaitingTotal + $reviewOverdueCount + $registersUnmarked;

        $periodKey = $filters['from'].'_'.$filters['to'];
        $commentaries = [];
        if (Schema::hasTable('management_report_commentaries')) {
            $commentRows = ManagementReportCommentary::with(['owner:id,name', 'recordedBy:id,name'])
                ->whereNull('management_pack_id')
                ->where('period_key', $periodKey)
                ->orderByDesc('id')
                ->get();
            foreach ($commentRows as $c) {
                if (! isset($commentaries[$c->area_key])) {
                    $commentaries[$c->area_key] = [
                        'id' => $c->id,
                        'area_key' => $c->area_key,
                        'reason_for_change' => $c->reason_for_change,
                        'action_text' => $c->action_text,
                        'owner_name' => $c->owner?->name ?? 'Assigned staff owner',
                        'expected_improvement_date' => $c->expected_improvement_date?->toDateString(),
                        'recorded_by' => $c->recordedBy?->name ?? 'Manager',
                        'updated_at' => $c->updated_at?->toIso8601String(),
                    ];
                }
            }
        }

        // Paginate detail slice beyond 200 without discarding overall cohort totals.
        $totalPages = max(1, (int) ceil($overallCount / $perPage));
        $currentPage = min($filters['page'], $totalPages);
        $offset = ($currentPage - 1) * $perPage;
        $pageRows = array_slice($allRows, $offset, $perPage);
        $pageCount = count($pageRows);

        $pageTotals = [
            'page_count' => $pageCount,
            'attended' => array_sum(array_column($pageRows, 'attendance_attended')),
            'expected' => array_sum(array_column($pageRows, 'attendance_expected')),
            'unmarked' => array_sum(array_column($pageRows, 'attendance_unmarked')),
            'awaiting_marking' => array_sum(array_column($pageRows, 'tasks_awaiting')),
            'overdue_marking' => array_sum(array_column($pageRows, 'tasks_overdue')),
        ];

        // Available filter options strictly scoped to caller's permission.
        $groupOptionsQuery = TutorGroup::query()->orderBy('name');
        if (! $auth['provider_wide']) {
            $groupOptionsQuery->whereIn('id', $auth['groups'] ?: [-1]);
        }
        $groupOptions = $groupOptionsQuery->get(['id', 'name']);

        $programmes = array_values(array_unique(array_map(
            fn ($p) => $p->programmeLabel() ?? 'Programme not recorded',
            $people->all()
        )));
        sort($programmes);

        $favourites = Schema::hasTable('saved_report_filters')
            ? SavedReportFilter::where('user_id', $user->id)
                ->where('report_key', 'management_performance')
                ->orderBy('name')
                ->get()
            : collect();

        $staffOwners = User::where('active', true)
            ->whereIn('role', DirectoryCatalog::STAFF_ROLES)
            ->orderBy('name')
            ->get(['id', 'name', 'role']);

        $tutorsQuery = User::where('active', true)
            ->where('role', 'tutor')
            ->orderBy('name');
        $employersQuery = Employer::orderBy('name');
        if (! $auth['provider_wide']) {
            $scopedGroupIds = $auth['groups'] ?: [-1];
            $allowedTutorIds = Apprentice::whereIn('tutor_group_id', $scopedGroupIds)
                ->whereNotNull('tutor_id')
                ->distinct()
                ->pluck('tutor_id')
                ->all();
            $allowedEmployerIds = Apprentice::whereIn('tutor_group_id', $scopedGroupIds)
                ->whereNotNull('employer_id')
                ->distinct()
                ->pluck('employer_id')
                ->all();
            $tutorsQuery->whereIn('id', $allowedTutorIds ?: [-1]);
            $employersQuery->whereIn('id', $allowedEmployerIds ?: [-1]);
        }

        $tutors = $tutorsQuery->get(['id', 'name']);
        $employers = $employersQuery->get(['id', 'name', 'reference']);

        $areas = [
            'apprentices' => [
                'key' => 'apprentices',
                'title' => self::AREAS['apprentices'],
                'total' => $overallCount,
                'status_counts' => $statusCounts,
                'summary' => "{$overallCount} authorised apprentice(s): {$statusCounts['Active']} Active, {$statusCounts['Break in learning']} Break, {$statusCounts['Completed']} Completed, ".($statusCounts['Withdrawn'] + $statusCounts['Transferred']).' Withdrawn/Transferred'.($statusCounts['Unknown'] > 0 ? ", {$statusCounts['Unknown']} Unknown" : '').'.',
                'commentary' => $commentaries['apprentices'] ?? null,
            ],
            'attendance' => [
                'key' => 'attendance',
                'title' => self::AREAS['attendance'],
                'percent' => $attendancePct,
                'display' => $attendanceDisplay,
                'attended' => $attAttended,
                'expected' => $attExpected,
                'unmarked' => $attUnmarked,
                'note' => $attendanceNote,
                'eval' => ReportTargetsService::evaluate('attendance_rate', $attendancePct, $targets),
                'commentary' => $commentaries['attendance'] ?? null,
            ],
            'progress' => [
                'key' => 'progress',
                'title' => self::AREAS['progress'],
                'on_track_percent' => $onTrackPct,
                'brag_counts' => $bragCounts,
                'otj_behind_count' => $otjBehindCount,
                'eval' => ReportTargetsService::evaluate('apprentices_on_track', $onTrackPct, $targets),
                'commentary' => $commentaries['progress'] ?? null,
            ],
            'achievement' => [
                'key' => 'achievement',
                'title' => self::AREAS['achievement'],
                'achievers_count' => $achieversCount,
                'early_leavers_count' => $earlyLeaversCount,
                'other_withdrawals_count' => $otherWithdrawalsCount,
                'transferred_count' => $transferredCount,
                'outcome_checks_count' => $outcomeChecksCount,
                'undated_outcomes_count' => $undatedOutcomesCount,
                'trend_available' => $trendAvailable,
                'note' => $achievementNote,
                'commentary' => $commentaries['achievement'] ?? null,
            ],
            'support_retention' => [
                'key' => 'support_retention',
                'title' => self::AREAS['support_retention'],
                'active_support_plans' => $activeSupportPlansTotal,
                'open_concerns' => $openConcernsTotal,
                'risk_counts' => $riskCounts,
                'note' => 'Aggregate caseload and Risk of Leaving band counts only; private support and safeguarding notes remain restricted.',
                'commentary' => $commentaries['support_retention'] ?? null,
            ],
            'quality_delivery' => [
                'key' => 'quality_delivery',
                'title' => self::AREAS['quality_delivery'],
                'reviews_on_time_percent' => $reviewsOnTimePct,
                'reviews_eligible' => $reviewEligibleCount,
                'reviews_known' => $reviewKnownCount,
                'reviews_unknown' => $reviewUnknownCount,
                'reviews_excluded' => $reviewExcludedCount,
                'reviews_denominator_note' => $reviewsDenominatorNote,
                'overdue_reviews' => $reviewOverdueCount,
                'reviews_eval' => ReportTargetsService::evaluate('reviews_on_time', $reviewsOnTimePct, $targets),
                'awaiting_marking' => $awaitingTotal,
                'overdue_marking' => $overdueMarkingTotal,
                'marking_7d_percent' => $marking7dPct,
                'marking_subset_note' => "{$awaitingTotal} awaiting marking (including {$overdueMarkingTotal} overdue > 7 days)",
                'marking_eval' => ReportTargetsService::evaluate('marking_within_7_days', $marking7dPct, $targets),
                'registers_completed' => $registersCompleted,
                'registers_marked_complete' => $registersMarkedComplete,
                'registers_unmarked' => $registersUnmarked,
                'registers_on_time_percent' => $registersOnTimePct,
                'registers_eval' => ReportTargetsService::evaluate('registers_on_time', $registersOnTimePct, $targets),
                'distinct_workload_items' => $distinctWorkloadItems,
                'commentary' => $commentaries['quality_delivery'] ?? null,
            ],
        ];

        $activeFilterLabels = [];
        if ($filters['year'] !== null) {
            $activeFilterLabels[] = 'Start year: '.$filters['year'];
        }
        if ($filters['group'] !== null) {
            $activeFilterLabels[] = 'Group: '.($groupOptions->firstWhere('id', $filters['group'])?->name ?? '#'.$filters['group']);
        }
        if ($filters['programme'] !== null) {
            $activeFilterLabels[] = 'Programme: '.$filters['programme'];
        }
        if ($filters['tutor'] !== null) {
            $activeFilterLabels[] = 'Tutor: '.($tutors->firstWhere('id', $filters['tutor'])?->name ?? '#'.$filters['tutor']);
        }
        if ($filters['employer'] !== null) {
            $activeFilterLabels[] = 'Employer: '.($employers->firstWhere('id', $filters['employer'])?->name ?? '#'.$filters['employer']);
        }
        if ($filters['status'] !== null) {
            $activeFilterLabels[] = 'Status: '.$filters['status'];
        }
        if ($filters['brag'] !== null) {
            $activeFilterLabels[] = 'BRAG: '.$filters['brag'];
        }
        if ($filters['risk'] !== null) {
            $activeFilterLabels[] = 'Risk: '.$filters['risk'];
        }

        return [
            'title' => 'Management & Performance Report',
            'branding' => 'Doncaster, Rotherham & District Motor Trades GTA',
            'generated_at' => now('Europe/London')->format('d M Y H:i').' UK time',
            'captured_iso' => now()->toIso8601String(),
            'period_key' => $periodKey,
            'period' => $filters['from'].' to '.$filters['to'],
            'auth' => $auth,
            'filters' => $filters,
            'active_filter_labels' => $activeFilterLabels,
            'targets' => $targets,
            'areas' => $areas,
            'wave7_measures' => [
                'movement' => [
                    ...$wave7MovementSummary,
                    'by_tutor' => collect($wave7Dimensions['tutor'])->sortByDesc('total')->values()->all(),
                    'by_programme' => collect($wave7Dimensions['programme'])->sortByDesc('total')->values()->all(),
                    'by_group' => collect($wave7Dimensions['group'])->sortByDesc('total')->values()->all(),
                    'by_employer' => collect($wave7Dimensions['employer'])->sortByDesc('total')->values()->all(),
                ],
                'stretch' => $stretchSummary,
                'epa_outcomes' => [
                    'total_recorded' => array_sum(array_column($epaBragBuckets, 'epa_recorded')),
                    'disclaimer' => 'Observed post-Gateway EPA and achievement counts recorded alongside prior BRAG tier and stretch participation. Blue recognition and stretch challenges do not predict or guarantee EPA grades.',
                    'by_brag_tier' => array_values($epaBragBuckets),
                    'by_stretch' => array_values($epaStretchBuckets),
                ],
            ],
            'overall_totals' => [
                'overall_count' => $overallCount,
                'attended' => $attAttended,
                'expected' => $attExpected,
                'unmarked' => $attUnmarked,
                'awaiting_marking' => $awaitingTotal,
                'overdue_marking' => $overdueMarkingTotal,
            ],
            'page_totals' => $pageTotals,
            'pagination' => [
                'per_page' => $perPage,
                'current_page' => $currentPage,
                'last_page' => $totalPages,
                'overall_count' => $overallCount,
                'page_count' => $pageCount,
                'showing_from' => $pageCount > 0 ? $offset + 1 : 0,
                'showing_to' => $pageCount > 0 ? $offset + $pageCount : 0,
            ],
            'rows' => $pageRows,
            'all_rows' => $allRows,
            'options' => [
                'groups' => $groupOptions,
                'programmes' => $programmes,
                'tutors' => $tutors,
                'employers' => $employers,
                'staff_owners' => $staffOwners,
            ],
            'favourites' => $favourites,
        ];
    }
}
