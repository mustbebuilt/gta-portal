<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\AttendanceMark;
use App\Models\CentreManagerGrant;
use App\Models\CommunicationDelivery;
use App\Models\EmployerApprenticeGrant;
use App\Models\SessionChangeReceipt;
use App\Models\SessionChangeRevision;
use App\Models\TrainingSession;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Patch 08.2 Decision 3 (CN-10, QA-03..06):
 * Save & Notify diff preview, distinct recipient list, 30s reversible undo,
 * urgency tiers (>48h, <=48h, <=24h explicit receipt, same-day emergency),
 * same-day call follow-up & Centre Manager escalation, and replacement session linking.
 */
class SaveAndNotifyService
{
    public const TRACKED_FIELDS = [
        'session_date',
        'start_time',
        'end_time',
        'centre_name',
        'room_name',
        'delivery_mode',
        'cover_tutor_id',
        'state',
        'planned_learning',
    ];

    public const PORTAL_ONLY_FIELDS = ['room_name', 'cover_tutor_id'];

    public const INTERNAL_ONLY_FIELDS = ['internal_note', 'planned_learning'];

    /** @return list<array{user: User, role_label: string}> */
    public static function resolveRecipients(TrainingSession $session): array
    {
        $session->loadMissing('group');
        $memberIds = array_values(array_unique(array_map('intval', is_array($session->members) ? $session->members : [])));
        $recipients = [];

        $add = static function (?User $user, string $roleLabel) use (&$recipients): void {
            if (! $user || ! $user->active || AccountLifecycle::blocked($user)) {
                return;
            }
            if (! isset($recipients[$user->id])) {
                $recipients[$user->id] = ['user' => $user, 'role_label' => $roleLabel];
            }
        };

        if ($memberIds !== []) {
            $apprentices = Apprentice::whereIn('id', $memberIds)->orderBy('id')->get();
            $learnerUserIds = $apprentices->pluck('user_id')->filter()->unique()->values()->all();
            $learnerUsers = $learnerUserIds !== []
                ? User::whereIn('id', $learnerUserIds)->get()->keyBy('id')
                : collect();

            foreach ($apprentices as $apprentice) {
                $add($learnerUsers->get($apprentice->user_id), 'Apprentice');
                foreach (LifecycleCommunicationEvents::authorisedEmployerUsers($apprentice) as $emp) {
                    $add($emp, 'Employer release contact');
                }
            }
        }

        if ($session->group?->tutor_id) {
            $add(User::find($session->group->tutor_id), 'Tutor');
        }
        if ($session->cover_tutor_id) {
            $add(User::find($session->cover_tutor_id), 'Cover Tutor');
        }

        foreach (CommunicationDispatcher::selectStaffRecipients(
            User::where('active', true)->where('role', 'admin')->orderBy('id')->get()
        ) as $admin) {
            $add($admin, 'Centre Admin');
        }

        $grantUserIds = CentreManagerGrant::where('active', true)->pluck('user_id')->all();
        if ($grantUserIds !== []) {
            foreach (User::whereIn('id', $grantUserIds)->where('active', true)->orderBy('id')->get() as $manager) {
                $policy = CentreManagerAccess::policy($manager);
                if ($policy && ($policy['administrator'] || in_array((int) $session->tutor_group_id, $policy['groups'] ?? [], true))) {
                    $add($manager, 'Centre Manager');
                }
            }
        }

        foreach (User::where('active', true)->where('role', 'manager')->orderBy('id')->get() as $mgr) {
            if (isset($recipients[$mgr->id])) {
                continue;
            }
            $policy = CentreManagerAccess::policy($mgr);
            if ($policy && ($policy['administrator'] || in_array((int) $session->tutor_group_id, $policy['groups'] ?? [], true))) {
                $add($mgr, 'Centre Manager');
            }
        }

        return array_values($recipients);
    }

