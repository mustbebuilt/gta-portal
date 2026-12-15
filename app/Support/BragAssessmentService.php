<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ApprenticeBragRecognition;
use App\Models\ApprenticeExperienceEntry;
use App\Models\ApprenticeStretchAssignment;
use App\Models\BragBlueNomination;
use App\Models\LearningTask;
use App\Models\ProgrammeOutcome;
use App\Models\TrainingTopic;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class BragAssessmentService
{
    public const RATINGS = ['Blue', 'Green', 'Amber', 'Red', 'Grey'];

    public const LABELS = [
        'Blue' => [
            'rating' => 'Blue',
            'label' => 'Blue',
            'title' => 'Blue — Exceeding expectations',
            'icon' => '★',
            'badge_text' => '★ Blue · Exceeding expectations',
            'css' => 'blue',
            'summary' => 'Tutor-confirmed performance above current stage. Recognition does not predict an EPA grade.',
        ],
        'Green' => [
            'rating' => 'Green',
            'label' => 'Green',
            'title' => 'Green — On track',
            'icon' => '●',
            'badge_text' => '● Green · On track',
            'css' => 'green',
            'summary' => 'Core training is on track with no unexplained overdue released work.',
        ],
        'Amber' => [
            'rating' => 'Amber',
            'label' => 'Amber',
            'title' => 'Amber — Requires attention',
            'icon' => '▲',
            'badge_text' => '▲ Amber · Requires attention',
            'css' => 'amber',
            'summary' => 'Core training shows emerging gaps: released due work not yet submitted. Attendance is shown separately.',
        ],
        'Red' => [
            'rating' => 'Red',
            'label' => 'Red',
            'title' => 'Red — Requires intervention',
            'icon' => '◆',
            'badge_text' => '◆ Red · Requires intervention',
            'css' => 'red',
            'summary' => 'Unexplained overdue released mandatory work or a significant OTJ gap. Attendance is shown separately.',
        ],
        'Grey' => [
            'rating' => 'Grey',
            'label' => 'Grey',
            'title' => 'Grey — Insufficient evidence',
            'icon' => '○',
            'badge_text' => '○ Grey · Insufficient evidence',
            'css' => 'neutral',
            'summary' => 'Insufficient assessed evidence to confirm on-track or exceeding status. Attendance alone is insufficient.',
        ],
    ];

    /** Template kinds that count as practical or workplace examples for Blue recognition. */
    public const PRACTICAL_KINDS = ['practical', 'jobcard', 'workplace'];

    public static function recentDays(): int
    {
        return max(1, (int) config('portal.blue_recent_days', 120));
    }

    public static function meta(string $rating): array
    {
        return self::LABELS[$rating] ?? self::LABELS['Grey'];
    }

    /**
     * Evaluate a single apprentice's BRAG position, Blue eligibility, and candidate assessed evidence.
     *
     * @return array<string, mixed>
     */
    public static function forApprentice(Apprentice $apprentice): array
    {
        $all = self::forApprentices(collect([$apprentice]));

        return $all[$apprentice->id] ?? [
            'rating' => 'Grey',
            'base_rating' => 'Grey',
            'meta' => self::meta('Grey'),
            'blue_eligible' => false,
            'blue_suggested' => false,
            'candidates' => [],
            'current_record' => null,
            'preserved_milestones' => collect(),
            'blockers' => ['Insufficient assessed evidence.'],
            'excluded_unreleased_count' => 0,
            'excluded_marking_delay_count' => 0,
            'previous_rating' => null,
            'movement_direction' => 'unchanged',
        ];
    }

    /**
     * Batch-evaluate BRAG positions and movement records across a collection of apprentices.
     *
     * @param  Collection<int, Apprentice>  $people
     * @return array<int, array<string, mixed>>
     */
    public static function forApprentices(Collection $people): array
    {
        if ($people->isEmpty()) {
            return [];
        }

        $ids = $people->pluck('id')->all();
        $targets = ReportTargetsService::all();
        $attTarget = (float) ($targets['attendance_rate']['target'] ?? 90.0);
        $attAmberFloor = (float) ($targets['attendance_rate']['amber_floor'] ?? 80.0);
        $otjFlagThreshold = (float) ($targets['otj_behind_plan_flag']['target'] ?? 10.0);

        $tasks = LearningTask::whereIn('apprentice_id', $ids)->orderBy('block')->orderBy('id')->get();
        $releaseStates = BlockRelease::states($tasks);
        $tasksByApprentice = $tasks->groupBy('apprentice_id');

        $topicsByApprentice = TrainingTopic::whereIn('apprentice_id', $ids)
            ->where('status', 'Completed')
            ->where('planned_hours', '>', 0)
            ->get(['id', 'apprentice_id', 'subject', 'topic', 'completion_date'])
            ->groupBy('apprentice_id');

        $experiencesByApprentice = ApprenticeExperienceEntry::whereIn('apprentice_id', $ids)
            ->where('kind', 'achievement')
            ->where('state', 'Approved')
            ->orderByDesc('happened_on')
            ->get(['id', 'apprentice_id', 'title', 'happened_on', 'response'])
            ->groupBy('apprentice_id');

        $outcomesByApprentice = ProgrammeOutcome::whereIn('apprentice_id', $ids)->get()->keyBy('apprentice_id');
        $ledger = AttendanceLedger::forIds($ids, false);

        $recognitionsByApprentice = Schema::hasTable('apprentice_brag_recognitions')
            ? ApprenticeBragRecognition::with('confirmedBy:id,name')
                ->whereIn('apprentice_id', $ids)
                ->orderByDesc('effective_date')
                ->orderByDesc('id')
                ->get()
                ->groupBy('apprentice_id')
            : collect();

        $completedStretchByApprentice = Schema::hasTable('apprentice_stretch_assignments')
            ? ApprenticeStretchAssignment::with('challenge')
                ->whereIn('apprentice_id', $ids)
                ->where('status', 'Completed')
                ->get()
                ->groupBy('apprentice_id')
            : collect();

        $todayStr = today()->toDateString();
        $recentCapFrom = today()->subDays(self::recentDays())->toDateString();
        $reviewCycles = SignedReviews::cyclesSummaryByApprentice($ids);
        $fromAttendance = today()->subWeeks(11)->startOfWeek()->toDateString();
        $out = [];

        ReportRead85::run($people, function () use (
            $people,
            $tasksByApprentice,
            $releaseStates,
            $topicsByApprentice,
            $experiencesByApprentice,
            $outcomesByApprentice,
            $ledger,
            $recognitionsByApprentice,
            $completedStretchByApprentice,
            $reviewCycles,
            $attTarget,
            $attAmberFloor,
            $otjFlagThreshold,
            $todayStr,
            $recentCapFrom,
            $fromAttendance,
            &$out
        ): void {
            foreach ($people as $a) {
                $appTasks = $tasksByApprentice->get($a->id, collect());
                $knownTasks = $appTasks->filter(fn ($t) => ($t->template['kind'] ?? 'source-pending') !== 'source-pending');

                $lastReviewMeeting = $reviewCycles[$a->id]['last_meeting'] ?? null;
                $boundedByReview = is_string($lastReviewMeeting) && $lastReviewMeeting > $recentCapFrom && $lastReviewMeeting <= $todayStr;
                $recentFrom = $boundedByReview ? $lastReviewMeeting : $recentCapFrom;
                $recentWindowLabel = $boundedByReview
                    ? 'since the last completed review on '.$lastReviewMeeting.' (capped at '.self::recentDays().' days)'
                    : 'from the last '.self::recentDays().' days';

                $excludedUnreleased = 0;
                $excludedMarkingDelays = 0;
                $overdueReleasedCount = 0;
                $dueReleasedCount = 0;
                $approvedReleasedCount = 0;
                // Core assessed evidence (decides Green vs Grey) and, separately, Blue-qualifying examples.
                $evidence = [];
                $candidates = [];
                $recency = fn (?string $date): bool => $date !== null && $date !== '' && $date >= $recentFrom && $date <= $todayStr;

                foreach ($knownTasks as $t) {
                    $isOpen = $releaseStates[$t->id]['open'] ?? true;
                    if (! $isOpen) {
                        $excludedUnreleased++;

                        continue;
                    }
                    if ($t->status === 'Awaiting marking') {
                        $excludedMarkingDelays++;
                    }
                    if ($t->status === 'Approved') {
                        $approvedReleasedCount++;
                    }
                    if ($t->due_date !== null && $t->due_date->toDateString() <= $todayStr) {
                        $dueReleasedCount++;
                        // Exclude marking delays (Awaiting marking) and Approved tasks from overdue blockers.
                        if (! in_array($t->status, ['Approved', 'Awaiting marking'], true) && $t->due_date->toDateString() < $todayStr) {
                            $overdueReleasedCount++;
                        }
                    }

                    $hasAssessedDecision = $t->status === 'Approved'
                        || collect($t->submissions ?? [])->contains(fn ($s) => filled($s['decision'] ?? null));
                    if ($hasAssessedDecision) {
                        $evidence['task:'.$t->id] = true;
                    }
                    // Blue examples: only work the Tutor has assessed as achieved (never referred or unmarked work).
                    if ($t->status === 'Approved') {
                        $latest = collect($t->submissions ?? [])->last();
                        $kind = (string) ($t->template['kind'] ?? '');
                        $date = substr((string) ($latest['decision']['date'] ?? ($latest['submitted_at'] ?? $t->updated_at)), 0, 10);
                        $candidates['task:'.$t->id] = [
                            'ref' => 'task:'.$t->id,
                            'kind' => in_array($kind, self::PRACTICAL_KINDS, true) ? 'Practical or workplace task' : 'Assessed task',
                            'category' => in_array($kind, self::PRACTICAL_KINDS, true) ? 'practical' : ($kind === 'knowledge' ? 'knowledge' : 'other'),
                            'label' => BlockTitleResolver::format($a, (int) $t->block).' · '.$t->reference.' · '.$t->title,
                            'outcome' => (string) ($latest['decision']['status'] ?? $latest['decision']['outcome'] ?? 'Approved'),
                            'date' => $date,
                            'recent' => $recency($date),
                            'url' => route('tasks.show', $t),
                        ];
                    }
                }

                foreach ($experiencesByApprentice->get($a->id, collect()) as $exp) {
                    $date = $exp->happened_on?->toDateString();
                    $evidence['experience:'.$exp->id] = true;
                    $candidates['experience:'.$exp->id] = [
                        'ref' => 'experience:'.$exp->id,
                        'kind' => 'Workplace evidence',
                        'category' => 'workplace',
                        'label' => 'Workplace achievement: '.$exp->title,
                        'outcome' => 'Approved',
                        'date' => $date,
                        'recent' => $recency($date),
                        'url' => route('experience.index', ['filter' => 'achievement']),
                    ];
                }

                // Routine Maths/English topic completions count as core assessed evidence, never as Blue examples.
                foreach ($topicsByApprentice->get($a->id, collect()) as $topic) {
                    $evidence['topic:'.$topic->id] = true;
                }

                // Optional stretch stays outside core evidence and mandatory totals; a completed challenge may be cited
                // as one Blue example, but never as the required practical or workplace example.
                foreach ($completedStretchByApprentice->get($a->id, collect()) as $stretch) {
                    $date = $stretch->completed_at?->toDateString();
                    $candidates['stretch:'.$stretch->id] = [
                        'ref' => 'stretch:'.$stretch->id,
                        'kind' => 'Optional stretch challenge',
                        'category' => 'stretch',
                        'label' => 'Challenge completed: '.($stretch->challenge?->title ?? '#'.$stretch->id),
                        'outcome' => 'Completed with tutor feedback',
                        'date' => $date,
                        'recent' => $recency($date),
                        'url' => route('recognition-stretch.show', $a),
                    ];
                }

                $attRows = array_values(array_filter(
                    $ledger[$a->id]['rows'] ?? [],
                    fn ($r) => $r['date'] >= $fromAttendance && $r['date'] <= $todayStr
                ));
                $attReport = AttendanceMath::report($attRows);
                $attPct = $attReport['percent'];
                // Attendance is reported as a separate warning and never changes BRAG or Blue.
                $attendanceWarning = $attPct === null ? null : ($attPct < $attAmberFloor
                    ? 'Attendance is '.number_format($attPct, 1).'% (below '.$attAmberFloor.'%).'
                    : ($attPct < $attTarget ? 'Attendance is '.number_format($attPct, 1).'% (below the '.$attTarget.'% target).' : null));

                $otj = OtjPosition::forApprentice($a)['summary'];
                $otjRecordedHours = round((float) ($otj['recorded_minutes'] ?? 0) / 60, 2);
                $otjDueHours = $otj['progressive_expected_hours'] ?? ($otj['planned_due_hours'] ?? null);
                $otjShortfallPct = ($otjDueHours !== null && $otjDueHours > 0)
                    ? round(max(0.0, ($otjDueHours - $otjRecordedHours) / $otjDueHours * 100), 1)
                    : null;
                $otjBehindFlag = $otjShortfallPct !== null && $otjShortfallPct >= $otjFlagThreshold;

                $outcomeStatus = (string) ($outcomesByApprentice->get($a->id)?->context['status'] ?? 'Unknown');
                // A recorded break in learning explains overdue work; it is not counted as unexplained.
                $overdueExplained = $overdueReleasedCount > 0 && in_array(strtolower($outcomeStatus), ['break in learning', 'break'], true);
                $assessedEvidenceCount = count($evidence);

                $blockers = [];
                if (($overdueReleasedCount > 0 && ! $overdueExplained) || $otjBehindFlag) {
                    $baseRating = 'Red';
                    if ($overdueReleasedCount > 0 && ! $overdueExplained) {
                        $blockers[] = $overdueReleasedCount.' released mandatory task(s) are overdue without completion or tutor submission.';
                    }
                    if ($otjBehindFlag) {
                        $blockers[] = 'OTJ hours are '.number_format($otjShortfallPct, 1).'% behind the approved plan reference.';
                    }
                } elseif (! $overdueExplained && $dueReleasedCount > 0 && ($approvedReleasedCount + $excludedMarkingDelays) < $dueReleasedCount) {
                    $baseRating = 'Amber';
                    $blockers[] = 'Some released due tasks remain unsubmitted.';
                } elseif ($assessedEvidenceCount === 0) {
                    // Attendance alone is NEVER sufficient: 0 assessed examples yields Grey.
                    $baseRating = 'Grey';
                    $blockers[] = 'No assessed task or workplace evidence is recorded yet (attendance alone is insufficient).';
                } else {
                    $baseRating = 'Green';
                }
                if ($overdueExplained) {
                    $blockers[] = $overdueReleasedCount.' overdue task(s) are explained by a recorded break in learning.';
                }

                $historyRows = $recognitionsByApprentice->get($a->id, collect());
                $currentRecord = $historyRows->firstWhere('is_current', true);
                $preservedMilestones = $historyRows
                    ->filter(fn ($row) => $row->milestone_preserved && $row->rating === 'Blue')
                    ->values();

                // A deferral note never freezes the rating. A confirmed Blue is held only while core progress stays on track.
                $blueSuspended = $currentRecord?->rating === 'Blue' && $baseRating !== 'Green';
                $effectiveRating = (! $currentRecord || $currentRecord->source === 'revisit_deferred' || $blueSuspended)
                    ? $baseRating
                    : $currentRecord->rating;
                if ($blueSuspended) {
                    $blockers[] = 'Blue recognition is on hold because core progress is no longer on track. The earlier Blue milestone is preserved.';
                }

                $recentCandidates = array_filter($candidates, fn ($c) => $c['recent']);
                $hasPracticalOrWorkplace = collect($recentCandidates)->contains(fn ($c) => in_array($c['category'], ['practical', 'workplace'], true));
                $blueRequirements = [];
                if ($baseRating !== 'Green') {
                    $blueRequirements[] = 'Core occupational progress must be on track (Green) with no unexplained overdue mandatory work.';
                }
                if (count($recentCandidates) < 2) {
                    $blueRequirements[] = 'Two distinct assessed examples '.$recentWindowLabel.' are needed.';
                }
                if (! $hasPracticalOrWorkplace) {
                    $blueRequirements[] = 'At least one recent example must be a practical or workplace example.';
                }
                $blueEligible = $blueRequirements === [];
                $blueSuggested = $blueEligible && $effectiveRating !== 'Blue';

                $previousRating = $currentRecord?->previous_rating;
                $rank = ['Grey' => 0, 'Red' => 1, 'Amber' => 2, 'Green' => 3, 'Blue' => 4];
                $movementDirection = 'unchanged';
                if ($previousRating !== null && isset($rank[$previousRating], $rank[$effectiveRating])) {
                    $movementDirection = $rank[$effectiveRating] > $rank[$previousRating]
                        ? 'improved'
                        : ($rank[$effectiveRating] < $rank[$previousRating] ? 'declined' : 'unchanged');
                }

                $out[$a->id] = [
                    'rating' => $effectiveRating,
                    'base_rating' => $baseRating,
                    'meta' => self::meta($effectiveRating),
                    'blue_eligible' => $blueEligible,
                    'blue_suggested' => $blueSuggested,
                    'blue_requirements' => $blueRequirements,
                    'blue_suspended' => $blueSuspended,
                    'recent_days' => self::recentDays(),
                    'recent_from' => $recentFrom,
                    'last_review_meeting' => $lastReviewMeeting,
                    'bounded_by_last_review' => $boundedByReview,
                    'recent_window_label' => $recentWindowLabel,
                    'candidates' => array_values($candidates),
                    'assessed_evidence_count' => $assessedEvidenceCount,
                    'attendance_percent' => $attPct,
                    'attendance_warning' => $attendanceWarning,
                    'current_record' => $currentRecord,
                    'preserved_milestones' => $preservedMilestones,
                    'history_rows' => $historyRows,
                    'blockers' => $blockers,
                    'excluded_unreleased_count' => $excludedUnreleased,
                    'excluded_marking_delay_count' => $excludedMarkingDelays,
                    'previous_rating' => $previousRating,
                    'movement_direction' => $movementDirection,
                    'revisit_flagged' => (bool) ($currentRecord?->revisit_at_next_review ?? false),
                ];
            }
        });

        return $out;
    }

    /**
     * GTA final instructions (A2): only the apprentice's Tutor confirms Blue. Two recent, distinct assessed examples,
     * at least one practical or workplace example; the Tutor explains what exceeded the expected standard for the
     * current stage and confirms the date. Blue is always reconsidered at the next review.
     */
    public static function confirmBlue(
        User $actor,
        Apprentice $apprentice,
        array $selectedRefs,
        string $reason,
        string $effectiveDate,
        bool $dateConfirmed = false,
        ?int $nominationId = null
    ): ApprenticeBragRecognition {
        // Manager status alone never confirms Blue; a Manager may nominate for Tutor review instead.
        abort_unless(LearningAccess::tutor($actor, $apprentice), 403);

        if ($effectiveDate > today()->toDateString()) {
            throw ValidationException::withMessages(['effective_date' => 'Recognition effective date cannot be in the future.']);
        }
        if (! $dateConfirmed) {
            throw ValidationException::withMessages(['date_confirmed' => 'Confirm the recognition date and that both examples were assessed recently.']);
        }
        $trimmedReason = trim($reason);
        if (mb_strlen($trimmedReason) < 20) {
            throw ValidationException::withMessages(['reason' => 'Explain what exceeded the expected standard for this apprentice’s current stage (at least 20 characters).']);
        }

        $eval = self::forApprentice($apprentice);
        if (! $eval['blue_eligible']) {
            throw ValidationException::withMessages([
                'rating' => 'This apprentice does not currently meet the Blue criteria: '.implode(' ', $eval['blue_requirements'] ?? []),
            ]);
        }

        $byRef = collect($eval['candidates'])->keyBy('ref');
        $chosen = [];
        foreach (array_values(array_unique(array_map('strval', $selectedRefs))) as $ref) {
            if ($byRef->has($ref)) {
                $chosen[] = $byRef->get($ref);
            }
        }
        if (count($chosen) < 2) {
            throw ValidationException::withMessages([
                'evidence_refs' => 'Select two distinct assessed examples belonging to this apprentice. The same evidence cannot be used twice.',
            ]);
        }
        if (collect($chosen)->contains(fn ($c) => ! $c['recent'])) {
            throw ValidationException::withMessages([
                'evidence_refs' => 'Each example must have been assessed '.($eval['recent_window_label'] ?? ('in the last '.self::recentDays().' days')).'.',
            ]);
        }
        if (! collect($chosen)->contains(fn ($c) => in_array($c['category'], ['practical', 'workplace'], true))) {
            throw ValidationException::withMessages([
                'evidence_refs' => 'At least one example must be a practical or workplace example.',
            ]);
        }

        return DB::transaction(function () use ($actor, $apprentice, $eval, $chosen, $trimmedReason, $effectiveDate, $nominationId): ApprenticeBragRecognition {
            $nomination = $nominationId ? BragBlueNomination::where('apprentice_id', $apprentice->id)->whereKey($nominationId)->lockForUpdate()->first() : null;
            if ($nominationId && (! $nomination || $nomination->status !== 'Pending')) {
                throw ValidationException::withMessages(['nomination_id' => 'This nomination has already been decided. Reopen the page.']);
            }
            $priorCurrent = ApprenticeBragRecognition::where('apprentice_id', $apprentice->id)
                ->where('is_current', true)
                ->lockForUpdate()
                ->get();
            foreach ($priorCurrent as $old) {
                $old->is_current = false;
                $old->save();
            }

            $previousRating = $eval['rating'];

            $record = ApprenticeBragRecognition::create([
                'apprentice_id' => $apprentice->id,
                'rating' => 'Blue',
                'previous_rating' => $previousRating,
                'source' => 'tutor_confirmed',
                'confirmed_by' => $actor->id,
                'effective_date' => $effectiveDate,
                'reason' => $trimmedReason,
                'evidence_items' => $chosen,
                'milestone_preserved' => true,
                'revisit_at_next_review' => true,
                'is_current' => true,
                'version' => 1,
                'history' => [[
                    'event' => 'blue_confirmed',
                    'from' => $previousRating,
                    'to' => 'Blue',
                    'by' => $actor->id,
                    'effective_date' => $effectiveDate,
                    'date_confirmed' => true,
                    'evidence_count' => count($chosen),
                    'nominated_by' => $nomination?->nominated_by,
                    'at' => now()->utc()->toIso8601String(),
                ]],
            ]);
            if ($nomination) {
                $nomination->forceFill(['status' => 'Accepted', 'decided_by' => $actor->id, 'decided_at' => now(), 'recognition_id' => $record->id])->save();
            }

            return $record;
        });
    }

    /** Managers (Admin, CEO, or active Centre Manager with training remit) may nominate an apprentice for Tutor Blue review. */
    public static function canNominate(User $actor, Apprentice $apprentice): bool
    {
        return $actor->active && (LearningAccess::manager($actor) || CentreManagerAccess::allows($actor, $apprentice, 'training'));
    }

    /** A Manager (Admin, CEO, or scoped Centre Manager) may nominate an apprentice for the Tutor to consider. Never changes the rating. */
    public static function nominateBlue(User $actor, Apprentice $apprentice, array $selectedRefs, string $note): BragBlueNomination
    {
        abort_unless(self::canNominate($actor, $apprentice), 403);
        $trimmed = trim($note);
        if ($trimmed === '') {
            throw ValidationException::withMessages(['note' => 'Explain why the Tutor should consider Blue recognition.']);
        }
        $byRef = collect(self::forApprentice($apprentice)['candidates'])->keyBy('ref');
        $chosen = collect(array_unique(array_map('strval', $selectedRefs)))->filter(fn ($r) => $byRef->has($r))->map(fn ($r) => $byRef->get($r))->values()->all();
        if ($chosen === []) {
            throw ValidationException::withMessages(['evidence_refs' => 'Select at least one assessed example for the Tutor to consider.']);
        }
        if (BragBlueNomination::where('apprentice_id', $apprentice->id)->where('status', 'Pending')->exists()) {
            throw ValidationException::withMessages(['note' => 'A nomination is already waiting for the Tutor’s decision.']);
        }

        return BragBlueNomination::create([
            'apprentice_id' => $apprentice->id,
            'nominated_by' => $actor->id,
            'evidence_items' => $chosen,
            'note' => $trimmed,
            'status' => 'Pending',
        ]);
    }

    public static function declineNomination(User $actor, Apprentice $apprentice, BragBlueNomination $nomination, string $note): void
    {
        abort_unless(LearningAccess::tutor($actor, $apprentice) && $nomination->apprentice_id === $apprentice->id, 403);
        $trimmed = trim($note);
        if ($trimmed === '') {
            throw ValidationException::withMessages(['note' => 'Record why Blue is not confirmed now.']);
        }
        DB::transaction(function () use ($actor, $nomination, $trimmed): void {
            $row = BragBlueNomination::whereKey($nomination->id)->lockForUpdate()->firstOrFail();
            if ($row->status !== 'Pending') {
                throw ValidationException::withMessages(['note' => 'This nomination has already been decided.']);
            }
            $row->forceFill(['status' => 'Declined', 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_note' => $trimmed])->save();
        });
    }

    /** Reconsider a current Blue at a progress review: keep it (still meeting the criteria) or step down to the core rating. */
    public static function reconsiderBlue(User $actor, Apprentice $apprentice, string $decision, string $note): ApprenticeBragRecognition
    {
        abort_unless(LearningAccess::tutor($actor, $apprentice), 403);
        $trimmed = trim($note);
        if ($trimmed === '') {
            throw ValidationException::withMessages(['note' => 'Record the review discussion behind this decision.']);
        }
        $eval = self::forApprentice($apprentice);
        $current = $eval['current_record'];
        if (! $current || $current->rating !== 'Blue' || ! $current->is_current) {
            throw ValidationException::withMessages(['decision' => 'There is no current Blue recognition to reconsider.']);
        }
        if ($decision === 'step_down') {
            return self::changeRating($actor, $apprentice, $eval['base_rating'] === 'Blue' ? 'Green' : $eval['base_rating'], 'Reconsidered at progress review: '.$trimmed, today()->toDateString());
        }
        if (! $eval['blue_eligible'] || $eval['blue_suspended']) {
            throw ValidationException::withMessages(['decision' => 'Blue can only be kept while the criteria are still met: '.implode(' ', $eval['blue_requirements'] ?? [])]);
        }

        return DB::transaction(function () use ($actor, $current, $trimmed): ApprenticeBragRecognition {
            $row = ApprenticeBragRecognition::whereKey($current->id)->lockForUpdate()->firstOrFail();
            $row->history = [...($row->history ?? []), ['event' => 'blue_reconsidered_kept', 'by' => $actor->id, 'note' => $trimmed, 'at' => now()->utc()->toIso8601String()]];
            $row->revisit_at_next_review = true;
            $row->version = (int) $row->version + 1;
            $row->save();

            return $row;
        });
    }

    public static function deferBlueReview(User $actor, Apprentice $apprentice, string $note): ApprenticeBragRecognition
    {
        abort_unless(LearningAccess::manager($actor) || LearningAccess::tutor($actor, $apprentice), 403);
        $trimmed = trim($note);
        if ($trimmed === '') {
            throw ValidationException::withMessages(['reason' => 'Record a note explaining when Blue recognition will be revisited.']);
        }

        $eval = self::forApprentice($apprentice);

        return DB::transaction(function () use ($actor, $apprentice, $eval, $trimmed): ApprenticeBragRecognition {
            ApprenticeBragRecognition::where('apprentice_id', $apprentice->id)
                ->where('is_current', true)
                ->lockForUpdate()
                ->update(['is_current' => false]);

            return ApprenticeBragRecognition::create([
                'apprentice_id' => $apprentice->id,
                'rating' => $eval['base_rating'],
                'previous_rating' => $eval['rating'],
                'source' => 'revisit_deferred',
                'confirmed_by' => $actor->id,
                'effective_date' => today()->toDateString(),
                'reason' => $trimmed,
                'evidence_items' => [],
                'milestone_preserved' => false,
                'revisit_at_next_review' => true,
                'is_current' => true,
                'version' => 1,
                'history' => [[
                    'event' => 'blue_deferred_for_next_review',
                    'rating_kept' => $eval['base_rating'],
                    'by' => $actor->id,
                    'at' => now()->utc()->toIso8601String(),
                ]],
            ]);
        });
    }

    public static function changeRating(
        User $actor,
        Apprentice $apprentice,
        string $newRating,
        string $reason,
        string $effectiveDate
    ): ApprenticeBragRecognition {
        abort_unless(LearningAccess::manager($actor) || LearningAccess::tutor($actor, $apprentice), 403);
        if (! in_array($newRating, ['Green', 'Amber', 'Red', 'Grey'], true)) {
            throw ValidationException::withMessages(['rating' => 'Use Confirm Blue for Blue recognition, or choose Green, Amber, Red, or Grey here.']);
        }
        $trimmed = trim($reason);
        if ($trimmed === '') {
            throw ValidationException::withMessages(['reason' => 'Record a reason for the rating update.']);
        }

        $eval = self::forApprentice($apprentice);

        return DB::transaction(function () use ($actor, $apprentice, $eval, $newRating, $trimmed, $effectiveDate): ApprenticeBragRecognition {
            // Preserve all prior milestone_preserved = true records intact; only close is_current.
            ApprenticeBragRecognition::where('apprentice_id', $apprentice->id)
                ->where('is_current', true)
                ->lockForUpdate()
                ->update(['is_current' => false]);

            return ApprenticeBragRecognition::create([
                'apprentice_id' => $apprentice->id,
                'rating' => $newRating,
                'previous_rating' => $eval['rating'],
                'source' => 'manual_rating_change',
                'confirmed_by' => $actor->id,
                'effective_date' => $effectiveDate,
                'reason' => $trimmed,
                'evidence_items' => [],
                'milestone_preserved' => false,
                'revisit_at_next_review' => false,
                'is_current' => true,
                'version' => 1,
                'history' => [[
                    'event' => 'rating_changed',
                    'from' => $eval['rating'],
                    'to' => $newRating,
                    'by' => $actor->id,
                    'reason' => $trimmed,
                    'at' => now()->utc()->toIso8601String(),
                ]],
            ]);
        });
    }
}
