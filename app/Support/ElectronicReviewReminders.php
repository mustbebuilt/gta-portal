<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ElectronicReviewPacket as Packet;
use App\Models\ElectronicReviewReminder;
use App\Models\ElectronicReviewSigner as Signer;
use App\Models\User;
use Carbon\CarbonInterface;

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
                    }
                }
            }

            if ($days >= 10) {
                $apprentice = Apprentice::find($packet->apprentice_id);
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
                }
            }
        }

        return $counts;
    }
}
