<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ApprenticeStretchAssignment;
use App\Models\ProgrammeStretchChallenge;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class StretchChallengeService
{
    public const PRACTICE_DISCLAIMER = 'Optional practice challenge mapped to higher-grade assessment criteria. Declining carries no penalty, does not count toward mandatory task completion totals, and has no effect on Gateway readiness or final EPA grades.';

    public const SEED_CATALOGUE = [
        [
            'programme_key' => 'autocare',
            'standard_code' => 'ST0499',
            'standard_version' => '1.3',
            'code' => 'ST0499-V13-VHC-PRIORITISE',
            'title' => 'Vehicle health check: prioritise two findings and justify customer advice',
            'prompt' => 'From a supervised vehicle health check, prioritise two findings in order of safety/roadworthiness urgency and justify in plain language the technical advice given to the customer.',
            'ksb_codes' => ['K12', 'K13', 'S8', 'S14', 'B2'],
            'higher_grade_criteria' => 'ST0499 v1.3 higher-standard practice (not an EPA grade): clear safety/regulatory risk triage, structured root-cause reasoning, and justified customer communication.',
        ],
        [
            'programme_key' => 'autocare',
            'standard_code' => 'ST0499',
            'standard_version' => '1.3',
            'code' => 'ST0499-V13-DIAG-TRACE',
            'title' => 'Compare two diagnostic pathways on an electrical or braking fault',
            'prompt' => 'Document an alternative structured test sequence for a recent workshop fault, explaining which measurements eliminate false positives fastest.',
            'ksb_codes' => ['K10', 'S11', 'B3'],
            'higher_grade_criteria' => 'ST0499 v1.3 higher-standard practice (not an EPA grade): methodical diagnostic validation beyond standard pass steps.',
        ],
        [
            'programme_key' => 'heavy-vehicle',
            'standard_code' => 'ST0068',
            'standard_version' => '1.5',
            'code' => 'ST0068-V15-AIRBRAKE-TRIAGE',
            'title' => 'Heavy vehicle air-brake inspection triage and DVSA compliance rationale',
            'prompt' => 'Evaluate two defects found on an inspection pit check, rank prohibition risk, and explain the repair-versus-monitor recommendation for the fleet operator.',
            'ksb_codes' => ['K6', 'S5', 'B1'],
            'higher_grade_criteria' => 'ST0068 v1.5 higher-standard practice (not an EPA grade): justified compliance reasoning and commercial fleet communication.',
        ],
        [
            'programme_key' => 'panel',
            'standard_code' => 'ST0403',
            'standard_version' => '1.3',
            'code' => 'ST0403-V13-STRUCTURAL-METHOD',
            'title' => 'Justify panel repair-versus-replace method against OEM tolerance data',
            'prompt' => 'Compare structural alignment readings against manufacturer tolerances and justify why repair or sectioning preserves crashworthiness without unnecessary waste.',
            'ksb_codes' => ['K9', 'S7', 'B2'],
            'higher_grade_criteria' => 'ST0403 v1.3 higher-standard practice (not an EPA grade): evidence-led OEM methodology justification.',
        ],
        [
            'programme_key' => 'paint',
            'standard_code' => 'ST0448',
            'standard_version' => '1.2',
            'code' => 'ST0448-V12-BLEND-ANALYSIS',
            'title' => 'Rectify colour variance and justify booth/blend strategy across adjacent panels',
            'prompt' => 'Analyse let-down panel variance under daylight and booth inspection lamps and justify spray-out adjustment decisions.',
            'ksb_codes' => ['K8', 'S6', 'B2'],
            'higher_grade_criteria' => 'ST0448 v1.2 higher-standard practice (not an EPA grade): critical colour-matching evaluation and process control.',
        ],
    ];

    public static function ensureLibrary(): void
    {
        if (! Schema::hasTable('programme_stretch_challenges')) {
            return;
        }

        foreach (self::SEED_CATALOGUE as $item) {
            ProgrammeStretchChallenge::firstOrCreate(
                ['code' => $item['code']],
                $item
            );
        }
    }

    /**
     * @return Collection<int, ProgrammeStretchChallenge>
     */
    public static function libraryForApprentice(Apprentice $apprentice): Collection
    {
        self::ensureLibrary();
        if (! Schema::hasTable('programme_stretch_challenges')) {
            return collect();
        }

        $key = TaskCatalogue::keyFor($apprentice);
        if (! $key) {
            return collect();
        }

        return ProgrammeStretchChallenge::where('programme_key', $key)
            ->where('active', true)
            ->orderBy('id')
            ->get();
    }

    public static function offer(
        User $actor,
        Apprentice $apprentice,
        ProgrammeStretchChallenge $challenge,
        ?string $suggestedDueDate = null
    ): ApprenticeStretchAssignment {
        abort_unless(LearningAccess::manager($actor) || LearningAccess::tutor($actor, $apprentice), 403);

        $programmeKey = TaskCatalogue::keyFor($apprentice);
        if (! $programmeKey || $challenge->programme_key !== $programmeKey || ! $challenge->active) {
            throw ValidationException::withMessages([
                'challenge_id' => 'Choose an active stretch challenge mapped to this apprentice’s current programme and assessment plan version.',
            ]);
        }

        $eval = BragAssessmentService::forApprentice($apprentice);
        // GTA final instructions: stretch is an optional extra for apprentices who are Green or Blue.
        if (! in_array($eval['rating'], ['Green', 'Blue'], true)) {
            throw ValidationException::withMessages([
                'challenge_id' => 'Optional stretch challenges are offered to apprentices whose current rating is Green or Blue. Focus first on the core training gaps shown.',
            ]);
        }

        return DB::transaction(function () use ($actor, $apprentice, $challenge, $suggestedDueDate, $eval): ApprenticeStretchAssignment {
            return ApprenticeStretchAssignment::create([
                'apprentice_id' => $apprentice->id,
                'challenge_id' => $challenge->id,
                'offered_by' => $actor->id,
                'offered_at_brag' => $eval['rating'],
                'status' => 'Offered',
                'agreed_due_date' => $suggestedDueDate,
                'version' => 1,
                'history' => [[
                    'event' => 'offered',
                    'by' => $actor->id,
                    'offered_at_brag' => $eval['rating'],
                    'suggested_due_date' => $suggestedDueDate,
                    'at' => now()->utc()->toIso8601String(),
                ]],
            ]);
        });
    }

    public static function respond(
        User $actor,
        ApprenticeStretchAssignment $assignment,
        string $decision,
        ?string $agreedDueDate = null,
        ?string $declineNote = null
    ): ApprenticeStretchAssignment {
        $apprentice = $assignment->apprentice()->firstOrFail();
        abort_unless(
            LearningAccess::learner($actor, $apprentice)
            || LearningAccess::tutor($actor, $apprentice)
            || LearningAccess::manager($actor),
            403
        );

        if (! in_array($decision, ['accept', 'decline'], true)) {
            throw ValidationException::withMessages(['decision' => 'Choose accept or decline.']);
        }
        if ($decision === 'accept' && ! filled($agreedDueDate)) {
            throw ValidationException::withMessages(['agreed_due_date' => 'Provide an agreed due date when accepting a stretch challenge.']);
        }

        return DB::transaction(function () use ($actor, $assignment, $decision, $agreedDueDate, $declineNote): ApprenticeStretchAssignment {
            $locked = ApprenticeStretchAssignment::whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['Offered', 'Accepted', 'Declined'], true)) {
                throw ValidationException::withMessages(['status' => 'This stretch challenge has already been submitted or completed.']);
            }

            if ($decision === 'accept') {
                $locked->status = 'Accepted';
                $locked->agreed_due_date = $agreedDueDate;
                $locked->decline_note = null;
            } else {
                $locked->status = 'Declined';
                $locked->agreed_due_date = null;
                $locked->decline_note = filled($declineNote) ? trim($declineNote) : 'Declined by apprentice (optional — no penalty).';
            }
            $locked->version++;
            $locked->history = [
                ...($locked->history ?? []),
                [
                    'event' => $decision === 'accept' ? 'accepted' : 'declined',
                    'by' => $actor->id,
                    'agreed_due_date' => $locked->agreed_due_date?->toDateString(),
                    'at' => now()->utc()->toIso8601String(),
                ],
            ];
            $locked->save();

            return $locked;
        });
    }

    public static function submit(User $actor, ApprenticeStretchAssignment $assignment, string $submissionText): ApprenticeStretchAssignment
    {
        $apprentice = $assignment->apprentice()->firstOrFail();
        abort_unless(LearningAccess::learner($actor, $apprentice), 403);

        $trimmed = trim($submissionText);
        if ($trimmed === '') {
            throw ValidationException::withMessages(['submission_text' => 'Enter your challenge response before submitting.']);
        }

        return DB::transaction(function () use ($actor, $assignment, $trimmed): ApprenticeStretchAssignment {
            $locked = ApprenticeStretchAssignment::whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['Offered', 'Accepted'], true)) {
                throw ValidationException::withMessages(['status' => 'Only offered or accepted stretch challenges can be submitted.']);
            }
            $locked->status = 'Submitted';
            $locked->submission_text = $trimmed;
            $locked->submitted_at = now()->utc();
            $locked->version++;
            $locked->history = [
                ...($locked->history ?? []),
                ['event' => 'submitted', 'by' => $actor->id, 'at' => now()->utc()->toIso8601String()],
            ];
            $locked->save();

            return $locked;
        });
    }

    public static function complete(User $actor, ApprenticeStretchAssignment $assignment, string $tutorFeedback): ApprenticeStretchAssignment
    {
        $apprentice = $assignment->apprentice()->firstOrFail();
        abort_unless(LearningAccess::manager($actor) || LearningAccess::tutor($actor, $apprentice), 403);

        $trimmed = trim($tutorFeedback);
        if ($trimmed === '') {
            throw ValidationException::withMessages(['tutor_feedback' => 'Record constructive tutor feedback before confirming challenge completion.']);
        }

        return DB::transaction(function () use ($actor, $assignment, $trimmed): ApprenticeStretchAssignment {
            $locked = ApprenticeStretchAssignment::whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['Accepted', 'Submitted'], true)) {
                throw ValidationException::withMessages(['status' => 'Accept or submit the stretch challenge before marking it completed.']);
            }
            $locked->status = 'Completed';
            $locked->tutor_feedback = $trimmed;
            $locked->reviewed_by = $actor->id;
            $locked->completed_at = now()->utc();
            $locked->version++;
            $locked->history = [
                ...($locked->history ?? []),
                ['event' => 'completed', 'by' => $actor->id, 'at' => now()->utc()->toIso8601String()],
            ];
            $locked->save();

            return $locked;
        });
    }
}
