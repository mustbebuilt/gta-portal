<?php

namespace App\Support;

use App\Models\AttendanceMark;
use App\Models\ExtraTraining;
use Illuminate\Support\Facades\DB;

class AttendanceLedger
{
    private const ROSTER_CHECK = 'Attendance totals are unavailable until an administrator checks the apprentice lists on the saved registers.';

    /** A damaged roster holds attendance only. Other reports retain the stricter ledger behaviour. */
    public static function reportPeriod(array $ids, string $from, string $to): ?array
    {
        try {
            return self::forIds($ids, false, $from, $to);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            if ($error->getStatusCode() !== 422 || $error->getMessage() !== self::ROSTER_CHECK) {
                throw $error;
            }

            return null;
        }
    }

    public static function forIds(array $ids, bool $includeOtj = true, ?string $from = null, ?string $through = null, ?string $code = null): array
    {
        if (! $ids) {
            return [];
        }
        $rows = array_fill_keys($ids, []);
        $allowed = array_flip($ids);
        $nowLocal = now(config('app.timezone'))->format('Y-m-d H:i:s');
        $throughDate = $through ?? today()->toDateString();

        $sessionQuery = DB::table('training_sessions')
            ->whereDate('session_date', '<=', $throughDate)
            ->when($from, fn ($query) => $query->whereDate('session_date', '>=', $from))
            ->when($code, fn ($query) => $query->whereIn('id', DB::table('attendance_marks')
                ->whereIn('apprentice_id', $ids)
                ->where('code', $code)
                ->select('training_session_id')))
            ->orderBy('id')
            ->select(['id', 'name', 'session_date', 'end_time', 'state', 'members', 'delivered_learning']);

        $endedSessions = [];
        $endedIds = [];
        foreach ($sessionQuery->get() as $s) {
            $dateStr = substr((string) $s->session_date, 0, 10);
            $endTime = strlen((string) $s->end_time) === 5 ? $s->end_time.':00' : (string) $s->end_time;
            if ($dateStr.' '.$endTime > $nowLocal) {
                continue;
            }
            $raw = is_string($s->members) ? json_decode($s->members, true) : $s->members;
            $shape = is_array($raw) && array_is_list($raw);
            $memberIds = [];
            $seen = [];
            $duplicates = false;
            if ($shape) {
                foreach ($raw as $member) {
                    if ((! is_int($member) && ! (is_string($member) && ctype_digit($member))) || (int) $member < 1 || (is_string($member) && (string) (int) $member !== ltrim($member, '0'))) {
                        $shape = false;
                        break;
                    }
                    $mid = (int) $member;
                    if (isset($seen[$mid])) {
                        $duplicates = true;
                    }
                    $seen[$mid] = true;
                    $memberIds[] = $mid;
                }
            }
            abort_unless($shape && ! $duplicates, 422, self::ROSTER_CHECK);

            $matched = [];
            foreach ($memberIds as $mid) {
                if (isset($allowed[$mid])) {
                    $matched[] = $mid;
                }
            }
            if ($matched === []) {
                continue;
            }

            $endedSessions[] = [
                'id' => (int) $s->id,
                'name' => $s->name,
                'date' => $dateStr,
                'cancelled' => $s->state === 'Cancelled',
                'delivered' => $s->delivered_learning,
                'matched' => $matched,
            ];
            $endedIds[] = (int) $s->id;
        }

        $marksBySession = [];
        foreach (array_chunk($endedIds, 300) as $chunk) {
            $marks = DB::table('attendance_marks')
                ->whereIn('training_session_id', $chunk)
                ->whereIn('apprentice_id', $ids)
                ->get(['training_session_id', 'apprentice_id', 'code', 'otj_confirmed', 'otj_decision', 'otj_minutes']);
            foreach ($marks as $m) {
                $marksBySession[(int) $m->training_session_id][(int) $m->apprentice_id] = $m;
            }
        }

        foreach ($endedSessions as $s) {
            $sessionMarks = $marksBySession[$s['id']] ?? [];
            foreach ($s['matched'] as $mid) {
                $m = $sessionMarks[$mid] ?? null;
                $mCode = $m?->code;
                if ($code && $mCode !== $code) {
                    continue;
                }
                $rows[$mid][] = [
                    'id' => $s['id'],
                    'name' => $s['name'],
                    'date' => $s['date'],
                    'code' => $mCode,
                    'minutes' => $s['cancelled'] ? 0 : (($m && (bool) $m->otj_confirmed) ? (int) $m->otj_minutes : null),
                    'otj_decision' => $m?->otj_decision,
                    'cancelled' => $s['cancelled'],
                    'delivered' => $s['delivered'],
                ];
            }
        }

        $extras = ExtraTraining::whereIn('apprentice_id', $ids)->whereNull('withdrawn_at')->whereNotNull('approval')->get()->filter(fn ($e) => $e->occurred())->groupBy('apprentice_id');
        $historicalMinutes = [];
        if ($includeOtj) {
            $people = \App\Models\Apprentice::whereIn('id', $ids)->get();
            ReportRead85::run($people, function () use ($people, &$historicalMinutes): void {
                foreach ($people as $person) {
                    $historicalMinutes[$person->id] = array_sum(array_column(HistoricalOtj::ledger($person), 'minutes'));
                }
            });
        }
        $out = [];
        foreach ($rows as $id => $v) {
            usort($v, fn ($a, $b) => strcmp($a['date'], $b['date']));
            $report = AttendanceMath::report($v);
            $out[$id] = ['rows' => $v, 'report' => $report, 'extraMinutes' => $extras->get($id, collect())->sum('minutes'), 'historicalMinutes' => $includeOtj ? ($historicalMinutes[$id] ?? 0) : null];
        }

        return $out;
    }
}
