<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\Programme;
use App\Models\ProgrammeSetupTemplate68;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** TIME-01: Group start/end date calculation and automatic upcoming-register apprentice list sync. */
final class GroupRegisterSync
{
    public static function expectedEndDate(?Programme $programme, ?string $startDate): ?string
    {
        if (! $programme || ! $startDate) {
            return null;
        }

        $start = CarbonImmutable::parse($startDate, config('app.timezone'));
        $template = ProgrammeSetupTemplate68::query()
            ->where('programme_id', $programme->id)
            ->where('active', true)
            ->orderByDesc('id')
            ->first();

        if ($template && is_array($template->template['blocks'] ?? null)) {
            $teachingBlocks = array_filter($template->template['blocks'], fn (array $b) => (int) ($b['number'] ?? 0) < 12);
            $maxDay = max(array_map(fn (array $b) => (int) ($b['end_day'] ?? 0), $teachingBlocks) ?: [365]);

            return $start->addDays($maxDay)->toDateString();
        }

        return $start->addDays(365)->toDateString();
    }

    /**
     * Sync active apprentices in $group onto all upcoming unsubmitted Planned registers
     * without requiring timetable republishing or altering submitted/past attendance.
     */
    public static function syncUpcomingRegisters(TutorGroup $group): int
    {
        return DB::transaction(function () use ($group): int {
            $memberIds = Apprentice::query()
                ->where('tutor_group_id', $group->id)
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            if (! $memberIds) {
                return 0;
            }

            $sessions = TrainingSession::query()
                ->where('tutor_group_id', $group->id)
                ->where('state', 'Planned')
                ->whereDate('session_date', '>=', today()->toDateString())
                ->whereDoesntHave('marks')
                ->lockForUpdate()
                ->get();

            $updated = 0;
            foreach ($sessions as $session) {
                $existing = array_values(array_unique(array_map('intval', is_array($session->members) ? $session->members : [])));
                $merged = array_values(array_unique([...$existing, ...$memberIds]));
                sort($merged);
                sort($existing);
                if ($merged !== $existing) {
                    $session->members = $merged;
                    $session->save();
                    $updated++;
                }
            }

            return $updated;
        }, 3);
    }

    public static function assignApprentice(Apprentice $apprentice, TutorGroup $group): int
    {
        return DB::transaction(function () use ($apprentice, $group): int {
            $apprentice->tutor_group_id = $group->id;
            if (! $apprentice->tutor_id && $group->tutor_id) {
                $apprentice->tutor_id = $group->tutor_id;
            }
            $apprentice->save();

            return self::syncUpcomingRegisters($group);
        }, 3);
    }
}