    /**
     * Build change diff, urgency tier, channel list, and exact recipient preview before committing.
     *
     * @param  array<string, mixed>  $proposed
     * @return array<string, mixed>
     */
    public static function preview(
        TrainingSession $session,
        array $proposed,
        ?CarbonInterface $now = null,
        string $action = 'edit',
        bool $isEmergency = false,
        bool $affectsAttendanceArrangements = false,
    ): array {
        $nowUk = UkWorkingCalendar::toUk($now ?? now());
        $changes = self::detectChanges($session, $proposed, $action);
        $changedKeys = array_keys($changes);

        if ($changedKeys === []) {
            return [
                'has_changes' => false,
                'notifies' => false,
                'action' => $action,
                'changed_fields' => [],
                'urgency_tier' => 'none',
                'channels' => [],
                'requires_receipt' => false,
                'bypass_undo' => false,
                'call_list_required' => false,
                'prominent_alert' => false,
                'hours_ahead' => null,
                'recipient_count' => 0,
                'recipients' => [],
                'audience_hash' => hash('sha256', 'none'),
                'button_label' => 'Save changes',
            ];
        }

        $nonInternal = array_values(array_diff($changedKeys, self::INTERNAL_ONLY_FIELDS));
        if ($nonInternal === []) {
            return [
                'has_changes' => true,
                'notifies' => false,
                'action' => $action,
                'changed_fields' => $changes,
                'urgency_tier' => 'none',
                'channels' => [],
                'requires_receipt' => false,
                'bypass_undo' => false,
                'call_list_required' => false,
                'prominent_alert' => false,
                'hours_ahead' => null,
                'recipient_count' => 0,
                'recipients' => [],
                'audience_hash' => hash('sha256', 'internal'),
                'button_label' => 'Save note',
            ];
        }

        $effectiveDate = (string) ($changes['session_date']['to'] ?? $session->session_date?->toDateString() ?? $nowUk->toDateString());
        $effectiveStart = substr((string) ($changes['start_time']['to'] ?? $session->start_time ?? '09:00'), 0, 5);
        $sessionStart = CarbonImmutable::parse($effectiveDate.' '.$effectiveStart, 'Europe/London');
        $hoursAhead = $nowUk->diffInSeconds($sessionStart, false) / 3600.0;

        $portalOnlyDiff = array_diff($nonInternal, self::PORTAL_ONLY_FIELDS) === []
            && ! in_array($action, ['cancel', 'weather_disruption', 'additional'], true)
            && ! $isEmergency
            && ! $affectsAttendanceArrangements;

        $sameDayCancel = ($action === 'cancel' || (($changes['state']['to'] ?? null) === 'Cancelled'))
            && $sessionStart->isSameDay($nowUk);

        $requiresReceipt = false;
        $bypassUndo = false;
        $callListRequired = false;
        $prominentAlert = false;

        if ($portalOnlyDiff) {
            $urgencyTier = 'portal_only';
            $channels = ['portal'];
        } elseif ($isEmergency || $action === 'weather_disruption' || $sameDayCancel) {
            $urgencyTier = 'same_day_emergency';
            $bypassUndo = true;
            $requiresReceipt = true;
            $callListRequired = true;
            $prominentAlert = true;
            $channels = ['portal', 'email'];
        } elseif ($hoursAhead <= 24.0) {
            $urgencyTier = 'receipt_le_24h';
            $requiresReceipt = true;
            $callListRequired = $action === 'cancel' || $sessionStart->isSameDay($nowUk);
            $prominentAlert = true;
            $channels = ['portal', 'email'];
        } elseif ($hoursAhead <= 48.0) {
            $urgencyTier = 'alert_le_48h';
            $prominentAlert = true;
            $channels = ['portal', 'email'];
        } else {
            $urgencyTier = 'standard_gt_48h';
            $channels = ['portal', 'email'];
        }

        if ($requiresReceipt && config('communications.sms_enabled') === true) {
            $channels[] = 'sms';
        }

        $rawRecipients = self::resolveRecipients($session);
        $recipientRows = [];
        $hashParts = [];
        foreach ($rawRecipients as $entry) {
            /** @var User $u */
            $u = $entry['user'];
            $recipientRows[] = [
                'id' => $u->id,
                'name' => $u->name,
                'role' => $u->role,
                'role_label' => $entry['role_label'],
                'channels' => $channels,
            ];
            $hashParts[] = $u->id.':'.implode(',', $channels);
        }
        sort($hashParts);

        $count = count($recipientRows);
        $noun = $count === 1 ? 'person' : 'people';
        $buttonLabel = match ($action) {
            'cancel' => "Cancel session and notify {$count} {$noun}",
            'additional' => "Add session and notify {$count} {$noun}",
            default => "Save changes and notify {$count} {$noun}",
        };

        return [
            'has_changes' => true,
            'notifies' => true,
            'action' => $action,
            'changed_fields' => $changes,
            'urgency_tier' => $urgencyTier,
            'channels' => $channels,
            'requires_receipt' => $requiresReceipt,
            'bypass_undo' => $bypassUndo,
            'call_list_required' => $callListRequired,
            'prominent_alert' => $prominentAlert,
            'hours_ahead' => round($hoursAhead, 2),
            'recipient_count' => $count,
            'recipients' => $recipientRows,
            'audience_hash' => hash('sha256', implode('|', $hashParts)),
            'button_label' => $buttonLabel,
        ];
    }

