<?php

namespace App\Support;

use App\Models\DailyPriorityDigest;
use App\Models\ElectronicReviewPacket;
use App\Models\LearningTask;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Groups routine daily priority notifications into one idempotent digest per user per day.
 * Completed review PDFs remain strictly separate in ReviewCompletionDeliveries.
 */
final class DailyPriorityDigestService
{
    public static function runForDate(?string $date = null): array
    {
        $targetDate = $date ?? today()->toDateString();
        $created = 0;
        $alreadyRecorded = 0;
        $skipped = 0;

        $users = User::where('active', true)
            ->whereIn('role', ['tutor', 'admin', 'ceo', 'apprentice'])
            ->orderBy('id')
            ->get();

        foreach ($users as $user) {
            $items = self::itemsForUser($user);
            if ($items === []) {
                $skipped++;

                continue;
            }

            $key = hash('sha256', "digest:{$user->id}:{$targetDate}:portal");

            DB::transaction(function () use ($user, $targetDate, $key, $items, &$created, &$alreadyRecorded): void {
                $existing = DailyPriorityDigest::where('notification_key', $key)->lockForUpdate()->first();
                if ($existing) {
                    $alreadyRecorded++;

                    return;
                }

                DailyPriorityDigest::create([
                    'user_id' => $user->id,
                    'digest_date' => $targetDate,
                    'notification_key' => $key,
                    'channel' => 'portal',
                    'item_count' => count($items),
                    'items' => $items,
                    'sent_at' => now(),
                ]);
                $created++;
            });
        }

        return [
            'date' => $targetDate,
            'created' => $created,
            'already_recorded' => $alreadyRecorded,
            'skipped' => $skipped,
        ];
    }

    /** @return list<array{kind: string, label: string, count: int, url: string}> */
    public static function itemsForUser(User $user): array
    {
        $items = [];

        if ($user->role === 'apprentice') {
            $apprentice = \App\Models\Apprentice::where('user_id', $user->id)->first();
            if ($apprentice) {
                $dueCount = LearningTask::where('apprentice_id', $apprentice->id)
                    ->whereIn('status', ['Draft', 'In progress', 'Referred'])
                    ->whereDate('due_date', '<=', today()->addDays(7)->toDateString())
                    ->count();
                if ($dueCount > 0) {
                    $items[] = [
                        'kind' => 'tasks_due',
                        'label' => $dueCount.' task(s) due or referred',
                        'count' => $dueCount,
                        'url' => route('experience.home'),
                    ];
                }
            }

            return $items;
        }

        if (MarkingReminders::allowed($user)) {
            $markingCount = MarkingReminders::query($user)->count();
            if ($markingCount > 0) {
                $items[] = [
                    'kind' => 'marking',
                    'label' => $markingCount.' submission(s) awaiting marking',
                    'count' => $markingCount,
                    'url' => route('marking.index'),
                ];
            }
        }

        $pendingSign = ElectronicReviewPacket::where('state', 'Released')
            ->whereHas('signers', fn ($q) => $q->where('user_id', $user->id)->where('state', 'Pending'))
            ->count();
        if ($pendingSign > 0) {
            $items[] = [
                'kind' => 'review_signing',
                'label' => $pendingSign.' review(s) awaiting your signature',
                'count' => $pendingSign,
                'url' => route('electronic-reviews.index'),
            ];
        }

        return $items;
    }
}
