<?php

namespace App\Support;

use App\Models\LearningTask;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Shared UK working-day marking SLA rules (CN-17 & Patch 09 Wave 5 reuse).
 *
 * Initial submission: 5 UK working days.
 * Resubmission after referral / multiple attempts: 3 UK working days.
 */
final class MarkingSla
{
    public const INITIAL_WORKING_DAYS = 5;

    public const RESUBMISSION_WORKING_DAYS = 3;

    public static function isResubmission(LearningTask $task): bool
    {
        $submissions = is_array($task->submissions) ? $task->submissions : [];
        if (count($submissions) > 1) {
            return true;
        }

        foreach ($submissions as $entry) {
            if (is_array($entry) && ($entry['decision'] ?? null) === 'Referred') {
                return true;
            }
        }

        return $submissions === [] && $task->resit_date !== null;
    }

    public static function slaWorkingDays(LearningTask $task): int
    {
        return self::isResubmission($task)
            ? self::RESUBMISSION_WORKING_DAYS
            : self::INITIAL_WORKING_DAYS;
    }

    public static function workingDaysWaiting(LearningTask $task, ?CarbonInterface $now = null): int
    {
        if (! $task->submitted_at) {
            return 0;
        }

        return UkWorkingCalendar::workingDaysBetween($task->submitted_at, $now ?? now());
    }

    public static function dueDate(LearningTask $task): ?CarbonImmutable
    {
        if (! $task->submitted_at) {
            return null;
        }

        return UkWorkingCalendar::addWorkingDays($task->submitted_at, self::slaWorkingDays($task));
    }

    public static function isLate(LearningTask $task, ?CarbonInterface $now = null): bool
    {
        if ($task->status !== 'Awaiting marking' || ! $task->submitted_at) {
            return false;
        }

        return self::workingDaysWaiting($task, $now) >= self::slaWorkingDays($task);
    }
}
