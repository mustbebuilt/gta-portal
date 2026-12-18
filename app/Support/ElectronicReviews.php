<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ElectronicReviewPacket as Packet;
use App\Models\ElectronicReviewSigner as Signer;
use App\Models\EmployerApprenticeGrant as Grant;
use App\Models\IndividualDeliveryPlan;
use App\Models\ProgressReviewDraft as Review;
use App\Models\ReviewSigningAuthority as Authority;
use App\Models\SignedReviewRecord;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ElectronicReviews
{
    public const ROLES = ['apprentice' => 'Apprentice', 'employer' => 'Employer representative', 'mentor' => 'Learning & Progress Mentor'];

    public const INTENT = 'I have read the participant review record shown above and confirm this is my own review sign-off.';

    public const DECLINE = 'I cannot sign this participant record and request GTA to review it.';

    public const FIELDS = ['reviewDate' => 'Actual meeting date', 'trainingFrom' => 'Training period from', 'mentor' => 'Learning & Progress Mentor', 'tutor' => 'Tutor', 'employerRep' => 'Employer representative', 'method' => 'Meeting method', 'attendance' => 'Employer contribution', 'absence' => 'Participation details', 'judgement' => 'Progress judgement', 'learning' => 'Learning discussed', 'progressDiscussion' => 'Progress discussion', 'planChange' => 'Training-plan change decision', 'planChangeNotes' => 'Plan-change notes', 'previousCheck' => 'Previous action check', 'previousNotes' => 'Previous action outcomes', 'summary' => 'Review discussion summary', 'nextReview' => 'Next review due reference (not a booked appointment)'];

    public static function displayFields(array $document):array
    {
        if (($document['layout83']??null)!=='simple83') return self::FIELDS;
        $keys=['reviewDate','trainingFrom','mentor','tutor','employerRep','method','attendance','judgement','summary','planChange','nextReview'];
        foreach(['learning','progressDiscussion','previousNotes'] as $key)if(filled($document['fields'][$key]??null))$keys[]=$key;
        if (($document['fields']['attendance']??null)==='Absent — opportunity to contribute recorded') $keys[]='absence';
        if (($document['fields']['planChange']??null)==='Yes') $keys[]='planChangeNotes';
        return array_intersect_key(self::FIELDS,array_flip($keys));
    }

    public static function staff(User $u, Apprentice $a): bool
    {
        return SignedReviews::allowed($u, $a);
    }

    private static function fail(string $s): never
    {
        throw ValidationException::withMessages(['version' => $s]);
    }

    private static function actor(User $u, int $auth): User
    {
        $x = User::whereKey($u->id)->lockForUpdate()->firstOrFail();
        abort_unless($x->active && $x->auth_version === $auth, 403);

        return $x;
    }

    private static function version($x, int $v): void
    {
        if ($x->version !== $v) {
            self::fail('This record changed. Reopen the current page.');
        }
    }

    private static function name(string $s): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($s)));
    }

    public static function digest(array $a): string
    {
        return hash_hmac('sha256', json_encode($a, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public static function profile(Apprentice $a): string
    {
        return ReviewedImports::hash($a->only('id', 'reference', 'first_name', 'last_name', 'programme_id', 'employer_id', 'employer', 'start_date', 'mentor_id', 'tutor_id', 'user_id'));
    }

    public static function grantHash(Grant $g): string
    {
        return ReviewedImports::hash($g->only('id', 'version', 'apprentice_id', 'user_id', 'employer_id', 'employer_version', 'identity_hash'));
    }

    public static function authorityValid(Authority $authority, Apprentice $a, bool $lock = false): bool
    {
        $g = Grant::whereKey($authority->employer_apprentice_grant_id)->when($lock, fn ($q) => $q->lockForUpdate())->first();

        return $authority->active && $authority->apprentice_id === $a->id && ! $authority->expires_on->lt(today()) && $g && EmployerActions::valid($g, $a) && hash_equals($authority->grant_binding, self::grantHash($g));
    }

    /** Read-only explanation of why a recorded signing authority is or is not usable. */
    public static function authorityStatus(?Authority $authority, Apprentice $a): array
    {
        if (! $authority) {
            return ['ok' => false, 'label' => 'No signing authority recorded'];
        }
        $g = Grant::find($authority->employer_apprentice_grant_id);
        if (! $authority->active) {
            return ['ok' => false, 'label' => 'Signing authority revoked'];
        }
        if ($authority->expires_on->lt(today())) {
            return ['ok' => false, 'label' => 'Signing authority expired on '.$authority->expires_on->format('d M Y')];
        }
        if (! $g || ! EmployerActions::valid($g, $a)) {
            return ['ok' => false, 'label' => 'Employer access for this account is no longer valid'];
        }
        if (! hash_equals((string) $authority->grant_binding, self::grantHash($g))) {
            return ['ok' => false, 'label' => 'Needs re-verifying: employer access was re-verified or the employer record changed after this signing authority was recorded'];
        }

        return ['ok' => true, 'label' => 'Current · valid until '.$authority->expires_on->format('d M Y')];
    }

    /**
     * Read-only checklist shown before preparing electronic signing. It mirrors the rules enforced by
     * bindings() so staff see every blocker at once, without changing the frozen review.
     */
    public static function signingReadiness(Review $r, Apprentice $a): array
    {
        $checks = [];
        $add = function (string $key, string $label, bool $ok, string $detail) use (&$checks): void {
            $checks[$key] = ['label' => $label, 'ok' => $ok, 'detail' => $detail];
        };
        $fields = $r->fields ?? [];

        $plan = DeliveryPlan::approved($a);
        $planOk = $plan && ($r->source_snapshot['delivery_plan']['hash'] ?? null) === $plan['hash'];
        $add('plan', 'Confirmed delivery plan', $planOk, $planOk
            ? 'The frozen review uses the current confirmed delivery plan.'
            : ($plan ? 'The delivery plan was confirmed after this review was frozen. Reopen the review and prepare it again.' : 'No current confirmed delivery plan.'));

        $grants = Grant::where('apprentice_id', $a->id)->get()->filter(fn ($g) => EmployerActions::valid($g, $a))->values();
        $authorities = Authority::where('apprentice_id', $a->id)->get()->keyBy('employer_apprentice_grant_id');
        $accounts = [];
        $currentHolders = [];
        foreach ($grants as $g) {
            $user = User::find($g->user_id);
            $status = self::authorityStatus($authorities->get($g->id), $a);
            $accounts[] = ['name' => $user?->name ?? 'Account needs checking', 'status' => $status];
            if ($status['ok'] && $user) {
                $currentHolders[] = $user;
            }
        }
        $expectedEmployer = (string) ($fields['employerRep'] ?? '');
        $matchingHolder = collect($currentHolders)->first(fn ($u) => self::name($u->name) === self::name($expectedEmployer));
        if ($grants->isEmpty()) {
            $employerDetail = 'No verified employer access account is linked to this apprentice. Verify employer access first.';
        } elseif (! $currentHolders) {
            $employerDetail = 'Verified employer access is not the same as signing authority. An Administrator or CEO must record review-signing authority for the employer account.';
        } elseif (! $matchingHolder) {
            $employerDetail = 'The frozen review names "'.$expectedEmployer.'" as employer representative, but the current signing authority is held by '.collect($currentHolders)->pluck('name')->implode(', ').'. The names must match.';
        } else {
            $employerDetail = $matchingHolder->name.' holds current review-signing authority and matches the frozen review.';
        }
        $add('employer', 'Employer representative signing authority', (bool) $matchingHolder, $employerDetail);

        $mentor = $a->mentor_id ? User::find($a->mentor_id) : null;
        $expectedMentor = (string) ($fields['mentor'] ?? '');
        $mentorOk = $mentor && $mentor->active && $mentor->email_verified_at && StaffDuties::assigned($mentor, $a, 'mentor') && self::name($mentor->name) === self::name($expectedMentor);
        $add('mentor', 'Learning & Progress Mentor', (bool) $mentorOk, match (true) {
            ! $mentor => 'No Learning & Progress Mentor is assigned to this apprentice.',
            ! $mentor->active || ! $mentor->email_verified_at => 'The assigned Learning & Progress Mentor account is inactive or not verified.',
            ! StaffDuties::assigned($mentor, $a, 'mentor') => 'The assigned Learning & Progress Mentor does not hold a current mentor duty for this apprentice.',
            self::name($mentor->name) !== self::name($expectedMentor) => 'The frozen review names "'.$expectedMentor.'" but the assigned mentor account is '.$mentor->name.'.',
            default => $mentor->name.' will sign as Learning & Progress Mentor.',
        });

        $learner = $a->user_id ? User::find($a->user_id) : null;
        $expectedLearner = $a->first_name.' '.$a->last_name;
        $learnerOk = $learner && $learner->active && $learner->email_verified_at && $learner->role === 'apprentice' && self::name($learner->name) === self::name($expectedLearner);
        $add('apprentice', 'Apprentice account', (bool) $learnerOk, match (true) {
            ! $learner => 'The apprentice has no linked portal account.',
            ! $learner->active || ! $learner->email_verified_at => 'The apprentice account is inactive or not verified.',
            $learner->role !== 'apprentice' => 'The linked account is not an apprentice account.',
            self::name($learner->name) !== self::name($expectedLearner) => 'The apprentice account name does not match the apprentice record.',
            default => 'The apprentice will sign from their own account.',
        });

        $ids = array_filter([$learner?->id, $matchingHolder?->id, $mentor?->id]);
        if (count($ids) === 3) {
            $distinct = count(array_unique($ids)) === 3;
            $add('distinct', 'Three separate signers', $distinct, $distinct ? 'Apprentice, employer representative and mentor use three different accounts.' : 'The apprentice, employer representative and mentor must use three different accounts.');
        }

        return ['checks' => $checks, 'accounts' => $accounts, 'ready' => collect($checks)->every(fn ($c) => $c['ok'])];
    }

    public static function saveAuthority(User $u, int $auth, Apprentice $profile, Grant $grant, array $d): Authority
    {
        return DB::transaction(function () use ($u, $auth, $profile, $grant, $d) {
            $a = Apprentice::whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $actor = self::actor($u, $auth);
            abort_unless(LearningAccess::manager($actor), 403);
            $g = Grant::whereKey($grant->id)->lockForUpdate()->firstOrFail();
            if ($g->apprentice_id !== $a->id || ! EmployerActions::valid($g, $a)) {
                self::fail('Verify the named current employer account and apprentice access first. Reply access alone is not signing authority.');
            }
            $x = Authority::where('employer_apprentice_grant_id', $g->id)->lockForUpdate()->first();
            if (($x?->version ?? 0) !== (int) $d['version']) {
                self::fail('The signing authority changed. Reload before verifying.');
            }
            $x ??= new Authority(['id' => (string) Str::uuid(), 'apprentice_id' => $a->id, 'employer_apprentice_grant_id' => $g->id]);
            $x->history = [...($x->history ?? []), ['event' => 'authority_verified', 'by' => $actor->id, 'at' => now()->toIso8601String(), 'reference' => $d['authority_reference'], 'expires_on' => $d['expires_on']]];
            $x->fill(['grant_binding' => self::grantHash($g), 'authority_reference' => $d['authority_reference'], 'expires_on' => $d['expires_on'], 'active' => true, 'verified_by' => $actor->id, 'version' => $x->exists ? $x->version + 1 : 1]);
            $x->save();
            self::event($actor, null, $x, 'authority_verified', $x->version);

            return $x;
        });
    }

    public static function revokeAuthority(User $u, int $auth, Authority $authority, int $v, string $reason): void
    {
        DB::transaction(function () use ($u, $auth, $authority, $v, $reason): void {
            Apprentice::whereKey($authority->apprentice_id)->lockForUpdate()->firstOrFail();
            $actor = self::actor($u, $auth);
            abort_unless(LearningAccess::manager($actor), 403);
            $x = Authority::whereKey($authority->id)->lockForUpdate()->firstOrFail();
            self::version($x, $v);
            if (! $x->active) {
                self::fail('This signing authority is already revoked.');
            }
            $x->active = false;
            $x->version++;
            $x->history = [...$x->history, ['event' => 'revoked', 'by' => $actor->id, 'at' => now()->toIso8601String(), 'reason' => $reason]];
            $x->save();
            self::event($actor, null, $x, 'authority_revoked', $x->version, $reason);
        });
    }

    private static function bindings(Apprentice $a, Review $r, Authority $authority, bool $lock): array
    {
        if ($a->programme_id) {
            $a->programmeRecord()->when($lock, fn ($q) => $q->lockForUpdate())->first();
        }
        IndividualDeliveryPlan::where('apprentice_id', $a->id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
        $plan = DeliveryPlan::approved($a);
        if ($r->apprentice_id !== $a->id || $r->state !== 'Ready for signatures' || ! $a->start_date || ! filled($r->fields['reviewDate'] ?? null) || $r->fields['reviewDate'] < $a->start_date->toDateString() || $r->fields['reviewDate'] > today()->toDateString() || ! $plan || ($r->source_snapshot['delivery_plan']['hash'] ?? null) !== $plan['hash']) {
            self::fail('Use a frozen prepared review with an actual meeting date and current provider-approved delivery plan.');
        }
        ReviewPreparation::requireReady($r->fields ?? [], $r->source_snapshot ?? [], $plan);
        if (! self::authorityValid($authority, $a, $lock)) {
            self::fail('Current named employer signing authority is required.');
        }
        $g = Grant::findOrFail($authority->employer_apprentice_grant_id);
        $ids = ['apprentice' => $a->user_id, 'employer' => $g->user_id, 'mentor' => $a->mentor_id];
        if (count(array_unique(array_values($ids))) !== 3 || in_array(null, $ids, true)) {
            self::fail('Three distinct named apprentice, employer and Learning & Progress Mentor accounts are required.');
        }
        $expected = ['apprentice' => $a->first_name.' '.$a->last_name, 'employer' => $r->fields['employerRep'] ?? '', 'mentor' => $r->fields['mentor'] ?? ''];
        $participants = [];
        foreach ($ids as $role => $id) {
            $u = User::whereKey($id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
            if (! $u?->active || ! $u->email_verified_at || self::name($u->name) !== self::name($expected[$role]) || in_array(self::name($u->name), ['unknown', 'n/a', 'not recorded'], true) || User::whereRaw('LOWER(email) = ?', [strtolower($u->email)])->count() !== 1 || ($role === 'apprentice' && ($u->role !== 'apprentice' || Apprentice::where('user_id', $u->id)->count() !== 1)) || ($role === 'employer' && $u->role !== 'employer') || ($role === 'mentor' && ! StaffDuties::assigned($u, $a, 'mentor'))) {
                self::fail('Match the frozen participant names to three current verified individual accounts and current duties. Shared/generic/mismatched accounts cannot sign.');
            }
            $participants[$role] = ['user_id' => $u->id, 'name' => $expected[$role], 'identity_hash' => EmployerActions::identity($u), 'auth_version' => $u->auth_version];
            if ($role === 'mentor') {
                $participants[$role]['duty_binding'] = StaffDuties::binding($u, 'mentor');
            }
        }

        return ['apprentice_id' => $a->id, 'profile_hash' => self::profile($a), 'review_id' => $r->id, 'review_version' => $r->version, 'review_hash' => SignedReviews::reviewHash($r), 'plan_hash' => $plan['hash'], 'authority_id' => $authority->id, 'authority_version' => $authority->version, 'grant_hash' => self::grantHash($g), 'participants' => $participants];
    }

    public static function intact(Packet $p): bool
    {
        try {
            $s = $p->snapshot;

            return $s['binding']['apprentice_id'] === $p->apprentice_id && $s['binding']['review_id'] === $p->progress_review_draft_id && $s['expires_on'] === $p->expires_on->toDateString() && $s['intent'] === self::INTENT && hash_equals($p->snapshot_hash, self::digest($s));
        } catch (\Throwable) {
            return false;
        }
    }

    public static function current(Packet $p, bool $lock = false): bool
    {
        try {
            if (! self::intact($p) || $p->expires_on->lt(today())) {
                return false;
            }$a = Apprentice::findOrFail($p->apprentice_id);
            $r = Review::whereKey($p->progress_review_draft_id)->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
            $authority = Authority::whereKey($p->snapshot['binding']['authority_id'])->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();

            return ReviewedImports::hash($p->snapshot['binding']) === ReviewedImports::hash(self::bindings($a, $r, $authority, $lock));
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Read-only, field-by-field comparison of the frozen signing binding with the live records.
     * Used by the reconciliation preview so an operator can see exactly which check would fail.
     * Returns booleans only (no names, emails or hashes).
     */
    public static function bindingComparison(Packet $p): array
    {
        $saved = $p->snapshot['binding'] ?? [];
        try {
            $a = Apprentice::findOrFail($p->apprentice_id);
            $r = Review::findOrFail($p->progress_review_draft_id);
            $authority = Authority::findOrFail($saved['authority_id'] ?? null);
            $live = self::bindings($a, $r, $authority, false);
        } catch (ValidationException $e) {
            $first = collect($e->errors())->flatten()->first();

            return ['rebuilt' => false, 'reason' => is_string($first) && $first !== '' ? $first : 'A readiness requirement is no longer met.'];
        } catch (\Throwable) {
            return ['rebuilt' => false, 'reason' => 'The linked review, signing authority or a participant account could not be loaded.'];
        }

        $out = ['rebuilt' => true];
        foreach (['apprentice_id', 'profile_hash', 'review_id', 'review_version', 'review_hash', 'plan_hash', 'authority_id', 'authority_version', 'grant_hash'] as $key) {
            $out[$key.'_matches'] = ($saved[$key] ?? null) === ($live[$key] ?? null);
        }
        foreach (['apprentice', 'employer', 'mentor'] as $role) {
            $s = $saved['participants'][$role] ?? [];
            $l = $live['participants'][$role] ?? [];
            foreach (array_unique([...array_keys($s), ...array_keys($l)]) as $key) {
                $out['participants'][$role][$key.'_matches'] = ($s[$key] ?? null) === ($l[$key] ?? null);
            }
        }

        return $out;
    }

    public static function currentMismatchReason(Packet $p): ?string
    {
        if (! self::intact($p)) {
            return 'The participant signing record failed its integrity check.';
        }
        if ($p->expires_on->lt(today())) {
            return 'The signing window ended on '.$p->expires_on->format('d M Y').'.';
        }
        try {
            $a = Apprentice::findOrFail($p->apprentice_id);
            $r = Review::findOrFail($p->progress_review_draft_id);
            $saved = $p->snapshot['binding'] ?? [];
            $authority = Authority::find($saved['authority_id'] ?? null);
            $plan = DeliveryPlan::approved($a);

            if ($r->state !== 'Ready for signatures' || $r->version !== ($saved['review_version'] ?? null) || SignedReviews::reviewHash($r) !== ($saved['review_hash'] ?? null)) {
                return 'The underlying progress review changed after this signing record was prepared.';
            }
            if (! $plan || ($saved['plan_hash'] ?? null) !== $plan['hash']) {
                return 'The apprentice’s approved delivery plan changed after this signing record was prepared.';
            }
            if (! $authority || ! self::authorityValid($authority, $a) || $authority->version !== ($saved['authority_version'] ?? null)) {
                return 'The named employer signing authority expired, was revoked or changed.';
            }
            if (($saved['profile_hash'] ?? null) !== self::profile($a)) {
                return 'The apprentice’s profile (programme, employer, start date or assigned staff) changed after this signing record was prepared.';
            }
            $current = self::bindings($a, $r, $authority, false);
            if (($saved['participants'] ?? null) !== ($current['participants'] ?? null)) {
                return 'A participant account (apprentice, employer representative or Learning & Progress Mentor) changed password/session version, identity or assigned duty after this signing record was prepared.';
            }
            if (ReviewedImports::hash($saved) !== ReviewedImports::hash($current)) {
                return 'The linked signing bindings changed after this signing record was prepared.';
            }

            return null;
        } catch (ValidationException $e) {
            $first = collect($e->errors())->flatten()->first();

            return is_string($first) && $first !== '' ? $first : 'A linked review, authority or participant requirement is no longer met.';
        } catch (\Throwable) {
            return 'A linked review, participant account or employer signing authority could not be verified.';
        }
    }

    public static function prepare(User $u, int $auth, Review $review, array $d): Packet
    {
        return DB::transaction(function () use ($u, $auth, $review, $d) {
            $a = Apprentice::whereKey($review->apprentice_id)->lockForUpdate()->firstOrFail();
            $actor = self::actor($u, $auth);
            abort_unless(self::staff($actor, $a), 403);
            $r = Review::whereKey($review->id)->lockForUpdate()->firstOrFail();
            self::version($r, (int) $d['version']);
            if (Packet::where('active_review_id', $r->id)->exists() || SignedReviewRecord::where('progress_review_draft_id', $r->id)->whereNull('withdrawn_at')->exists()) {
                self::fail('This frozen review already has an open signing packet or signed-copy record. Resolve/withdraw it first.');
            }
            $authority = Authority::whereKey($d['authority_id'])->where('apprentice_id', $a->id)->lockForUpdate()->firstOrFail();
            $binding = self::bindings($a, $r, $authority, true);
            $actions = [];
            foreach ($d['action_ids'] ?? [] as $id) {
                $row = collect($r->source_snapshot['action_plan'] ?? [])->firstWhere('id', (int) $id);
                if (! $row) {
                    self::fail('Select only actions captured in this frozen review.');
                }$actions[] = collect($row)->only('id', 'action_number', 'title', 'owner', 'status', 'due_date', 'completion_date')->all();
            }
            $document = ['reference' => $a->reference, 'apprentice_name' => $a->first_name.' '.$a->last_name, 'employer' => $a->employerLabel(), 'review_id' => $r->id, 'review_version' => $r->version, 'fields' => collect($r->fields)->only(array_keys(self::FIELDS))->all(), 'actions' => $actions, 'excluded' => 'Restricted support needs/summary, questionnaires, careers, private feedback, evidence files and internal source snapshots are not included.'];
            if (($r->fields['format83'] ?? null) === 'simple83') {
                $document['layout83'] = 'simple83';
                $document['review_sections'] = ParticipantReviewSections::capture($a, $r);
                $document['excluded'] = 'Restricted support and incident details, private evidence and internal references are kept in their own records.';
            }
            $s = ['document' => $document, 'binding' => $binding, 'expires_on' => $d['expires_on'], 'intent' => self::INTENT, 'declaration_version' => 'gta-participant-review-1'];
            $p = Packet::create(['id' => (string) Str::uuid(), 'apprentice_id' => $a->id, 'progress_review_draft_id' => $r->id, 'active_review_id' => $r->id, 'prepared_by' => $actor->id, 'snapshot' => $s, 'snapshot_hash' => self::digest($s), 'expires_on' => $d['expires_on']]);
            foreach ($binding['participants'] as $role => $person) {
                Signer::create(['id' => (string) Str::uuid(), 'packet_id' => $p->id, 'role' => $role, 'user_id' => $person['user_id'], 'expected_name' => $person['name'], 'identity_hash' => $person['identity_hash'], 'auth_version' => $person['auth_version']]);
            }
            self::event($actor, $p, null, 'packet_prepared', 1);

            return $p;
        });
    }

    public static function release(User $u, int $auth, Packet $packet, int $v): void
    {
        DB::transaction(function () use ($u, $auth, $packet, $v): void {
            $a = Apprentice::whereKey($packet->apprentice_id)->lockForUpdate()->firstOrFail();
            $actor = self::actor($u, $auth);
            abort_unless(self::staff($actor, $a), 403);
            Review::whereKey($packet->progress_review_draft_id)->lockForUpdate()->firstOrFail();
            $p = Packet::whereKey($packet->id)->lockForUpdate()->firstOrFail();
            self::version($p, $v);
            if ($p->state !== 'Draft' || ! self::current($p, true)) {
                self::fail('This draft packet/source/participant authority changed or expired. Withdraw it and prepare a fresh record.');
            }
            $p->state = 'Released';
            $p->released_at = now();
            $p->released_by = $actor->id;
            $p->version++;
            $p->save();
            self::event($actor, $p, null, 'record_released', $p->version);
        });
    }

    private static function participantView(User $u, Packet $p): bool
    {
        if (! $u->active || ! $u->email_verified_at || $p->state === 'Draft' || ! self::intact($p)) {
            return false;
        }
        $slot = Signer::where('packet_id', $p->id)->where('user_id', $u->id)->first();
        if (! $slot || $slot->identity_hash !== EmployerActions::identity($u)) {
            return false;
        }$a = Apprentice::findOrFail($p->apprentice_id);
        if ($slot->role === 'apprentice') {
            return $u->role === 'apprentice' && $a->user_id === $u->id && Apprentice::where('user_id', $u->id)->count() === 1;
        }
        if ($slot->role === 'mentor') {
            return StaffDuties::assigned($u, $a, 'mentor');
        }
        $authority = Authority::find($p->snapshot['binding']['authority_id']);

        return $u->role === 'employer' && $authority && self::authorityValid($authority, $a) && Grant::find($authority->employer_apprentice_grant_id)?->user_id === $u->id;
    }

    public static function visible(User $u, Packet $p): bool
    {
        return self::staff($u, Apprentice::findOrFail($p->apprentice_id)) || self::participantView($u, $p);
    }

    public static function queue(User $u)
    {
        abort_unless($u->active, 403);
        $ids = Apprentice::get()->filter(fn ($a) => self::staff($u, $a))->pluck('id');

        return Packet::where(fn ($q) => $q->whereIn('apprentice_id', $ids)->orWhereHas('signers', fn ($q) => $q->where('user_id', $u->id)));
    }

    public static function nextSignature(User $user): ?Packet
    {
        return Packet::where('state', 'Released')->whereDate('expires_on', '>=', today()->toDateString())
            ->whereHas('signers', fn ($q) => $q->where('user_id', $user->id)->where('state', 'Pending'))
            ->orderBy('expires_on')->orderBy('id')->cursor()
            ->first(fn (Packet $packet) => self::participantView($user, $packet) && self::current($packet));
    }

    public static function signerIntact(Signer $s, Packet $p): bool
    {
        try {
            $b = $p->snapshot['binding']['participants'][$s->role];
            if ($b['user_id'] !== $s->user_id || $b['name'] !== $s->expected_name || $b['identity_hash'] !== $s->identity_hash || $b['auth_version'] !== $s->auth_version) {
                return false;
            }
            if ($s->state === 'Pending') {
                return $s->attested_at === null && $s->attestation_hash === null && $s->attestation === null;
            }
            $a = $s->attestation;

            return in_array($s->state, ['Signed', 'Declined'], true) && $a['packet_id'] === $p->id && $a['snapshot_hash'] === $p->snapshot_hash && $a['role'] === $s->role && $a['user_id'] === $s->user_id && $a['name'] === $s->expected_name && $a['identity_hash'] === $s->identity_hash && $a['auth_version'] === $s->auth_version && $a['decision'] === $s->state && $a['at'] === $s->attested_at->toIso8601String() && $a['intent'] === ($s->state === 'Signed' ? self::INTENT : self::DECLINE) && hash_equals($s->attestation_hash, self::digest($a));
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Record one participant decision. When the third valid signature is saved against the
     * same frozen version, the review completes automatically (no separate staff check).
     *
     * @return array{outcome: string, remaining: list<string>, record_id: ?int, next_due: ?string, problem: ?string}
     */
    public static function respond(User $u, int $auth, Packet $packet, array $d): array
    {
        $result = DB::transaction(function () use ($u, $auth, $packet, $d): array {
            $a = Apprentice::whereKey($packet->apprentice_id)->lockForUpdate()->firstOrFail();
            $actor = self::actor($u, $auth);
            Review::whereKey($packet->progress_review_draft_id)->lockForUpdate()->firstOrFail();
            $p = Packet::whereKey($packet->id)->lockForUpdate()->firstOrFail();
            abort_unless(self::participantView($actor, $p), 403);
            $slot = Signer::where('packet_id', $p->id)->where('user_id', $actor->id)->lockForUpdate()->firstOrFail();
            // A refresh or double-click resubmitting an already recorded identical signature is
            // acknowledged without a second signature, event, completion or error message, unless withdrawn/declined.
            if (in_array($p->state, ['Released', 'All signed', 'Checked'], true)
                && $slot->state === 'Signed' && ($d['decision'] ?? null) === 'Signed'
                && hash_equals((string) ($slot->attestation['snapshot_hash'] ?? ''), (string) $d['document_hash'])
                && self::signerIntact($slot, $p)) {
                return ['outcome' => 'already_signed', 'packet_id' => $p->id, 'actor_id' => $actor->id];
            }
            self::version($slot, (int) $d['version']);
            if ($p->state !== 'Released' || ! self::current($p, true) || $slot->state !== 'Pending' || ! self::signerIntact($slot, $p) || ! hash_equals($p->snapshot_hash, $d['document_hash'])) {
                self::fail('The record, participant authority or your signing slot changed or expired. Reopen the current request or contact GTA.');
            }
            if (! Hash::check($d['current_password'], $actor->password)) {
                throw ValidationException::withMessages(['current_password' => 'Confirm your current sign-in password.']);
            }
            if (self::name($d['typed_name']) !== self::name($slot->expected_name) || ! ($d['confirmed'] ?? false)) {
                self::fail('Type your own recorded participant name and explicitly confirm your decision.');
            }
            $decision = $d['decision'];
            if ($decision === 'Declined' && ! filled($d['reason'] ?? null)) {
                self::fail('Explain privately to GTA what needs changing before you can sign.');
            }
            $at = now()->startOfSecond();
            $attestation = ['packet_id' => $p->id, 'snapshot_hash' => $p->snapshot_hash, 'role' => $slot->role, 'user_id' => $actor->id, 'name' => $slot->expected_name, 'identity_hash' => $slot->identity_hash, 'auth_version' => $actor->auth_version, 'decision' => $decision, 'at' => $at->toIso8601String(), 'intent' => $decision === 'Signed' ? self::INTENT : self::DECLINE, 'private_reason' => $d['reason'] ?? null, 'authentication' => 'current authenticated account and password recheck'];
            $slot->state = $decision;
            $slot->attestation = $attestation;
            $slot->attestation_hash = self::digest($attestation);
            $slot->attested_at = $at;
            $slot->version++;
            $slot->save();
            $allSigned = false;
            if ($decision === 'Declined') {
                $p->state = 'Declined';
            } elseif (Signer::where('packet_id', $p->id)->where('state', 'Signed')->count() === 3) {
                $p->state = 'All signed';
                $allSigned = true;
            }
            $p->version++;
            $p->save();
            self::event($actor, $p, null, $decision === 'Signed' ? 'participant_signed' : 'participant_declined', $p->version);

            return ['outcome' => $decision === 'Declined' ? 'declined' : ($allSigned ? 'third_signature' : 'signed'), 'packet_id' => $p->id, 'actor_id' => $actor->id];
        });

        // The signature above is committed first, so a completion problem can never lose it.
        $problem = null;
        $record = null;
        $fresh = Packet::findOrFail($result['packet_id']);
        if ($result['outcome'] === 'third_signature') {
            [$record, $problem] = self::attemptCompletion($fresh, User::findOrFail($result['actor_id']), 'third_signature');
            $fresh->refresh();
        } elseif ($result['outcome'] === 'already_signed' && $fresh->state === 'Checked' && $fresh->signed_review_record_id) {
            $record = SignedReviewRecord::find($fresh->signed_review_record_id);
        }

        $remaining = Signer::where('packet_id', $fresh->id)->where('state', 'Pending')->orderBy('role')->get()
            ->map(fn (Signer $s) => self::ROLES[$s->role].' ('.$s->expected_name.')')->values()->all();

        return [
            'outcome' => $result['outcome'] === 'already_signed' ? 'already_signed' : ($record ? 'completed' : ($result['outcome'] === 'third_signature' ? 'completion_held' : $result['outcome'])),
            'remaining' => $remaining,
            'record_id' => $record?->id,
            'next_due' => $record ? $record->meeting_date->copy()->addDays(70)->toDateString() : null,
            'problem' => $problem,
        ];
    }

    /**
     * Supervised in-person tablet handover signature for one of the three authorised participant roles.
     * Supports mixing tablet and remote signatures and automatically completes at the third signature.
     *
     * @return array{outcome: string, remaining: list<string>, record_id: ?int, next_due: ?string, problem: ?string}
     */
    public static function respondOnTablet(User $staffUser, int $staffAuth, Packet $packet, array $d): array
    {
        $role = (string) ($d['role'] ?? '');
        if (! array_key_exists($role, self::ROLES)) {
            self::fail('Only the Apprentice, Employer representative or Learning & Progress Mentor can sign a review.');
        }

        $result = DB::transaction(function () use ($staffUser, $staffAuth, $packet, $role, $d): array {
            $a = Apprentice::whereKey($packet->apprentice_id)->lockForUpdate()->firstOrFail();
            $staffActor = self::actor($staffUser, $staffAuth);
            abort_unless(self::staff($staffActor, $a), 403);
            Review::whereKey($packet->progress_review_draft_id)->lockForUpdate()->firstOrFail();
            $p = Packet::whereKey($packet->id)->lockForUpdate()->firstOrFail();
            $slot = Signer::where('packet_id', $p->id)->where('role', $role)->lockForUpdate()->firstOrFail();

            if (in_array($p->state, ['Released', 'All signed', 'Checked'], true)
                && $slot->state === 'Signed'
                && hash_equals((string) ($slot->attestation['snapshot_hash'] ?? ''), (string) $d['document_hash'])
                && self::signerIntact($slot, $p)) {
                return ['outcome' => 'already_signed', 'packet_id' => $p->id, 'actor_id' => $staffActor->id];
            }

            if ($p->state !== 'Released' || ! self::current($p, true) || $slot->state !== 'Pending' || ! self::signerIntact($slot, $p) || ! hash_equals($p->snapshot_hash, (string) $d['document_hash'])) {
                self::fail('This review copy or participant authority changed or expired. Reopen the current signing page.');
            }
            if (self::name((string) $d['typed_name']) !== self::name($slot->expected_name) || empty($d['confirmed']) || empty($d['identity_confirmed'])) {
                self::fail('Confirm the named signer’s identity, type their recorded name and tick the declaration.');
            }

            $svg = trim((string) ($d['signature_svg'] ?? ''));
            if ($svg === '' || mb_strlen($svg) > 20000) {
                self::fail('Draw a clear signature before confirming.');
            }

            $at = now()->startOfSecond();
            $participantUser = User::whereKey($slot->user_id)->firstOrFail();
            $attestation = [
                'packet_id' => $p->id,
                'snapshot_hash' => $p->snapshot_hash,
                'role' => $slot->role,
                'user_id' => $slot->user_id,
                'name' => $slot->expected_name,
                'identity_hash' => $slot->identity_hash,
                'auth_version' => $slot->auth_version,
                'decision' => 'Signed',
                'at' => $at->toIso8601String(),
                'intent' => self::INTENT,
                'private_reason' => null,
                'authentication' => 'in-person staff-supervised tablet handover (staff #'.$staffActor->id.', '.$participantUser->email.')',
                'signing_mode' => 'tablet',
                'signature_hash' => hash('sha256', $svg),
            ];
            $slot->state = 'Signed';
            $slot->signing_mode = 'tablet';
            $slot->signature_svg = $svg;
            $slot->signature_hash = hash('sha256', $svg);
            $slot->attestation = $attestation;
            $slot->attestation_hash = self::digest($attestation);
            $slot->attested_at = $at;
            $slot->version++;
            $slot->save();

            $allSigned = false;
            if (Signer::where('packet_id', $p->id)->where('state', 'Signed')->count() === 3) {
                $p->state = 'All signed';
                $allSigned = true;
            }
            $p->version++;
            $p->save();
            self::event($staffActor, $p, null, 'participant_signed_tablet', $p->version, $slot->role);

            return ['outcome' => $allSigned ? 'third_signature' : 'signed', 'packet_id' => $p->id, 'actor_id' => $staffActor->id];
        });

        $problem = null;
        $record = null;
        $fresh = Packet::findOrFail($result['packet_id']);
        if ($result['outcome'] === 'third_signature') {
            [$record, $problem] = self::attemptCompletion($fresh, User::findOrFail($result['actor_id']), 'third_signature');
            $fresh->refresh();
        } elseif ($result['outcome'] === 'already_signed' && $fresh->state === 'Checked' && $fresh->signed_review_record_id) {
            $record = SignedReviewRecord::find($fresh->signed_review_record_id);
        }

        $remaining = Signer::where('packet_id', $fresh->id)->where('state', 'Pending')->orderBy('role')->get()
            ->map(fn (Signer $s) => self::ROLES[$s->role].' ('.$s->expected_name.')')->values()->all();

        return [
            'outcome' => $result['outcome'] === 'already_signed' ? 'already_signed' : ($record ? 'completed' : ($result['outcome'] === 'third_signature' ? 'completion_held' : $result['outcome'])),
            'remaining' => $remaining,
            'record_id' => $record?->id,
            'next_due' => $record ? $record->meeting_date->copy()->addDays(70)->toDateString() : null,
            'problem' => $problem,
        ];
    }

    /**
     * Complete a fully signed packet without an independent staff check. Never throws: the
     * signatures are already saved, so any problem is recorded and reported to staff instead.
     *
     * @return array{0: ?SignedReviewRecord, 1: ?string}
     */
    public static function attemptCompletion(Packet $packet, User $actor, string $trigger): array
    {
        try {
            return [self::completeSigned($packet, $actor, $trigger), null];
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first() ?? 'Completion needs checking.';
            self::event($actor, $packet, null, 'completion_held', $packet->fresh()->version, $message);

            return [null, $message];
        } catch (\Throwable $e) {
            report($e);
            $message = 'The completed review PDF could not be generated or saved. All three signatures are kept. A tutor or administrator can retry completion from the signing page.';
            try {
                self::event($actor, $packet, null, 'completion_failed', $packet->fresh()->version, $message);
            } catch (\Throwable) {
            }

            return [null, $message];
        }
    }

    /** Staff may retry completion only after an automatic attempt was held or failed. */
    public static function completionRetryAllowed(Packet $p): bool
    {
        return $p->state === 'All signed' && DB::table('electronic_review_events')
            ->where('packet_id', $p->id)->whereIn('event', ['completion_held', 'completion_failed'])->exists();
    }

    public static function retryCompletion(User $u, int $auth, Packet $packet, int $v): array
    {
        $actor = self::actor($u, $auth);
        abort_unless(self::staff($actor, Apprentice::findOrFail($packet->apprentice_id)), 403);
        $p = Packet::findOrFail($packet->id);
        self::version($p, $v);
        if (! self::completionRetryAllowed($p)) {
            self::fail('This review is not waiting for a completion retry.');
        }

        return self::attemptCompletion($p, $actor, 'staff_retry');
    }

    /** Reconciliation for packets fully signed before automatic completion existed. */
    public static function reconcileLegacy(Packet $packet, User $actor): array
    {
        return self::attemptCompletion($packet, $actor, 'legacy_reconciliation');
    }

    /** Read-only readiness check used by the reconciliation preview. */
    public static function completionBlocker(Packet $p): ?string
    {
        if ($p->state !== 'All signed') {
            return 'Not fully signed';
        }
        if (! self::intact($p)) {
            return 'Signing record integrity needs checking';
        }
        $signers = Signer::where('packet_id', $p->id)->get();
        if ($signers->count() !== 3 || $signers->contains(fn ($s) => $s->state !== 'Signed' || ! self::signerIntact($s, $p))) {
            return 'Signatures need checking';
        }
        if (! self::current($p)) {
            return self::currentMismatchReason($p) ?? 'Review, participant or authority changed since signing';
        }
        $review = Review::find($p->progress_review_draft_id);
        if ($review && (SignedReviewRecord::where('progress_review_draft_id', $review->id)->whereNull('withdrawn_at')->exists()
            || SignedReviewRecord::where('apprentice_id', $p->apprentice_id)->whereDate('meeting_date', $review->fields['reviewDate'] ?? '1900-01-01')->whereNotNull('checked_at')->whereNull('withdrawn_at')->exists())) {
            return 'A completed record already exists for this review or meeting date';
        }

        return null;
    }

    private static function completeSigned(Packet $packet, User $actor, string $trigger): SignedReviewRecord
    {
        $entry = null;
        $temporary = null;
        try {
            $record = DB::transaction(function () use ($packet, $actor, $trigger, &$entry, &$temporary) {
                $a = Apprentice::whereKey($packet->apprentice_id)->lockForUpdate()->firstOrFail();
                $r = Review::whereKey($packet->progress_review_draft_id)->lockForUpdate()->firstOrFail();
                $p = Packet::whereKey($packet->id)->lockForUpdate()->firstOrFail();
                if ($p->state === 'Checked' && $p->signed_review_record_id) {
                    return SignedReviewRecord::findOrFail($p->signed_review_record_id);
                }
                $signers = Signer::where('packet_id', $p->id)->orderBy('role')->lockForUpdate()->get();
                if ($p->state !== 'All signed' || $signers->count() !== 3 || $signers->contains(fn ($s) => $s->state !== 'Signed' || ! self::signerIntact($s, $p))) {
                    self::fail('All three valid signatures on this exact version are needed before the review can complete.');
                }
                if (! self::current($p, true)) {
                    self::fail((self::currentMismatchReason($p) ?? 'The review, a participant or the employer signing authority changed after signing.').' The tutor or an administrator should withdraw this record, correct the review and collect fresh signatures on a new version.');
                }
                if (SignedReviewRecord::where('progress_review_draft_id', $r->id)->whereNull('withdrawn_at')->exists() || SignedReviewRecord::where('apprentice_id', $a->id)->whereDate('meeting_date', $r->fields['reviewDate'])->whereNotNull('checked_at')->whereNull('withdrawn_at')->exists()) {
                    self::fail('A completed record already exists for this review or meeting date. An administrator should reconcile it.');
                }
                $completed = now()->startOfSecond();
                $isLegacyReconciliation = $trigger === 'legacy_reconciliation';
                $finalSignedAt = $signers->where('state', 'Signed')->whereNotNull('attested_at')->sortBy('attested_at')->last()?->attested_at;
                $completionLabel = $isLegacyReconciliation
                    ? 'Legacy completion reconciled after all three signatures were recorded'
                    : 'Completed automatically when the third signature was recorded';
                $pdf = PortalPdf::response('pdf.electronic-review', ['packet' => $p, 'document' => $p->snapshot['document'], 'signers' => $signers, 'checkedName' => $completionLabel, 'checkedAt' => $completed->toIso8601String(), 'completionBasis' => 'third_signature', 'completionTrigger' => $trigger, 'finalSignedAt' => $finalSignedAt?->toIso8601String(), 'nextDue' => \Illuminate\Support\Carbon::parse($r->fields['reviewDate'])->addDays(70)->format('j F Y')], 'GTA-electronic-review-'.$p->id)->getContent();
                $temporary = tempnam(sys_get_temp_dir(), 'gta-review-');
                if ($temporary === false) {
                    throw new \RuntimeException('Private PDF temporary file unavailable.');
                }
                chmod($temporary, 0600);
                file_put_contents($temporary, $pdf);
                $entry = PrivateEvidence::store(new UploadedFile($temporary, 'GTA-electronic-review.pdf', 'application/pdf', null, true), 'electronic-review-records', $actor->id);
                $signatory = [];
                foreach ($signers as $s) {
                    $signatory[$s->role.'_name'] = $s->expected_name;
                    $signatory[$s->role.'_date'] = $s->attested_at->toDateString();
                }
                $snapshot = ['origin' => 'electronic', 'electronic_packet_id' => $p->id, 'packet_hash' => $p->snapshot_hash, 'review_id' => $r->id, 'review_version' => $r->version, 'review_hash' => SignedReviews::reviewHash($r), 'apprentice_id' => $a->id, 'reference' => $a->reference, 'apprentice_name' => $a->first_name.' '.$a->last_name, 'employer' => $a->employerLabel(), 'profile_binding' => ReviewedImports::hash($a->only('id', 'reference', 'first_name', 'last_name', 'programme_id', 'employer_id', 'employer', 'start_date', 'mentor_id', 'tutor_id')), 'fields' => $r->fields, 'source_snapshot' => $r->source_snapshot, 'signatories' => $signatory, 'source_reference' => 'Electronic participant record '.$p->id, 'identity_reference' => $completionLabel, 'prepared_name' => User::findOrFail($p->prepared_by)->name, 'file_sha256' => $entry['sha256'], 'completion_basis' => 'third_signature', 'completion_trigger' => $trigger];
                $record = SignedReviewRecord::create(['apprentice_id' => $a->id, 'progress_review_draft_id' => $r->id, 'review_version' => $r->version, 'meeting_date' => $r->fields['reviewDate'], 'snapshot' => $snapshot, 'snapshot_hash' => ReviewedImports::hash($snapshot), 'file' => $entry, 'prepared_by' => $p->prepared_by, 'checked_by' => null, 'checked_at' => $completed, 'history' => [['event' => 'completed_at_third_signature', 'packet_id' => $p->id, 'by' => $actor->id, 'trigger' => $trigger, 'at' => $completed->toIso8601String()]]]);
                $p->state = 'Checked';
                $p->checked_at = $completed;
                $p->checked_by = null;
                $p->signed_review_record_id = $record->id;
                $p->completion = ['packet_id' => $p->id, 'snapshot_hash' => $p->snapshot_hash, 'record_id' => $record->id, 'file_sha256' => $entry['sha256'], 'checked_by' => null, 'checked_at' => $completed->toIso8601String(), 'signatures' => $signers->map(fn ($s) => ['id' => $s->id, 'hash' => $s->attestation_hash])->all(), 'basis' => 'third_signature', 'trigger' => $trigger];
                $p->completion_hash = self::digest($p->completion);
                $p->version++;
                $p->save();
                DB::table('signed_review_events')->insert(['signed_review_record_id' => $record->id, 'actor_id' => $actor->id, 'event' => 'completed_at_third_signature', 'created_at' => now()]);
                self::event($actor, $p, null, 'completed_at_third_signature', $p->version, $trigger);

                return $record;
            });

            if ($trigger !== 'legacy_reconciliation') {
                try {
                    ReviewPdfDistribution::dispatchForCompleted($packet->fresh(), $record, $actor);
                } catch (\Throwable $mailEx) {
                    report($mailEx);
                }
            }

            return $record;
        } catch (\Throwable $e) {
            if ($entry) {
                PrivateEvidence::delete($entry);
            }
            throw $e;
        } finally {
            if ($temporary && is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public static function completedIntact(Packet $p): bool
    {
        try {
            if (! self::intact($p) || ! $p->checked_at || ! $p->signed_review_record_id || ! in_array($p->state, ['Checked', 'Withdrawn'], true)) {
                return false;
            }$s = Signer::where('packet_id', $p->id)->orderBy('role')->get();
            if ($s->count() !== 3 || $s->pluck('role')->sort()->values()->all() !== ['apprentice', 'employer', 'mentor'] || $s->contains(fn ($x) => $x->state !== 'Signed' || ! self::signerIntact($x, $p))) {
                return false;
            }
            $c = $p->completion;

            return $c['packet_id'] === $p->id && $c['snapshot_hash'] === $p->snapshot_hash && $c['record_id'] === $p->signed_review_record_id && $c['checked_by'] === $p->checked_by && $c['checked_at'] === $p->checked_at->toIso8601String() && $c['signatures'] === $s->map(fn ($x) => ['id' => $x->id, 'hash' => $x->attestation_hash])->all() && hash_equals($p->completion_hash, self::digest($c));
        } catch (\Throwable) {
            return false;
        }
    }

    public static function recordIntact(Packet $p, SignedReviewRecord $r): bool
    {
        try {
            if (! self::completedIntact($p) || $r->apprentice_id !== $p->apprentice_id || $r->progress_review_draft_id !== $p->progress_review_draft_id || $r->review_version !== $p->snapshot['binding']['review_version'] || $r->prepared_by !== $p->prepared_by || $r->checked_by !== $p->checked_by || $r->checked_at?->toIso8601String() !== $p->checked_at->toIso8601String()) {
                return false;
            }
            $hash = ReviewedImports::hash(['id' => $r->progress_review_draft_id, 'version' => $r->review_version, 'fields' => $r->snapshot['fields'], 'source_snapshot' => $r->snapshot['source_snapshot']]);
            if ($hash !== $p->snapshot['binding']['review_hash'] || ($r->snapshot['review_hash'] ?? null) !== $hash) {
                return false;
            }
            $expected = [];
            foreach (Signer::where('packet_id', $p->id)->orderBy('role')->get() as $s) {
                $expected[$s->role.'_name'] = $s->expected_name;
                $expected[$s->role.'_date'] = $s->attested_at->toDateString();
            }

            // MySQL JSON columns store object keys in their own order, so compare signatories by key, not position.
            $saved = $r->snapshot['signatories'] ?? null;
            if (! is_array($saved)) {
                return false;
            }
            ksort($expected);
            ksort($saved);

            return $expected === $saved;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Returns structured chronology metadata when a completed electronic review was
     * reconciled after the final participant signature (without modifying retained PDF bytes).
     *
     * @return array<string, mixed>|null
     */
    public static function reconciliationChronology(?Packet $packet = null, ?SignedReviewRecord $record = null): ?array
    {
        if (! $packet && $record && ($record->snapshot['origin'] ?? null) === 'electronic' && filled($record->snapshot['electronic_packet_id'] ?? null)) {
            $packet = Packet::find($record->snapshot['electronic_packet_id']);
        }
        if (! $record && $packet && $packet->signed_review_record_id) {
            $record = SignedReviewRecord::find($packet->signed_review_record_id);
        }
        if (! $packet || ! $record || ! $record->checked_at) {
            return null;
        }
        $signers = $packet->relationLoaded('signers')
            ? $packet->signers->sortBy('role')->values()
            : Signer::where('packet_id', $packet->id)->orderBy('role')->get();
        $finalSig = $signers->where('state', 'Signed')->whereNotNull('attested_at')->sortBy('attested_at')->last();
        if (! $finalSig) {
            return null;
        }
        $trigger = $record->snapshot['completion_trigger'] ?? $packet->completion['trigger'] ?? null;
        $isLegacy = $trigger === 'legacy_reconciliation'
            || abs($record->checked_at->diffInSeconds($finalSig->attested_at)) > 300;
        if (! $isLegacy) {
            return null;
        }
        $doc = $packet->snapshot['document'] ?? [];

        return [
            'apprentice_reference' => (string) ($doc['reference'] ?? ($record->apprentice?->reference ?? '')),
            'apprentice_name' => (string) ($doc['apprentice_name'] ?? ''),
            'review_id' => $record->progress_review_draft_id,
            'review_version' => $record->review_version,
            'packet_id' => $packet->id,
            'record_id' => $record->id,
            'meeting_date' => $record->meeting_date?->toDateString(),
            'next_due' => $record->meeting_date?->copy()->addDays(70)->toDateString(),
            'final_signed_at' => $finalSig->attested_at,
            'reconciled_at' => $record->checked_at,
            'original_file_sha256' => (string) ($record->file['sha256'] ?? ''),
            'signers' => $signers->map(fn ($s) => [
                'role' => $s->role,
                'name' => $s->expected_name,
                'attested_at' => $s->attested_at,
            ])->all(),
        ];
    }

    public static function withdraw(User $u, int $auth, Packet $packet, int $v, string $reason): void
    {
        DB::transaction(function () use ($u, $auth, $packet, $v, $reason): void {
            $a = Apprentice::whereKey($packet->apprentice_id)->lockForUpdate()->firstOrFail();
            $actor = self::actor($u, $auth);
            abort_unless(self::staff($actor, $a), 403);
            Review::whereKey($packet->progress_review_draft_id)->lockForUpdate()->firstOrFail();
            $p = Packet::whereKey($packet->id)->lockForUpdate()->firstOrFail();
            self::version($p, $v);
            if ($p->state === 'Withdrawn') {
                self::fail('This packet is already withdrawn.');
            }if ($p->checked_at) {
                abort_unless(LearningAccess::manager($actor), 403);
            }
            if ($p->signed_review_record_id) {
                $record = SignedReviewRecord::whereKey($p->signed_review_record_id)->lockForUpdate()->firstOrFail();
                $record->withdrawn_at = now();
                $record->version++;
                $record->history = [...$record->history, ['event' => 'electronic_record_withdrawn', 'by' => $actor->id, 'reason' => $reason, 'at' => now()->toIso8601String()]];
                $record->save();
                DB::table('signed_review_events')->insert(['signed_review_record_id' => $record->id, 'actor_id' => $actor->id, 'event' => 'electronic_record_withdrawn', 'created_at' => now()]);
            }
            self::markWithdrawn($p, $actor, $reason);
        });
    }

    /** Called only inside the existing manager-authorised signed-record withdrawal transaction. */
    public static function withdrawFromRecord(SignedReviewRecord $record, User $actor, string $reason): void
    {
        $p = Packet::whereKey($record->snapshot['electronic_packet_id'] ?? null)->lockForUpdate()->firstOrFail();
        if ($p->signed_review_record_id !== $record->id || $p->apprentice_id !== $record->apprentice_id) {
            self::fail('Electronic record mapping needs checking.');
        }self::markWithdrawn($p,$actor,$reason);
    }

    private static function markWithdrawn(Packet $p,User $u,string $reason): void
    {
        $p->state = 'Withdrawn';
        $p->active_review_id = null;
        $p->withdrawn_at = now();
        $p->withdrawn_by = $u->id;
        $p->version++;
        $p->save();
        self::event($u,$p,null,'record_withdrawn',$p->version,$reason);
    }

    public static function event(User $u,?Packet $p,?Authority $authority,string $event,int $v,?string $note = null): void
    {
        DB::table('electronic_review_events')->insert(['packet_id' => $p?->id, 'authority_id' => $authority?->id, 'actor_id' => $u->id, 'event' => $event, 'record_version' => $v, 'private_note' => $note === null ? null : encrypt($note), 'created_at' => now()]);
    }
}
