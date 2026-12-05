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
