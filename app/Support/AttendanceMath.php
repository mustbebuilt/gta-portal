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
