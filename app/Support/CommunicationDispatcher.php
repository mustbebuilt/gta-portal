<?php

namespace App\Support;

use App\Mail\PortalCommunicationMail;
use App\Models\CommunicationDelivery;
use App\Models\CommunicationEvent;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class CommunicationDispatcher
{
    public static function sendKey(
        string $eventCode,
        string $sourceType,
        int|string $sourceId,
        int $sourceVersion,
        int|string $recipientId,
        string $stage = 'initial',
        string $channel = 'email',
    ): string {
        return hash('sha256', implode('|', [
            strtoupper(trim($eventCode)),
            trim($sourceType),
            (string) $sourceId,
            (string) $sourceVersion,
            (string) $recipientId,
            trim($stage),
            strtolower(trim($channel)),
        ]));
    }

    /** @return list<string> */
    public static function pilotAllowedEmails(): array
    {
        $configured = config('communications.pilot_allowed_recipients', []);
        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }
        if (! is_array($configured)) {
            return [];
        }

        $emails = [];
        foreach ($configured as $email) {
            if (! is_string($email)) {
                continue;
            }
            $normalized = strtolower(trim($email));
            if ($normalized !== '') {
                $emails[$normalized] = $normalized;
            }
        }

        return array_values($emails);
    }

    public static function pilotIsolationActive(): bool
    {
        return config('communications.pilot_only') === true
            || self::pilotAllowedEmails() !== [];
    }

    public static function recipientAllowedByPilot(?User $user): bool
    {
        if (! self::pilotIsolationActive()) {
            return true;
        }
        if (! $user || ! filled($user->email)) {
            return false;
        }

        return in_array(strtolower(trim($user->email)), self::pilotAllowedEmails(), true);
    }

    /**
     * Filter & deduplicate staff/fallback recipients, strictly excluding non-pilot staff when pilot isolation is active.
     *
     * @param  iterable<int, ?User>  $candidates
     * @return list<User>
     */
    public static function selectStaffRecipients(iterable $candidates, bool $single = false): array
    {
        $selected = [];
        foreach ($candidates as $candidate) {
            if (! $candidate instanceof User || ! $candidate->active || AccountLifecycle::blocked($candidate)) {
                continue;
            }
            if (! self::recipientAllowedByPilot($candidate)) {
                continue;
            }
            $selected[$candidate->id] = $candidate;
            if ($single) {
                break;
            }
        }

        return array_values($selected);
    }

    public static function workflowEnabled(string $workflow): bool
    {
        return config('communications.enabled') === true
            && config('communications.'.$workflow) === true;
    }

    /**
     * Queue one idempotent delivery record keyed by send_key.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function queue(
        string $eventCode,
        string $workflow,
        string $sourceType,
        int|string $sourceId,
        int $sourceVersion,
        User $recipient,
        string $stage = 'initial',
        string $channel = 'email',
        array $attributes = [],
    ): CommunicationDelivery {
        $sendKey = self::sendKey($eventCode, $sourceType, $sourceId, $sourceVersion, $recipient->id, $stage, $channel);

        return DB::transaction(function () use (
            $sendKey,
            $eventCode,
            $workflow,
            $sourceType,
            $sourceId,
            $sourceVersion,
            $recipient,
            $stage,
            $channel,
            $attributes
        ): CommunicationDelivery {
            $existing = CommunicationDelivery::where('send_key', $sendKey)->first();
            if ($existing) {
                return $existing;
            }

            $undoSeconds = (int) ($attributes['undo_seconds'] ?? 0);
            $undoToken = $attributes['undo_token'] ?? ($undoSeconds > 0 ? Str::random(40) : null);
            $undoExpires = $attributes['undo_expires_at'] ?? ($undoSeconds > 0 ? now()->addSeconds($undoSeconds) : null);

            $delivery = CommunicationDelivery::create([
                'send_key' => $sendKey,
                'event_code' => $eventCode,
                'workflow' => $workflow,
                'source_type' => $sourceType,
                'source_id' => is_numeric($sourceId) ? (int) $sourceId : null,
                'source_version' => $sourceVersion,
                'stage' => $stage,
                'channel' => $channel,
                'recipient_user_id' => $recipient->id,
                'recipient_role' => $recipient->role,
                'recipient_email_hash' => $recipient->email ? hash('sha256', strtolower(trim($recipient->email))) : null,
                'subject' => $attributes['subject'] ?? null,
                'action_url' => $attributes['action_url'] ?? null,
                'status' => $attributes['status'] ?? 'queued',
                'undo_token' => $undoToken,
                'undo_expires_at' => $undoExpires instanceof CarbonInterface ? $undoExpires : null,
                'scheduled_for' => $attributes['scheduled_for'] ?? null,
                'actor_user_id' => $attributes['actor_user_id'] ?? null,
                'payload' => $attributes['payload'] ?? [],
            ]);

            self::recordEvent($delivery, 'queued', $attributes['actor_user_id'] ?? null, 'Queued '.$eventCode.' ('.$channel.')');

            return $delivery;
        });
    }

    public static function dispatch(
        CommunicationDelivery $delivery,
        ?callable $guard = null,
        ?callable $sender = null,
    ): CommunicationDelivery {
        $delivery->refresh();

        if (in_array($delivery->status, ['provider_accepted', 'acknowledged', 'cancelled', 'suppressed'], true)) {
            return $delivery;
        }

        // Uncertain outcome from prior attempt: never blind-duplicate without operator reconciliation.
        if ($delivery->status === 'attempted') {
            self::recordEvent($delivery, 'reconcile_required', null, 'Prior attempt incomplete; reconcile before retry');

            return $delivery;
        }

        // Wait until any reversible undo window expires.
        if ($delivery->undo_expires_at && now()->lt($delivery->undo_expires_at)) {
            return $delivery;
        }

        $recipient = $delivery->recipient()->first();
        if (! $recipient || ! $recipient->active || AccountLifecycle::blocked($recipient)) {
            $delivery->update(['status' => 'suppressed', 'failure_reason' => 'recipient_inactive_or_restricted']);
            self::recordEvent($delivery, 'suppressed', null, 'Recipient inactive or restricted');

            return $delivery;
        }

        if (! self::recipientAllowedByPilot($recipient)) {
            $delivery->update(['status' => 'suppressed', 'failure_reason' => 'excluded_outside_pilot']);
            self::recordEvent($delivery, 'suppressed', null, 'Recipient excluded outside controlled pilot allow-list');

            return $delivery;
        }

        if ($guard !== null && $guard($delivery, $recipient) === false) {
            $delivery->update(['status' => 'suppressed', 'failure_reason' => 'guard_rejected']);
            self::recordEvent($delivery, 'suppressed', null, 'Pre-dispatch authority or state guard declined send');

            return $delivery;
        }

        // Keep new external sends off unless enabled; portal records remain safe in-portal.
        if ($delivery->channel !== 'portal' && ! self::workflowEnabled($delivery->workflow)) {
            if ($delivery->status !== 'held') {
                $delivery->update(['status' => 'held', 'failure_reason' => 'workflow_disabled']);
                self::recordEvent($delivery, 'held', null, 'Workflow disabled outside controlled pilot');
            }

            return $delivery;
        }

        if ($delivery->channel === 'portal') {
            $delivery->update([
                'status' => 'provider_accepted',
                'attempted_at' => now(),
                'sent_at' => now(),
                'provider_ref' => 'portal-'.$delivery->id,
                'failure_reason' => null,
            ]);
            self::recordEvent($delivery, 'provider_accepted', null, 'Recorded in portal');

            return $delivery;
        }

        if ($delivery->channel === 'sms') {
            $delivery->update(['status' => 'attempted', 'attempted_at' => now()]);
            $body = (string) ($delivery->payload['body'] ?? $delivery->subject ?? 'GTA Portal notification');
            $sms = SimulatedSmsTransport::send((string) ($delivery->payload['phone'] ?? 'sim-'.$recipient->id), $body);
            if (! $sms['ok']) {
                $delivery->update(['status' => 'held', 'failure_reason' => $sms['reason']]);
                self::recordEvent($delivery, 'held', null, 'SMS held: '.($sms['reason'] ?? 'disabled'));

                return $delivery;
            }
            $delivery->update([
                'status' => 'provider_accepted',
                'sent_at' => now(),
                'provider_ref' => $sms['provider_ref'],
                'failure_reason' => null,
            ]);
            self::recordEvent($delivery, 'provider_accepted', null, 'Simulated SMS accepted');

            return $delivery;
        }

        if (! filled($recipient->email)) {
            $delivery->update(['status' => 'failed', 'attempted_at' => now(), 'failure_reason' => 'missing_email']);
            self::recordEvent($delivery, 'failed', null, 'Recipient missing email address');

            return $delivery;
        }

        $delivery->update(['status' => 'attempted', 'attempted_at' => now()]);
        self::recordEvent($delivery, 'attempted', null, 'Dispatching email');

        try {
            $ref = $sender !== null
                ? $sender($delivery, $recipient)
                : self::sendDefaultEmail($delivery, $recipient);

            $delivery->update([
                'status' => 'provider_accepted',
                'sent_at' => now(),
                'provider_ref' => is_string($ref) && $ref !== '' ? $ref : 'mail-'.$delivery->id,
                'failure_reason' => null,
            ]);
            self::recordEvent($delivery, 'provider_accepted', null, 'Email handed to mail transport');
        } catch (\Throwable $e) {
            $delivery->update([
                'status' => 'failed',
                'failure_reason' => 'mail_transport_failed',
            ]);
            self::recordEvent($delivery, 'failed', null, 'Mail transport error');
        }

        return $delivery;
    }

    public static function retryFailed(
        CommunicationDelivery $delivery,
        User $actor,
        ?callable $guard = null,
        ?callable $sender = null,
    ): CommunicationDelivery {
        $delivery->refresh();
        if (! in_array($delivery->status, ['failed', 'held'], true)) {
            return $delivery;
        }

        self::recordEvent($delivery, 'retry_requested', $actor->id, 'Targeted retry after failure/hold');
        $delivery->update(['status' => 'queued', 'failure_reason' => null]);

        return self::dispatch($delivery, $guard, $sender);
    }

    public static function cancelPendingByUndoToken(string $undoToken, User $actor, string $reason = 'undone_within_window'): int
    {
        $rows = CommunicationDelivery::where('undo_token', $undoToken)
            ->whereIn('status', ['queued', 'held'])
            ->get();

        $cancelled = 0;
        foreach ($rows as $row) {
            $row->update(['status' => 'cancelled', 'failure_reason' => $reason]);
            self::recordEvent($row, 'cancelled', $actor->id, $reason);
            $cancelled++;
        }

        return $cancelled;
    }

    public static function cancelPendingForSource(string $sourceType, int $sourceId, ?int $actorId = null, string $reason = 'superseded'): int
    {
        $rows = CommunicationDelivery::where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->whereIn('status', ['queued', 'held'])
            ->get();

        $cancelled = 0;
        foreach ($rows as $row) {
            $row->update(['status' => 'cancelled', 'failure_reason' => $reason]);
            self::recordEvent($row, 'cancelled', $actorId, $reason);
            $cancelled++;
        }

        return $cancelled;
    }

    public static function acknowledge(CommunicationDelivery $delivery, User $actor): CommunicationDelivery
    {
        if (! $delivery->acknowledged_at) {
            $delivery->update([
                'status' => 'acknowledged',
                'acknowledged_at' => now(),
            ]);
            self::recordEvent($delivery, 'acknowledged', $actor->id, 'Explicit recipient confirmation');
        }

        return $delivery;
    }

    public static function recordEvent(CommunicationDelivery $delivery, string $event, ?int $actorUserId = null, ?string $detail = null): void
    {
        CommunicationEvent::create([
            'delivery_id' => $delivery->id,
            'event' => $event,
            'actor_user_id' => $actorUserId,
            'detail' => $detail ? Str::limit($detail, 250, '') : null,
            'created_at' => now(),
        ]);
    }

    private static function sendDefaultEmail(CommunicationDelivery $delivery, User $recipient): string
    {
        Mail::to($recipient->email)->send(new PortalCommunicationMail($delivery));

        return 'mail-'.$delivery->id.'-'.now()->timestamp;
    }
}
