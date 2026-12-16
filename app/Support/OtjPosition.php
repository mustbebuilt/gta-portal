<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ExtraTraining;
use App\Models\RegisterTrainingRecord;
use App\Models\TrainingSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class OtjPosition
{
    private static function deliveredSubjectsSummary(TrainingSession $session, ?RegisterTrainingRecord $trainingRecord): ?string
    {
        return RegisterTraining::sessionSummary($session, $trainingRecord)['subjects_label'];
    }

    public static function forApprentice(Apprentice $a, ?string $asOfDate = null): array
    {
        $todayStr = today(config('app.timezone'))->toDateString();
        $effectiveDate = $asOfDate ?? $todayStr;
        $memoKey = $asOfDate !== null ? 'otj_sessions_v1:'.$asOfDate : 'otj_sessions_v1';
        $frameIds = ReportRead85::ids();
        if ($frameIds !== null && in_array($a->id, $frameIds, true)) {
            $batched = ReportRead85::remember($memoKey, function () use ($frameIds, $asOfDate, $todayStr): array {
                $allowed = array_flip($frameIds);
                $byApprentice = [];
                foreach ($frameIds as $id) {
                    $byApprentice[$id] = ['rows' => [], 'pending' => 0, 'invalid' => 0];
                }
                $nowLocal = now(config('app.timezone'))->format('Y-m-d H:i:s');
                $sessions = DB::table('training_sessions')
                    ->orderBy('session_date')
                    ->orderBy('id')
                    ->get(['id', 'name', 'session_date', 'end_time', 'state', 'members', 'version']);

                $endedRows = [];
                $endedIds = [];
                foreach ($sessions as $s) {
                    $dateStr = substr((string) $s->session_date, 0, 10);
                    $endTime = strlen((string) $s->end_time) === 5 ? $s->end_time.':00' : (string) $s->end_time;
                    if ($asOfDate !== null) {
                        if ($dateStr > $asOfDate) {
                            continue;
                        }
                        if ($asOfDate >= $todayStr && $dateStr.' '.$endTime > $nowLocal) {
                            continue;
                        }
                    } elseif ($dateStr.' '.$endTime > $nowLocal) {
                        continue;
                    }
                    $raw = is_string($s->members) ? json_decode($s->members, true) : $s->members;
                    if (! is_array($raw)) {
                        continue;
                    }
                    $matchedIds = [];
                    $shapeOk = array_is_list($raw);
                    $seen = [];
                    $duplicates = false;
                    foreach ($raw as $member) {
                        if (is_int($member) && $member > 0) {
                            $mid = $member;
                        } elseif (is_string($member) && ctype_digit($member) && (int) $member > 0) {
                            $mid = (int) $member;
                        } else {
                            $shapeOk = false;
                            continue;
                        }
                        if (isset($seen[$mid])) {
                            $duplicates = true;
                        }
                        $seen[$mid] = true;
                        if (isset($allowed[$mid])) {
                            $matchedIds[$mid] = true;
                        }
                    }
                    if (! $matchedIds) {
                        continue;
                    }
                    if (! $shapeOk || $duplicates) {
                        foreach (array_keys($matchedIds) as $aid) {
                            $byApprentice[$aid]['invalid']++;
                        }
                        continue;
                    }
                    $endedIds[] = (int) $s->id;
                    $endedRows[] = [$s, $dateStr, array_keys($matchedIds)];
                }

                $marksMap = [];
                if ($endedIds !== []) {
                    foreach (array_chunk($endedIds, 500) as $idChunk) {
                        $marks = DB::table('attendance_marks')
                            ->whereIn('training_session_id', $idChunk)
                            ->whereIn('apprentice_id', $frameIds)
                            ->get(['training_session_id', 'apprentice_id', 'code', 'otj_confirmed', 'otj_decision', 'otj_minutes']);
                        foreach ($marks as $m) {
                            $marksMap[(int) $m->training_session_id][(int) $m->apprentice_id] = $m;
                        }
                    }
                }

                foreach ($endedRows as [$s, $dateStr, $matchedIds]) {
                    $sid = (int) $s->id;
                    $sessionMarks = $marksMap[$sid] ?? [];
                    foreach ($matchedIds as $aid) {
                        $mark = $sessionMarks[$aid] ?? null;
                        $minutes = 0;
                        $state = 'Excluded';
                        if ($s->state === 'Cancelled') {
                            $state = 'Cancelled';
                        } elseif (! $mark || ! $mark->code) {
                            $state = 'Register not marked';
                            $byApprentice[$aid]['pending']++;
                        } elseif (in_array($mark->code, ['O', 'T'], true)) {
                            if (($mark->otj_decision ?? null) === 'explicit_none') {
                                $minutes = 0;
                                $state = 'No eligible OTJ';
                            } elseif (! $mark->otj_confirmed) {
                                $state = 'OTJ not confirmed';
                                $byApprentice[$aid]['pending']++;
                            } elseif ($mark->otj_minutes === null || (int) $mark->otj_minutes < 0) {
                                $state = 'Minutes need checking';
                                $byApprentice[$aid]['invalid']++;
                            } else {
                                $minutes = (int) $mark->otj_minutes;
                                $state = 'Confirmed';
                            }
                        }
                        $byApprentice[$aid]['rows'][] = ['kind' => 'session', 'id' => $sid, 'date' => $dateStr, 'title' => $s->name, 'minutes' => $minutes, 'state' => $state, 'code' => $mark?->code, 'source_version' => (int) $s->version];
                    }
                }

                return $byApprentice;
            });
            $rows = $batched[$a->id]['rows'] ?? [];
            $pending = $batched[$a->id]['pending'] ?? 0;
            $invalid = $batched[$a->id]['invalid'] ?? 0;
        } else {
            $rows = [];
            $pending = 0;
            $invalid = 0;
            $sessions = TrainingSession::with(['marks' => fn ($q) => $q->where('apprentice_id', $a->id)])->where(fn ($query) => $query->whereJsonContains('members', $a->id)->orWhereJsonContains('members', (string) $a->id))->orderBy('session_date')->orderBy('id')->get();
            $trainingRecords = $sessions->isEmpty()
                ? collect()
                : RegisterTrainingRecord::whereIn('training_session_id', $sessions->pluck('id')->all())->get()->keyBy('training_session_id');
            foreach ($sessions as $s) {
                $sessionDateStr = $s->session_date->toDateString();
                if ($asOfDate !== null) {
                    if ($sessionDateStr > $asOfDate) {
                        continue;
                    }
                    if ($asOfDate >= $todayStr && ! $s->ended()) {
                        continue;
                    }
                } elseif (! $s->ended()) {
                    continue;
                }
                $roster = RegisterFollowup::roster($s);
                if (! $roster['shape'] || $roster['duplicates']) {
                    $invalid++;

                    continue;
                }
                $mark = $s->marks->first();
                $minutes = 0;
                $state = 'Excluded';
                if ($s->state === 'Cancelled') {
                    $state = 'Cancelled';
                } elseif (! $mark || ! $mark->code) {
                    $state = 'Register not marked';
                    $pending++;
                } elseif (in_array($mark->code, ['O', 'T'], true)) {
                    if (($mark->otj_decision ?? null) === 'explicit_none') {
                        $minutes = 0;
                        $state = 'No eligible OTJ';
                    } elseif (! $mark->otj_confirmed) {
                        $state = 'OTJ not confirmed';
                        $pending++;
                    } elseif ($mark->otj_minutes === null || $mark->otj_minutes < 0) {
                        $state = 'Minutes need checking';
                        $invalid++;
                    } else {
                        $minutes = (int) $mark->otj_minutes;
                        $state = 'Confirmed';
                    }
                }
                $deliveredSubjects = self::deliveredSubjectsSummary($s, $trainingRecords->get($s->id));
                $subjectsMissing = $state === 'Confirmed' && $deliveredSubjects === null;
                $rows[] = ['kind' => 'session', 'id' => $s->id, 'date' => $s->session_date->toDateString(), 'title' => $s->name, 'minutes' => $minutes, 'state' => $state, 'code' => $mark?->code, 'source_version' => $s->version, 'delivered_subjects' => $deliveredSubjects, 'subjects_missing' => $subjectsMissing];
            }
        }
        foreach (ReportRead85::rows(ExtraTraining::class, $a->id, fn () => ExtraTraining::where('apprentice_id', $a->id)->orderBy('training_date')->orderBy('id')->get())->sortBy(fn ($row) => [$row->training_date->toDateString(), $row->id]) as $e) {
            $extraDateStr = $e->training_date->toDateString();
            if ($asOfDate !== null) {
                if ($extraDateStr > $asOfDate) {
                    continue;
                }
                if ($asOfDate >= $todayStr && ! $e->occurred()) {
                    continue;
                }
            } elseif (! $e->occurred()) {
                continue;
            }
            $included = ! $e->withdrawn_at && $e->approval && $e->minutes > 0;
            $state = $e->withdrawn_at ? 'Withdrawn' : ($included ? 'Approved extra training' : 'Awaiting approval / check');
            if (! $included && ! $e->withdrawn_at) {
                $pending++;
            }
            $rows[] = ['kind' => 'extra', 'id' => $e->id, 'date' => $extraDateStr, 'title' => $e->topic, 'minutes' => $included ? (int) $e->minutes : 0, 'state' => $state, 'code' => null, 'source_version' => $e->version];
        }
        $historical = HistoricalOtj::ledger($a);
        if ($asOfDate !== null) {
            $historical = array_values(array_filter($historical, fn ($r) => ($r['date'] ?? '') <= $asOfDate));
            $invalid += count(array_filter($historical, fn ($r) => $r['data_check']));
        } else {
            $invalid += count(array_filter($historical, fn ($r) => $r['data_check']));
        }
        $rows = [...$rows, ...$historical];
        usort($rows, fn ($x, $y) => [$x['date'], $x['kind'], $x['id']] <=> [$y['date'], $y['kind'], $y['id']]);
        $cumulative = 0;
        foreach ($rows as &$row) {
            $cumulative += $row['minutes'];
            $row['cumulative_minutes'] = $cumulative;
        }
        unset($row);
        $plan = DeliveryPlan::approved($a);
        $target = $plan && is_numeric($plan['details']['target_hours'] ?? null) ? (float) $plan['details']['target_hours'] : null;
        // No daily interpolation: planned hours become due only after a whole block has ended.
        $due = $plan ? array_sum(array_column(array_filter($plan['blocks'] ?? [], fn ($b) => ($b['number'] ?? 0) < 12 && ($b['end'] ?? '9999-12-31') < $effectiveDate), 'hours')) : null;
        $summary = ['captured_at' => now()->toIso8601String(), 'date' => $effectiveDate, 'session_minutes' => array_sum(array_column(array_filter($rows, fn ($r) => $r['kind'] === 'session'), 'minutes')), 'historical_minutes' => array_sum(array_column($historical, 'minutes')), 'extra_minutes' => array_sum(array_column(array_filter($rows, fn ($r) => $r['kind'] === 'extra'), 'minutes')), 'recorded_minutes' => $cumulative, 'pending_sources' => $pending, 'invalid_sources' => $invalid, 'target_hours' => $target, 'plan_hash' => $plan['hash'] ?? null, 'plan_source' => $plan['details']['source_ref'] ?? null, 'planned_due_hours' => $due, 'recorded_percent' => $target > 0 ? $cumulative / 60 / $target * 100 : null, 'loaded_record_gap_hours' => $due !== null ? max(0, $due - $cumulative / 60) : null, 'historical_completeness' => 'Not verified; loaded source records only', 'pace_basis' => 'Planned hours in blocks ending before '.$effectiveDate.'; no assumed daily distribution or historic target reconstruction'];

        $expected = self::progressiveHours($plan, $effectiveDate);
        $summary['has_source_records'] = $rows !== [];
        $summary['progressive_expected_hours'] = $expected;
        $summary['progressive_gap_hours'] = $expected === null ? null : round(max(0, $expected - $cumulative / 60), 2);
        $summary['progressive_basis'] = $asOfDate !== null
            ? 'Indicative pace by elapsed calendar days within each dated training block up to '.$effectiveDate.'.'
            : 'Indicative pace by elapsed calendar days within each dated training block. Includes time up to the start of today.';

        return ['summary' => $summary, 'rows' => $rows];
    }

    /** Common read-only headline for the register history, progress and OTJ ledger. */
    public static function headline(array $position): array
    {
        $validRecorded = ($position['summary']['invalid_sources'] ?? 0) === 0
            && isset($position['summary']['recorded_minutes']);

        return self::summaryHeadline($position['summary'], $validRecorded);
    }

    public static function summaryHeadline(array $summary, ?bool $hasRecords = null): array
    {
        // Valid zero hours (0 invalid sources) stay distinct from unavailable targets or invalid source rows.
        $hasValidRecorded = ($summary['invalid_sources'] ?? 0) === 0 && isset($summary['recorded_minutes']);
        $hasRecords ??= $summary['has_source_records'] ?? $hasValidRecorded;
        $recorded = ($hasValidRecorded && ($hasRecords || array_key_exists('recorded_minutes', $summary)))
            ? round($summary['recorded_minutes'] / 60, 2)
            : null;

        return [
            'recorded_hours' => $recorded,
            'expected_hours' => $summary['progressive_expected_hours'] ?? null,
            'gap_hours' => $recorded !== null ? ($summary['progressive_gap_hours'] ?? null) : null,
            'target_hours' => $summary['target_hours'] ?? null,
            'needs_check' => ($summary['pending_sources'] ?? 0) > 0 || ($summary['invalid_sources'] ?? 0) > 0,
        ];
    }

    public static function progressiveHours(?array $plan, string $date): ?float
    {
        if ($plan === null) {
            return null;
        }

        $asOf = CarbonImmutable::parse($date);
        $hours = 0.0;
        $scheduled = 0.0;
        foreach ($plan['blocks'] as $block) {
            if ($block['number'] >= 12) {
                continue;
            }
            if (! is_numeric($block['hours'] ?? null) || (float) $block['hours'] < 0) {
                return null;
            }
            $blockHours = (float) $block['hours'];
            if ($blockHours === 0.0) {
                continue;
            }
            if (! filled($block['start'] ?? null) || ! filled($block['end'] ?? null) || $block['end'] < $block['start']) {
                return null;
            }

            $start = CarbonImmutable::parse($block['start']);
            $end = CarbonImmutable::parse($block['end'])->addDay();
            $elapsed = $start->diffInDays($asOf, false);
            $fraction = min(1, max(0, $elapsed / $start->diffInDays($end)));
            $scheduled += $blockHours;
            $hours += $blockHours * $fraction;
        }

        if (! is_numeric($plan['details']['target_hours'] ?? null)
            || abs($scheduled - (float) $plan['details']['target_hours']) > 0.001) {
            return null;
        }

        return round($hours, 2);
    }
}
