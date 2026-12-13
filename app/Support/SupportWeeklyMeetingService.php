<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\RolReviewAction;
use App\Models\RolScore;
use App\Models\SupportConcern;
use App\Models\SupportMarkerSchedule71;
use App\Models\SupportPlan;
use App\Models\SupportReferral;
use App\Models\SupportSharedAction71;
use App\Models\SupportWeeklyMeetingEntry;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SupportWeeklyMeetingService
{
    public const OUTCOMES = [
        'continue_monitoring' => 'Continue monitoring and scheduled reviews',
        'action_assigned' => 'Assign or update follow-up action',
        'escalated' => 'Escalate unresolved case for lead review',
        'reduce_frequency' => 'Step down review frequency (observed improvement)',
        'closed_authorised' => 'Authorised closure (lead decision recorded)',
    ];

    /**
     * Derive deduplicated agenda trigger labels for an apprentice from urgent cases, rising risk,
     * new referrals, overdue/upcoming reviews, open actions, and possible closure candidates.
     *
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    public static function agendaReasons(
        array $row,
        Collection $pendingReferrals,
        ?array $rolMovement,
        ?array $guidance,
        string $today
    ): array {
        $reasons = [];
        $rolAct = $row['rol_action'] ?? null;
        $open = $row['open'] ?? collect();

        if (($rolAct?->priority ?? null) === RolReviewAction::PRIORITY_URGENT
            || $open->contains(fn ($c) => ($c->urgency ?? null) === 'urgent' || $c->code === 'IM34')) {
            $reasons[] = 'Urgent case';
        }
        if (($rolMovement['direction'] ?? null) === 'up' || ($rolMovement['latest']?->score ?? 0) >= 60) {
            $reasons[] = 'Rising or high risk';
        }
        if ($open->contains(fn ($c) => $c->acknowledged_at === null) || $pendingReferrals->isNotEmpty()) {
            $reasons[] = 'New referral';
        }
        if (! empty($row['overdue'])) {
            $reasons[] = 'Overdue review';
        } elseif (! empty($row['needs_review'])) {
            $reasons[] = 'Upcoming or first review due';
        }
        if ($row['next_action'] !== null) {
            $reasons[] = 'Open action';
        }
        if (! empty($guidance['improvement_prompt'])) {
            $reasons[] = 'Possible closure / step-down';
        }

        return array_values(array_unique($reasons));
    }

    /**
     * Save or update one unified weekly meeting entry per (meeting_date, apprentice_id, register_scope),
     * optionally creating/updating one linked SupportSharedAction71 and recording owner reminder state.
     *
     * @param  array<string, mixed>  $data
     */
    public static function saveEntry(User $actor, Apprentice $apprentice, array $data): SupportWeeklyMeetingEntry
    {
        $scope = SupportRegisterArea::normalize($data['register_scope'] ?? null) ?? SupportRegisterArea::SUPPORT;
        abort_unless(SupportAccess::canAccessRegister($actor, $scope, $apprentice), 403);

        $meetingDate = (string) ($data['meeting_date'] ?? today()->toDateString());
        $outcomeCode = (string) ($data['outcome_code'] ?? '');
        if (! isset(self::OUTCOMES[$outcomeCode])) {
            throw ValidationException::withMessages(['outcome_code' => 'Choose a valid weekly meeting outcome.']);
        }

        $impactRating = filled($data['impact_rating'] ?? null) ? (string) $data['impact_rating'] : null;
        if ($impactRating !== null && ! isset(SupportReviewLimits::IMPACT_RATINGS[$impactRating])) {
            throw ValidationException::withMessages(['impact_rating' => 'Choose a valid impact rating.']);
        }

        $nextReviewDate = filled($data['next_review_date'] ?? null) ? (string) $data['next_review_date'] : null;
        if ($nextReviewDate !== null) {
            SupportReviewLimits::assertWithinSixMonths($meetingDate, $nextReviewDate, 'next_review_date');
        }

        if ($outcomeCode === 'closed_authorised') {
            if (! SupportAccess::lead($actor, $apprentice) && ! ($scope === SupportRegisterArea::RETENTION && SupportAccess::hasRetention($actor, $apprentice))) {
                throw ValidationException::withMessages(['outcome_code' => 'Only an authorised team lead or register owner may close an episode.']);
            }
            if (! filled($data['closure_reason'] ?? null)) {
                throw ValidationException::withMessages(['closure_reason' => 'Record a closure reason before authorising case closure.']);
            }
        }

        $owner = null;
        if (filled($data['owner_id'] ?? null)) {
            $owner = User::whereKey((int) $data['owner_id'])->where('active', true)->first();
            if (! $owner || in_array($owner->role, ['apprentice', 'employer'], true)) {
                throw ValidationException::withMessages(['owner_id' => 'Choose an active staff owner.']);
            }
        }

        $token = filled($data['request_token'] ?? null) ? trim((string) $data['request_token']) : null;

        return DB::transaction(function () use (
            $actor,
            $apprentice,
            $scope,
            $meetingDate,
            $outcomeCode,
            $impactRating,
            $nextReviewDate,
            $owner,
            $token,
            $data
        ): SupportWeeklyMeetingEntry {
            $locked = Apprentice::whereKey($apprentice->id)->lockForUpdate()->firstOrFail();
            abort_unless(SupportAccess::canAccessRegister($actor, $scope, $locked), 403);

            if ($token !== null) {
                $byToken = SupportWeeklyMeetingEntry::where('apprentice_id', $locked->id)
                    ->where('request_token', $token)
                    ->first();
                if ($byToken) {
                    return $byToken;
                }
            }

            $entry = SupportWeeklyMeetingEntry::where('meeting_date', $meetingDate)
                ->where('apprentice_id', $locked->id)
                ->where('register_scope', $scope)
                ->lockForUpdate()
                ->first();

            $action = null;
            if (filled($data['action_summary'] ?? null)) {
                if (! $owner) {
                    throw ValidationException::withMessages(['owner_id' => 'Choose an owner for the follow-up action.']);
                }
                if (! filled($data['action_due_date'] ?? null)) {
                    throw ValidationException::withMessages(['action_due_date' => 'Provide a due date for the follow-up action.']);
                }
                $actionUuid = $entry?->support_shared_action_id
                    ? SupportSharedAction71::whereKey($entry->support_shared_action_id)->value('request_uuid')
                    : null;
                $actionUuid ??= (string) Str::uuid();

                $areaConcern = SupportConcern::where('apprentice_id', $locked->id)
                    ->where('status', '!=', 'Closed')
                    ->get()
                    ->first(fn (SupportConcern $c) => SupportRegisterArea::forConcern($c) === $scope);

                $action = SupportSharedAction71::where('request_uuid', $actionUuid)->first();
                if ($action) {
                    $details = $action->details ?? [];
                    $details['summary'] = trim((string) $data['action_summary']);
                    $details['lead_team'] = $scope === SupportRegisterArea::RETENTION ? 'marketing' : 'inclusion';
                    if ($impactRating !== null) {
                        $details['impact_rating'] = $impactRating;
                        $details['impact_assessed_at'] = now()->toIso8601String();
                        $details['impact_assessed_by'] = $actor->id;
                    }
                    $action->owner_id = $owner->id;
                    $action->due_date = (string) $data['action_due_date'];
                    $action->details = $details;
                    $action->history = [
                        ...($action->history ?? []),
                        ['event' => 'updated_from_weekly_meeting', 'by' => $actor->id, 'at' => now()->toIso8601String()],
                    ];
                    $action->version++;
                    $action->save();
                } else {
                    $action = SupportRegister71::createAction($actor, $locked, [
                        'owner_id' => $owner->id,
                        'due_date' => (string) $data['action_due_date'],
                        'summary' => trim((string) $data['action_summary']),
                        'request_uuid' => $actionUuid,
                        'support_concern_id' => $areaConcern?->id,
                        'lead_team' => $scope === SupportRegisterArea::RETENTION ? 'marketing' : 'inclusion',
                    ]);
                    if ($impactRating !== null) {
                        $action = SupportRegister71::recordActionImpact($actor, $action, $impactRating);
                    }
                }
            }

            if ($nextReviewDate !== null) {
                $openAreaConcerns = SupportConcern::where('apprentice_id', $locked->id)
                    ->where('status', '!=', 'Closed')
                    ->lockForUpdate()
                    ->get()
                    ->filter(fn (SupportConcern $c) => SupportRegisterArea::forConcern($c) === $scope);

                foreach ($openAreaConcerns as $concern) {
                    $concern->next_review = $nextReviewDate;
                    $concern->history = [
                        ...($concern->history ?? []),
                        [
                            'event' => 'weekly_meeting_next_review_set',
                            'by' => $actor->id,
                            'at' => now()->toIso8601String(),
                            'next_review' => $nextReviewDate,
                            'outcome_code' => $outcomeCode,
                        ],
                    ];
                    $concern->version++;
                    $concern->save();

                    $sched = SupportMarkerSchedule71::where('support_concern_id', $concern->id)->lockForUpdate()->first();
                    if ($sched) {
                        $sched->next_due_date = $nextReviewDate;
                        if ($outcomeCode === 'reduce_frequency') {
                            $sched->interval_key = SupportReviewLimits::nextLessFrequentInterval($sched->interval_key);
                        }
                        $sched->history = [
                            ...($sched->history ?? []),
                            [
                                'event' => 'weekly_meeting_updated',
                                'by' => $actor->id,
                                'at' => now()->toIso8601String(),
                                'next_due_date' => $nextReviewDate,
                            ],
                        ];
                        $sched->version++;
                        $sched->save();
                    }
                }
            }

            if ($outcomeCode === 'escalated') {
                $openAreaConcerns = SupportConcern::where('apprentice_id', $locked->id)
                    ->where('status', '!=', 'Closed')
                    ->lockForUpdate()
                    ->get()
                    ->filter(fn (SupportConcern $c) => SupportRegisterArea::forConcern($c) === $scope);
                foreach ($openAreaConcerns as $concern) {
                    $concern->history = [
                        ...($concern->history ?? []),
                        [
                            'event' => 'escalated',
                            'by' => $actor->id,
                            'at' => now()->toIso8601String(),
                            'reason' => trim((string) ($data['shareable_summary'] ?? 'Escalated in weekly meeting')),
                        ],
                    ];
                    $concern->version++;
                    $concern->save();
                }
            } elseif ($outcomeCode === 'closed_authorised') {
                $closureReason = trim((string) $data['closure_reason']);
                $openAreaConcerns = SupportConcern::where('apprentice_id', $locked->id)
                    ->where('status', '!=', 'Closed')
                    ->lockForUpdate()
                    ->get()
                    ->filter(fn (SupportConcern $c) => SupportRegisterArea::forConcern($c) === $scope);
                foreach ($openAreaConcerns as $concern) {
                    $concern->status = 'Closed';
                    $concern->outcome = $closureReason;
                    $concern->closed_at = now();
                    $concern->history = [
                        ...($concern->history ?? []),
                        [
                            'event' => 'closed_by_weekly_meeting',
                            'by' => $actor->id,
                            'at' => now()->toIso8601String(),
                            'outcome' => $closureReason,
                        ],
                    ];
                    $concern->version++;
                    $concern->save();
                }
                if ($scope === SupportRegisterArea::RETENTION) {
                    RolReviewAction::where('apprentice_id', $locked->id)
                        ->where('status', RolReviewAction::STATUS_OPEN)
                        ->update([
                            'status' => RolReviewAction::STATUS_CLOSED,
                            'closed_at' => now(),
                            'closed_by' => $actor->id,
                            'closure_note' => 'Closed by authorised decision in weekly meeting: '.$closureReason,
                        ]);
                }
            }

            $reminderHistory = $entry?->reminder_history ?? [];
            $dueStr = filled($data['action_due_date'] ?? null) ? (string) $data['action_due_date'] : ($nextReviewDate ?? $meetingDate);
            if ($owner) {
                $dedupKey = $owner->id.':'.$dueStr;
                $alreadyLogged = collect($reminderHistory)->contains('dedup_key', $dedupKey);
                if (! $alreadyLogged) {
                    $reminderHistory[] = [
                        'dedup_key' => $dedupKey,
                        'owner_id' => $owner->id,
                        'owner_name' => $owner->name,
                        'due_date' => $dueStr,
                        'kind' => 'initial_owner_reminder',
                        'sent_at' => now()->utc()->toIso8601String(),
                        'status' => 'logged',
                    ];
                }
            }

            $reasons = array_values(array_filter(array_map('strval', (array) ($data['agenda_reasons'] ?? []))));
            $payload = [
                'meeting_date' => $meetingDate,
                'apprentice_id' => $locked->id,
                'register_scope' => $scope,
                'recorded_by' => $actor->id,
                'owner_id' => $owner?->id,
                'request_token' => $token,
                'agenda_reasons' => $reasons,
                'outcome_code' => $outcomeCode,
                'impact_rating' => $impactRating,
                'next_review_date' => $nextReviewDate,
                'action_due_date' => filled($data['action_due_date'] ?? null) ? (string) $data['action_due_date'] : null,
                'support_shared_action_id' => $action?->id ?? $entry?->support_shared_action_id,
                'private_notes' => filled($data['private_notes'] ?? null) ? trim((string) $data['private_notes']) : null,
                'shareable_summary' => filled($data['shareable_summary'] ?? null) ? trim((string) $data['shareable_summary']) : null,
                'reminder_history' => $reminderHistory,
            ];

            if ($entry) {
                $entry->fill($payload);
                $entry->version++;
                $entry->history = [
                    ...($entry->history ?? []),
                    [
                        'event' => 'entry_updated',
                        'by' => $actor->id,
                        'outcome_code' => $outcomeCode,
                        'impact_rating' => $impactRating,
                        'at' => now()->utc()->toIso8601String(),
                    ],
                ];
                $entry->save();

                return $entry;
            }

            return SupportWeeklyMeetingEntry::create([
                ...$payload,
                'version' => 1,
                'history' => [[
                    'event' => 'entry_recorded',
                    'by' => $actor->id,
                    'outcome_code' => $outcomeCode,
                    'impact_rating' => $impactRating,
                    'at' => now()->utc()->toIso8601String(),
                ]],
            ]);
        });
    }

    public static function retryReminder(User $actor, SupportWeeklyMeetingEntry $entry): SupportWeeklyMeetingEntry
    {
        $apprentice = $entry->apprentice()->firstOrFail();
        abort_unless(SupportAccess::canAccessRegister($actor, $entry->register_scope, $apprentice), 403);

        return DB::transaction(function () use ($actor, $entry): SupportWeeklyMeetingEntry {
            $locked = SupportWeeklyMeetingEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();
            $owner = $locked->owner_id ? User::find($locked->owner_id) : null;
            if (! $owner) {
                throw ValidationException::withMessages(['owner_id' => 'Assign a staff owner before retrying a reminder.']);
            }
            $history = $locked->reminder_history ?? [];
            $history[] = [
                'dedup_key' => $owner->id.':retry:'.(count($history) + 1),
                'owner_id' => $owner->id,
                'owner_name' => $owner->name,
                'due_date' => $locked->action_due_date?->toDateString() ?? $locked->next_review_date?->toDateString(),
                'kind' => 'manual_retry_after_history_check',
                'sent_at' => now()->utc()->toIso8601String(),
                'by' => $actor->id,
                'status' => 'resent',
            ];
            $locked->reminder_history = $history;
            $locked->version++;
            $locked->save();

            return $locked;
        });
    }

    /**
     * Build role-appropriate meeting minutes so Support private notes, markers, and safeguarding details
     * never cross into Retention-only or non-team Tutor views.
     *
     * @return array<string, mixed>
     */
    public static function scopedMinutes(User $viewer, string $meetingDate): array
    {
        $canSupport = SupportAccess::hasSupport($viewer);
        $canRetention = SupportAccess::hasRetention($viewer);
        $isAssignedTutor = $viewer->active && $viewer->role === 'tutor' && ! $canSupport && ! $canRetention;

        if (! $canSupport && ! $canRetention && ! $isAssignedTutor) {
            abort(403, 'You are not authorised to open Support and Retention meeting minutes.');
        }

        if ($isAssignedTutor) {
            $tutorIds = Apprentice::where('tutor_id', $viewer->id)->pluck('id')->all();
            abort_unless($tutorIds !== [], 403, 'You have no assigned apprentices with meeting minutes.');
            $visibleIds = $tutorIds;
        } else {
            $visibleIds = SupportAccess::ids($viewer);
        }

        if (! Schema::hasTable('support_weekly_meeting_entries')) {
            return ['meeting_date' => $meetingDate, 'scope_label' => 'No entries', 'rows' => []];
        }

        $entries = SupportWeeklyMeetingEntry::with(['apprentice:id,reference,first_name,last_name,tutor_id', 'owner:id,name', 'recorder:id,name', 'sharedAction'])
            ->whereDate('meeting_date', $meetingDate)
            ->whereIn('apprentice_id', $visibleIds ?: [-1])
            ->orderBy('apprentice_id')
            ->orderBy('register_scope')
            ->get();

        $apprenticeIds = $entries->pluck('apprentice_id')->unique()->all();
        $referralsByApprentice = SupportReferral::whereIn('apprentice_id', $apprenticeIds)
            ->latest('id')
            ->get()
            ->groupBy('apprentice_id');

        $rows = [];
        foreach ($entries as $entry) {
            // Role filtering by register scope:
            if ($canRetention && ! $canSupport && $entry->register_scope !== SupportRegisterArea::RETENTION) {
                continue;
            }
            if ($canSupport && ! $canRetention && $entry->register_scope !== SupportRegisterArea::SUPPORT) {
                continue;
            }

            $showPrivateNotes = ($canSupport && $entry->register_scope === SupportRegisterArea::SUPPORT)
                || ($canRetention && $entry->register_scope === SupportRegisterArea::RETENTION);

            $permReferrals = $referralsByApprentice->get($entry->apprentice_id, collect())
                ->map(fn (SupportReferral $r) => $r->statusLabel())
                ->values()
                ->all();

            $rows[] = [
                'entry_id' => $entry->id,
                'apprentice_id' => $entry->apprentice_id,
                'apprentice_name' => $entry->apprentice?->first_name.' '.$entry->apprentice?->last_name,
                'apprentice_reference' => $entry->apprentice?->reference,
                'register_scope' => $isAssignedTutor ? 'tutor_summary' : $entry->register_scope,
                'register_label' => $isAssignedTutor ? 'Assigned Tutor summary' : SupportRegisterArea::label($entry->register_scope),
                'outcome_label' => self::OUTCOMES[$entry->outcome_code] ?? $entry->outcome_code,
                'impact_label' => $entry->impact_rating ? (SupportReviewLimits::IMPACT_RATINGS[$entry->impact_rating] ?? $entry->impact_rating) : 'Not recorded',
                'owner_name' => $entry->owner?->name ?? 'Unassigned',
                'next_review_date' => $entry->next_review_date?->toDateString(),
                'action_due_date' => $entry->action_due_date?->toDateString(),
                'shareable_summary' => $entry->shareable_summary ?? 'No tutor/shared summary recorded.',
                'private_notes' => $showPrivateNotes ? $entry->private_notes : null,
                'permitted_referrals' => $permReferrals,
                'reminder_count' => count($entry->reminder_history ?? []),
                'reminder_history' => $showPrivateNotes ? ($entry->reminder_history ?? []) : [],
            ];
        }

        $scopeLabel = $isAssignedTutor
            ? 'Assigned apprentice shareable summary only (private team notes excluded)'
            : ($canSupport && $canRetention
                ? 'Combined Support & Retention minutes'
                : ($canRetention ? 'Retention Register minutes only (private Support notes excluded)' : 'Support Register minutes only'));

        return [
            'meeting_date' => $meetingDate,
            'scope_label' => $scopeLabel,
            'rows' => $rows,
        ];
    }
}
