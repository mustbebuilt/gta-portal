<?php

use App\Models\TrainingSession;
use Illuminate\Support\Facades\Artisan;

/*
 * Stage B OTJ history preview (strictly read-only under GTA Decision D1).
 * Only sessions whose latest submitted register event explicitly recorded
 * otj_basis === 'none' ("No eligible OTJ this session") qualify for Stage B.
 * Neither delivery/mark notes nor 0-minute values alone establish "No eligible OTJ".
 */
Artisan::command('gta:otj-stage-b-preview', function () {
    $submissionEvents = ['register_saved', 'attendance_saved', 'submitted', 'attendance_corrected'];

    $latestBasisFor = static function (TrainingSession $session) use ($submissionEvents): ?string {
        $latest = collect($session->history ?? [])
            ->filter(fn ($event) => is_array($event) && in_array($event['event'] ?? null, $submissionEvents, true))
            ->last();

        $basis = $latest['otj_basis'] ?? null;

        return is_string($basis) && $basis !== '' ? $basis : null;
    };

    $zeroOrNotesFlagFor = static function (TrainingSession $session, $mark): bool {
        if ($mark->otj_minutes === 0) {
            return true;
        }
        foreach ([$session->delivered_learning, $mark->comment] as $note) {
            if (is_string($note) && $note !== '' && str_contains(mb_strtolower($note), 'otj')) {
                return true;
            }
        }

        return false;
    };

    $sessions = TrainingSession::with([
        'marks' => fn ($q) => $q->whereIn('code', ['O', 'T'])
            ->where('otj_confirmed', false)
            ->whereNull('otj_decision'),
    ])
        ->where('state', '!=', 'Cancelled')
        ->whereHas('marks', fn ($q) => $q->whereIn('code', ['O', 'T'])
            ->where('otj_confirmed', false)
            ->whereNull('otj_decision'))
        ->orderBy('id')
        ->get();

    $eligibleSessions = [];
    $awaitingSessions = [];
    $eligibleMarksCount = 0;
    $awaitingMarksCount = 0;
    $excludedWithZeroHoursOrNotesCount = 0;

    $stageBChangesFor = static function (TrainingSession $session): array {
        $apprenticeRefs = \App\Models\Apprentice::whereIn('id', $session->marks->pluck('apprentice_id')->all())
            ->pluck('reference', 'id');

        return $session->marks->map(fn ($mark) => [
            'apprentice_id' => (int) $mark->apprentice_id,
            'apprentice_reference' => $apprenticeRefs->get($mark->apprentice_id),
            'code' => $mark->code,
            'before' => [
                'otj_confirmed' => (bool) $mark->otj_confirmed,
                'otj_decision' => $mark->otj_decision,
                'otj_minutes' => $mark->otj_minutes,
                'ledger_state' => 'OTJ not confirmed',
                'pending_source_delta' => 1,
            ],
            'proposed_after' => [
                'otj_confirmed' => false,
                'otj_decision' => 'explicit_none',
                'otj_minutes' => 0,
                'ledger_state' => 'No eligible OTJ',
                'pending_source_delta' => 0,
                'recorded_minutes_change' => 0,
            ],
        ])->values()->all();
    };

    foreach ($sessions as $session) {
        if (! $session->ended() || $session->marks->isEmpty()) {
            continue;
        }

        $basis = $latestBasisFor($session);
        $markCount = $session->marks->count();
        $entry = [
            'session_id' => (int) $session->id,
            'session_date' => $session->session_date?->toDateString(),
            'latest_otj_basis' => $basis,
            'attended_unconfirmed_count' => $markCount,
        ];

        if ($basis === 'none') {
            $entry['stage_b_change_preview'] = $stageBChangesFor($session);
            $eligibleSessions[] = $entry;
            $eligibleMarksCount += $markCount;
        } else {
            $zeroOrNotes = $session->marks->filter(fn ($m) => $zeroOrNotesFlagFor($session, $m))->count();
            $entry['zero_hours_or_notes_count'] = $zeroOrNotes;
            $awaitingSessions[] = $entry;
            $awaitingMarksCount += $markCount;
            $excludedWithZeroHoursOrNotesCount += $zeroOrNotes;
        }
    }

    $r1309 = TrainingSession::with([
        'marks' => fn ($q) => $q->whereIn('code', ['O', 'T'])
            ->where('otj_confirmed', false)
            ->whereNull('otj_decision'),
    ])->find(1309);

    if (! $r1309) {
        $register1309 = ['exists' => false];
    } else {
        $r1309Basis = $latestBasisFor($r1309);
        $r1309Count = $r1309->state === 'Cancelled' || ! $r1309->ended() ? 0 : $r1309->marks->count();
        $r1309Eligible = $r1309Basis === 'none' && $r1309Count > 0;
        $r1309ZeroOrNotes = $r1309Count > 0
            ? $r1309->marks->filter(fn ($m) => $zeroOrNotesFlagFor($r1309, $m))->count()
            : 0;

        $register1309 = [
            'exists' => true,
            'session_id' => 1309,
            'session_date' => $r1309->session_date?->toDateString(),
            'state' => $r1309->state,
            'latest_otj_basis' => $r1309Basis,
            'attended_unconfirmed_count' => $r1309Count,
            'zero_hours_or_notes_count' => $r1309ZeroOrNotes,
            'status' => $r1309Eligible ? 'eligible_explicit_none' : 'unchanged_awaiting_confirmation',
            'stage_b_change_preview' => $r1309Eligible ? $stageBChangesFor($r1309) : [],
        ];
    }

    $payload = [
        'mode' => 'preview_read_only',
        'writes_performed' => false,
        'decision_rule' => 'D1: Stage B requires explicit otj_basis === "none"; neither notes nor zero minutes establish No eligible OTJ.',
        'summary' => [
            'eligible_sessions_count' => count($eligibleSessions),
            'eligible_marks_count' => $eligibleMarksCount,
            'awaiting_confirmation_sessions_count' => count($awaitingSessions),
            'awaiting_confirmation_marks_count' => $awaitingMarksCount,
            'excluded_with_zero_hours_or_notes_count' => $excludedWithZeroHoursOrNotesCount,
        ],
        'register_1309' => $register1309,
        'eligible_sessions' => $eligibleSessions,
        'awaiting_confirmation_sessions' => $awaitingSessions,
    ];

    $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    return 0;
})->purpose('Read-only Stage B OTJ history preview under GTA Decision D1 (leaves Register 1309 unchanged)');
