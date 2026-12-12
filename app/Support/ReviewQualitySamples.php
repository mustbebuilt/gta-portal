<?php

namespace App\Support;

use App\Models\ElectronicReviewPacket as Packet;
use App\Models\ReviewQualitySample;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Optional quality sampling of completed progress reviews. A sample is a separate record:
 * it never changes completion, signatures, the signed PDF or the next review date.
 */
final class ReviewQualitySamples
{
    public const FINDINGS = ['No issues', 'Follow-up needed'];

    public static function forPacket(Packet $packet): Collection
    {
        if (! $packet->signed_review_record_id) {
            return collect();
        }

        return ReviewQualitySample::with(['checker:id,name', 'followUpOwner:id,name'])
            ->where('signed_review_record_id', $packet->signed_review_record_id)
            ->orderByDesc('sampled_at')
            ->get();
    }

    public static function record(User $u, int $auth, Packet $packet, array $d): ReviewQualitySample
    {
        return DB::transaction(function () use ($u, $auth, $packet, $d): ReviewQualitySample {
            $actor = User::whereKey($u->id)->lockForUpdate()->firstOrFail();
            abort_unless($actor->active && $actor->auth_version === $auth && LearningAccess::manager($actor), 403);
            $p = Packet::whereKey($packet->id)->firstOrFail();
            if ($p->version !== (int) $d['version']) {
                throw ValidationException::withMessages(['version' => 'This record changed. Reopen the current page.']);
            }
            if ($p->state !== 'Checked' || ! $p->signed_review_record_id || ! ElectronicReviews::completedIntact($p)) {
                throw ValidationException::withMessages(['finding' => 'Only an intact completed review can be sampled.']);
            }
            $followUp = $d['finding'] === 'Follow-up needed';

            return ReviewQualitySample::create([
                'signed_review_record_id' => $p->signed_review_record_id,
                'packet_id' => $p->id,
                'checker_id' => $actor->id,
                'sampled_at' => now()->startOfSecond(),
                'finding' => $d['finding'],
                'notes' => $d['notes'],
                'follow_up' => $followUp ? $d['follow_up'] : null,
                'follow_up_owner_id' => $followUp ? (int) $d['follow_up_owner_id'] : null,
                'follow_up_due' => $followUp ? $d['follow_up_due'] : null,
            ]);
        });
    }
}
