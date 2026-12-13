<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\Employer;
use App\Models\EmployerApprenticeGrant;
use App\Models\ProgressReviewDraft;
use App\Models\ReviewSigningAuthority;
use App\Models\ScheduledEmployerTransfer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EmployerTransferService
{
    public static function preview(Apprentice $apprentice, Employer $target, string $effectiveOn): array
    {
        $activeGrants = EmployerApprenticeGrant::where('apprentice_id', $apprentice->id)
            ->where('active', true)
            ->count();
        $activeAuthorities = ReviewSigningAuthority::where('apprentice_id', $apprentice->id)
            ->where('active', true)
            ->count();
        $openReviews = ProgressReviewDraft::where('apprentice_id', $apprentice->id)
            ->whereNotIn('state', ['Completed', 'Cancelled', 'Superseded'])
            ->count();

        return [
            'current_employer' => $apprentice->employerLabel() ?? 'No employer linked',
            'target_employer' => $target->name.' · '.$target->reference,
            'effective_on' => $effectiveOn,
            'is_scheduled' => $effectiveOn > today()->toDateString(),
            'active_grants_count' => $activeGrants,
            'active_signing_authorities_count' => $activeAuthorities,
            'has_approved_plan' => DeliveryPlan::approved($apprentice) !== null,
            'open_reviews_count' => $openReviews,
        ];
    }

    public static function applyTransfer(
        User $actor,
        Apprentice $profile,
        Employer $employer,
        string $effectiveOn,
        ?string $reason = null,
    ): void {
        if ($profile->employer_id === $employer->id) {
            return;
        }

        $before = $profile->only(AssignmentHistory::KEYS);
        $profile->employer_id = $employer->id;
        $profile->employer = $employer->name;
        $profile->version++;
        $profile->save();

        AssignmentHistory::record($profile, $actor->id, $before);
        EntryContext::employment($actor, $profile, [
            'entry_employer_id' => $employer->id,
            'effective_on' => $effectiveOn,
            'reason' => filled($reason) ? trim($reason) : ($before['employer_id'] ? 'Employer changed' : 'Employer linked'),
        ]);

        $grants = EmployerApprenticeGrant::where('apprentice_id', $profile->id)
            ->where('active', true)
            ->orderBy('id')
            ->get();
        foreach ($grants as $grant) {
            EmployerActions::revoke($actor, $actor->auth_version, $grant, $grant->version, 'Linked employer changed');
        }

        ReviewSigningAuthority::where('apprentice_id', $profile->id)
            ->where('active', true)
            ->update(['active' => false]);
    }

    public static function scheduleOrApply(
        User $actorUser,
        int $authVersion,
        Apprentice $apprentice,
        Employer $employerTarget,
        int $apprenticeVersion,
        int $employerVersion,
        string $effectiveOn,
        ?string $reason = null,
    ): string {
        return DB::transaction(function () use (
            $actorUser,
            $authVersion,
            $apprentice,
            $employerTarget,
            $apprenticeVersion,
            $employerVersion,
            $effectiveOn,
            $reason,
        ): string {
            $profile = Apprentice::whereKey($apprentice->id)->lockForUpdate()->firstOrFail();
            $actor = EmployerActions::actor($actorUser, $authVersion, $profile, true);
            abort_if(\App\Models\ProgrammeOutcome::closed()->where('apprentice_id', $profile->id)->exists(), 404);

            if ($profile->version !== $apprenticeVersion) {
                throw ValidationException::withMessages(['version' => 'The apprentice record changed. Reopen the employer change before saving.']);
            }
            $employer = Employer::whereKey($employerTarget->id)->lockForUpdate()->first();
            if (! $employer?->active || $employer->record_version !== $employerVersion) {
                throw ValidationException::withMessages(['employer_id' => 'The employer record changed. Select it again from the directory.']);
            }
            if ($profile->employer_id === $employer->id) {
                return 'unchanged';
            }

            $today = today()->toDateString();
            if ($effectiveOn > $today) {
                ScheduledEmployerTransfer::where('apprentice_id', $profile->id)
                    ->where('status', 'scheduled')
                    ->update(['status' => 'superseded']);

                ScheduledEmployerTransfer::create([
                    'apprentice_id' => $profile->id,
                    'from_employer_id' => $profile->employer_id,
                    'to_employer_id' => $employer->id,
                    'effective_on' => $effectiveOn,
                    'reason' => filled($reason) ? trim($reason) : 'Scheduled employer transfer',
                    'status' => 'scheduled',
                    'created_by' => $actor->id,
                ]);

                DB::table('audit_events')->insert([
                    'user_id' => $actor->id,
                    'apprentice_id' => $profile->id,
                    'event' => 'employer_transfer_scheduled',
                    'created_at' => now(),
                ]);

                return 'scheduled';
            }

            ScheduledEmployerTransfer::where('apprentice_id', $profile->id)
                ->where('status', 'scheduled')
                ->update(['status' => 'superseded']);

            self::applyTransfer($actor, $profile, $employer, $effectiveOn, $reason);

            return 'applied';
        });
    }

    public static function applyDue(?int $apprenticeId = null): int
    {
        $today = today()->toDateString();
        $hasDue = ScheduledEmployerTransfer::where('status', 'scheduled')
            ->whereDate('effective_on', '<=', $today)
            ->when($apprenticeId !== null, fn ($q) => $q->where('apprentice_id', $apprenticeId))
            ->exists();

        if (! $hasDue) {
            return 0;
        }

        $dueIds = ScheduledEmployerTransfer::where('status', 'scheduled')
            ->whereDate('effective_on', '<=', $today)
            ->when($apprenticeId !== null, fn ($q) => $q->where('apprentice_id', $apprenticeId))
            ->orderBy('effective_on')
            ->orderBy('id')
            ->pluck('id');

        $applied = 0;
        foreach ($dueIds as $id) {
            DB::transaction(function () use ($id, $today, &$applied): void {
                $transfer = ScheduledEmployerTransfer::whereKey($id)->lockForUpdate()->first();
                if (! $transfer || $transfer->status !== 'scheduled' || $transfer->effective_on->toDateString() > $today) {
                    return;
                }
                $profile = Apprentice::whereKey($transfer->apprentice_id)->lockForUpdate()->first();
                $employer = Employer::whereKey($transfer->to_employer_id)->lockForUpdate()->first();
                $actor = User::whereKey($transfer->created_by)->first();
                if (! $profile || ! $employer?->active || ! $actor || ! LearningAccess::manager($actor)) {
                    return;
                }
                self::applyTransfer($actor, $profile, $employer, $transfer->effective_on->toDateString(), $transfer->reason);
                $transfer->status = 'applied';
                $transfer->applied_at = now();
                $transfer->save();
                $applied++;
            });
        }

        return $applied;
    }
}
