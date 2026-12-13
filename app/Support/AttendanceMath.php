<?php

namespace App\Support;

use Carbon\Carbon;

class AttendanceMath
{
    public const CODES = ['O' => 'Attended', 'A' => 'Absent', 'H' => 'Approved Holiday', 'S' => 'Sickness', 'T' => 'GTA technical course', 'W' => 'Kept at work', 'E' => 'Awaiting EPA test or result', 'C' => 'GTA Closed', 'B' => 'Break in learning'];

    public static function time(string $s): int
    {
        $p = explode(':', $s);

        return (int) $p[0] * 60 + (int) $p[1];
    }

    public static function parts(string $arrival, string $departure, string $start, string $end, array $breaks): array
    {
        $a = max(self::time($arrival), self::time($start));
        $b = min(self::time($departure), self::time($end));
        if ($b <= $a) {
            return [];
        }$parts = [[$a, $b]];
        foreach ($breaks as $break) {
            $x = self::time($break['start']);
            $y = self::time($break['end']);
            $next = [];
            foreach ($parts as [$s,$e]) {
                if ($y <= $s || $x >= $e) {
                    $next[] = [$s, $e];
                } else {
                    if ($x > $s) {
                        $next[] = [$s, min($x, $e)];
                    }if ($y < $e) {
                        $next[] = [max($y, $s), $e];
                    }
                }
            }$parts = $next;
        }

return $parts;
    }

    public static function overlap(array $a, array $b): bool
    {
        foreach ($a as [$x,$y]) {
            foreach ($b as [$u,$v]) {
                if (max($x, $u) < min($y, $v)) {
                    return true;
                }
            }
        }

return false;
    }

    /**
     * Validate break intervals against session bounds (start < end, no midnight wrap, no overlapping breaks).
     *
     * @return array<int, array{start: string, end: string}>
     */
    public static function validateBreaks(string $sessionStart, string $sessionEnd, array $breaks): array
    {
        $start = substr($sessionStart, 0, 5);
        $end = substr($sessionEnd, 0, 5);
        if ($end <= $start) {
            throw \Illuminate\Validation\ValidationException::withMessages(['end_time' => 'Session end time must be after start time on the same day.']);
        }

        $clean = array_values(array_filter(
            $breaks,
            fn ($b) => is_array($b) && (filled($b['start'] ?? null) || filled($b['end'] ?? null))
        ));

        $intervals = [];
        foreach ($clean as $b) {
            $bStart = substr((string) ($b['start'] ?? ''), 0, 5);
            $bEnd = substr((string) ($b['end'] ?? ''), 0, 5);
            if ($bStart === '' || $bEnd === '' || $bStart < $start || $bEnd > $end || $bEnd <= $bStart) {
                throw \Illuminate\Validation\ValidationException::withMessages(['breaks' => 'Excluded break periods must be within the session and end after they start.']);
            }
            $newInterval = [[self::time($bStart), self::time($bEnd)]];
            if (self::overlap($intervals, $newInterval)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['breaks' => 'Excluded break periods must not overlap each other.']);
            }
            $intervals[] = $newInterval[0];
        }

