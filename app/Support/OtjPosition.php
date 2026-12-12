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
        $parts = [];
        $details = is_array($trainingRecord?->details) ? $trainingRecord->details : [];
        $items = is_array($details['items'] ?? null) ? $details['items'] : [];
        $sowSubject = trim((string) ($details['scheme_of_work']['subject'] ?? ''));
        $sowWeekId = (string) ($details['scheme_of_work']['week_id'] ?? '');
        // WS-01: the selected scheme-of-work week is usually also saved as a delivered vocational
        // item ("Block 1 · Week 1 · FS01 — …"). Show that subject once, using the fuller item label.
        $weekAlsoDelivered = $sowSubject !== '' && collect($items)->contains(function ($item) use ($sowSubject, $sowWeekId): bool {
            if ($sowWeekId !== '' && (string) ($item['subjectId'] ?? '') === $sowWeekId) {
                return true;
            }
            $label = trim((string) ($item['label'] ?? $item['topic'] ?? $item['title'] ?? ''));

            return $label === $sowSubject || preg_match('/·\s*'.preg_quote($sowSubject, '/').'(\s*—|\s*$)/u', $label) === 1;
        });
        if ($sowSubject !== '' && ! $weekAlsoDelivered) {
            $parts[] = $sowSubject;
        }
        foreach ($items as $item) {
            $label = trim((string) ($item['label'] ?? $item['topic'] ?? $item['title'] ?? ''));
            if ($label !== '' && ! in_array($label, $parts, true)) {
                $parts[] = $label;
            }
        }
        if ($parts !== []) {
            return implode('; ', $parts);
        }
        $legacy = trim((string) ($session->delivered_learning ?? ''));

        return $legacy !== '' ? $legacy : null;
    }

    public static function forApprentice(Apprentice $a): array
    {
        $frameIds = ReportRead85::ids();
        if ($frameIds !== null && in_array($a->id, $frameIds, true)) {
            $batched = ReportRead85::remember('otj_sessions_v1', function () use ($frameIds): array {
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
                    if ($dateStr.' '.$endTime > $nowLocal) {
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
                            ->get(['training_session_id', 'apprentice_id', 'code', 'otj_confirmed', 'otj_minutes']);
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
                            if (! $mark->otj_confirmed) {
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
                if (! $s->ended()) {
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
                    if (! $mark->otj_confirmed) {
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
            if (! $e->occurred()) {
                continue;
            }
            $included = ! $e->withdrawn_at && $e->approval && $e->minutes > 0;
            $state = $e->withdrawn_at ? 'Withdrawn' : ($included ? 'Approved extra training' : 'Awaiting approval / check');
            if (! $included && ! $e->withdrawn_at) {
                $pending++;
            }
            $rows[] = ['kind' => 'extra', 'id' => $e->id, 'date' => $e->training_date->toDateString(), 'title' => $e->topic, 'minutes' => $included ? (int) $e->minutes : 0, 'state' => $state, 'code' => null, 'source_version' => $e->version];
        }
        $historical = HistoricalOtj::ledger($a);
        $invalid += count(array_filter($historical, fn ($r) => $r['data_check']));
        $rows = [...$rows, ...$historical];
        usort($rows, fn ($x, $y) => [$x['date'], $x['kind'], $x['id']] <=> [$y['date'], $y['kind'], $y['id']]);
        $cumulative = 0;
        foreach ($rows as &$row) {
            $cumulative += $row['minutes'];
            $row['cumulative_minutes'] = $cumulative;
        }
        unset($row);
        $plan = DeliveryPlan::approved($a);
        $target = $plan ? (float) $plan['details']['target_hours'] : null;
        // No daily interpolation: planned hours become due only after a whole block has ended.
        $due = $plan ? array_sum(array_column(array_filter($plan['blocks'], fn ($b) => $b['number'] < 12 && $b['end'] < today()->toDateString()), 'hours')) : null;
        $summary = ['captured_at' => now()->toIso8601String(), 'date' => today()->toDateString(), 'session_minutes' => array_sum(array_column(array_filter($rows, fn ($r) => $r['kind'] === 'session'), 'minutes')), 'historical_minutes' => array_sum(array_column($historical, 'minutes')), 'extra_minutes' => array_sum(array_column(array_filter($rows, fn ($r) => $r['kind'] === 'extra'), 'minutes')), 'recorded_minutes' => $cumulative, 'pending_sources' => $pending, 'invalid_sources' => $invalid, 'target_hours' => $target, 'plan_hash' => $plan['hash'] ?? null, 'plan_source' => $plan['details']['source_ref'] ?? null, 'planned_due_hours' => $due, 'recorded_percent' => $target > 0 ? $cumulative / 60 / $target * 100 : null, 'loaded_record_gap_hours' => $due !== null ? max(0, $due - $cumulative / 60) : null, 'historical_completeness' => 'Not verified; loaded source records only', 'pace_basis' => 'Planned hours in blocks ending before today; no assumed daily distribution or historic target reconstruction'];

        $expected = self::progressiveHours($plan, today()->toDateString());
        $summary['has_source_records'] = $rows !== [];
        $summary['progressive_expected_hours'] = $expected;
        $summary['progressive_gap_hours'] = $expected === null ? null : round(max(0, $expected - $cumulative / 60), 2);
        $summary['progressive_basis'] = 'Indicative pace by elapsed calendar days within each dated training block. Includes time up to the start of today.';

        return ['summary' => $summary, 'rows' => $rows];
    }

    /** Common read-only headline for the register history, progress and OTJ ledger. */
    public static function headline(array $position): array
    {
        return self::summaryHeadline($position['summary'], $position['rows'] !== []);
    }

    public static function summaryHeadline(array $summary, ?bool $hasRecords = null): array
    {
        // Older frozen review snapshots already displayed their saved subtotal.
        $hasRecords ??= $summary['has_source_records'] ?? isset($summary['recorded_minutes']);

        return [
            'recorded_hours' => $hasRecords ? round($summary['recorded_minutes'] / 60, 2) : null,
            'expected_hours' => $summary['progressive_expected_hours'] ?? null,
            'gap_hours' => $hasRecords ? ($summary['progressive_gap_hours'] ?? null) : null,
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