    /**
     * @param  array<string, mixed>  $proposed
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public static function commit(
        TrainingSession $session,
        User $actor,
        array $proposed,
        array $options = [],
        ?CarbonInterface $now = null,
    ): array {
        $saveMode = (string) ($options['save_mode'] ?? 'submit');
        if ($saveMode === 'draft') {
            return [
                'saved' => true,
                'draft' => true,
                'unchanged' => false,
                'notified' => false,
                'deliveries_queued' => 0,
                'revision' => null,
            ];
        }

        $nowUk = UkWorkingCalendar::toUk($now ?? now());
        $action = (string) ($options['action'] ?? 'edit');
        $isEmergency = (bool) ($options['is_emergency'] ?? false);
        $affectsAttendance = (bool) ($options['affects_attendance_arrangements'] ?? false);
        $requestToken = filled($options['request_token'] ?? null) ? trim((string) $options['request_token']) : null;

        $result = DB::transaction(function () use (
            $session,
            $actor,
            $proposed,
            $options,
            $nowUk,
            $action,
            $isEmergency,
            $affectsAttendance,
            $requestToken
        ): array {
            $locked = TrainingSession::whereKey($session->id)->lockForUpdate()->firstOrFail();

            if ($requestToken) {
                $existing = SessionChangeRevision::where('training_session_id', $locked->id)
                    ->where('request_token', $requestToken)
                    ->first();
                if ($existing) {
                    return [
                        'saved' => true,
                        'draft' => false,
                        'duplicate_retry' => true,
                        'unchanged' => false,
                        'notified' => $existing->recipient_count > 0,
                        'deliveries_queued' => 0,
                        'revision' => $existing,
                    ];
                }
            }

            $preview = self::preview($locked, $proposed, $nowUk, $action, $isEmergency, $affectsAttendance);
            if (! $preview['has_changes']) {
                return [
                    'saved' => false,
                    'draft' => false,
                    'duplicate_retry' => false,
                    'unchanged' => true,
                    'notified' => false,
                    'deliveries_queued' => 0,
                    'revision' => null,
                    'preview' => $preview,
                ];
            }

            if (array_key_exists('preview_recipient_count', $options) && $options['preview_recipient_count'] !== null) {
                $expectedCount = (int) $options['preview_recipient_count'];
                if ($preview['notifies'] && $preview['recipient_count'] > $expectedCount) {
                    throw ValidationException::withMessages([
                        'audience_expanded' => "The affected audience increased from {$expectedCount} to {$preview['recipient_count']} people since preview. Review the refreshed recipients before saving.",
                    ]);
                }
            }

            $beforeSnapshot = self::snapshot($locked);

            foreach ($preview['changed_fields'] as $field => $diff) {
                if ($field === 'internal_note') {
                    continue;
                }
                if ($field === 'state' && $diff['to'] === 'Cancelled') {
                    $locked->state = 'Cancelled';
                    $locked->cancellation_reason = (string) ($proposed['reason'] ?? $proposed['cancellation_reason'] ?? 'Cancelled');
                } else {
                    $locked->{$field} = $diff['to'];
                }
            }

            $history = is_array($locked->history) ? $locked->history : [];
            $history[] = [
                'event' => ($preview['changed_fields']['state']['to'] ?? null) === 'Cancelled' ? 'session_cancelled' : 'session_changed',
                'by' => $actor->id,
                'at' => $nowUk->toIso8601String(),
                'changed_fields' => array_keys($preview['changed_fields']),
                'note' => $proposed['internal_note'] ?? ($proposed['reason'] ?? null),
            ];
            $locked->history = $history;
            $locked->version = ((int) $locked->version) + 1;
            $locked->save();

            $afterSnapshot = self::snapshot($locked);
            $revNumber = ((int) SessionChangeRevision::where('training_session_id', $locked->id)->max('revision_number')) + 1;

            $undoSeconds = ($preview['notifies'] && ! $preview['bypass_undo'])
                ? max(0, (int) config('communications.undo_window_seconds', 30))
                : 0;
            $undoToken = $undoSeconds > 0 ? Str::random(40) : null;
            $undoExpiresAt = $undoToken ? $nowUk->copy()->addSeconds($undoSeconds) : null;

            $revision = SessionChangeRevision::create([
                'training_session_id' => $locked->id,
                'revision_number' => $revNumber,
                'actor_user_id' => $actor->id,
                'change_type' => $preview['notifies'] ? $action : 'internal_note',
                'changed_fields' => $preview['changed_fields'],
                'before_snapshot' => $beforeSnapshot,
                'after_snapshot' => $afterSnapshot,
                'urgency_tier' => $preview['urgency_tier'],
                'is_emergency' => $isEmergency || $preview['bypass_undo'],
                'undo_token' => $undoToken,
                'undo_expires_at' => $undoExpiresAt,
                'recipient_count' => $preview['recipient_count'],
                'preview_audience_hash' => $preview['audience_hash'],
                'request_token' => $requestToken,
                'note' => filled($proposed['internal_note'] ?? null)
                    ? trim((string) $proposed['internal_note'])
                    : (filled($proposed['reason'] ?? null) ? trim((string) $proposed['reason']) : null),
            ]);

            $queuedCount = 0;
            if ($preview['notifies']) {
                $message = self::formatNotice($locked, $preview, $revision);

                foreach ($preview['recipients'] as $entry) {
                    /** @var User $recipient */
                    $recipient = User::findOrFail($entry['id']);

