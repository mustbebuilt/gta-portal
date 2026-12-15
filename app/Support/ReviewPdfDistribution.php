<?php

namespace App\Support;

use App\Mail\CompletedProgressReviewMail;
use App\Models\Apprentice;
use App\Models\ElectronicReviewPacket as Packet;
use App\Models\ElectronicReviewSigner as Signer;
use App\Models\EmployerApprenticeGrant as Grant;
use App\Models\ReviewPdfDelivery;
use App\Models\ReviewSigningAuthority as Authority;
use App\Models\SignedReviewRecord;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/**
 * Distributes individual completed progress review PDF emails to Tutor, Apprentice, and
 * authorised Employer representative without blocking completion on a held/invalid inbox.
 */
final class ReviewPdfDistribution
{
    public static function dispatchForCompleted(Packet $packet, SignedReviewRecord $record, User $actor): array
    {
        $apprentice = Apprentice::findOrFail($packet->apprentice_id);
        $reviewVersion = (int) ($packet->snapshot['binding']['review_version'] ?? $record->review_version);
        $targets = self::resolveRecipients($apprentice, $packet);

        return self::deliver($apprentice, $record, $actor, $targets, $packet->id.'|'.$reviewVersion, $reviewVersion, $packet->id,
            fn (string $role, string $reason) => ElectronicReviews::event($actor, $packet, null, 'pdf_delivery_held', $packet->version, $role.': '.$reason));
    }

