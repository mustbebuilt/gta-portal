<?php

namespace App\Support;

/** Compares user-editable progress review fields when a stale draft save conflicts with a newer revision. */
final class ReviewConflict
{
    public const FIELD_LABELS = [
        'reviewDate' => 'Actual meeting date',
        'trainingFrom' => 'Start of training period',
        'mentor' => 'Learning & Progress Mentor',
        'tutor' => 'Tutor',
        'employerRep' => 'Employer representative',
        'method' => 'Meeting method',
        'attendance' => 'Employer participation',
        'absence' => 'Employer contribution details',
        'judgement' => 'Progress judgement',
        'learning' => 'Brief learning and progress discussion',
        'progressDiscussion' => 'Basis for progress judgement',
        'summary' => 'Progress and discussion summary',
        'planChange' => 'Training-plan change needed',
        'planChangeNotes' => 'Training-plan change details',
        'previousCheck' => 'Previous action plan check',
        'previousNotes' => 'Previous action outcomes',
        'newNeeds' => 'Support follow-up needed',
        'sharedSupport' => 'Proposed shareable support summary',
        'safetyAnswer' => 'Accidents, injuries and near misses',
        'safetyFollowup' => 'Safety follow-up reference',
    ];

    /**
     * @param  array<string, mixed>  $saved
     * @param  array<string, mixed>  $submitted
     * @return list<array{key: string, label: string, saved: string, unsaved: string}>
     */
    public static function diff(array $saved, array $submitted): array
    {
        $diffs = [];
        foreach (self::FIELD_LABELS as $key => $label) {
            if (! array_key_exists($key, $submitted)) {
                continue;
            }
            $savedText = trim((string) ($saved[$key] ?? ''));
            $submittedText = trim((string) ($submitted[$key] ?? ''));
            if ($savedText !== $submittedText) {
                $diffs[] = [
                    'key' => $key,
                    'label' => $label,
                    'saved' => $savedText !== '' ? $savedText : 'Not recorded',
                    'unsaved' => $submittedText !== '' ? $submittedText : 'Not recorded',
                ];
            }
        }

        return $diffs;
    }
}
