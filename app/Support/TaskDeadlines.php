<?php

namespace App\Support;

use App\Models\LearningTask;
use Carbon\Carbon;

/**
 * Resolves standard task deadlines: block end for new tasks, +7 calendar days for marking
 * and referral resubmissions, while keeping resit and stretch dates separate.
 */
final class TaskDeadlines
{
    public static function defaultTaskDeadline(LearningTask $task, ?array $plan = null): ?string
    {
        if ($task->due_date) {
            return $task->due_date->toDateString();
        }

        $plan ??= DeliveryPlan::approved($task->apprentice);
        if (! $plan) {
            return null;
        }

        $block = collect($plan['blocks'] ?? [])->firstWhere('number', (int) $task->block);

        return is_array($block) && filled($block['end'] ?? null)
            ? (string) $block['end']
            : DeliveryPlan::deadline($task, $plan);
    }

    public static function markingDeadline(LearningTask $task): ?string
    {
        if (! $task->submitted_at || $task->submitted_at->gt(now())) {
            return null;
        }

        return $task->submitted_at->copy()->addDays(7)->toDateString();
    }

    public static function resubmissionDeadline(string $referralDate): string
    {
        return Carbon::createFromFormat('!Y-m-d', $referralDate)->addDays(7)->toDateString();
    }
}