    /**
     * Paper reviews follow the same distribution rule as electronic ones: one personalised email with the
     * retained signed PDF to the Tutor, the apprentice and the authorised employer representative.
     */
    public static function dispatchForPaper(SignedReviewRecord $record, User $actor): array
    {
        if (! $record->checked_at || $record->withdrawn_at || ($record->snapshot['origin'] ?? null) === 'electronic') {
            return [];
        }
        $apprentice = Apprentice::findOrFail($record->apprentice_id);
        $targets = self::resolvePaperRecipients($apprentice, $record);

        try {
            return self::deliver($apprentice, $record, $actor, $targets, 'record:'.$record->id.'|'.$record->review_version, (int) $record->review_version, null,
                fn (string $role, string $reason) => SignedReviews::event($record, $actor, 'pdf_delivery_held:'.$role));
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /** @return \Illuminate\Support\Collection<int, ReviewPdfDelivery> */
    public static function forRecords(array $recordIds): \Illuminate\Support\Collection
    {
        return $recordIds === [] ? collect() : ReviewPdfDelivery::whereIn('signed_review_record_id', $recordIds)->orderBy('recipient_role')->get();
    }

    private static function deliver(Apprentice $apprentice, SignedReviewRecord $record, User $actor, array $targets, string $keyBase, int $reviewVersion, ?string $packetId, callable $onHold): array
    {
        $apprenticeFullName = trim($apprentice->first_name.' '.$apprentice->last_name);
        $pdfSha = (string) ($record->file['sha256'] ?? '');
        $pdfBytes = PrivateEvidence::readBytes($record->file);
        $pdfFilename = 'GTA-completed-progress-review-'.$apprentice->reference.'-v'.$reviewVersion.'.pdf';
        $results = [];

        foreach ($targets as $role => $info) {
            $deliveryKey = hash('sha256', $keyBase.'|completed_review_pdf|'.$role);
            $delivery = ReviewPdfDelivery::firstOrCreate(
                ['delivery_key' => $deliveryKey],
                [
                    'electronic_review_packet_id' => $packetId,
                    'signed_review_record_id' => $record->id,
                    'apprentice_id' => $apprentice->id,
                    'recipient_role' => $role,
                    'recipient_user_id' => $info['user']?->id,
                    'recipient_email' => $info['user']?->email,
                    'status' => 'pending',
                    'pdf_sha256' => $pdfSha,
                    'attempts' => 0,
                ]
            );

            if ($delivery->status === 'sent') {
                $results[$role] = $delivery;
                continue;
            }

            // Refresh target info before attempting send/retry
            $delivery->recipient_user_id = $info['user']?->id;
            $delivery->recipient_email = $info['user']?->email;

            if ($info['hold_reason'] !== null || $pdfBytes === null) {
                $reason = $info['hold_reason'] ?? 'Completed PDF file unavailable or failed digest check.';
                $delivery->status = 'held';
                $delivery->hold_reason = $reason;
                $delivery->save();

                $onHold($role, $reason);
                $results[$role] = $delivery;
                continue;
            }

            $user = $info['user'];
            if (CommunicationDispatcher::pilotIsolationActive() && ! CommunicationDispatcher::recipientAllowedByPilot($user)) {
                $reason = 'Recipient excluded outside controlled pilot allow-list.';
                $delivery->status = 'held';
                $delivery->hold_reason = $reason;
                $delivery->save();

                $onHold($role, $reason);
                $results[$role] = $delivery;
                continue;
            }

            $firstName = self::firstName($user->name);
            try {
                $delivery->attempts++;
                $sent = Mail::to($user->email)->send(new CompletedProgressReviewMail(
                    recipientFirstName: $firstName,
                    apprenticeFullName: $apprenticeFullName,
                    pdfFilename: $pdfFilename,
                    pdfBytes: $pdfBytes,
                ));
                $delivery->status = 'sent';
                $delivery->hold_reason = null;
                $delivery->last_error = null;
                $delivery->sent_at = now();
                $delivery->provider_message_id = is_object($sent) && method_exists($sent, 'getMessageId')
                    ? (string) $sent->getMessageId()
                    : null;
                $delivery->save();
            } catch (\Throwable $e) {
                $delivery->status = 'failed';
                $delivery->last_error = $e->getMessage();
                $delivery->save();
            }

            $results[$role] = $delivery;
        }

        return $results;
    }

    public static function retryFailed(User $actor, int $auth, Packet $packet): array
    {
        abort_unless($actor->active && $actor->auth_version === $auth, 403);
        $apprentice = Apprentice::findOrFail($packet->apprentice_id);
        abort_unless(ElectronicReviews::staff($actor, $apprentice), 403);
        abort_if($packet->state !== 'Checked' || ! $packet->signed_review_record_id, 409, 'Only completed reviews can retry PDF email delivery.');

        $record = SignedReviewRecord::findOrFail($packet->signed_review_record_id);

        return self::dispatchForCompleted($packet, $record, $actor);
    }

    /**
     * @return array<string, array{user: ?User, hold_reason: ?string}>
     */
    private static function resolveRecipients(Apprentice $apprentice, Packet $packet): array
    {
        // 1) Tutor
        $tutor = $apprentice->tutor_id ? User::find($apprentice->tutor_id) : null;
        $tutorHold = null;
        if (! $tutor || ! $tutor->active || ! LearningAccess::tutor($tutor, $apprentice)) {
            $tutorHold = 'No active authorised Tutor assigned to this apprentice.';
        } elseif (! $tutor->email_verified_at || ! filter_var($tutor->email, FILTER_VALIDATE_EMAIL)) {
            $tutorHold = 'Tutor email address is missing or unverified.';
        }

        // 2) Apprentice
        $learner = $apprentice->user_id ? User::find($apprentice->user_id) : null;
        $learnerHold = null;
        if (! $learner || ! $learner->active || $learner->role !== 'apprentice' || Apprentice::where('user_id', $learner->id)->count() !== 1) {
            $learnerHold = 'No unique active Apprentice portal account linked.';
        } elseif (! $learner->email_verified_at || ! filter_var($learner->email, FILTER_VALIDATE_EMAIL)) {
            $learnerHold = 'Apprentice email address is missing or unverified.';
        }

        // 3) Employer representative from the signed packet authority
        $empSigner = Signer::where('packet_id', $packet->id)->where('role', 'employer')->first();
        $empUser = $empSigner?->user_id ? User::find($empSigner->user_id) : null;
        $authority = isset($packet->snapshot['binding']['authority_id'])
            ? Authority::find($packet->snapshot['binding']['authority_id'])
            : null;
        $empHold = null;
        if (! $empUser || ! $empUser->active || $empUser->role !== 'employer') {
            $empHold = 'Employer representative account is inactive or missing.';
        } elseif (! $authority || ! ElectronicReviews::authorityValid($authority, $apprentice) || Grant::find($authority->employer_apprentice_grant_id)?->user_id !== $empUser->id) {
            $empHold = 'Employer representative signing authority is no longer current.';
        } elseif (! $empUser->email_verified_at || ! filter_var($empUser->email, FILTER_VALIDATE_EMAIL)) {
            $empHold = 'Employer representative email address is missing or unverified.';
        }

        return [
            'tutor' => ['user' => $tutor, 'hold_reason' => $tutorHold],
            'apprentice' => ['user' => $learner, 'hold_reason' => $learnerHold],
            'employer' => ['user' => $empUser, 'hold_reason' => $empHold],
        ];
    }

    /**
     * @return array<string, array{user: ?User, hold_reason: ?string}>
     */
    private static function resolvePaperRecipients(Apprentice $apprentice, SignedReviewRecord $record): array
    {
        $base = self::tutorAndApprentice($apprentice);

        // Employer representative: the current review-signing authority holder whose name matches the signed copy.
        $signedName = mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) ($record->snapshot['signatories']['employer_name'] ?? ''))));
        $empUser = null;
        $empHold = 'No current employer review-signing authority matches the employer representative named on the signed copy.';
        foreach (Authority::where('apprentice_id', $apprentice->id)->where('active', true)->get() as $authority) {
            $grant = Grant::find($authority->employer_apprentice_grant_id);
            $candidate = $grant ? User::find($grant->user_id) : null;
            if (! $candidate || ! ElectronicReviews::authorityValid($authority, $apprentice)
                || mb_strtolower(preg_replace('/\s+/u', ' ', trim($candidate->name))) !== $signedName) {
                continue;
            }
            $empUser = $candidate;
            $empHold = null;
            if (! $candidate->active || $candidate->role !== 'employer') {
                $empHold = 'Employer representative account is inactive or missing.';
            } elseif (! $candidate->email_verified_at || ! filter_var($candidate->email, FILTER_VALIDATE_EMAIL)) {
                $empHold = 'Employer representative email address is missing or unverified.';
            }
            break;
        }

        return [...$base, 'employer' => ['user' => $empUser, 'hold_reason' => $empHold]];
    }

    /**
     * @return array<string, array{user: ?User, hold_reason: ?string}>
     */
    private static function tutorAndApprentice(Apprentice $apprentice): array
    {
        $tutor = $apprentice->tutor_id ? User::find($apprentice->tutor_id) : null;
        $tutorHold = null;
        if (! $tutor || ! $tutor->active || ! LearningAccess::tutor($tutor, $apprentice)) {
            $tutorHold = 'No active authorised Tutor assigned to this apprentice.';
        } elseif (! $tutor->email_verified_at || ! filter_var($tutor->email, FILTER_VALIDATE_EMAIL)) {
            $tutorHold = 'Tutor email address is missing or unverified.';
        }

        $learner = $apprentice->user_id ? User::find($apprentice->user_id) : null;
        $learnerHold = null;
        if (! $learner || ! $learner->active || $learner->role !== 'apprentice' || Apprentice::where('user_id', $learner->id)->count() !== 1) {
            $learnerHold = 'No unique active Apprentice portal account linked.';
        } elseif (! $learner->email_verified_at || ! filter_var($learner->email, FILTER_VALIDATE_EMAIL)) {
            $learnerHold = 'Apprentice email address is missing or unverified.';
        }

        return [
            'tutor' => ['user' => $tutor, 'hold_reason' => $tutorHold],
            'apprentice' => ['user' => $learner, 'hold_reason' => $learnerHold],
        ];
    }

    private static function firstName(string $fullName): string
    {
        $parts = preg_split('/\s+/u', trim($fullName)) ?: [];

        return $parts[0] ?? 'there';
    }
}
