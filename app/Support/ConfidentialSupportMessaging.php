<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ConfidentialSupportMessage;
use App\Models\SupportCapability;
use App\Models\SupportConcern;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Patch 08.2 Decision 4 (CN-29, QA-07):
 * Confidential Support messaging from the Support record with zero leakage into digests,
 * employer views, unrelated tutors, SMS previews, or email bodies.
 */
class ConfidentialSupportMessaging
{
    public const GENERIC_NOTICE = 'You have a private message from GTA. Please sign in or contact your GTA representative.';

    public static function canStaffAccess(User $user, Apprentice $apprentice): bool
    {
        if (! $user->active || AccountLifecycle::blocked($user)) {
            return false;
        }

        // Strictly requires Support Register access (excludes employers, unrelated tutors, and retention-only users).
        return SupportAccess::hasSupport($user, $apprentice);
    }

    public static function canApprenticeAccess(User $user, Apprentice $apprentice): bool
    {
        if (! $user->active || AccountLifecycle::blocked($user)) {
            return false;
        }

        return (int) $user->id === (int) $apprentice->user_id;
    }

    /** @return Collection<int, User> */
    public static function resolveDslRecipients(): Collection
    {
        $leadCapIds = SupportCapability::where('duty', 'lead')->pluck('user_id')->all();

        $leads = User::where('active', true)
            ->where(function ($q) use ($leadCapIds): void {
                $q->where('role', 'inclusion_lead');
                if ($leadCapIds !== []) {
                    $q->orWhereIn('id', $leadCapIds);
                }
            })
            ->orderBy('id')
            ->get()
            ->filter(fn (User $u) => ! AccountLifecycle::blocked($u))
            ->values();

        if ($leads->isNotEmpty()) {
            return $leads;
        }

        return User::where('active', true)
            ->whereIn('role', ['ceo', 'admin'])
            ->orderBy('id')
            ->get()
            ->filter(fn (User $u) => ! AccountLifecycle::blocked($u))
            ->values();
    }

    /** @return Collection<int, ConfidentialSupportMessage> */
    public static function thread(User $viewer, Apprentice $apprentice): Collection
    {
        $isStaff = self::canStaffAccess($viewer, $apprentice);
        $isLearner = self::canApprenticeAccess($viewer, $apprentice);
        abort_unless($isStaff || $isLearner, 403);

        ConfidentialSupportMessage::where('apprentice_id', $apprentice->id)
            ->where('recipient_user_id', $viewer->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return ConfidentialSupportMessage::where('apprentice_id', $apprentice->id)
            ->with(['sender:id,name,role', 'recipient:id,name,role', 'escalatedTo:id,name,role'])
            ->orderBy('id')
            ->get();
    }

    public static function send(
        User $sender,
        Apprentice $apprentice,
        string $body,
        ?SupportConcern $concern = null,
        bool $isUrgentSafeguarding = false,
    ): ConfidentialSupportMessage {
        $isStaff = self::canStaffAccess($sender, $apprentice);
        $isLearner = self::canApprenticeAccess($sender, $apprentice);
        abort_unless($isStaff || $isLearner, 403);

        if ($concern && (int) $concern->apprentice_id !== (int) $apprentice->id) {
            abort(404);
        }

        $recipient = $isStaff
            ? ($apprentice->user_id ? User::find($apprentice->user_id) : null)
            : self::resolveSupportOwnerForApprentice($apprentice, $concern);

        abort_unless($recipient && $recipient->active && ! AccountLifecycle::blocked($recipient), 422, 'No active authorised recipient account is available for confidential contact.');

        $dslRecipients = $isUrgentSafeguarding ? self::resolveDslRecipients() : collect();
        $primaryDsl = $dslRecipients->first();

        $message = ConfidentialSupportMessage::create([
            'support_concern_id' => $concern?->id,
            'apprentice_id' => $apprentice->id,
            'sender_user_id' => $sender->id,
            'recipient_user_id' => $recipient->id,
            'body' => trim($body),
            'is_urgent_safeguarding' => $isUrgentSafeguarding,
            'escalated_to_dsl_at' => $isUrgentSafeguarding ? now() : null,
            'escalated_to_user_id' => $primaryDsl?->id,
        ]);

        $targetUrl = (int) $recipient->id === (int) $apprentice->user_id
            ? route('my-private-messages.index')
            : route('support.private-messages.index', $apprentice);

        foreach (['portal', 'email'] as $channel) {
            $delivery = CommunicationDispatcher::queue(
                'CN-29',
                'confidential_support',
                'confidential_support_message',
                $message->id,
                1,
                $recipient,
                'private_message',
                $channel,
                [
                    'subject' => 'Private message from GTA',
                    'action_url' => $targetUrl,
                    'actor_user_id' => $sender->id,
                    'payload' => [
                        'lines' => [self::GENERIC_NOTICE],
                        'action_label' => 'Open my GTA Portal',
                        'confidential' => true,
                    ],
                ]
            );
            CommunicationDispatcher::dispatch($delivery);
        }

        if ($isUrgentSafeguarding) {
            foreach ($dslRecipients as $dsl) {
                foreach (['portal', 'email'] as $channel) {
                    $dslDelivery = CommunicationDispatcher::queue(
                        'CN-29',
                        'confidential_support',
                        'confidential_support_message',
                        $message->id,
                        1,
                        $dsl,
                        'urgent_safeguarding_dsl',
                        $channel,
                        [
                            'subject' => 'Urgent safeguarding contact — immediate DSL review',
                            'action_url' => route('support.private-messages.index', $apprentice),
                            'actor_user_id' => $sender->id,
                            'payload' => [
                                'lines' => [self::GENERIC_NOTICE],
                                'action_label' => 'Review restricted support record',
                                'urgent_safeguarding' => true,
                            ],
                        ]
                    );
                    CommunicationDispatcher::dispatch($dslDelivery);
                }
            }
        }

        return $message;
    }

    private static function resolveSupportOwnerForApprentice(Apprentice $apprentice, ?SupportConcern $concern): ?User
    {
        if ($concern && $concern->owner_id) {
            $owner = User::find($concern->owner_id);
            if ($owner && self::canStaffAccess($owner, $apprentice)) {
                return $owner;
            }
        }

        return SupportAccess::owners($apprentice)
            ->first(fn (User $u) => self::canStaffAccess($u, $apprentice));
    }
}
