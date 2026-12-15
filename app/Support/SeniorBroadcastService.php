<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\CommunicationDelivery;
use App\Models\EmployerApprenticeGrant;
use App\Models\ProgrammeOutcome;
use App\Models\SeniorBroadcast;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Patch 08.2 Decision 3: Exceptional senior broadcasts for Admin, CEO, or scoped Centre Managers.
 */
class SeniorBroadcastService
{
    public const SCOPES = [
        'all_apprentices' => 'All active apprentices',
        'all_employers' => 'All active authorised employers',
        'centre' => 'All learners and staff for a group/centre',
        'group' => 'Specific tutor group',
        'attendance_date' => 'All apprentices scheduled on a specific date',
    ];

    public static function canBroadcast(User $user): bool
    {
        if (! $user->active || AccountLifecycle::blocked($user)) {
            return false;
        }

        return in_array($user->role, ['admin', 'ceo'], true) || CentreManagerAccess::workspace($user);
    }

    /**
     * @param  array<string, mixed>  $filter
     * @return array{scope: string, scope_label: string, recipient_count: int, recipients: list<array{id: int, name: string, role: string}>}
     */
    public static function preview(User $actor, string $scope, array $filter = []): array
    {
        abort_unless(self::canBroadcast($actor), 403);
        if (! array_key_exists($scope, self::SCOPES)) {
            throw ValidationException::withMessages(['target_scope' => 'Choose a valid broadcast audience scope.']);
        }

        $policy = in_array($actor->role, ['admin', 'ceo'], true) ? null : CentreManagerAccess::policy($actor);
        $allowedGroupIds = $policy && ! $policy['administrator'] ? ($policy['groups'] ?? []) : null;

        $endedApprenticeIds = ProgrammeOutcome::all(['apprentice_id', 'context'])
            ->filter(function (ProgrammeOutcome $o): bool {
                $status = $o->context['status'] ?? null;

                return in_array($status, ['Completed', 'Withdrawn', 'Transferred'], true)
                    || filled($o->context['epa_closure']['archived_at'] ?? null);
            })
            ->pluck('apprentice_id')
            ->all();

        $apprenticeQuery = Apprentice::query()
            ->when($endedApprenticeIds !== [], fn ($q) => $q->whereNotIn('id', $endedApprenticeIds));
        if ($allowedGroupIds !== null) {
            $apprenticeQuery->whereIn('tutor_group_id', $allowedGroupIds);
        }

        $users = [];
        $addUser = static function (?User $u) use (&$users): void {
            if (! $u || ! $u->active || AccountLifecycle::blocked($u)) {
                return;
            }
            $users[$u->id] = $u;
        };

        if ($scope === 'all_apprentices') {
            $userIds = $apprenticeQuery->whereNotNull('user_id')->pluck('user_id')->all();
            foreach (User::whereIn('id', $userIds)->orderBy('id')->get() as $u) {
                $addUser($u);
            }
        } elseif ($scope === 'all_employers') {
            $apprenticeIds = $apprenticeQuery->pluck('id')->all();
            if ($apprenticeIds !== []) {
                $apprentices = Apprentice::whereIn('id', $apprenticeIds)->get()->keyBy('id');
                $grants = EmployerApprenticeGrant::whereIn('apprentice_id', $apprenticeIds)
                    ->where('active', true)
                    ->get();
                foreach ($grants as $grant) {
                    $app = $apprentices->get($grant->apprentice_id);
                    if ($app && EmployerActions::valid($grant, $app)) {
                        $addUser(User::find($grant->user_id));
                    }
                }
            }
        } elseif (in_array($scope, ['group', 'centre'], true)) {
            $groupId = (int) ($filter['tutor_group_id'] ?? 0);
            $centreName = trim((string) ($filter['centre_name'] ?? ''));

            if ($scope === 'group' && $groupId > 0) {
                if ($allowedGroupIds !== null && ! in_array($groupId, $allowedGroupIds, true)) {
                    abort(403);
                }
                $group = TutorGroup::find($groupId);
                if ($group) {
                    $addUser($group->tutor_id ? User::find($group->tutor_id) : null);
                    foreach ($apprenticeQuery->where('tutor_group_id', $group->id)->get() as $app) {
                        $addUser($app->user_id ? User::find($app->user_id) : null);
                    }
                }
            } else {
                $sessionQuery = TrainingSession::where('state', '!=', 'Cancelled');
                if ($centreName !== '') {
                    $sessionQuery->where('centre_name', $centreName);
                }
                if ($allowedGroupIds !== null) {
                    $sessionQuery->whereIn('tutor_group_id', $allowedGroupIds);
                }
                $memberIds = [];
                foreach ($sessionQuery->get() as $sess) {
                    foreach ((array) $sess->members as $mid) {
                        $memberIds[(int) $mid] = (int) $mid;
                    }
                }
                if ($memberIds !== []) {
                    foreach (Apprentice::whereIn('id', array_values($memberIds))->get() as $app) {
                        $addUser($app->user_id ? User::find($app->user_id) : null);
                        $addUser($app->tutor_id ? User::find($app->tutor_id) : null);
                    }
                }
            }
        } elseif ($scope === 'attendance_date') {
            $date = (string) ($filter['attendance_date'] ?? '');
            $sessionQuery = TrainingSession::whereDate('session_date', $date)->where('state', '!=', 'Cancelled');
            if ($allowedGroupIds !== null) {
                $sessionQuery->whereIn('tutor_group_id', $allowedGroupIds);
            }
            $memberIds = [];
            foreach ($sessionQuery->get() as $sess) {
                foreach ((array) $sess->members as $mid) {
                    $memberIds[(int) $mid] = (int) $mid;
                }
            }
            if ($memberIds !== []) {
                foreach (Apprentice::whereIn('id', array_values($memberIds))->get() as $app) {
                    $addUser($app->user_id ? User::find($app->user_id) : null);
                }
            }
        }

        ksort($users);
        $list = array_values(array_map(fn (User $u) => [
            'id' => $u->id,
            'name' => $u->name,
            'role' => $u->role,
        ], $users));

        return [
            'scope' => $scope,
            'scope_label' => self::SCOPES[$scope],
            'recipient_count' => count($list),
            'recipients' => $list,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function send(User $actor, array $data): SeniorBroadcast
    {
        abort_unless(self::canBroadcast($actor), 403);
        if (empty($data['confirmed'])) {
            throw ValidationException::withMessages(['confirmed' => 'Confirm the target scope and recipient count before sending a senior broadcast.']);
        }

        $scope = (string) ($data['target_scope'] ?? '');
        $filter = is_array($data['target_filter'] ?? null) ? $data['target_filter'] : [];
        $preview = self::preview($actor, $scope, $filter);
        $urgency = ($data['urgency'] ?? 'routine') === 'emergency' ? 'emergency' : 'routine';

        $broadcast = SeniorBroadcast::create([
            'actor_user_id' => $actor->id,
            'target_scope' => $scope,
            'target_filter' => $filter,
            'subject' => trim((string) $data['subject']),
            'message' => trim((string) $data['message']),
            'recipient_count' => $preview['recipient_count'],
            'urgency' => $urgency,
            'confirmed_at' => now(),
            'dispatched_at' => now(),
        ]);

        foreach ($preview['recipients'] as $entry) {
            $user = User::find($entry['id']);
            if (! $user) {
                continue;
            }
            foreach (['portal', 'email'] as $channel) {
                $d = CommunicationDispatcher::queue(
                    'CN-10',
                    'session_changes',
                    'senior_broadcast',
                    $broadcast->id,
                    1,
                    $user,
                    $urgency === 'emergency' ? 'same_day_emergency' : 'senior_broadcast',
                    $channel,
                    [
                        'subject' => $broadcast->subject,
                        'action_url' => route('home.index'),
                        'actor_user_id' => $actor->id,
                        'payload' => ['lines' => [$broadcast->message]],
                    ]
                );
                if ($urgency === 'emergency' || $channel === 'portal') {
                    CommunicationDispatcher::dispatch($d);
                }
            }
        }

        return $broadcast;
    }
}
