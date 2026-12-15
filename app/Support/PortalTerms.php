<?php

namespace App\Support;

use App\Models\PortalTermsDecision;
use App\Models\PortalTermsVersion;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PortalTerms
{
    public static function agreedBody(?string $privacyUrl = null): string
    {
        $url = $privacyUrl ?? PortalPrivacy::statementUrl();

        return <<<TERMS
Doncaster, Rotherham and District Motor Trades GTA Ltd (GTA) runs this portal. These terms apply when you use a GTA Portal account as an apprentice, member of staff, employer representative, workplace mentor or other authorised user.

1. Your account
Use the account GTA issued to you. Keep your password, setup links and security codes private. Follow the security checks GTA asks you to complete. Tell GTA promptly if you think someone else has used your account or if you can see information you should not have access to.

2. Using the portal
Use the portal for your authorised GTA training, assessment, workplace support or staff duties. Access only the records and tools you need for that role. Take reasonable care to enter accurate information and tell GTA if you spot an important error.

Keep information about other people confidential. Share it only with people authorised to receive it and through an approved channel. Keep any authorised downloads secure. Use GTA’s designated safeguarding route to report a safeguarding concern.

Do not attempt to bypass access controls, disrupt the service or upload harmful files. Tell GTA if your role, employer, mentor assignment or need for access changes.

3. Work and evidence you submit
You keep any rights you already have in your work. By submitting work that you are entitled to share, you allow GTA to store and use it as needed to deliver training, assess and verify work, administer your programme and keep required records. Remove unnecessary personal or confidential details from workplace evidence and check that you have permission to share any information it needs to contain.

Check that the portal shows important work as received. If an upload fails or a deadline is affected by a portal problem, contact GTA promptly so we can review what happened and agree the next step.

4. If you decline or your access is restricted
If you confirm that you decline these terms, your portal access will be locked. Declining the terms or losing portal access does not end your apprenticeship or change your training or employment agreements. Your records are kept in line with GTA’s retention arrangements.

If you need to submit work, access your records, attend a review or get support while you cannot use the portal, call GTA on 01302 832831. We’ll help you arrange another way to do what you need to do. If you change your mind about accepting the terms, contact GTA to ask for the terms to be shown again.

GTA may restrict access where reasonably necessary to protect users, accounts or information, or when you are no longer authorised to use the portal. Where appropriate, we’ll explain the reason and how you can ask for a review.

5. Privacy and your rights
The GTA Privacy Statement ({$url}) explains how we use your personal information and how to contact us about it. Choosing Accept terms and continue records your agreement to these Terms of Use. You can exercise your data protection rights whether or not you accept the terms.

These terms leave your statutory rights and GTA’s legal duties in place, including your right to complain or seek a remedy available under the law.

6. Changes and help
We’ll publish the current version with its effective date and tell you about material changes. If GTA needs you to accept updated terms, you’ll have an opportunity to read them before making your choice.

For help with the terms or an accessible copy, call GTA on 01302 832831.
TERMS;
    }

    public static function hashBody(string $version, string $effectiveDate, string $body): string
    {
        return hash('sha256', $version."\n".$effectiveDate."\n".trim($body));
    }

    public static function intact(PortalTermsVersion $record): bool
    {
        return hash_equals(
            $record->body_hash,
            self::hashBody($record->version, $record->effective_date->toDateString(), $record->body)
        );
    }

    public static function current(): ?PortalTermsVersion
    {
        try {
            if (! Schema::hasTable('portal_terms_versions')) {
                return null;
            }
            $record = PortalTermsVersion::query()
                ->where('state', 'Published')
                ->where('enabled', true)
                ->orderByDesc('published_at')
                ->orderByDesc('created_at')
                ->first();

            return $record && self::intact($record) ? $record : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function publicCurrent(): ?PortalTermsVersion
    {
        try {
            if (! Schema::hasTable('portal_terms_versions')) {
                return null;
            }
            $record = PortalTermsVersion::query()
                ->where('state', 'Published')
                ->orderByDesc('published_at')
                ->orderByDesc('created_at')
                ->first();

            return $record && self::intact($record) ? $record : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function isLocked(User $user): bool
    {
        return $user->terms_locked_at !== null;
    }

    public static function hasAccepted(User $user, PortalTermsVersion $terms): bool
    {
        if (self::isLocked($user)) {
            return false;
        }

        $latest = PortalTermsDecision::query()
            ->where('user_id', $user->id)
            ->where('terms_version_id', $terms->id)
            ->orderByDesc('id')
            ->first();

        return $latest !== null
            && $latest->decision === 'accepted'
            && hash_equals($latest->body_hash, $terms->body_hash);
    }

    public static function publish(User $actor, string $version, string $effectiveDate, string $body, bool $enable = false): PortalTermsVersion
    {
        abort_unless($actor->active && in_array($actor->role, ['admin', 'ceo'], true), 403);

        return DB::transaction(function () use ($actor, $version, $effectiveDate, $body, $enable): PortalTermsVersion {
            if ($enable) {
                PortalTermsVersion::query()->where('enabled', true)->update(['enabled' => false]);
            }

            $record = PortalTermsVersion::create([
                'id' => (string) Str::uuid(),
                'version' => trim($version),
                'effective_date' => $effectiveDate,
                'body' => trim($body),
                'body_hash' => self::hashBody(trim($version), $effectiveDate, $body),
                'state' => 'Published',
                'enabled' => $enable,
                'created_by' => $actor->id,
                'published_by' => $actor->id,
                'published_at' => now()->utc(),
            ]);

            return $record;
        }, 3);
    }

    public static function accept(Request $request, User $actor, string $versionId, string $bodyHash): PortalTermsDecision
    {
        return DB::transaction(function () use ($request, $actor, $versionId, $bodyHash): PortalTermsDecision {
            $user = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless($user->active, 403);

            if (self::isLocked($user)) {
                throw ValidationException::withMessages(['terms' => 'Your portal access is locked. Contact GTA to reopen your decision before accepting.']);
            }

            $current = self::current();
            if (! $current || $current->id !== $versionId || ! hash_equals($current->body_hash, $bodyHash)) {
                throw ValidationException::withMessages(['terms' => 'The Terms of Use version has changed. Please review the current version before deciding.']);
            }

            $existing = PortalTermsDecision::query()
                ->where('user_id', $user->id)
                ->where('terms_version_id', $current->id)
                ->orderByDesc('id')
                ->first();

            if ($existing && $existing->decision === 'accepted' && hash_equals($existing->body_hash, $current->body_hash)) {
                return $existing;
            }

            $decision = PortalTermsDecision::create([
                'user_id' => $user->id,
                'terms_version_id' => $current->id,
                'version' => $current->version,
                'body_hash' => $current->body_hash,
                'decision' => 'accepted',
                'actor_id' => $user->id,
                'decided_at' => now()->utc(),
                'created_at' => now()->utc(),
            ]);

            SecurityAudit85::record($request, 'terms_accepted', [
                'terms_version_id' => $current->id,
                'version' => $current->version,
            ]);

            return $decision;
        }, 3);
    }

    public static function declineAndLock(Request $request, User $actor, string $versionId, string $bodyHash): PortalTermsDecision
    {
        return DB::transaction(function () use ($request, $actor, $versionId, $bodyHash): PortalTermsDecision {
            $user = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless($user->active, 403);

            $current = self::current();
            if (! $current || $current->id !== $versionId || ! hash_equals($current->body_hash, $bodyHash)) {
                throw ValidationException::withMessages(['terms' => 'The Terms of Use version has changed. Please review the current version before deciding.']);
            }

            $now = now()->utc();
            $decision = PortalTermsDecision::create([
                'user_id' => $user->id,
                'terms_version_id' => $current->id,
                'version' => $current->version,
                'body_hash' => $current->body_hash,
                'decision' => 'declined',
                'actor_id' => $user->id,
                'decided_at' => $now,
                'created_at' => $now,
            ]);

            $user->forceFill([
                'terms_locked_at' => $now,
                'terms_locked_version_id' => $current->id,
                'auth_version' => ((int) $user->auth_version) + 1,
            ])->save();

            SecurityAudit85::record($request, 'terms_declined_and_locked', [
                'terms_version_id' => $current->id,
                'version' => $current->version,
            ]);

            if (Schema::hasTable('communication_deliveries')) {
                $admins = CommunicationDispatcher::selectStaffRecipients(
                    User::where('active', true)->whereIn('role', ['admin', 'ceo'])->orderBy('id')->get()
                );
                foreach ($admins as $admin) {
                    $alert = CommunicationDispatcher::queue(
                        'CN-03',
                        'access_reminders',
                        'portal_terms_decision',
                        $decision->id,
                        1,
                        $admin,
                        'terms_declined_user_'.$user->id,
                        'portal',
                        [
                            'subject' => 'Terms of Use declined — access restricted',
                            'action_url' => route('onboarding.index', ['state' => 'all'], false),
                            'payload' => [
                                'recipient_first_name' => strtok(trim($admin->name), ' ') ?: 'Admin',
                                'declined_user_id' => $user->id,
                                'declined_user_role' => $user->role,
                                'terms_version' => $current->version,
                            ],
                        ]
                    );
                    CommunicationDispatcher::dispatch($alert);
                }
            }

            return $decision;
        }, 3);
    }

    public static function reconsider(Request $request, User $actor): PortalTermsDecision
    {
        return DB::transaction(function () use ($request, $actor): PortalTermsDecision {
            $user = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless($user->active, 403);

            $version = $user->terms_locked_version_id
                ? PortalTermsVersion::find($user->terms_locked_version_id)
                : self::current();

            if (! $version) {
                throw ValidationException::withMessages(['terms' => 'No published Terms of Use version is available to review.']);
            }

            $now = now()->utc();
            $user->forceFill([
                'terms_locked_at' => null,
                'terms_locked_version_id' => null,
            ])->save();

            $decision = PortalTermsDecision::create([
                'user_id' => $user->id,
                'terms_version_id' => $version->id,
                'version' => $version->version,
                'body_hash' => $version->body_hash,
                'decision' => 'reopened',
                'actor_id' => $user->id,
                'reason' => 'User requested reconsideration of Terms of Use without a new invitation.',
                'decided_at' => $now,
                'created_at' => $now,
            ]);

            SecurityAudit85::record($request, 'terms_decision_reconsidered', [
                'target_user_id' => $user->id,
                'terms_version_id' => $version->id,
                'version' => $version->version,
            ]);

            return $decision;
        }, 3);
    }

    public static function reopen(Request $request, User $actor, User $target, string $reason): PortalTermsDecision
    {
        abort_unless($actor->active && in_array($actor->role, ['admin', 'ceo'], true), 403);
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 2000) {
            throw ValidationException::withMessages(['reason' => 'Provide a brief reason for reopening the Terms of Use decision.']);
        }

        return DB::transaction(function () use ($request, $actor, $target, $reason): PortalTermsDecision {
            $user = User::whereKey($target->id)->lockForUpdate()->firstOrFail();
            $version = $user->terms_locked_version_id
                ? PortalTermsVersion::find($user->terms_locked_version_id)
                : self::current();

            if (! $version) {
                throw ValidationException::withMessages(['terms' => 'No published Terms of Use version is available to reopen.']);
            }

            $now = now()->utc();
            $user->forceFill([
                'terms_locked_at' => null,
                'terms_locked_version_id' => null,
            ])->save();

            $decision = PortalTermsDecision::create([
                'user_id' => $user->id,
                'terms_version_id' => $version->id,
                'version' => $version->version,
                'body_hash' => $version->body_hash,
                'decision' => 'reopened',
                'actor_id' => $actor->id,
                'reason' => $reason,
                'decided_at' => $now,
                'created_at' => $now,
            ]);

            SecurityAudit85::record($request, 'terms_decision_reopened', [
                'target_user_id' => $user->id,
                'terms_version_id' => $version->id,
                'version' => $version->version,
            ]);

            return $decision;
        }, 3);
    }
}
