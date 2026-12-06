<?php

namespace App\Support;

use App\Models\TutorGroup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** REG-01: Resolves SOW teaching week and approved lesson plan from group start date, session date and teaching calendar. */
final class SowWeekResolver
{
    /**
     * @return array{
     *   teaching_week: ?int,
     *   week: ?array,
     *   lesson_plan: ?array,
     *   missing_warning: ?string
     * }
     */
    public static function resolve(TutorGroup $group, string $sessionDate, iterable $members = []): array
    {
        $catalogue = SchemeOfWork120::catalogue($group, $members);
        $weeks = $catalogue['weeks'] ?? [];

        $startDate = $group->start_date?->toDateString();
        if (! $startDate) {
            foreach ($members as $member) {
                $candidate = $member->start_date?->toDateString();
                if ($candidate && ($startDate === null || $candidate < $startDate)) {
                    $startDate = $candidate;
                }
            }
        }

        if (! $startDate || $sessionDate < $startDate) {
            return [
                'teaching_week' => null,
                'week' => null,
                'lesson_plan' => null,
                'missing_warning' => $startDate ? null : 'Set a group start date to auto-populate the Scheme of Work week and lesson plan.',
            ];
        }

        $startMonday = CarbonImmutable::parse($startDate, config('app.timezone'))->startOfWeek(CarbonImmutable::MONDAY);
        $targetMonday = CarbonImmutable::parse($sessionDate, config('app.timezone'))->startOfWeek(CarbonImmutable::MONDAY);

        // Exclude any teaching-calendar closure weeks between start and session date
        $closedWeeks = self::closedWeekMondays($startMonday->toDateString(), $targetMonday->toDateString());

        $teachingWeek = 0;
        $cursor = $startMonday;
        while ($cursor->lte($targetMonday)) {
            if (! in_array($cursor->toDateString(), $closedWeeks, true)) {
                $teachingWeek++;
            }
            $cursor = $cursor->addWeek();
        }

        if ($teachingWeek < 1 || ! isset($weeks[$teachingWeek - 1])) {
            return [
                'teaching_week' => $teachingWeek > 0 ? $teachingWeek : null,
                'week' => null,
                'lesson_plan' => null,
                'missing_warning' => 'Teaching week '.$teachingWeek.' has no mapped Scheme of Work entry for this programme. Confirm the curriculum source without substituting another week.',
            ];
        }

        $week = $weeks[$teachingWeek - 1];
        $plans = self::lessonPlans();
        $lessonPlan = $plans[$week['id']] ?? null;
        $missingWarning = $lessonPlan === null
            ? 'No approved lesson plan is linked for Week '.$teachingWeek.' ('.$week['subject'].'). Review curriculum records before marking.'
            : null;

        return [
            'teaching_week' => $teachingWeek,
            'week' => $week,
            'lesson_plan' => $lessonPlan,
            'missing_warning' => $missingWarning,
        ];
    }

    public static function lessonPlans(): array
    {
        $path = resource_path('data/lesson-plans.json');
        if (! is_file($path)) {
            return [];
        }

        return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return list<string> */
    private static function closedWeekMondays(string $fromMonday, string $toMonday): array
    {
        try {
            if (! Schema::hasTable('centre_closures')) {
                return [];
            }

            return DB::table('centre_closures')
                ->whereBetween('closure_date', [$fromMonday, CarbonImmutable::parse($toMonday)->endOfWeek(CarbonImmutable::SUNDAY)->toDateString()])
                ->pluck('closure_date')
                ->map(fn ($date) => CarbonImmutable::parse((string) $date)->startOfWeek(CarbonImmutable::MONDAY)->toDateString())
                ->unique()
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }
}
