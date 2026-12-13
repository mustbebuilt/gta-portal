<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ElectronicReviewPacket;
use App\Models\ElectronicReviewSigner;
use App\Models\ProgressReviewDraft;
use App\Models\ReviewAppointment;
use App\Models\SignedReviewRecord;
use App\Models\User;

/**
 * Resolves a single deterministic next review action from live review state
 * so bookmarks, retries, and stale links never create duplicate reviews.
 */
final class ReviewStateRouter
{
    public static function nextAction(Apprentice $apprentice, User $actor): array
    {
        $completedPacket = ElectronicReviewPacket::where('apprentice_id', $apprentice->id)
            ->where('state', 'Completed')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();

        $packet = ElectronicReviewPacket::where('apprentice_id', $apprentice->id)
            ->where('state', 'Released')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        if ($packet) {
            $pendingSlot = ElectronicReviewSigner::where('packet_id', $packet->id)
                ->where('user_id', $actor->id)
                ->where('state', 'Pending')
                ->first();

            return [
                'state' => 'awaiting_signatures',
                'label' => $pendingSlot ? 'Review and sign' : 'View signing progress',
                'url' => $pendingSlot
                    ? route('electronic-reviews.show', $packet)
                    : route('reviews.history', $apprentice),
                'packet_id' => $packet->id,
                'draft_id' => $packet->progress_review_draft_id,
            ];
        }

        $draft = ProgressReviewDraft::where('apprentice_id', $apprentice->id)
            ->whereIn('state', ['Draft', 'Ready for signatures'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();

        if ($draft) {
            return [
                'state' => 'draft',
                'label' => $draft->state === 'Ready for signatures' ? 'Open prepared review' : 'Continue draft review',
                'url' => route('reviews.edit', [$apprentice, $draft]),
                'draft_id' => $draft->id,
            ];
        }

        $appointment = ReviewAppointment::where('apprentice_id', $apprentice->id)
            ->where('state', 'Published')
            ->orderBy('starts_at')
            ->orderBy('id')
            ->first();

        if ($appointment) {
            return [
                'state' => 'booked',
                'label' => 'Open booked review',
                'url' => route('reviews.from-booking', [$apprentice, $appointment]),
                'appointment_id' => $appointment->id,
            ];
        }

        if ($completedPacket) {
            return [
                'state' => 'completed',
                'label' => 'Open completed review',
                'url' => route('electronic-reviews.show', $completedPacket),
                'packet_id' => $completedPacket->id,
                'pdf_url' => $completedPacket->final_pdf_path ? route('electronic-reviews.pdf', $completedPacket) : null,
            ];
        }

        $signedRecord = SignedReviewRecord::where('apprentice_id', $apprentice->id)
            ->where('state', 'Confirmed')
            ->orderByDesc('meeting_date')
            ->orderByDesc('id')
            ->first();

        if ($signedRecord) {
            return [
                'state' => 'completed',
                'label' => 'Open completed review',
                'url' => route('reviews.history', $apprentice),
                'signed_record_id' => $signedRecord->id,
            ];
        }

        return [
            'state' => 'none',
            'label' => 'Open review workspace',
            'url' => route('reviews.history', $apprentice),
        ];
    }
}
