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

/*
 * Stage B single-record apply command under GTA Decision D2 (16 Dec 2026):
 * Strictly scoped to Register 1309 and Apprentice 261 only, guarded by explicit
 * otj_basis === 'none' verification, preview-only unless --confirm is passed, and idempotent.
 */
Artisan::command('gta:otj-stage-b-apply {--session=1309} {--apprentice=261} {--operator=} {--confirm}', function () {
    $sessionId = (int) $this->option('session');
    $apprenticeId = (int) $this->option('apprentice');
    $operator = trim((string) $this->option('operator'));
    $confirm = (bool) $this->option('confirm');

    if ($sessionId !== 1309 || $apprenticeId !== 261) {
        $this->error('D2 authorises Stage B application ONLY for session 1309 and apprentice 261.');

        return 1;
    }

    if ($confirm && $operator === '') {
        $this->error('Provide a non-empty --operator="..." audit name when using --confirm.');

        return 1;
    }

    $submissionEvents = ['register_saved', 'attendance_saved', 'submitted', 'attendance_corrected'];
    $latestBasisFor = static function (TrainingSession $session) use ($submissionEvents): ?string {
        $latest = collect($session->history ?? [])
            ->filter(fn ($event) => is_array($event) && in_array($event['event'] ?? null, $submissionEvents, true))
            ->last();

        $basis = $latest['otj_basis'] ?? null;

        return is_string($basis) && $basis !== '' ? $basis : null;
    };

    $checkedAtUk = now('Europe/London')->format('Y-m-d H:i:s T');

    if (! $confirm) {
        $session = TrainingSession::with(['marks' => fn ($q) => $q->where('apprentice_id', $apprenticeId)])->find($sessionId);
        $mark = $session?->marks?->first();
        $basis = $session ? $latestBasisFor($session) : null;
        $alreadyApplied = $mark && $mark->otj_decision === 'explicit_none' && ! $mark->otj_confirmed && (int) $mark->otj_minutes === 0;
        $eligible = $session && $session->state !== 'Cancelled' && $session->ended()
            && $basis === 'none'
            && $mark && in_array($mark->code, ['O', 'T'], true)
            && ! $mark->otj_confirmed && $mark->otj_decision === null;

        $this->line(json_encode([
            'mode' => 'preview_only_pass_confirm_to_apply',
            'writes_performed' => false,
            'checked_at_uk' => $checkedAtUk,
            'session_id' => $sessionId,
            'apprentice_id' => $apprenticeId,
            'latest_otj_basis' => $basis,
            'eligible' => (bool) $eligible,
            'already_applied' => (bool) $alreadyApplied,
            'mark' => $mark ? [
                'code' => $mark->code,
                'otj_confirmed' => (bool) $mark->otj_confirmed,
                'otj_decision' => $mark->otj_decision,
                'otj_minutes' => $mark->otj_minutes,
            ] : null,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return 0;
    }

    try {
        $result = \Illuminate\Support\Facades\DB::transaction(function () use ($sessionId, $apprenticeId, $operator, $latestBasisFor): array {
            $session = TrainingSession::whereKey($sessionId)->lockForUpdate()->first();
            if (! $session) {
                return ['error' => 'Register session 1309 not found.'];
            }
            if ($session->state === 'Cancelled' || ! $session->ended()) {
                return ['error' => 'Register session 1309 must be non-cancelled and ended before Stage B can run.'];
            }

            $basis = $latestBasisFor($session);
            $mark = \App\Models\AttendanceMark::where('training_session_id', $session->id)
                ->where('apprentice_id', $apprenticeId)
                ->lockForUpdate()
                ->first();

            if (! $mark || ! in_array($mark->code, ['O', 'T'], true)) {
                return ['error' => 'Expected an attended O/T mark for apprentice 261 on register 1309.'];
            }

            if ($mark->otj_decision === 'explicit_none' && ! $mark->otj_confirmed && (int) $mark->otj_minutes === 0) {
                $existingAudit = collect($session->history ?? [])
                    ->filter(fn ($e) => is_array($e) && ($e['event'] ?? null) === 'stage_b_d2_explicit_none_applied')
                    ->last();

                return [
                    'mode' => 'apply',
                    'status' => 'already_applied',
                    'writes_performed' => false,
                    'checked_at_uk' => now('Europe/London')->format('Y-m-d H:i:s T'),
                    'session_id' => $sessionId,
                    'apprentice_id' => $apprenticeId,
                    'latest_otj_basis' => $basis,
                    'mark' => [
                        'code' => $mark->code,
                        'otj_confirmed' => (bool) $mark->otj_confirmed,
                        'otj_decision' => $mark->otj_decision,
                        'otj_minutes' => $mark->otj_minutes,
                    ],
                    'prior_audit' => $existingAudit,
                ];
            }

            if ($basis !== 'none' || $mark->otj_confirmed || $mark->otj_decision !== null) {
                return [
                    'error' => 'Safety guard: register 1309 / apprentice 261 no longer matches the approved D2 preview (otj_basis must be "none", otj_confirmed=false, otj_decision=null). Stopping without writes.',
                    'latest_otj_basis' => $basis,
                    'otj_confirmed' => (bool) $mark->otj_confirmed,
                    'otj_decision' => $mark->otj_decision,
                ];
            }

            $before = [
                'code' => $mark->code,
                'otj_confirmed' => (bool) $mark->otj_confirmed,
                'otj_decision' => $mark->otj_decision,
                'otj_minutes' => $mark->otj_minutes,
                'ledger_state' => 'OTJ not confirmed',
                'session_version' => (int) $session->version,
            ];

            $mark->otj_confirmed = false;
            $mark->otj_decision = 'explicit_none';
            $mark->otj_minutes = 0;
            $mark->save();

            $appliedAtUtc = now();
            $appliedAtUk = $appliedAtUtc->clone()->timezone('Europe/London')->format('Y-m-d H:i:s T');
            $rollbackRef = 'd2-stage-b-s'.$session->id.'-a'.$apprenticeId.'-v'.((int) $session->version + 1);

            $after = [
                'code' => $mark->code,
                'otj_confirmed' => (bool) $mark->otj_confirmed,
                'otj_decision' => $mark->otj_decision,
                'otj_minutes' => (int) $mark->otj_minutes,
                'ledger_state' => 'No eligible OTJ',
                'session_version' => (int) $session->version + 1,
            ];

            $actorId = \App\Models\User::where('active', true)
                ->whereIn('role', ['admin', 'ceo'])
                ->orderBy('id')
                ->value('id') ?? $session->created_by;

            $auditEntry = [
                'event' => 'stage_b_d2_explicit_none_applied',
                'decision' => 'D2',
                'by' => $actorId,
                'operator' => $operator,
                'applied_at_uk' => $appliedAtUk,
                'at' => $appliedAtUtc->toIso8601String(),
                'apprentice_id' => $apprenticeId,
                'latest_otj_basis' => $basis,
                'rollback_reference' => $rollbackRef,
                'before' => $before,
                'after' => $after,
            ];

            $history = is_array($session->history) ? $session->history : [];
            $history[] = $auditEntry;
            $session->history = $history;
            $session->version = (int) $session->version + 1;
            $session->save();

            if ($actorId && \Illuminate\Support\Facades\Schema::hasTable('learning_events')) {
                \Illuminate\Support\Facades\DB::table('learning_events')->insert([
                    'user_id' => $actorId,
                    'apprentice_id' => $apprenticeId,
                    'kind' => 'session',
                    'record_id' => $session->id,
                    'event' => 'stage_b_d2_explicit_none_applied',
                    'created_at' => $appliedAtUtc,
                ]);
            }

            return [
                'mode' => 'apply',
                'status' => 'applied',
                'writes_performed' => true,
                'operator' => $operator,
                'applied_at_uk' => $appliedAtUk,
                'session_id' => $session->id,
                'apprentice_id' => $apprenticeId,
                'rollback_reference' => $rollbackRef,
                'before' => $before,
                'after' => $after,
                'audit_entry' => $auditEntry,
            ];
        }, 3);
    } catch (\Throwable $e) {
        $this->error($e->getMessage());

        return 1;
    }

    if (isset($result['error'])) {
        $this->error($result['error']);

        return 1;
    }

    $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    return 0;
})->purpose('Apply approved Stage B explicit_none decision for Register 1309 / Apprentice 261 only (GTA Decision D2)');
