<?php

namespace App\Support;

use App\Models\InvitationTracking;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AccountOnboardingStatus
{
    public const STATUS_ACTIVE = 'Active';

    public const STATUS_INVITED = 'Invited';

    public const STATUS_ACTION_REQUIRED = 'Action required';

    public const STATUS_EXPIRED = 'Expired';

    public const STATUS_DELIVERY_FAILED = 'Delivery failed';

    public const STATUS_ACCESS_RESTRICTED = 'Access restricted';

    /**
     * Resolve canonical Decision 1 onboarding/access state with direct corrective action.
     *
     * @return array{code: string, label: string, detail: string, action_label: ?string, action_url: ?string}
     */
    public static function forUser(User $user): array
    {
        if (! $user->active || AccountLifecycle::blocked($user) || PortalTerms::isLocked($user)) {
            $detail = PortalTerms::isLocked($user)
                ? 'Terms of Use declined; portal access locked pending reconsideration.'
                : 'Account restricted or inactive.';

            return [
                'code' => 'access_restricted',
                'label' => self::STATUS_ACCESS_RESTRICTED,
                'detail' => $detail,
                'action_label' => PortalTerms::isLocked($user) ? 'Reopen terms decision' : 'Review account access',
                'action_url' => PortalTerms::isLocked($user) ? route('terms.locked', [], false) : null,
            ];
        }

        $tracking = Schema::hasTable('invitation_tracking')
            ? InvitationTracking::where('user_id', $user->id)->orderByDesc('latest_invited_at')->first()
            : null;

        if (! $user->email_verified_at) {
            if ($tracking && $tracking->delivery_status === 'failed') {
                return [
                    'code' => 'delivery_failed',
                    'label' => self::STATUS_DELIVERY_FAILED,
                    'detail' => 'Last invitation delivery failed ('.($tracking->last_error_code ?: 'transport error').'). Verify email address and resend.',
                    'action_label' => 'Verify email & resend link',
                    'action_url' => self::manageUrlFor($user),
                ];
            }

            $token = DB::table('account_onboarding_tokens')
                ->where('user_id', $user->id)
                ->orderByDesc('created_at')
                ->first();

            if ($token) {
                if (now()->greaterThanOrEqualTo($token->expires_at)) {
                    return [
                        'code' => 'expired',
                        'label' => self::STATUS_EXPIRED,
                        'detail' => 'Setup link expired at '.$token->expires_at.'. Request or send a fresh link.',
                        'action_label' => 'Request a new link',
                        'action_url' => self::manageUrlFor($user),
                    ];
                }

                return [
                    'code' => 'invited',
                    'label' => self::STATUS_INVITED,
                    'detail' => 'Setup link active until '.$token->expires_at.'.',
                    'action_label' => 'Resend or revoke link',
                    'action_url' => self::manageUrlFor($user),
                ];
            }

            if ($tracking && $tracking->expires_at && now()->greaterThanOrEqualTo($tracking->expires_at)) {
                return [
                    'code' => 'expired',
                    'label' => self::STATUS_EXPIRED,
                    'detail' => 'Previous setup link expired or was revoked. Send a new invitation when ready.',
                    'action_label' => 'Send new invitation',
                    'action_url' => self::manageUrlFor($user),
                ];
            }

            return [
                'code' => 'action_required',
                'label' => self::STATUS_ACTION_REQUIRED,
                'detail' => 'Email confirmation or initial invitation required before activation.',
                'action_label' => 'Send setup invitation',
                'action_url' => self::manageUrlFor($user),
            ];
        }

        $terms = PortalTerms::current();
        if ($terms && ! PortalTerms::hasAccepted($user, $terms)) {
            return [
                'code' => 'action_required',
                'label' => self::STATUS_ACTION_REQUIRED,
                'detail' => 'Pending acceptance of published Terms of Use.',
                'action_label' => 'Review Terms of Use',
                'action_url' => route('terms.gate', [], false),
            ];
        }

        $privacy = PortalPrivacy::current();
        if (PortalPrivacy::enabled() && $privacy && ! PortalPrivacy::acknowledged($user, $privacy)) {
            return [
                'code' => 'action_required',
                'label' => self::STATUS_ACTION_REQUIRED,
                'detail' => 'Pending acknowledgement of the published GTA Privacy Notice.',
                'action_label' => 'Review Privacy Notice',
                'action_url' => route('portal-privacy.form', [], false),
            ];
        }

        return [
            'code' => 'active',
            'label' => self::STATUS_ACTIVE,
            'detail' => 'Account verified and up to date.',
            'action_label' => null,
            'action_url' => null,
        ];
    }

    private static function manageUrlFor(User $user): ?string
    {
        if (in_array($user->role, DirectoryCatalog::MANAGED_STAFF_ROLES, true)) {
            return route('onboarding.index', ['state' => 'all'], false);
        }

        return null;
    }
}
