<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class UkWorkingCalendar
{
    public const TIMEZONE = 'Europe/London';

    /**
     * @return list<string> Y-m-d holiday dates in England & Wales
     */
    public static function holidays(): array
    {
        $configured = config('communications.uk_bank_holidays', []);
        $dates = is_array($configured)
            ? array_values(array_filter($configured, fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)))
            : [];

        if (Schema::hasTable('uk_calendar_holidays')) {
            $dbDates = DB::table('uk_calendar_holidays')
                ->where('active', true)
                ->pluck('holiday_date')
                ->map(fn ($d) => substr((string) $d, 0, 10))
                ->all();
            $dates = array_merge($dates, $dbDates);
        }

        return array_values(array_unique($dates));
    }

    public static function isWorkingDay(CarbonInterface|string $date): bool
    {
        $uk = self::toUk($date);
        if ($uk->isWeekend()) {
            return false;
        }

        return ! in_array($uk->toDateString(), self::holidays(), true);
    }

    public static function nextWorkingDay(CarbonInterface|string $date, bool $strictlyAfter = false): CarbonImmutable
    {
        $uk = self::toUk($date)->startOfDay();
        if ($strictlyAfter) {
            $uk = $uk->addDay();
        }

        while (! self::isWorkingDay($uk)) {
            $uk = $uk->addDay();
        }

        return $uk;
    }

    public static function addWorkingDays(CarbonInterface|string $date, int $days): CarbonImmutable
    {
        $uk = self::toUk($date)->startOfDay();
        if ($days <= 0) {
            return $uk;
        }

        $remaining = $days;
        while ($remaining > 0) {
            $uk = $uk->addDay();
            if (self::isWorkingDay($uk)) {
                $remaining--;
            }
        }

        return $uk;
    }

    public static function subWorkingDays(CarbonInterface|string $date, int $days): CarbonImmutable
    {
        $uk = self::toUk($date)->startOfDay();
        if ($days <= 0) {
            return $uk;
        }

        $remaining = $days;
        while ($remaining > 0) {
            $uk = $uk->subDay();
            if (self::isWorkingDay($uk)) {
                $remaining--;
            }
        }

        return $uk;
    }

    public static function workingDaysBetween(CarbonInterface|string $from, CarbonInterface|string $to): int
    {
        $start = self::toUk($from)->startOfDay();
        $end = self::toUk($to)->startOfDay();
        if ($end->lte($start)) {
            return 0;
        }

        $holidays = array_flip(self::holidays());
        $count = 0;
        $cursor = $start->addDay();
        while ($cursor->lte($end)) {
            if (! $cursor->isWeekend() && ! isset($holidays[$cursor->toDateString()])) {
                $count++;
            }
            $cursor = $cursor->addDay();
        }

        return $count;
    }

    public static function addCalendarMonthsSafe(CarbonInterface|string $date, int $months): CarbonImmutable
    {
        $uk = self::toUk($date)->startOfDay();

        return $months >= 0
            ? $uk->addMonthsNoOverflow($months)
            : $uk->subMonthsNoOverflow(abs($months));
    }

    public static function toUk(CarbonInterface|string $date): CarbonImmutable
    {
        if ($date instanceof CarbonInterface) {
            return CarbonImmutable::instance($date)->timezone(self::TIMEZONE);
        }

        return CarbonImmutable::parse($date, self::TIMEZONE)->timezone(self::TIMEZONE);
    }
}
