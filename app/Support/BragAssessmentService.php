<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ApprenticeBragRecognition;
use App\Models\ApprenticeExperienceEntry;
use App\Models\ApprenticeStretchAssignment;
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
            'css' => 'achieved',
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
            'summary' => 'Core training shows emerging gaps or attendance below target.',
        ],
        'Red' => [
            'rating' => 'Red',
            'label' => 'Red',
            'title' => 'Red — Requires intervention',
            'icon' => '◆',
            'badge_text' => '◆ Red · Requires intervention',
            'css' => 'red',
            'summary' => 'Unexplained overdue released mandatory work, significant OTJ gap, or low attendance.',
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
            $attTarget,
            $attAmberFloor,
            $otjFlagThreshold,
            $todayStr,
            $fromAttendance,
            &$out
        ): void {
            foreach ($people as $a) {
                $appTasks = $tasksByApprentice->get($a->id, collect());
                $knownTasks = $appTasks->filter(fn ($t) => ($t->template['kind'] ?? 'source-pending') !== 'source-pending');

                $excludedUnreleased = 0;
                $excludedMarkingDelays = 0;
                $overdueReleasedCount = 0;
                $dueReleasedCount = 0;
                $approvedReleasedCount = 0;
                $candidates = [];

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

                    // Candidate assessed examples: Approved tasks OR tasks with a recorded tutor assessment decision (Pass/Approved/Refer).
                    $hasAssessedDecision = $t->status === 'Approved'
                        || collect($t->submissions ?? [])->contains(fn ($s) => filled($s['decision'] ?? null));
                    if ($hasAssessedDecision) {
                        $latest = collect($t->submissions ?? [])->last();
                        $resultOutcome = $latest['decision']['status']
                            ?? $latest['decision']['outcome']
                            ?? ($t->status === 'Approved' ? 'Pass' : $t->status);
                        $candidates['task:'.$t->id] = [
                            'ref' => 'task:'.$t->id,
                            'kind' => 'Assessed task',
                            'label' => BlockTitleResolver::format($a, (int) $t->block).' · '.$t->reference.' · '.$t->title,
                            'outcome' => (string) $resultOutcome,
                            'date' => substr((string) ($latest['decision']['date'] ?? ($latest['submitted_at'] ?? $t->updated_at)), 0, 10),
                            'url' => route('tasks.show', $t),
                        ];
                    }
                }

                foreach ($experiencesByApprentice->get($a->id, collect()) as $exp) {
                    $candidates['experience:'.$exp->id] = [
                        'ref' => 'experience:'.$exp->id,
                        'kind' => 'Workplace evidence',
                        'label' => 'Workplace achievement: '.$exp->title,
                        'outcome' => 'Approved',
                        'date' => $exp->happened_on?->toDateString(),
                        'url' => route('experience.index', ['filter' => 'achievement']),
                    ];
                }

                foreach ($topicsByApprentice->get($a->id, collect()) as $topic) {
                    $candidates['topic:'.$topic->id] = [
                        'ref' => 'topic:'.$topic->id,
                        'kind' => ucfirst($topic->subject).' training',
                        'label' => ucfirst($topic->subject).' topic: '.$topic->topic,
                        'outcome' => 'Completed',
                        'date' => $topic->completion_date?->toDateString(),
                        'url' => route('topics.show', $topic),
                    ];
                }

                foreach ($completedStretchByApprentice->get($a->id, collect()) as $stretch) {
                    $candidates['stretch:'.$stretch->id] = [
                        'ref' => 'stretch:'.$stretch->id,
                        'kind' => 'Stretch & challenge',
                        'label' => 'Challenge completed: '.($stretch->challenge?->title ?? '#'.$stretch->id),
                        'outcome' => 'Completed practice challenge',
                        'date' => $stretch->completed_at?->toDateString(),
                        'url' => route('recognition-stretch.show', $a),
                    ];
                }

                $attRows = array_values(array_filter(
                    $ledger[$a->id]['rows'] ?? [],
                    fn ($r) => $r['date'] >= $fromAttendance && $r['date'] <= $todayStr
                ));
                $attReport = AttendanceMath::report($attRows);
                $attPct = $attReport['percent'];

                $otj = OtjPosition::forApprentice($a)['summary'];
                $otjRecordedHours = round((float) ($otj['recorded_minutes'] ?? 0) / 60, 2);
                $otjDueHours = $otj['progressive_expected_hours'] ?? ($otj['planned_due_hours'] ?? null);
                $otjShortfallPct = ($otjDueHours !== null && $otjDueHours > 0)
                    ? round(max(0.0, ($otjDueHours - $otjRecordedHours) / $otjDueHours * 100), 1)
                    : null;
                $otjBehindFlag = $otjShortfallPct !== null && $otjShortfallPct >= $otjFlagThreshold;

                $outcomeStatus = $outcomesByApprentice->get($a->id)?->context['status'] ?? 'Unknown';
                $assessedEvidenceCount = count($candidates);

                $blockers = [];
                if (
                    $overdueReleasedCount > 0
                    || $otjBehindFlag
                    || ($attPct !== null && $attPct < $attAmberFloor)
                ) {
                    $baseRating = 'Red';
                    if ($overdueReleasedCount > 0) {
                        $blockers[] = $overdueReleasedCount.' released mandatory task(s) are overdue without completion or tutor submission.';
                    }
                    if ($otjBehindFlag) {
                        $blockers[] = 'OTJ hours are '.number_format($otjShortfallPct, 1).'% behind the approved plan reference.';
                    }
                    if ($attPct !== null && $attPct < $attAmberFloor) {
                        $blockers[] = 'Attendance is '.number_format($attPct, 1).'% (below '.$attAmberFloor.'%).';
                    }
                } elseif (
                    ($attPct !== null && $attPct < $attTarget)
                    || ($dueReleasedCount > 0 && ($approvedReleasedCount + $excludedMarkingDelays) < $dueReleasedCount)
                ) {
                    $baseRating = 'Amber';
                    if ($attPct !== null && $attPct < $attTarget) {
                        $blockers[] = 'Attendance is '.number_format($attPct, 1).'% (below '.$attTarget.'% target).';
                    }
                    if ($dueReleasedCount > 0 && ($approvedReleasedCount + $excludedMarkingDelays) < $dueReleasedCount) {
                        $blockers[] = 'Some released due tasks remain unsubmitted.';
                    }
                } elseif ($assessedEvidenceCount === 0) {
                    // Attendance alone is NEVER sufficient: 0 assessed examples yields Grey.
                    $baseRating = 'Grey';
                    $blockers[] = 'No assessed task or workplace evidence is recorded yet (attendance alone is insufficient).';
                } else {
                    $baseRating = 'Green';
                }

                $historyRows = $recognitionsByApprentice->get($a->id, collect());
                $currentRecord = $historyRows->firstWhere('is_current', true);
                $preservedMilestones = $historyRows
                    ->filter(fn ($row) => $row->milestone_preserved && $row->rating === 'Blue')
                    ->values();

                $effectiveRating = $currentRecord ? $currentRecord->rating : $baseRating;
                $blueEligible = $baseRating === 'Green' && $assessedEvidenceCount >= 2;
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
                    'candidates' => array_values($candidates),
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

    public static function confirmBlue(
        User $actor,
        Apprentice $apprentice,
        array $selectedRefs,
        string $reason,
        string $effectiveDate,
        bool $revisitNextReview = false
    ): ApprenticeBragRecognition {
        abort_unless(LearningAccess::manager($actor) || LearningAccess::tutor($actor, $apprentice), 403);

        if ($effectiveDate > today()->toDateString()) {
            throw ValidationException::withMessages(['effective_date' => 'Recognition effective date cannot be in the future.']);
        }
        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw ValidationException::withMessages(['reason' => 'Record a clear reason supporting Blue recognition.']);
        }

        $eval = self::forApprentice($apprentice);
        if (! $eval['blue_eligible']) {
            throw ValidationException::withMessages([
                'rating' => 'This apprentice does not currently meet Blue criteria (requires on-track core progress with no unexplained overdue released work, and at least two distinct assessed examples; attendance alone is insufficient).',
            ]);
        }

        $byRef = collect($eval['candidates'])->keyBy('ref');
        $chosen = [];
        foreach (array_unique($selectedRefs) as $ref) {
            if ($byRef->has($ref)) {
                $chosen[] = $byRef->get($ref);
            }
        }
        if (count($chosen) < 2) {
            throw ValidationException::withMessages([
                'evidence_refs' => 'Select at least two distinct assessed examples belonging to this apprentice.',
            ]);
        }

        return DB::transaction(function () use ($actor, $apprentice, $eval, $chosen, $trimmedReason, $effectiveDate, $revisitNextReview): ApprenticeBragRecognition {
            $priorCurrent = ApprenticeBragRecognition::where('apprentice_id', $apprentice->id)
                ->where('is_current', true)
                ->lockForUpdate()
                ->get();
            foreach ($priorCurrent as $old) {
                $old->is_current = false;
                $old->save();
            }

            $previousRating = $eval['rating'];

            return ApprenticeBragRecognition::create([
                'apprentice_id' => $apprentice->id,
                'rating' => 'Blue',
                'previous_rating' => $previousRating,
                'source' => 'tutor_confirmed',
                'confirmed_by' => $actor->id,
                'effective_date' => $effectiveDate,
                'reason' => $trimmedReason,
                'evidence_items' => $chosen,
                'milestone_preserved' => true,
                'revisit_at_next_review' => $revisitNextReview,
                'is_current' => true,
                'version' => 1,
                'history' => [[
                    'event' => 'blue_confirmed',
                    'from' => $previousRating,
                    'to' => 'Blue',
                    'by' => $actor->id,
                    'effective_date' => $effectiveDate,
                    'evidence_count' => count($chosen),
                    'at' => now()->utc()->toIso8601String(),
                ]],
            ]);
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
