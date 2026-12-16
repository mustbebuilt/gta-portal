<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\TimetablePlan;
use App\Models\TimetablePlanEntry;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** TIME-02: Automatically materialises ready-to-mark weekly registers from published timetable slots with zero extra setup. */
final class AutoPublishedRegisters
{
    public static function materialiseForPlan(User $actor, TimetablePlan $plan): int
    {
        if ($plan->state !== 'Published') {
            return 0;
        }

        $entries = TimetablePlanEntry::query()
            ->where('plan_id', $plan->id)
            ->where('kind', 'Teaching')
            ->whereNotNull('group_id')
            ->whereDate('work_date', '>=', today()->toDateString())
            ->orderBy('work_date')
            ->get();

        return self::materialiseEntries($actor, $entries, $plan->source['data']['args']['title'] ?? 'Weekly register');
    }

    public static function materialiseForGroups(User $actor, Collection $groups): int
    {
        $groupIds = $groups->pluck('id')->filter()->unique()->values()->all();
        if (! $groupIds) {
            return 0;
        }

        $publishedPlanIds = TimetablePlan::query()
            ->where('state', 'Published')
            ->pluck('id')
            ->all();

        if (! $publishedPlanIds) {
            return 0;
        }

        $entries = TimetablePlanEntry::query()
            ->whereIn('plan_id', $publishedPlanIds)
            ->where('kind', 'Teaching')
            ->whereIn('group_id', $groupIds)
            ->whereNull('training_session_id')
            ->whereDate('work_date', '>=', today()->toDateString())
            ->orderBy('work_date')
            ->get();

        return self::materialiseEntries($actor, $entries, 'Weekly register');
    }

    private static function materialiseEntries(User $actor, Collection $entries, string $defaultTitle): int
    {
        if ($entries->isEmpty()) {
            return 0;
        }

        $created = 0;
        $groups = TutorGroup::with('programme')->whereIn('id', $entries->pluck('group_id')->unique())->get()->keyBy('id');

        foreach ($entries as $entry) {
            $group = $groups->get($entry->group_id);
            if (! $group || ! $group->active) {
                continue;
            }

            $workDate = $entry->work_date->toDateString();
            $weekMonday = CarbonImmutable::parse($workDate, config('app.timezone'))
                ->startOfWeek(CarbonImmutable::MONDAY)
                ->toDateString();

            DB::transaction(function () use ($actor, $entry, $group, $workDate, $weekMonday, $defaultTitle, &$created): void {
                $lockedEntry = TimetablePlanEntry::whereKey($entry->id)->lockForUpdate()->first();
                if (! $lockedEntry || $lockedEntry->training_session_id) {
                    return;
                }

                // Check for an existing non-cancelled register in this teaching week for this group
                $existing = TrainingSession::query()
                    ->where('tutor_group_id', $group->id)
                    ->where('state', '!=', 'Cancelled')
                    ->where(function ($q) use ($weekMonday, $workDate): void {
                        $q->where('regular_week', $weekMonday)
                            ->orWhereDate('session_date', $workDate);
                    })
                    ->first();

                if ($existing) {
                    $lockedEntry->training_session_id = $existing->id;
                    $lockedEntry->save();

                    return;
                }

                $members = Apprentice::query()
                    ->where('tutor_group_id', $group->id)
                    ->orderBy('id')
                    ->get();

                $memberIds = $members->pluck('id')->map(fn ($id) => (int) $id)->all();
                if (! $memberIds) {
                    return;
                }

                $resolved = SowWeekResolver::resolve($group, $workDate, $members);
                $plannedLearning = $resolved['week']['label'] ?? $defaultTitle;

                $roomName = $lockedEntry->room_id
                    ? \App\Models\TimetableRoom::whereKey($lockedEntry->room_id)->value('name')
                    : null;
                $session = new TrainingSession([
                    'tutor_group_id' => $group->id,
                    'created_by' => $actor->id,
                    'name' => $defaultTitle,
                    'session_date' => $workDate,
                    'start_time' => substr((string) $lockedEntry->start_time, 0, 5),
                    'end_time' => substr((string) $lockedEntry->end_time, 0, 5),
                    'planned_learning' => $plannedLearning,
                    'breaks' => [
                        ['start' => '10:30', 'end' => '10:45'],
                        ['start' => '12:15', 'end' => '12:45'],
                        ['start' => '14:15', 'end' => '14:30'],
                    ],
                    'members' => $memberIds,
                ]);
                $session->centre_name = $lockedEntry->site;
                $session->room_name = $roomName;
                $session->regular_week = $weekMonday;
                $session->planned_sow_week_id = $resolved['week']['id'] ?? null;
                $session->planned_lesson_plan = $resolved['lesson_plan'];
                $session->save();

                $lockedEntry->training_session_id = $session->id;
                $lockedEntry->save();
                $created++;
            }, 3);
        }

        return $created;
    }
}
