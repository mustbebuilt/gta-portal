<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\SupportSharedAction71;
use App\Models\User;
use App\Models\WeeklyRetentionCheck;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

final class AttendanceSupportHandoff
{
    public static function forMeeting(Collection $people): Collection
    {
        $monday = WeeklyRetention::monday();
        $candidates = WeeklyRetentionCheck::whereIn('apprentice_id', $people->modelKeys())
            ->where('week_of', $monday->toDateString())->whereNull('reviewed_at')->get()
            ->filter(fn (WeeklyRetentionCheck $check) => count($check->evidence['attendance'] ?? []) === 2)
            ->keyBy('apprentice_id');
        $keys = $candidates->map(fn ($check) => self::key($check));
        $saved = SupportSharedAction71::whereIn('request_uuid', $keys->values())
            ->whereIn('apprentice_id', $candidates->keys())->pluck('request_uuid')->flip();

        return $candidates->reject(fn ($check, $id) => isset($saved[$keys[$id]])
            || ! self::current($check, $people->firstWhere('id', $id), $monday));
    }

    public static function create(User $actor, WeeklyRetentionCheck $check, array $data): void
    {
        DB::transaction(function () use ($actor, $check, $data): void {
            $apprentice = Apprentice::whereKey($check->apprentice_id)->lockForUpdate()->firstOrFail();
            abort_unless(SupportAccess::team($actor, $apprentice), 403);
            $check = WeeklyRetentionCheck::whereKey($check->id)->lockForUpdate()->firstOrFail();
            $key = self::key($check);
            if (SupportSharedAction71::where('apprentice_id', $apprentice->id)->where('request_uuid', $key)->exists()) {
                return;
            }

            if ($check->reviewed_at || ! self::current($check, $apprentice, WeeklyRetention::monday())) {
                throw ValidationException::withMessages(['attendance_warning' => 'The attendance warning changed. Check the register before setting an action.']);
            }
            if (! SupportAccess::owners($apprentice)->contains('id', (int) $data['owner_id'])) {
                throw ValidationException::withMessages(['owner_id' => 'Choose an active member of Support and Retention for this apprentice.']);
            }

            SupportRegister71::createAction($actor, $apprentice, [
                ...$data,
                'request_uuid' => $key,
                'lead_team' => 'marketing',
                'attendance_warning' => ['check_id' => $check->id, 'share_status' => (bool) ($data['share_status'] ?? false)],
            ]);
        });
    }

    public static function ownedBy(User $user): Collection
    {
        if (! SupportAccess::team($user)) {
            return collect();
        }

        return SupportSharedAction71::with('apprentice')->where('owner_id', $user->id)->where('state', 'Open')
            ->whereIn('apprentice_id', SupportAccess::ids($user))->orderBy('due_date')->orderBy('id')->get()
            ->filter(fn ($action) => isset($action->details['attendance_warning']));
    }

    public static function reviewStatus(Apprentice $apprentice, ?string $from, ?string $meeting): array
    {
        if (! $meeting || ! $from) {
            return [];
        }

        return SupportSharedAction71::where('apprentice_id', $apprentice->id)
            ->whereDate('created_at', '<=', $meeting)->orderBy('due_date')->orderBy('id')->get()
            ->filter(fn ($action) => ! empty($action->details['attendance_warning']['share_status'])
                && (! $action->completed_at || $action->completed_at->toDateString() >= $from))
            ->map(fn ($action) => [
                'due' => $action->due_date->toDateString(),
                'status' => $action->completed_at && $action->completed_at->toDateString() <= $meeting ? 'Completed' : 'Open',
            ])->values()->all();
    }

    private static function current(WeeklyRetentionCheck $check, Apprentice $apprentice, CarbonImmutable $monday): bool
    {
        $recorded = $check->evidence['attendance'] ?? [];
        if ($check->week_of !== $monday->toDateString() || count($recorded) !== 2) {
            return false;
        }

        $live = WeeklyRetention::evidence($apprentice, $monday)['attendance'] ?? [];

        return array_column($recorded, 'date') === array_column($live, 'date');
    }

    private static function key(WeeklyRetentionCheck $check): string
    {
        // The same pair can appear in more than one weekly capture. Give the pair one action key.
        $dates = array_column($check->evidence['attendance'] ?? [], 'date');

        return Uuid::uuid5(Uuid::NAMESPACE_URL, 'gta:attendance-handoff:'.$check->apprentice_id.':'.implode(':', $dates))->toString();
    }
}