        return array_map(fn ($b) => ['start' => substr((string) $b['start'], 0, 5), 'end' => substr((string) $b['end'], 0, 5)], $clean);
    }

    public static function attendanceBand(?float $percent): string
    {
        if ($percent === null) {
            return 'unknown';
        }
        if ($percent >= 90.0) {
            return 'normal';
        }

        return $percent >= 80.0 ? 'amber' : 'red';
    }

    public static function consecutiveMissedDays(array $rows): array
    {
        $training = array_values(array_filter($rows, static function (array $row): bool {
            if (! empty($row['cancelled'])) {
                return false;
            }
            $code = $row['code'] ?? null;

            return in_array($code, ['O', 'T', 'A', 'W', 'S', 'H'], true);
        }));

        usort($training, fn ($a, $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);
        if (count($training) < 2) {
            return [];
        }
        $lastTwo = array_slice($training, -2);
        foreach ($lastTwo as $row) {
            if (! in_array($row['code'] ?? null, ['A', 'W', 'S'], true)) {
                return [];
            }
        }

        return array_map(fn ($row) => ['id' => $row['id'], 'date' => $row['date'], 'code' => $row['code']], $lastTwo);
    }

    public static function repeatedKeptAtWork(array $rows): int
    {
        $count = 0;
        foreach ($rows as $row) {
            if (empty($row['cancelled']) && ($row['code'] ?? null) === 'W') {
                $count++;
            }
        }

        return $count;
    }

    public static function recentWarningSessions(array $rows, string $from, string $before): array
    {
        $sessions = array_filter($rows, fn ($row) => !$row['cancelled'] && $row['code'] !== 'C'
            && $row['date'] >= $from && $row['date'] < $before);
        usort($sessions, fn ($a, $b) => [$a['date'], $a['id']] <=> [$b['date'], $b['id']]);

        return array_slice($sessions, -2);
    }

    public static function missedWarningSessions(array $sessions): array
    {
        if (count($sessions) !== 2 || array_diff(array_column($sessions, 'code'), ['A', 'W']) !== []) {
            return [];
        }

        return array_map(fn ($row) => ['date' => $row['date'], 'code' => $row['code']], $sessions);
    }

    /** @var array<string, string> */
    private static array $weekStartCache = [];

    /** @var array<string, string> */
    private static array $plus7Cache = [];

    /** @var array<string, string> */
    private static array $plus6Cache = [];

    private static function weekStart(string $date): string
    {
        return self::$weekStartCache[$date] ??= Carbon::parse($date)->startOfWeek()->toDateString();
    }

    private static function plusDays(string $date, int $days): string
    {
        if ($days === 7) {
            return self::$plus7Cache[$date] ??= Carbon::parse($date)->addDays(7)->toDateString();
        }

        return self::$plus6Cache[$date] ??= Carbon::parse($date)->addDays(6)->toDateString();
    }

    public static function report(array $rows): array
    {
        $out = ['attended' => 0, 'missed' => 0, 'excluded' => 0, 'unmarked' => 0, 'cancelled' => 0, 'minutes' => 0, 'percent' => null, 'pairs' => []];
        $weeks = [];
        foreach ($rows as $row) {
            if ($row['cancelled']) {
                $out['cancelled']++;

                continue;
            }
            $code = $row['code'];
            $bucket = ($code === 'O' || $code === 'T') ? 'attended' : (($code === 'A' || $code === 'H' || $code === 'S' || $code === 'W') ? 'missed' : (($code === 'C' || $code === 'B' || $code === 'E') ? 'excluded' : 'unmarked'));
            $out[$bucket]++;
            $out['minutes'] += $row['minutes'] ?? 0;
            $week = self::weekStart($row['date']);
            if (! isset($weeks[$week])) {
                $weeks[$week] = ['attended' => 0, 'missed' => 0, 'unmarked' => 0, 'excluded' => 0];
            }
            $weeks[$week][$bucket]++;
        }
        $out['expected'] = $out['attended'] + $out['missed'] + $out['unmarked'];
        if (! $out['unmarked'] && $out['expected']) {
            $out['percent'] = 100 * $out['attended'] / $out['expected'];
        }
        ksort($weeks);
        $keys = array_keys($weeks);
        $todayStr = today()->toDateString();
        $n = count($keys);
        for ($i = 1; $i < $n; $i++) {
            $a = $keys[$i - 1];
            $b = $keys[$i];
            $one = $weeks[$a];
            $two = $weeks[$b];
            if ($one['missed'] > 0 && $two['missed'] > 0 && ! $one['attended'] && ! $two['attended'] && ! $one['unmarked'] && ! $two['unmarked']) {
                if (self::plusDays($a, 7) === $b) {
                    $endOfB = self::plusDays($b, 6);
                    if ($endOfB < $todayStr) {
                        $out['pairs'][] = ['from' => $a, 'to' => $endOfB];
                    }
                }
            }
        }

        return $out;
    }
}
