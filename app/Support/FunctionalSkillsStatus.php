<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ProgrammeOutcome;
use App\Models\Qualification;
use App\Models\TrainingTopic;
use App\Models\VocationalFsExample;
use Illuminate\Support\Collection;

/**
 * Computes authoritative Functional Skills status per apprentice from Step 6 setup,
 * detects conflicts against separate Qualification records, excludes zero-hour Secure topics,
 * and surfaces active embedded vocational Maths & English examples.
 */
final class FunctionalSkillsStatus
{
    public const STATUS_LABELS = [
        'working_towards' => 'Working towards qualification',
        'maintaining' => 'Maintaining skills',
        'needs_checking' => 'Needs checking',
    ];

    public static function forApprentice(
        Apprentice $apprentice,
        ?Collection $qualifications = null,
        ?Collection $topics = null,
        ?ProgrammeOutcome $outcome = null,
        ?Collection $examples = null,
    ): array {
        $outcome ??= ProgrammeOutcome::where('apprentice_id', $apprentice->id)->first();
        $setup = is_array($outcome?->context['functional_skills_setup82'] ?? null)
            ? $outcome->context['functional_skills_setup82']
            : [];

        $qualifications ??= Qualification::where('apprentice_id', $apprentice->id)
            ->orderBy('subject')
            ->orderBy('id')
            ->get();

        $topics ??= TrainingTopic::where('apprentice_id', $apprentice->id)
            ->orderBy('subject')
            ->orderBy('topic')
            ->get();

        $examples ??= VocationalFsExample::where('apprentice_id', $apprentice->id)
            ->where('status', 'active')
            ->orderByDesc('session_date')
            ->orderByDesc('id')
            ->get();

        $result = [];

        foreach (['maths', 'english'] as $subject) {
            $subjectSetup = is_array($setup[$subject] ?? null) ? $setup[$subject] : [];
            $step6Status = $subjectSetup['qualification_status'] ?? null; // 'required' | 'exempt' | null
            $subjectQuals = $qualifications->where('subject', $subject)->values();
            $subjectTopics = $topics->where('subject', $subject)->values();

            $hasWorkingTowardsQual = $subjectQuals->contains(
                fn (Qualification $q) => $q->status === 'Working towards'
            );
            $hasExemptQual = $subjectQuals->contains(
                fn (Qualification $q) => in_array($q->status, ['Exemption confirmed', 'Already held'], true)
            );
            $allQualsAchievedOrExempt = $subjectQuals->isNotEmpty()
                && $subjectQuals->every(fn (Qualification $q) => $q->achieved());

            // Never infer exemption from a blank qualification target date; Step 6 is authoritative.
            $conflict = ($step6Status === 'exempt' && $hasWorkingTowardsQual)
                || ($step6Status === 'required' && $hasExemptQual && ! $hasWorkingTowardsQual);

            if ($conflict) {
                $statusKey = 'needs_checking';
                $conflictMessage = $step6Status === 'exempt'
                    ? 'Step 6 records maintaining skills (exempt), but an active Working towards qualification record exists.'
                    : 'Step 6 records Functional Skills required, but qualification records show Exemption confirmed / Already held.';
                $omitPrompts = false;
            } elseif ($step6Status === 'exempt') {
                $statusKey = 'maintaining';
                $conflictMessage = null;
                $omitPrompts = true;
            } elseif ($step6Status === null && $allQualsAchievedOrExempt) {
                $statusKey = 'maintaining';
                $conflictMessage = null;
                $omitPrompts = true;
            } elseif ($step6Status === null && $subjectQuals->isEmpty()) {
                $statusKey = 'needs_checking';
                $conflictMessage = null;
                $omitPrompts = false;
            } else {
                $statusKey = 'working_towards';
                $conflictMessage = null;
                $omitPrompts = false;
            }

            $activeTopics = $subjectTopics->filter(fn (TrainingTopic $t) => (float) $t->planned_hours > 0.0)->values();
            $secureExcluded = $subjectTopics->filter(
                fn (TrainingTopic $t) => (float) $t->planned_hours <= 0.0 && $t->status === 'Secure'
            )->count();

            $subjectExamples = $examples
                ->where('subject', $subject)
                ->values()
                ->map(fn (VocationalFsExample $ex) => [
                    'id' => $ex->id,
                    'training_session_id' => $ex->training_session_id,
                    'session_date' => $ex->session_date?->toDateString(),
                    'block_number' => $ex->block_number,
                    'block_title' => $ex->block_title,
                    'vocational_subject' => $ex->vocational_subject,
                    'example_text' => $ex->example_text,
                ])
                ->all();

            $result[$subject] = [
                'subject' => $subject,
                'status_key' => $statusKey,
                'status_label' => self::STATUS_LABELS[$statusKey],
                'step6_status' => $step6Status,
                'target_level' => (string) ($subjectSetup['target_level'] ?? ''),
                'exemption_reason' => (string) ($subjectSetup['exemption_reason'] ?? ''),
                'conflict' => $conflict,
                'conflict_message' => $conflictMessage,
                'omit_qualification_prompts' => $omitPrompts,
                'links' => [
                    'setup' => route('em.index', ['apprentice' => $apprentice, 'subject' => $subject]).'#assessment-'.$subject,
                    'qualifications' => route('em.index', ['apprentice' => $apprentice, 'subject' => $subject]).'#em-qualification-results',
                ],
                'assigned_topics' => $activeTopics->count(),
                'completed_topics' => $activeTopics->where('status', 'Completed')->count(),
                'planned_hours' => (float) $activeTopics->sum('planned_hours'),
                'secure_excluded' => $secureExcluded,
                'vocational_examples' => $subjectExamples,
            ];
        }

        return $result;
    }
}
