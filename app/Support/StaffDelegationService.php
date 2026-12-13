<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\StaffTemporaryDelegation;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Manages time-bounded temporary tutor delegations from a single handover console
 * while expiring access cleanly and preserving historical decision authors.
 */
final class StaffDelegationService
{
    /** @return list<int> */
    public static function delegatedApprenticeIds(User $user, ?CarbonInterface $at = null): array
    {
        if (! $user->active || $user->role !== 'tutor') {
            return [];
        }

        $point = $at ?? now();

        return StaffTemporaryDelegation::where('delegate_user_id', $user->id)
            ->whereNull('revoked_at')
            ->where('starts_at', '<=', $point)
            ->where('expires_at', '>', $point)
            ->pluck('apprentice_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public static function isDelegated(User $user, Apprentice $apprentice, ?CarbonInterface $at = null): bool
    {
        if (! $user->active || $user->role !== 'tutor') {
            return false;
        }

        $point = $at ?? now();

        return StaffTemporaryDelegation::where('apprentice_id', $apprentice->id)
            ->where('delegate_user_id', $user->id)
            ->whereNull('revoked_at')
            ->where('starts_at', '<=', $point)
            ->where('expires_at', '>', $point)
            ->exists();
    }

    public static function grant(
        User $actor,
        int $authVersion,
        int $apprenticeId,
        int $delegateUserId,
        string $expiresAt,
        string $reason,
    ): StaffTemporaryDelegation {
        return DB::transaction(function () use ($actor, $authVersion, $apprenticeId, $delegateUserId, $expiresAt, $reason): StaffTemporaryDelegation {
            $manager = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless(LearningAccess::manager($manager) && $manager->auth_version === $authVersion, 403);

            $apprentice = Apprentice::whereKey($apprenticeId)->lockForUpdate()->firstOrFail();
            $delegate = User::whereKey($delegateUserId)->lockForUpdate()->firstOrFail();

            if (! $delegate->active || $delegate->role !== 'tutor') {
                throw ValidationException::withMessages(['delegate_user_id' => 'Choose an active tutor as temporary delegate.']);
            }
            if ((int) $apprentice->tutor_id === (int) $delegate->id) {
                throw ValidationException::withMessages(['delegate_user_id' => 'This tutor is already the assigned main tutor.']);
            }

            $expiry = Carbon::parse($expiresAt);
            if ($expiry->lte(now())) {
                throw ValidationException::withMessages(['expires_at' => 'Temporary delegation expiry must be in the future.']);
            }

            $delegation = StaffTemporaryDelegation::create([
                'apprentice_id' => $apprentice->id,
                'from_user_id' => $apprentice->tutor_id,
                'delegate_user_id' => $delegate->id,
                'scope' => 'tutor_all',
                'starts_at' => now(),
                'expires_at' => $expiry,
                'reason' => $reason,
                'created_by' => $manager->id,
                'history' => [[
                    'event' => 'delegated',
                    'by' => $manager->id,
                    'at' => now()->toIso8601String(),
                    'expires_at' => $expiry->toIso8601String(),
                    'reason' => $reason,
                ]],
            ]);

            DB::table('audit_events')->insert([
                'user_id' => $manager->id,
                'apprentice_id' => $apprentice->id,
                'event' => 'staff_delegation_created',
                'created_at' => now(),
            ]);

            return $delegation;
        });
    }

    public static function revoke(
        User $actor,
        int $authVersion,
        StaffTemporaryDelegation $delegation,
        string $reason,
    ): StaffTemporaryDelegation {
        return DB::transaction(function () use ($actor, $authVersion, $delegation, $reason): StaffTemporaryDelegation {
            $manager = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless(LearningAccess::manager($manager) && $manager->auth_version === $authVersion, 403);

            $locked = StaffTemporaryDelegation::whereKey($delegation->id)->lockForUpdate()->firstOrFail();
            if ($locked->revoked_at !== null) {
                return $locked;
            }

            $history = is_array($locked->history) ? $locked->history : [];
            $history[] = [
                'event' => 'revoked',
                'by' => $manager->id,
                'at' => now()->toIso8601String(),
                'reason' => $reason,
            ];

            $locked->revoked_at = now();
            $locked->revoked_by = $manager->id;
            $locked->history = $history;
            $locked->save();

            DB::table('audit_events')->insert([
                'user_id' => $manager->id,
                'apprentice_id' => $locked->apprentice_id,
                'event' => 'staff_delegation_revoked',
                'created_at' => now(),
            ]);

            return $locked;
        });
    }
}
