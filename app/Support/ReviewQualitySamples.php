<?php

namespace App\Support;

use App\Models\ElectronicReviewPacket as Packet;
use App\Models\ReviewQualitySample;
use App\Models\SignedReviewRecord;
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

    public static function configuredPercent(): ?int
    {
        $value = config('portal.review_sample_percent');

        return is_numeric($value) ? max(0, min(100, (int) $value)) : null;
    }

    /**
     * Filter completed progress reviews eligible for optional quality sampling.
     */
    public static function candidates(User $actor, array $filters = []): Collection
    {
        abort_unless(LearningAccess::manager($actor), 403);

        $q = Packet::where('state', 'Checked')
            ->whereNotNull('checked_at')
            ->whereNotNull('signed_review_record_id')
            ->with(['apprentice:id,reference,first_name,last_name,tutor_id,programme_id,tutor_group_id']);

        $q->whereHas('apprentice', function ($aq) use ($filters): void {
            if (! empty($filters['tutor_id'])) {
                $aq->where('tutor_id', (int) $filters['tutor_id']);
            }
            if (! empty($filters['programme_id'])) {
                $aq->where('programme_id', (int) $filters['programme_id']);
            }
            if (! empty($filters['group_id'])) {
                $aq->where('tutor_group_id', (int) $filters['group_id']);
            }
        });

        if (! empty($filters['from'])) {
            $q->whereDate('checked_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $q->whereDate('checked_at', '<=', $filters['to']);
        }
        if (! empty($filters['unsampled_only'])) {
            $q->whereNotIn('signed_review_record_id', ReviewQualitySample::select('signed_review_record_id'));
        }

        return $q->orderByDesc('checked_at')->get()
            ->filter(fn (Packet $p) => ElectronicReviews::completedIntact($p))
            ->values();
    }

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

    public static function forRecords(array $recordIds): Collection
    {
        return $recordIds === [] ? collect() : ReviewQualitySample::with(['checker:id,name', 'followUpOwner:id,name'])
            ->whereIn('signed_review_record_id', $recordIds)
            ->orderByDesc('sampled_at')
            ->get();
    }

    /** Optional sample of a completed paper review: same rules as electronic sampling, never changes the record. */
    public static function recordForPaper(User $u, int $auth, SignedReviewRecord $record, array $d): ReviewQualitySample
    {
        return DB::transaction(function () use ($u, $auth, $record, $d): ReviewQualitySample {
            $actor = User::whereKey($u->id)->lockForUpdate()->firstOrFail();
            abort_unless($actor->active && $actor->auth_version === $auth && LearningAccess::manager($actor), 403);
            $row = SignedReviewRecord::whereKey($record->id)->firstOrFail();
            if ($row->version !== (int) $d['version']) {
                throw ValidationException::withMessages(['version' => 'This record changed. Reopen the current page.']);
            }
            if (! $row->checked_at || $row->withdrawn_at || ($row->snapshot['origin'] ?? null) === 'electronic' || ! SignedReviews::intact($row)) {
                throw ValidationException::withMessages(['finding' => 'Only an intact completed paper review can be sampled here.']);
            }
            $followUp = $d['finding'] === 'Follow-up needed';

            return ReviewQualitySample::create([
                'signed_review_record_id' => $row->id,
                'packet_id' => null,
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
