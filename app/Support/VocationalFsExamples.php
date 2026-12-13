<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\AttendanceMark;
use App\Models\RegisterTrainingRecord;
use App\Models\TrainingSession;
use App\Models\VocationalFsExample;
use Illuminate\Support\Str;

/**
 * Syncs per-session embedded vocational Maths & English examples to participating
 * attendees idempotently without changing planned topic hours, topic completion, or OTJ minutes.
 */
final class VocationalFsExamples
{
    public static function syncFromRegister(
        TrainingSession $session,
        ?RegisterTrainingRecord $record,
        int $actorId,
        ?string $reason = null,
    ): void {
        $details = is_array($record?->details) ? $record->details : [];
        $examples = [
            'maths' => trim((string) ($details['embedded_maths_example'] ?? '')),
            'english' => trim((string) ($details['embedded_english_example'] ?? '')),
        ];

        $marks = $session->marks()->get()->keyBy('apprentice_id');
        $exceptions = is_array($details['exceptions'] ?? null) ? $details['exceptions'] : [];
        $sow = is_array($details['scheme_of_work'] ?? null) ? $details['scheme_of_work'] : null;

        $participatingIds = [];
        foreach ($marks as $aid => $mark) {
            /** @var AttendanceMark $mark */
            if (! in_array($mark->code, ['O', 'T'], true)) {
                continue;
            }
            if (($exceptions[$aid]['functional_skills'] ?? null) === 'missed') {
                continue;
            }
            $participatingIds[] = (int) $aid;
        }

        $blockNumber = isset($sow['block']) && is_numeric($sow['block']) ? (int) $sow['block'] : null;
        $summary = RegisterTraining::sessionSummary($session, $record);
        $rawSubject = filled($sow['subject'] ?? null)
            ? (string) $sow['subject']
            : ($summary['topic_label'] ?? null);
        $vocationalSubject = $rawSubject !== null ? Str::limit($rawSubject, 250, '') : null;

        $apprentices = Apprentice::whereIn('id', $participatingIds)->get()->keyBy('id');
        $existingRows = VocationalFsExample::where('training_session_id', $session->id)->get()
            ->groupBy('subject');

        $now = now()->toIso8601String();
        $sessionDate = $session->session_date->toDateString();

        foreach (['maths', 'english'] as $subject) {
            $text = $examples[$subject];
            $subjectRows = $existingRows->get($subject, collect())->keyBy('apprentice_id');

            if ($text !== '') {
                foreach ($participatingIds as $aid) {
                    $apprentice = $apprentices->get($aid);
                    $blockTitle = $blockNumber !== null && $apprentice
                        ? BlockTitleResolver::format($apprentice, $blockNumber)
                        : null;

                    /** @var ?VocationalFsExample $row */
                    $row = $subjectRows->get($aid);
                    if ($row && $row->status === 'active'
                        && $row->example_text === $text
                        && $row->block_number === $blockNumber
                        && $row->block_title === $blockTitle
                        && $row->vocational_subject === $vocationalSubject) {
                        continue;
                    }

                    if (! $row) {
                        $row = new VocationalFsExample([
                            'apprentice_id' => $aid,
                            'training_session_id' => $session->id,
                            'subject' => $subject,
                            'history' => [],
                        ]);
                        $event = 'recorded';
                    } else {
                        $event = $row->status !== 'active' ? 'reactivated' : 'updated';
                    }

                    $history = is_array($row->history) ? $row->history : [];
                    $history[] = [
                        'event' => $event,
                        'example_text' => $text,
                        'by' => $actorId,
                        'at' => $now,
                        'reason' => $reason,
                    ];

                    $row->fill([
                        'session_date' => $sessionDate,
                        'block_number' => $blockNumber,
                        'block_title' => $blockTitle,
                        'vocational_subject' => $vocationalSubject,
                        'example_text' => $text,
                        'recorded_by' => $actorId,
                        'status' => 'active',
                        'history' => $history,
                    ]);
                    $row->save();
                }
            }

            foreach ($subjectRows as $aid => $row) {
                $participating = in_array((int) $aid, $participatingIds, true);
                $targetStatus = ! $participating ? 'removed_attendance_corrected' : ($text === '' ? 'removed' : null);
                if ($targetStatus === null || $row->status === $targetStatus) {
                    continue;
                }

                $history = is_array($row->history) ? $row->history : [];
                $history[] = [
                    'event' => $targetStatus,
                    'previous_status' => $row->status,
                    'by' => $actorId,
                    'at' => $now,
                    'reason' => $reason,
                ];

                $row->status = $targetStatus;
                $row->recorded_by = $actorId;
                $row->history = $history;
                $row->save();
            }
        }
    }
}
