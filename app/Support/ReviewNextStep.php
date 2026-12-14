<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ReviewAppointment;
use App\Models\SignedReviewRecord;
use App\Models\User;

/** One read-only review presentation for apprentice home and journey. */
class ReviewNextStep
{
    public static function for(User $user, Apprentice $a): array
    {
        abort_unless(LearningAccess::training($user, $a) || JourneyOverview::allowed($user, $a), 403);
        $milestones = [];
        $checks = 0;
        foreach (ReportRead85::rows(SignedReviewRecord::class, $a->id, fn () => SignedReviewRecord::where('apprentice_id', $a->id)->get())->whereNotNull('checked_at')->whereNull('withdrawn_at')->sortBy(fn ($record) => [$record->meeting_date->toDateString(), $record->id]) as $record) {
            try {
                $completedAtThirdSignature = ! $record->checked_by
                    && ($record->snapshot['origin'] ?? null) === 'electronic'
                    && ($record->snapshot['completion_basis'] ?? null) === 'third_signature';
                // GTA final instructions: completion needs no separate second checker. Electronic reviews complete at the
                // third signature; paper reviews are confirmed once by the Tutor or an Administrator/CEO.
                $intact = SignedReviews::intact($record) && $record->checked_at->lte(now())
                    && ($completedAtThirdSignature || $record->checked_by);
            } catch (\Throwable) {
                $intact = false;
            }
            if (! $intact) {
                $checks++;

                continue;
            }
            $milestones[] = ['date' => $record->meeting_date->toDateString(), 'type' => 'Progress review recorded', 'title' => 'Checked progress review', 'detail' => 'A completed signed-review record is held. Meeting date shown; training achievement and Gateway decisions remain separate.', 'url' => SignedReviews::allowed($user, $a) ? route('reviews.signed.form', $record->progress_review_draft_id) : null];
        }
        $cycle = SignedReviews::cycle($a);
        if ($checks) {
            $cycle['next_due'] = null;
            $cycle['status'] = 'Evidence integrity needs checking';
        }
        $candidates = ReviewAppointment::where('apprentice_id', $a->id)->where('state', 'Published')->where('ends_at', '>', now()->utc())->orderBy('starts_at')->orderBy('id')->limit(51)->get();
        $appointment = null;
        foreach ($candidates->take(50) as $p) {
            if (ReviewAppointments::published($p) && ReviewAppointments::current($p) && ReviewAppointments::visible($user, $p)) {
                $appointment = $p;
                break;
            }
        }

        return ['cycle' => $cycle, 'appointment' => $appointment, 'limited' => $candidates->count() > 50, 'checks' => $checks, 'milestones' => $milestones];
    }
}