                    foreach ($entry['channels'] as $channel) {
                        CommunicationDispatcher::queue(
                            'CN-10',
                            'session_changes',
                            'session_change_revision',
                            $revision->id,
                            $revision->revision_number,
                            $recipient,
                            $preview['urgency_tier'],
                            $channel,
                            [
                                'subject' => $message['subject'],
                                'action_url' => route('session-notify.show', $revision->id),
                                'actor_user_id' => $actor->id,
                                'undo_token' => $undoToken,
                                'undo_expires_at' => $undoExpiresAt,
                                'payload' => [
                                    'lines' => $message['lines'],
                                    'body' => implode(' ', $message['lines']),
                                    'action_label' => $preview['requires_receipt'] ? 'Confirm receipt' : 'View session details',
                                    'prominent_alert' => $preview['prominent_alert'],
                                    'requires_receipt' => $preview['requires_receipt'],
                                    'session_id' => $locked->id,
                                    'revision_id' => $revision->id,
                                ],
                            ]
                        );
                        $queuedCount++;
                    }

                    if ($preview['requires_receipt']) {
                        SessionChangeReceipt::firstOrCreate(
                            ['revision_id' => $revision->id, 'recipient_user_id' => $recipient->id],
                            [
                                'recipient_role' => $entry['role_label'],
                                'channel' => implode(',', $entry['channels']),
                                'status' => $preview['call_list_required'] ? 'call_needed' : 'issued',
                            ]
                        );
                    }
                }
            }

            return [
                'saved' => true,
                'draft' => false,
                'duplicate_retry' => false,
                'unchanged' => false,
                'notified' => $preview['notifies'],
                'deliveries_queued' => $queuedCount,
                'revision' => $revision,
                'preview' => $preview,
            ];
        });

        if (($result['saved'] ?? false)
            && ! ($result['draft'] ?? false)
            && ! ($result['duplicate_retry'] ?? false)
            && ($result['notified'] ?? false)
            && ($result['preview']['bypass_undo'] ?? false)
            && $result['revision'] instanceof SessionChangeRevision
        ) {
            self::dispatchRevision($result['revision'], $nowUk);
        }

        return $result;
    }

    /**
     * Dispatch pending deliveries for one revision after undo window expires (or immediately for emergency),
     * rechecking recipient active state and current employer grant before dispatch.
     *
     * @return array<string, int>
     */
    public static function dispatchRevision(SessionChangeRevision $revision, ?CarbonInterface $now = null): array
    {
        $revision->refresh();
        $nowUk = UkWorkingCalendar::toUk($now ?? now());

        if ($revision->undone_at !== null) {
            return ['dispatched' => 0, 'suppressed' => 0, 'held' => 0, 'failed' => 0];
        }

        if ($revision->undo_expires_at && $nowUk->lt($revision->undo_expires_at) && ! $revision->is_emergency) {
            return ['dispatched' => 0, 'suppressed' => 0, 'held' => 0, 'failed' => 0];
        }

        $session = $revision->session()->with('group')->first();
        if (! $session) {
            return ['dispatched' => 0, 'suppressed' => 0, 'held' => 0, 'failed' => 0];
        }

        $deliveries = CommunicationDelivery::where('source_type', 'session_change_revision')
            ->where('source_id', $revision->id)
            ->where('source_version', $revision->revision_number)
            ->whereIn('status', ['queued', 'held', 'failed'])
            ->orderBy('id')
            ->get();

        // Clear undo_expires_at gate on simulated/test time travel past the 30s window.
        foreach ($deliveries as $delivery) {
            if ($delivery->undo_expires_at && $nowUk->gte($delivery->undo_expires_at)) {
                $delivery->undo_expires_at = null;
                $delivery->save();
            }
        }

        $stats = ['dispatched' => 0, 'suppressed' => 0, 'held' => 0, 'failed' => 0];
        $guard = self::recipientGuard($session, $revision);

        foreach ($deliveries as $delivery) {
            $after = CommunicationDispatcher::dispatch($delivery, $guard);
            if ($after->status === 'provider_accepted') {
                $stats['dispatched']++;
            } elseif ($after->status === 'suppressed') {
                $stats['suppressed']++;
                SessionChangeReceipt::where('revision_id', $revision->id)
                    ->where('recipient_user_id', $after->recipient_user_id)
                    ->whereIn('status', ['issued', 'call_needed'])
                    ->update(['status' => 'suppressed']);
            } elseif ($after->status === 'failed') {
                $stats['failed']++;
                SessionChangeReceipt::where('revision_id', $revision->id)
                    ->where('recipient_user_id', $after->recipient_user_id)
                    ->whereIn('status', ['issued', 'call_needed'])
                    ->update(['status' => 'failed']);
            } else {
                $stats['held']++;
            }
        }

        if ($revision->dispatched_at === null) {
            $revision->update(['dispatched_at' => $nowUk]);
        }

        return $stats;
    }

    /** @return array<string, int> */
    public static function dispatchDueRevisions(?CarbonInterface $now = null): array
    {
        $nowUk = UkWorkingCalendar::toUk($now ?? now());
        $revisions = SessionChangeRevision::whereNull('undone_at')
            ->whereNull('dispatched_at')
            ->where(function ($q) use ($nowUk): void {
                $q->whereNull('undo_expires_at')->orWhere('undo_expires_at', '<=', $nowUk);
            })
            ->orderBy('id')
            ->get();

        $totals = ['revisions' => 0, 'dispatched' => 0, 'suppressed' => 0, 'held' => 0, 'failed' => 0];
        foreach ($revisions as $revision) {
            $res = self::dispatchRevision($revision, $nowUk);
            $totals['revisions']++;
            foreach (['dispatched', 'suppressed', 'held', 'failed'] as $k) {
                $totals[$k] += $res[$k];
            }
        }

        return $totals;
    }

    /**
     * Reverse a still-pending revision within its 30s undo window without overwriting newer work.
     *
     * @return array<string, mixed>
     */
    public static function undo(SessionChangeRevision $revision, User $actor, ?CarbonInterface $now = null): array
    {
        $nowUk = UkWorkingCalendar::toUk($now ?? now());

        return DB::transaction(function () use ($revision, $actor, $nowUk): array {
            $rev = SessionChangeRevision::whereKey($revision->id)->lockForUpdate()->firstOrFail();
            $session = TrainingSession::whereKey($rev->training_session_id)->lockForUpdate()->firstOrFail();

            if ($rev->undone_at !== null) {
                return ['undone' => false, 'correction_required' => false, 'message' => 'This change has already been undone.'];
            }

            if ($rev->dispatched_at !== null || ! $rev->undo_token || ! $rev->undo_expires_at || $nowUk->gt($rev->undo_expires_at)) {
                return [
                    'undone' => false,
                    'correction_required' => true,
                    'message' => 'The 30-second undo window has passed or dispatch has started. Send a correction update instead.',
                ];
            }

            $newerExists = SessionChangeRevision::where('training_session_id', $session->id)
                ->where('revision_number', '>', $rev->revision_number)
                ->exists();
            $expectedVersion = (int) ($rev->after_snapshot['version'] ?? -1);
            $laterMarksExist = AttendanceMark::where('training_session_id', $session->id)
                ->where('updated_at', '>', $rev->created_at)
                ->exists();

            if ($newerExists || $session->version !== $expectedVersion || $laterMarksExist) {
                return [
                    'undone' => false,
                    'correction_required' => true,
                    'message' => 'Another change or signed register update intervened after this revision. Make a formal correction instead.',
                ];
            }

            $cancelledDeliveries = CommunicationDispatcher::cancelPendingByUndoToken($rev->undo_token, $actor);

            SessionChangeReceipt::where('revision_id', $rev->id)
                ->whereIn('status', ['issued', 'call_needed'])
                ->update(['status' => 'cancelled']);

            $before = is_array($rev->before_snapshot) ? $rev->before_snapshot : [];
            foreach (['session_date', 'start_time', 'end_time', 'centre_name', 'room_name', 'delivery_mode', 'cover_tutor_id', 'state', 'cancellation_reason', 'planned_learning'] as $field) {
                if (array_key_exists($field, $before)) {
                    $session->{$field} = $before[$field];
                }
            }
            $history = is_array($session->history) ? $session->history : [];
            $history[] = [
                'event' => 'session_change_undone',
                'by' => $actor->id,
                'at' => $nowUk->toIso8601String(),
                'reverted_revision' => $rev->revision_number,
            ];
            $session->history = $history;
            $session->version++;
            $session->save();

            $rev->undone_at = $nowUk;
            $rev->undone_by = $actor->id;
            $rev->save();

            return [
                'undone' => true,
                'correction_required' => false,
                'cancelled_deliveries' => $cancelledDeliveries,
                'message' => 'Session changes reversed and queued notifications cancelled.',
            ];
        });
    }

    public static function acknowledgeReceipt(SessionChangeRevision $revision, User $recipient): SessionChangeReceipt
    {
        $receipt = SessionChangeReceipt::where('revision_id', $revision->id)
            ->where('recipient_user_id', $recipient->id)
            ->firstOrFail();

        if (! $receipt->acknowledged_at) {
            $receipt->update([
                'status' => 'acknowledged',
                'acknowledged_at' => now(),
            ]);
        }

        $deliveries = CommunicationDelivery::where('source_type', 'session_change_revision')
            ->where('source_id', $revision->id)
            ->where('recipient_user_id', $recipient->id)
            ->get();

        foreach ($deliveries as $delivery) {
            CommunicationDispatcher::acknowledge($delivery, $recipient);
        }

        return $receipt->fresh();
    }

    public static function recordCallFollowup(
        SessionChangeRevision $revision,
        SessionChangeReceipt $receipt,
        User $caller,
        string $outcome,
        bool $confirmed = false,
        bool $escalate = false,
        ?int $centreManagerId = null,
    ): SessionChangeReceipt {
        abort_unless((int) $receipt->revision_id === (int) $revision->id, 404);

        $status = $confirmed ? 'called_confirmed' : ($escalate ? 'escalated' : 'call_needed');
        $escalationTarget = null;

        if ($escalate) {
            $targetUser = $centreManagerId
                ? User::whereKey($centreManagerId)->where('active', true)->first()
                : self::resolveCentreManager($revision->session);
            $escalationTarget = $targetUser?->id;

            if ($targetUser) {
                $d = CommunicationDispatcher::queue(
                    'CN-10',
                    'session_changes',
                    'session_change_escalation',
                    $receipt->id,
                    1,
                    $targetUser,
                    'escalated_unconfirmed',
                    'portal',
                    [
                        'subject' => 'Centre Manager escalation: unconfirmed urgent session change',
                        'action_url' => route('session-notify.show', $revision->id),
                        'actor_user_id' => $caller->id,
                        'payload' => [
                            'lines' => [
                                'Urgent session change notification could not be confirmed by '.($receipt->recipient?->name ?? 'recipient').'.',
                                'Call outcome: '.$outcome,
                            ],
                        ],
                    ]
                );
                CommunicationDispatcher::dispatch($d);
            }
        }

        $receipt->update([
            'status' => $status,
            'called_by' => $caller->id,
            'called_at' => now(),
            'call_outcome' => trim($outcome),
            'acknowledged_at' => $confirmed ? ($receipt->acknowledged_at ?? now()) : $receipt->acknowledged_at,
            'escalated_at' => $escalate ? now() : $receipt->escalated_at,
            'escalated_to' => $escalate ? $escalationTarget : $receipt->escalated_to,
        ]);

        return $receipt->fresh();
    }

    /** @return array<string, int> */
    public static function receiptCounts(SessionChangeRevision $revision): array
    {
        $rows = $revision->receipts()->get(['status']);
        $acknowledged = $rows->whereIn('status', ['acknowledged', 'called_confirmed'])->count();
        $callNeeded = $rows->where('status', 'call_needed')->count();
        $escalated = $rows->where('status', 'escalated')->count();
        $failed = $rows->where('status', 'failed')->count();
        $issued = $rows->whereNotIn('status', ['cancelled', 'suppressed'])->count();
        $outstanding = $rows->whereIn('status', ['issued', 'call_needed', 'escalated', 'failed'])->count();

        return [
            'issued' => $issued,
            'acknowledged' => $acknowledged,
            'outstanding' => $outstanding,
            'call_needed' => $callNeeded,
            'called_confirmed' => $rows->where('status', 'called_confirmed')->count(),
            'escalated' => $escalated,
            'failed' => $failed,
        ];
    }

    public static function linkReplacementSession(
        TrainingSession $cancelled,
        TrainingSession $replacement,
        User $actor,
    ): SessionChangeRevision {
        if ($cancelled->state !== 'Cancelled') {
            throw ValidationException::withMessages(['cancelled_session' => 'Only a cancelled session can be linked to a replacement session.']);
        }
        if ($replacement->id === $cancelled->id || $replacement->state === 'Cancelled') {
            throw ValidationException::withMessages(['replacement_session_id' => 'Choose a separate active replacement training session.']);
        }

        return DB::transaction(function () use ($cancelled, $replacement, $actor): SessionChangeRevision {
            $c = TrainingSession::whereKey($cancelled->id)->lockForUpdate()->firstOrFail();
            $r = TrainingSession::whereKey($replacement->id)->lockForUpdate()->firstOrFail();

            $r->replaces_session_id = $c->id;
            $rh = is_array($r->history) ? $r->history : [];
            $rh[] = [
                'event' => 'replacement_session_linked',
                'by' => $actor->id,
                'at' => now()->toIso8601String(),
                'replaces_session_id' => $c->id,
            ];
            $r->history = $rh;
            $r->save();

            $ch = is_array($c->history) ? $c->history : [];
            $ch[] = [
                'event' => 'replacement_session_linked',
                'by' => $actor->id,
                'at' => now()->toIso8601String(),
                'replacement_session_id' => $r->id,
            ];
            $c->history = $ch;
            $c->save();

            $latestRev = SessionChangeRevision::where('training_session_id', $c->id)
                ->orderByDesc('revision_number')
                ->first();

            if ($latestRev) {
                $latestRev->update(['replacement_session_id' => $r->id]);

                return $latestRev->fresh();
            }

            return SessionChangeRevision::create([
                'training_session_id' => $c->id,
                'revision_number' => 1,
                'actor_user_id' => $actor->id,
                'change_type' => 'replacement_linked',
                'changed_fields' => ['replacement_session_id' => ['from' => null, 'to' => $r->id]],
                'before_snapshot' => self::snapshot($c),
                'after_snapshot' => self::snapshot($c),
                'urgency_tier' => 'portal_only',
                'is_emergency' => false,
                'replacement_session_id' => $r->id,
                'recipient_count' => 0,
            ]);
        });
    }

    /** Record and notify when AttendanceController::cancel() cancels an upcoming session. */
    public static function recordExternalCancellation(TrainingSession $session, User $actor, string $reason): ?SessionChangeRevision
    {
        $nowUk = UkWorkingCalendar::toUk(now());
        $sessionStart = CarbonImmutable::parse($session->session_date->toDateString().' '.substr((string) $session->start_time, 0, 5), 'Europe/London');
        $sameDay = $sessionStart->isSameDay($nowUk);
        $hoursAhead = $nowUk->diffInSeconds($sessionStart, false) / 3600.0;

        $urgencyTier = $sameDay ? 'same_day_emergency' : ($hoursAhead <= 24.0 ? 'receipt_le_24h' : ($hoursAhead <= 48.0 ? 'alert_le_48h' : 'standard_gt_48h'));
        $requiresReceipt = $sameDay || $hoursAhead <= 24.0;
        $channels = ['portal', 'email'];
        $recipients = self::resolveRecipients($session);

        $revNumber = ((int) SessionChangeRevision::where('training_session_id', $session->id)->max('revision_number')) + 1;
        $revision = SessionChangeRevision::create([
            'training_session_id' => $session->id,
            'revision_number' => $revNumber,
            'actor_user_id' => $actor->id,
            'change_type' => 'cancel',
            'changed_fields' => ['state' => ['from' => 'Planned', 'to' => 'Cancelled']],
            'before_snapshot' => self::snapshot($session) + ['state' => 'Planned'],
            'after_snapshot' => self::snapshot($session),
            'urgency_tier' => $urgencyTier,
            'is_emergency' => $sameDay,
            'recipient_count' => count($recipients),
            'note' => $reason,
        ]);

        $dateLabel = $session->session_date->format('j F Y');
        $centre = $session->centre_name ?: ($session->group?->name ?? 'GTA Centre');
        $copy = "GTA training on {$dateLabel} at {$centre} is cancelled. Please do not travel. Contact your employer about work arrangements. Confirm receipt or call 01302 832831.";

        foreach ($recipients as $entry) {
            /** @var User $u */
            $u = $entry['user'];
            foreach ($channels as $ch) {
                CommunicationDispatcher::queue(
                    'CN-10',
                    'session_changes',
                    'session_change_revision',
                    $revision->id,
                    $revision->revision_number,
                    $u,
                    $urgencyTier,
                    $ch,
                    [
                        'subject' => 'Cancelled GTA training on '.$dateLabel,
                        'action_url' => route('session-notify.show', $revision->id),
                        'actor_user_id' => $actor->id,
                        'payload' => ['lines' => [$copy, 'Reason: '.$reason]],
                    ]
                );
            }
            if ($requiresReceipt) {
                SessionChangeReceipt::firstOrCreate(
                    ['revision_id' => $revision->id, 'recipient_user_id' => $u->id],
                    [
                        'recipient_role' => $entry['role_label'],
                        'channel' => implode(',', $channels),
                        'status' => ($sameDay ? 'call_needed' : 'issued'),
                    ]
                );
            }
        }

        if ($sameDay) {
            self::dispatchRevision($revision, $nowUk);
        }

        return $revision;
    }

    /** @param array<string, mixed> $proposed */
    private static function detectChanges(TrainingSession $session, array $proposed, string $action): array
    {
        if ($action === 'cancel' && $session->state !== 'Cancelled') {
            $proposed['state'] = 'Cancelled';
        }

        $changes = [];
        foreach (self::TRACKED_FIELDS as $field) {
            if (! array_key_exists($field, $proposed)) {
                continue;
            }
            $current = match ($field) {
                'session_date' => $session->session_date?->toDateString(),
                'start_time', 'end_time' => $session->{$field} ? substr((string) $session->{$field}, 0, 5) : null,
                'cover_tutor_id' => $session->cover_tutor_id !== null ? (int) $session->cover_tutor_id : null,
                default => $session->{$field},
            };
            $next = match ($field) {
                'start_time', 'end_time' => filled($proposed[$field]) ? substr((string) $proposed[$field], 0, 5) : null,
                'cover_tutor_id' => filled($proposed[$field]) ? (int) $proposed[$field] : null,
                'session_date' => filled($proposed[$field]) ? (string) $proposed[$field] : null,
                default => is_string($proposed[$field]) ? trim($proposed[$field]) : $proposed[$field],
            };
            if ($next === '' && $current === null) {
                continue;
            }
            if ($current !== $next) {
                $changes[$field] = ['from' => $current, 'to' => $next];
            }
        }

        if (filled($proposed['internal_note'] ?? null)) {
            $changes['internal_note'] = ['from' => null, 'to' => trim((string) $proposed['internal_note'])];
        }

        return $changes;
    }

    /** @return array<string, mixed> */
    private static function snapshot(TrainingSession $session): array
    {
        return [
            'version' => (int) $session->version,
            'session_date' => $session->session_date?->toDateString(),
            'start_time' => $session->start_time ? substr((string) $session->start_time, 0, 5) : null,
            'end_time' => $session->end_time ? substr((string) $session->end_time, 0, 5) : null,
            'centre_name' => $session->centre_name,
            'room_name' => $session->room_name,
            'delivery_mode' => $session->delivery_mode,
            'cover_tutor_id' => $session->cover_tutor_id,
            'state' => $session->state,
            'cancellation_reason' => $session->cancellation_reason,
            'planned_learning' => $session->planned_learning,
        ];
    }

    /** @return array{subject: string, lines: list<string>} */
    private static function formatNotice(TrainingSession $session, array $preview, SessionChangeRevision $revision): array
    {
        $dateLabel = $session->session_date ? $session->session_date->format('j F Y') : 'upcoming session';
        $centre = $session->centre_name ?: ($session->group?->name ?? 'GTA Centre');

        if (($preview['changed_fields']['state']['to'] ?? null) === 'Cancelled' || $preview['action'] === 'cancel') {
            return [
                'subject' => 'Cancelled GTA training on '.$dateLabel,
                'lines' => [
                    "GTA training on {$dateLabel} at {$centre} is cancelled. Please do not travel. Contact your employer about work arrangements. Confirm receipt or call 01302 832831.",
                    ...($revision->note ? ['Reason: '.$revision->note] : []),
                ],
            ];
        }

        $summaryParts = [];
        foreach ($preview['changed_fields'] as $field => $diff) {
            if ($field === 'internal_note') {
                continue;
            }
            $label = str_replace('_', ' ', ucfirst($field));
            $summaryParts[] = "{$label}: ".($diff['from'] ?? 'Not set').' → '.($diff['to'] ?? 'Not set');
        }

        $prefix = $preview['requires_receipt']
            ? 'Urgent session update requiring confirmation: '
            : ($preview['prominent_alert'] ? 'Important session update: ' : 'Session update: ');

        return [
            'subject' => $prefix.($session->name ?: 'GTA Training').' ('.$dateLabel.')',
            'lines' => [
                "Training session '{$session->name}' ({$centre}) has updated details:",
                implode('; ', $summaryParts).'.',
                ...($preview['requires_receipt'] ? ['Please sign in and confirm receipt, or call '.config('communications.help_phone', '01302 832831').'.'] : []),
            ],
        ];
    }

    private static function recipientGuard(TrainingSession $session, SessionChangeRevision $revision): callable
    {
        $memberIds = array_values(array_unique(array_map('intval', is_array($session->members) ? $session->members : [])));
        $apprentices = $memberIds !== [] ? Apprentice::whereIn('id', $memberIds)->get() : collect();

        return static function (CommunicationDelivery $delivery, User $recipient) use ($apprentices, $revision): bool {
            if ($revision->undone_at !== null) {
                return false;
            }
            if ($recipient->role === 'employer') {
                if ($apprentices->isEmpty()) {
                    return false;
                }
                foreach ($apprentices as $apprentice) {
                    $grant = EmployerApprenticeGrant::where('apprentice_id', $apprentice->id)
                        ->where('user_id', $recipient->id)
                        ->where('active', true)
                        ->first();
                    if ($grant && EmployerActions::valid($grant, $apprentice)) {
                        return true;
                    }
                }

                return false;
            }

            return true;
        };
    }

    private static function resolveCentreManager(?TrainingSession $session): ?User
    {
        $managers = CommunicationDispatcher::selectStaffRecipients(
            User::where('active', true)->whereIn('role', ['manager', 'admin'])->orderBy('id')->get()
        );
        if ($session) {
            foreach ($managers as $u) {
                if ($u->role === 'manager') {
                    $policy = CentreManagerAccess::policy($u);
                    if ($policy && ($policy['administrator'] || in_array((int) $session->tutor_group_id, $policy['groups'] ?? [], true))) {
                        return $u;
                    }
                }
            }
        }

        return collect($managers)->firstWhere('role', 'admin') ?? ($managers[0] ?? null);
    }
}
