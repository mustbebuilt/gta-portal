<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\RolReviewAction;
use App\Models\SupportCapability;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\WeeklyRetentionCheck;
use App\Models\WeeklyRetentionReminder;
use Illuminate\Support\Facades\DB;

final class AttendanceFollowup
{
    public static function syncAfterRegisterSave(TrainingSession $session, User $actor): void
    {
        $roster = RegisterFollowup::roster($session);
        if (! $roster['shape'] || $roster['ids'] === []) {
            return;
        }

        $apprentices = Apprentice::whereIn('id', $roster['ids'])->orderBy('id')->get()->keyBy('id');
        if ($apprentices->isEmpty()) {
            return;
        }

        $marks = $session->marks()->whereIn('apprentice_id', $apprentices->keys()->all())->get()->keyBy('apprentice_id');
        $ledgers = AttendanceLedger::forIds($apprentices->keys()->all(), false);
        $monday = WeeklyRetention::monday()->toDateString();

        $retentionCapUserIds = SupportCapability::whereIn('duty', ['retention', 'member', 'lead'])->pluck('user_id')->all();
        $retentionUsers = User::where('active', true)
            ->where(function ($q) use ($retentionCapUserIds): void {
                $q->whereIn('role', ['inclusion_lead', 'inclusion_member']);
                if ($retentionCapUserIds !== []) {
                    $q->orWhereIn('id', $retentionCapUserIds);
                }
            })
            ->orderBy('id')
            ->get();

        foreach ($apprentices as $apprentice) {
            $mark = $marks->get($apprentice->id);
            if (! $mark || ! in_array($mark->code, ['A', 'W', 'S'], true)) {
                continue;
            }

            $rows = $ledgers[$apprentice->id]['rows'] ?? [];
            $consecutiveMissed = AttendanceMath::consecutiveMissedDays($rows);
            $keptAtWork = AttendanceMath::repeatedKeptAtWork($rows);

            if ($consecutiveMissed === [] && $keptAtWork < 2) {
                continue;
            }

            $reasons = [];
            if ($consecutiveMissed !== []) {
                $dates = array_column($consecutiveMissed, 'date');
                $reasons[] = 'Two consecutive missed training days ('.implode(' and ', $dates).')';
            }
            if ($keptAtWork >= 2) {
                $reasons[] = 'Repeated Kept at work entries ('.$keptAtWork.' sessions)';
            }
            $reasonText = implode('; ', $reasons);

            DB::transaction(function () use ($apprentice, $actor, $monday, $consecutiveMissed, $keptAtWork, $reasonText, $retentionUsers): void {
                $openAction = RolReviewAction::where('apprentice_id', $apprentice->id)
                    ->where('status', RolReviewAction::STATUS_OPEN)
                    ->lockForUpdate()
                    ->first();

                if ($openAction) {
                    $history = is_array($openAction->history) ? $openAction->history : [];
                    $history[] = [
                        'event' => 'attendance_followup_reused',
                        'at' => now()->toIso8601String(),
                        'by' => $actor->id,
                        'reason' => $reasonText,
                    ];
                    $openAction->trigger_reason = $reasonText;
                    $openAction->last_triggered_at = now();
                    $openAction->version++;
                    $openAction->history = $history;
                    $openAction->save();
                } else {
                    RolReviewAction::create([
                        'apprentice_id' => $apprentice->id,
                        'concern_key' => 'attendance_followup',
                        'status' => RolReviewAction::STATUS_OPEN,
                        'priority' => RolReviewAction::PRIORITY_HIGH,
                        'trigger_reason' => $reasonText,
                        'opened_at' => now(),
                        'last_triggered_at' => now(),
                        'version' => 1,
                        'history' => [[
                            'event' => 'attendance_followup_opened',
                            'at' => now()->toIso8601String(),
                            'by' => $actor->id,
                            'reason' => $reasonText,
                        ]],
                    ]);
                }

                $check = WeeklyRetentionCheck::where('apprentice_id', $apprentice->id)
                    ->where('week_of', $monday)
                    ->lockForUpdate()
                    ->first();

                $evidence = is_array($check?->evidence) ? $check->evidence : [];
                $evidence['attendance'] = $consecutiveMissed ?: ($evidence['attendance'] ?? []);
                $evidence['kept_at_work_count'] = $keptAtWork;
                $evidence['checks'] = array_values(array_unique([...($evidence['checks'] ?? []), $reasonText]));

                if ($check) {
                    $check->evidence = $evidence;
                    $check->save();
                } else {
                    $check = WeeklyRetentionCheck::create([
                        'apprentice_id' => $apprentice->id,
                        'week_of' => $monday,
                        'evidence' => $evidence,
                    ]);
                }

                // Notify assigned Tutor and authorised Retention team members idempotently
                $recipientIds = [];
                if ($apprentice->tutor_id) {
                    $tutor = User::whereKey($apprentice->tutor_id)->where('active', true)->first();
                    if ($tutor && LearningAccess::tutor($tutor, $apprentice)) {
                        $recipientIds[$tutor->id] = $tutor->id;
                    }
                }
                foreach ($retentionUsers as $retUser) {
                    if (SupportAccess::hasRetention($retUser, $apprentice)) {
                        $recipientIds[$retUser->id] = $retUser->id;
                    }
                }

                foreach ($recipientIds as $uid) {
                    $check->reminders()->firstOrCreate(['user_id' => $uid]);
                }
            });
        }
    }
}
