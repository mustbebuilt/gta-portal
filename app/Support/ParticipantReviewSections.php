<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ProgressReviewDraft;
use Illuminate\Support\Arr;

final class ParticipantReviewSections
{
    public static function capture(Apprentice $apprentice, ProgressReviewDraft $review): array
    {
        $source = $review->source_snapshot;
        $fields = $review->fields;
        $snapshot = Arr::only($source, [
            'progress_meters', 'journey_summary', 'sow_upcoming', 'programme_dates',
            'block_reflections', 'monthly_snapshots', 'formal_ksb_results',
            'delivered', 'planned', 'topics', 'qualifications',
        ]);
        $snapshot['review_summary'] = Arr::only($source['review_summary'] ?? [], ['progress', 'attendance']);
        $snapshot['otj_position'] = Arr::only($source['otj_position'] ?? [], [
            'has_source_records', 'recorded_minutes', 'progressive_expected_hours', 'progressive_gap_hours',
            'target_hours', 'pending_sources', 'invalid_sources', 'progressive_basis',
        ]);
        $snapshot['delivery_plan'] = Arr::only($source['delivery_plan'] ?? [], ['next_period_blocks']);
        $snapshot['known_next_period_tasks'] = array_map(
            fn (array $row) => Arr::only($row, ['title', 'name', 'due_date']),
            $source['known_next_period_tasks'] ?? [],
        );

        if (is_array($source['sow_delivered'] ?? null)) {
            $snapshot['sow_delivered'] = Arr::only($source['sow_delivered'], ['catch_up_count', 'period_summary']);
            $snapshot['sow_delivered']['sessions'] = array_map(
                fn (array $row) => Arr::only($row, [
                    'date', 'name', 'session_context', 'attendance_state', 'attendance_label', 'topic_label', 'outcome_label', 'catch_up_needed',
                ]),
                $source['sow_delivered']['sessions'] ?? [],
            );
        }

        return [
            'programme' => $apprentice->programmeLabel(),
            'group' => $apprentice->groupLabel(),
            'snapshot' => $snapshot,
            'support_follow_up' => match ($fields['newNeeds'] ?? null) {
                'No' => 'No',
                'Yes', 'Yes — follow up in restricted support record' => 'Follow-up recorded separately',
                default => 'Not recorded',
            },
            'safety_answer' => match ($fields['safetyAnswer'] ?? null) {
                'no' => 'No',
                'yes' => 'Yes',
                'private' => 'Discuss privately',
                default => 'Not recorded',
            },
            'provider_checked' => ! empty($fields['checked83']),
        ];
    }
}
