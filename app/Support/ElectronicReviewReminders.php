<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ElectronicReviewPacket as Packet;
use App\Models\ElectronicReviewReminder;
use App\Models\ElectronicReviewSigner as Signer;
use App\Models\User;
use Carbon\CarbonInterface;

use Illuminate\Support\Facades\Schema;

/**
 * Day 3, Day 7, and Day 10 reminders for outstanding electronic review signatures.
 */
final class ElectronicReviewReminders
{
    public static function process(?CarbonInterface $now = null): array
    {
        $now ??= now();
        $counts = ['day_3' => 0, 'day_7' => 0, 'day_10_escalation' => 0];

        $packets = Packet::where('state', 'Released')
            ->whereNotNull('released_at')
            ->whereDate('expires_on', '>=', $now->toDateString())
            ->orderBy('created_at')
            ->get();

        foreach ($packets as $packet) {
            if (! ElectronicReviews::current($packet)) {
                continue;
            }

            $days = $packet->released_at->diffInDays($now);
            if ($days < 3) {
                continue;
            }

            $pendingSigners = Signer::where('packet_id', $packet->id)
                ->where('state', 'Pending')
                ->orderBy('role')
                ->get();

            if ($pendingSigners->isEmpty()) {
                continue;
            }

            $apprentice = Apprentice::find($packet->apprentice_id);

            foreach ($pendingSigners as $signer) {
                foreach ([3 => 'day_3', 7 => 'day_7'] as $threshold => $stage) {
                    if ($days < $threshold) {
                        continue;
                    }
                    $key = hash('sha256', $packet->id.'|'.$signer->role.'|'.$stage);
                    $reminder = ElectronicReviewReminder::firstOrCreate(
                        ['reminder_key' => $key],
                        [
                            'electronic_review_packet_id' => $packet->id,
                            'recipient_role' => $signer->role,
                            'recipient_user_id' => $signer->user_id,
                            'stage' => $stage,
                            'status' => 'sent',
                            'sent_at' => $now,
                        ]
                    );
                    if ($reminder->wasRecentlyCreated) {
                        $counts[$stage]++;
                        self::dispatchDelivery($packet, $apprentice, $signer->user_id, $stage, false);
                    }
                }
            }

            if ($days >= 10) {
                $leadUser = User::find($packet->prepared_by) ?? ($apprentice?->tutor_id ? User::find($apprentice->tutor_id) : null);
                $key = hash('sha256', $packet->id.'|lead|day_10_escalation');
                $escalation = ElectronicReviewReminder::firstOrCreate(
                    ['reminder_key' => $key],
                    [
                        'electronic_review_packet_id' => $packet->id,
                        'recipient_role' => 'lead',
                        'recipient_user_id' => $leadUser?->id,
                        'stage' => 'day_10_escalation',
                        'status' => 'sent',
                        'sent_at' => $now,
                    ]
                );
                if ($escalation->wasRecentlyCreated) {
                    $counts['day_10_escalation']++;
                    self::dispatchDelivery($packet, $apprentice, $leadUser?->id, 'day_10_escalation', true);
                }
            }
        }

        return $counts;
    }

    private static function dispatchDelivery(Packet $packet, ?Apprentice $apprentice, ?int $userId, string $stage, bool $isEscalation): void
    {
        if (! $userId || ! Schema::hasTable('communication_deliveries')) {
            return;
        }
        $recipient = User::find($userId);
        if (! $recipient || ! $recipient->active) {
            return;
        }

        $first = strtok(trim((string) $recipient->name), ' ') ?: 'there';
        $subject = $isEscalation
            ? 'Review signing requires follow-up (Day 10 escalation)'
            : 'Reminder: please sign the apprentice progress review';
        $line = $isEscalation
            ? 'A progress review released 10 days ago still has an outstanding signature. Open the review signing record to follow up.'
            : 'We still need your signature for the progress review. Open the review to read and sign, or contact GTA if a correction is needed.';

        $actionUrl = route('home.index');
        if (\Illuminate\Support\Facades\Route::has('electronic-reviews.show')) {
            $actionUrl = route('electronic-reviews.show', $packet->id);
        }

        foreach (['portal', 'email'] as $channel) {
            $delivery = CommunicationDispatcher::queue(
                'CN-26',
                'review_reminders',
                'electronic_review_packet',
                (string) $packet->id,
                max(1, (int) ($packet->review_version ?? 1)),
                $recipient,
                $stage,
                $channel,
                [
                    'subject' => $subject,
                    'action_url' => $actionUrl,
                    'payload' => [
                        'recipient_first_name' => $first,
                        'packet_id' => $packet->id,
                        'apprentice_id' => $apprentice?->id,
                        'lines' => [$line],
                        'action_label' => 'Read and sign review',
                    ],
                ]
            );

            CommunicationDispatcher::dispatch($delivery, function () use ($packet, $recipient, $isEscalation): bool {
                $freshPacket = Packet::find($packet->id);
                if (! $freshPacket || $freshPacket->state !== 'Released') {
                    return false;
                }
                if ($isEscalation) {
                    return Signer::where('packet_id', $packet->id)->where('state', 'Pending')->exists();
                }

                return Signer::where('packet_id', $packet->id)
                    ->where('user_id', $recipient->id)
                    ->where('state', 'Pending')
                    ->exists();
            });
        }
    }
}
