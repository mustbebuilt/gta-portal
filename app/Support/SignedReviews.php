<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ElectronicReviewPacket;
use App\Models\IndividualDeliveryPlan;
use App\Models\ProgressReviewDraft;
use App\Models\SignedReviewRecord;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SignedReviews
{
    public static function allowed(User $u, Apprentice $a): bool
    {
        return $u->active && (LearningAccess::manager($u) || LearningAccess::tutor($u, $a) || StaffDuties::assigned($u, $a, 'mentor'));
    }

    /** GTA final instructions: the apprentice's Tutor (or an Administrator/CEO) uploads, checks all three signatures and confirms once. */
    public static function canConfirm(User $u, Apprentice $a): bool
    {
        return $u->active && (LearningAccess::manager($u) || LearningAccess::tutor($u, $a));
    }

    public static function event(SignedReviewRecord $r, User $u, string $event): void
    {
        DB::table('signed_review_events')->insert(['signed_review_record_id' => $r->id, 'actor_id' => $u->id, 'event' => $event, 'created_at' => now()]);
    }

    private static function fail(string $text): never
    {
        throw ValidationException::withMessages(['version' => $text]);
    }

    private static function profile(Apprentice $a): string
    {
        return ReviewedImports::hash($a->only('id', 'reference', 'first_name', 'last_name', 'programme_id', 'employer_id', 'employer', 'start_date', 'mentor_id', 'tutor_id'));
    }

    public static function reviewHash(ProgressReviewDraft $r): string
    {
        return ReviewedImports::hash(['id' => $r->id, 'version' => $r->version, 'fields' => $r->fields, 'source_snapshot' => $r->source_snapshot]);
    }

    public static function intact(SignedReviewRecord $r, ElectronicReviewPacket|null|false $packet = false): bool
    {
        if (($r->snapshot['origin'] ?? null) === 'electronic') {
            if ($packet === false) {
                $frameIds = ReportRead85::ids();
                if ($frameIds !== null && in_array($r->apprentice_id, $frameIds, true)) {
                    $batchedPackets = ReportRead85::remember(
                        'electronic_review_packets_by_id',
                        fn () => ElectronicReviewPacket::whereIn('apprentice_id', $frameIds)->get()->keyBy('id')
                    );
                    $packet = $batchedPackets->get($r->snapshot['electronic_packet_id'] ?? null);
                } else {
                    $packet = ElectronicReviewPacket::find($r->snapshot['electronic_packet_id'] ?? null);
                }
            }
            if (! $packet || $packet->signed_review_record_id !== $r->id || ($r->snapshot['packet_hash'] ?? null) !== $packet->snapshot_hash || ($packet->completion['file_sha256'] ?? null) !== ($r->file['sha256'] ?? null) || ! ElectronicReviews::recordIntact($packet, $r)) {
                return false;
            }
        }

        return ($r->snapshot['apprentice_id'] ?? null) === $r->apprentice_id && ($r->snapshot['review_id'] ?? null) === $r->progress_review_draft_id && ! $r->meeting_date->gt(today()) && ReviewedImports::hash($r->snapshot) === $r->snapshot_hash && ($r->file['sha256'] ?? null) === ($r->snapshot['file_sha256'] ?? null) && ($r->snapshot['review_version'] ?? null) === $r->review_version && ($r->snapshot['fields']['reviewDate'] ?? null) === $r->meeting_date->toDateString();
    }

    private static function current(Apprentice $a, ProgressReviewDraft $r): void
    {
        $plan = DeliveryPlan::approved($a);
        if ($r->state !== 'Ready for signatures' || ! $a->start_date || ! filled($r->fields['reviewDate'] ?? null) || $r->fields['reviewDate'] < $a->start_date->toDateString() || $r->fields['reviewDate'] > today()->toDateString() || ! $plan || ($r->source_snapshot['delivery_plan']['hash'] ?? null) !== $plan['hash']) {
            self::fail('Use a frozen ready revision with an actual meeting on/after known first learning and the current provider-approved plan.');
        }
    }

    private static function name(string $v): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($v)));
    }

    public static function prepare(ProgressReviewDraft $review, User $actor, UploadedFile $file, array $data): SignedReviewRecord
    {
        $entry = null;
        try {
            return DB::transaction(function () use ($review, $actor, $file, $data, &$entry) {
                $u = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
                $a = Apprentice::whereKey($review->apprentice_id)->lockForUpdate()->firstOrFail();
                abort_unless(self::canConfirm($u, $a), 403);
                if ($a->programme_id) {
                    $a->programmeRecord()->lockForUpdate()->first();
                }IndividualDeliveryPlan::where('apprentice_id', $a->id)->lockForUpdate()->first();
                $r = ProgressReviewDraft::whereKey($review->id)->lockForUpdate()->firstOrFail();
                if ($r->version !== (int) $data['version']) {
                    self::fail('This frozen review changed. Reopen its current evidence page.');
                }self::current($a, $r);
                if (empty($data['signatures_checked'])) {
                    self::fail('Confirm that you checked all three signatures on the uploaded document.');
                }
                if (ElectronicReviewPacket::where('active_review_id', $r->id)->exists()) {
                    self::fail('Withdraw the active electronic participant record before adding an external signed copy.');
                }
                if (SignedReviewRecord::where('progress_review_draft_id', $r->id)->whereNull('withdrawn_at')->exists()) {
                    self::fail('A current signed-copy record already exists. Resolve it before adding another.');
                }
                if (SignedReviewRecord::where('apprentice_id', $a->id)->whereDate('meeting_date', $r->fields['reviewDate'])->whereNotNull('checked_at')->whereNull('withdrawn_at')->exists()) {
                    self::fail('A completed review already exists for this apprentice and meeting date. Reconcile the duplicate before adding another.');
                }
                $expected = ['apprentice' => $a->first_name.' '.$a->last_name, 'employer' => $r->fields['employerRep'] ?? '', 'mentor' => $r->fields['mentor'] ?? ''];
                foreach ($expected as $role => $name) {
                    $signed = $data[$role.'_name'];
                    $date = $data[$role.'_date'];
                    if (! filled($name) || in_array(self::name($signed), ['n/a', 'unknown', 'not recorded'], true) || self::name($signed) !== self::name($name) || $date < $r->fields['reviewDate'] || $date > today()->toDateString()) {
                        self::fail('Match all three signatories to the frozen participant names; signature dates must be on/after the meeting and not future. Correct source discrepancies before recording.');
                    }
                }
                $entry = PrivateEvidence::store($file, 'signed-review-evidence', $u->id);
                $snapshot = ['review_id' => $r->id, 'review_version' => $r->version, 'review_hash' => self::reviewHash($r), 'apprentice_id' => $a->id, 'reference' => $a->reference, 'apprentice_name' => $a->first_name.' '.$a->last_name, 'employer' => $a->employerLabel(), 'profile_binding' => self::profile($a), 'fields' => $r->fields, 'source_snapshot' => $r->source_snapshot, 'signatories' => collect($data)->only('apprentice_name', 'apprentice_date', 'employer_name', 'employer_date', 'mentor_name', 'mentor_date')->all(), 'source_reference' => $data['source_reference'], 'identity_reference' => $data['identity_reference'], 'prepared_name' => $u->name, 'file_sha256' => $entry['sha256'], 'origin' => 'paper', 'completion_basis' => 'tutor_confirmation', 'confirmed_name' => $u->name, 'signatures_checked' => true];
                $at = now()->startOfSecond();
                $record = SignedReviewRecord::create(['apprentice_id' => $a->id, 'progress_review_draft_id' => $r->id, 'review_version' => $r->version, 'meeting_date' => $r->fields['reviewDate'], 'snapshot' => $snapshot, 'snapshot_hash' => ReviewedImports::hash($snapshot), 'file' => $entry, 'prepared_by' => $u->id, 'checked_by' => $u->id, 'checked_at' => $at, 'history' => [
                    ['event' => 'copy_prepared', 'by' => $u->id, 'at' => $at->toIso8601String()],
                    ['event' => 'signed_copy_confirmed', 'by' => $u->id, 'name' => $u->name, 'basis' => 'tutor_confirmation', 'at' => $at->toIso8601String()],
                ]]);
                self::event($record, $u, 'copy_prepared');
                self::event($record, $u, 'signed_copy_confirmed');

                return $record;
            });
        } catch (\Throwable $e) {
            if ($entry) {
                PrivateEvidence::delete($entry);
            }throw $e;
        }
    }

    /**
     * Confirm a copy uploaded before single confirmation existed (still pending). The Tutor or an
     * Administrator/CEO confirms once; a different second checker is no longer required.
     */
    public static function confirm(SignedReviewRecord $record, User $actor, int $version): void
    {
        DB::transaction(function () use ($record, $actor, $version): void {
            $u = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            $a = Apprentice::whereKey($record->apprentice_id)->lockForUpdate()->firstOrFail();
            abort_unless(self::canConfirm($u, $a), 403);
            if ($a->programme_id) {
                $a->programmeRecord()->lockForUpdate()->first();
            }IndividualDeliveryPlan::where('apprentice_id', $a->id)->lockForUpdate()->first();
            $r = ProgressReviewDraft::whereKey($record->progress_review_draft_id)->lockForUpdate()->firstOrFail();
            $row = SignedReviewRecord::whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ($row->version !== $version || $row->checked_at || $row->withdrawn_at) {
                self::fail('Only the current unwithdrawn pending copy can be confirmed, once.');
            }
            self::current($a, $r);
            if (SignedReviewRecord::where('apprentice_id', $a->id)->whereDate('meeting_date', $row->meeting_date->toDateString())->whereNotNull('checked_at')->whereNull('withdrawn_at')->where('id', '!=', $row->id)->exists()) {
                self::fail('A checked signed review already exists for this apprentice and meeting date. Reconcile the duplicate source first.');
            }
            if (! self::intact($row) || self::reviewHash($r) !== $row->snapshot['review_hash'] || self::profile($a) !== $row->snapshot['profile_binding'] || ! PrivateEvidence::matchesHash($row->file)) {
                self::fail('The frozen review, participant mapping or signed file changed/is unavailable. Reconcile the source before confirming.');
            }
            $row->checked_at = now();
            $row->checked_by = $u->id;
            $row->version++;
            $row->history = [...$row->history, ['event' => 'signed_copy_confirmed', 'by' => $u->id, 'name' => $u->name, 'at' => now()->toIso8601String()]];
            $row->save();
            self::event($row, $u, 'signed_copy_confirmed');
        });
    }

    public static function withdraw(SignedReviewRecord $record, User $actor, int $version, string $reason): void
    {
        abort_unless(LearningAccess::manager($actor), 403);
        DB::transaction(function () use ($record, $actor, $version, $reason): void {
            $u = User::whereKey($actor->id)->lockForUpdate()->firstOrFail();
            abort_unless(LearningAccess::manager($u), 403);
            Apprentice::whereKey($record->apprentice_id)->lockForUpdate()->firstOrFail();
            ProgressReviewDraft::whereKey($record->progress_review_draft_id)->lockForUpdate()->firstOrFail();
            $row = SignedReviewRecord::whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ($row->version !== $version || $row->withdrawn_at) {
                self::fail('This evidence record changed or is already withdrawn.');
            }
            if (($row->snapshot['origin'] ?? null) === 'electronic') {
                ElectronicReviews::withdrawFromRecord($row, $u, $reason);
            }
            $row->withdrawn_at = now();
            $row->version++;
            $row->history = [...$row->history, ['event' => 'copy_withdrawn', 'by' => $u->id, 'reason' => $reason, 'at' => now()->toIso8601String()]];
            $row->save();
            self::event($row, $u, 'copy_withdrawn');
        });
    }

    public static function cycle(Apprentice $a): array
    {
        $records = ReportRead85::rows(SignedReviewRecord::class, $a->id, fn () => SignedReviewRecord::where('apprentice_id', $a->id)->get())->whereNotNull('checked_at')->whereNull('withdrawn_at')->sortByDesc(fn ($record) => [$record->meeting_date->toDateString(), $record->id])->values();
        $invalid = $records->filter(fn ($r) => ! self::intact($r))->count();
        $latest = $records->first(fn ($r) => self::intact($r));
        $due = $latest && ! $invalid ? $latest->meeting_date->copy()->addDays(70) : null;

        return ['confirmed_count' => $records->count() - $invalid, 'integrity_checks' => $invalid, 'latest_record_id' => $latest?->id, 'last_meeting' => $latest?->meeting_date->toDateString(), 'next_due' => $due?->toDateString(), 'status' => $invalid ? 'Evidence integrity needs checking' : (! $due ? 'History to check' : ($due->lt(today()) ? 'Overdue tracked reference' : ($due->isToday() ? 'Due today' : 'Future tracked reference'))), 'first_review_reference' => $a->start_date?->copy()->addDays(70)->toDateString(), 'basis' => $due ? 'Latest unwithdrawn completed signed copy in this portal' : 'No reliable completed-copy reference; check historical records', 'history_completeness' => 'Not verified; no whole-cohort compliance rate inferred'];
    }

    /**
     * Reconcile confirmed due dates vs provisional first-review references across profile, appointments, and calendar.
     */
    public static function dueDateSummary(Apprentice $a, ?array $cycle = null): array
    {
        $cycle ??= self::cycle($a);
        $confirmed = $cycle['next_due'] ?? null;
        $provisional = $confirmed ? null : ($cycle['first_review_reference'] ?? null);
        $isProvisional = $confirmed === null && filled($provisional);

        return [
            'confirmed_due' => $confirmed,
            'provisional_reference' => $provisional,
            'is_provisional' => $isProvisional,
            'display' => $confirmed
                ?? ($isProvisional
                    ? 'Provisional first-review reference: '.$provisional.' (no completed review recorded yet)'
                    : 'Check review history'),
            'short_display' => $confirmed
                ?? ($isProvisional ? 'Provisional: '.$provisional : 'Check review history'),
        ];
    }

    public static function nextDueByApprentice(array $apprenticeIds): array
    {
        if (! $apprenticeIds) {
            return [];
        }
        $state = [];
        SignedReviewRecord::whereIn('apprentice_id', $apprenticeIds)
            ->whereNotNull('checked_at')
            ->whereNull('withdrawn_at')
            ->orderBy('id')
            ->chunkById(100, function ($chunk) use (&$state): void {
                $packetIds = $chunk
                    ->filter(fn ($r) => ($r->snapshot['origin'] ?? null) === 'electronic' && ! empty($r->snapshot['electronic_packet_id']))
                    ->map(fn ($r) => $r->snapshot['electronic_packet_id'])
                    ->unique()
                    ->values();
                $packets = $packetIds->isEmpty()
                    ? collect()
                    : ElectronicReviewPacket::whereIn('id', $packetIds)->get()->keyBy('id');

                foreach ($chunk as $r) {
                    $aid = $r->apprentice_id;
                    $state[$aid] ??= ['invalid' => false, 'latest_key' => null, 'latest_date' => null];
                    $packet = ($r->snapshot['origin'] ?? null) === 'electronic'
                        ? $packets->get($r->snapshot['electronic_packet_id'] ?? null)
                        : null;
                    if (! self::intact($r, $packet)) {
                        $state[$aid]['invalid'] = true;

                        continue;
                    }
                    $key = [$r->meeting_date->toDateString(), $r->id];
                    if ($state[$aid]['latest_key'] === null || $key > $state[$aid]['latest_key']) {
                        $state[$aid]['latest_key'] = $key;
                        $state[$aid]['latest_date'] = $r->meeting_date->copy();
                    }
                }
            });

        $due = [];
        foreach ($apprenticeIds as $aid) {
            $entry = $state[$aid] ?? null;
            $due[$aid] = ($entry && ! $entry['invalid'] && $entry['latest_date'])
                ? $entry['latest_date']->addDays(70)->toDateString()
                : null;
        }

        return $due;
    }

    public static function cyclesSummaryByApprentice(array $apprenticeIds): array
    {
        if (! $apprenticeIds) {
            return [];
        }
        $state = [];
        SignedReviewRecord::whereIn('apprentice_id', $apprenticeIds)
            ->whereNotNull('checked_at')
            ->whereNull('withdrawn_at')
            ->orderBy('id')
            ->chunkById(100, function ($chunk) use (&$state): void {
                $packetIds = $chunk
                    ->filter(fn ($r) => ($r->snapshot['origin'] ?? null) === 'electronic' && ! empty($r->snapshot['electronic_packet_id']))
                    ->map(fn ($r) => $r->snapshot['electronic_packet_id'])
                    ->unique()
                    ->values();
                $packets = $packetIds->isEmpty()
                    ? collect()
                    : ElectronicReviewPacket::whereIn('id', $packetIds)->get()->keyBy('id');

                foreach ($chunk as $r) {
                    $aid = $r->apprentice_id;
                    $state[$aid] ??= ['invalid' => 0, 'latest_key' => null, 'latest_date' => null];
                    $packet = ($r->snapshot['origin'] ?? null) === 'electronic'
                        ? $packets->get($r->snapshot['electronic_packet_id'] ?? null)
                        : null;
                    if (! self::intact($r, $packet)) {
                        $state[$aid]['invalid']++;

                        continue;
                    }
                    $key = [$r->meeting_date->toDateString(), $r->id];
                    if ($state[$aid]['latest_key'] === null || $key > $state[$aid]['latest_key']) {
                        $state[$aid]['latest_key'] = $key;
                        $state[$aid]['latest_date'] = $r->meeting_date->copy();
                    }
                }
            });

        $out = [];
        foreach ($apprenticeIds as $aid) {
            $entry = $state[$aid] ?? null;
            $invalid = $entry['invalid'] ?? 0;
            $latestDate = $entry['latest_date'] ?? null;
            $due = $latestDate && ! $invalid ? $latestDate->copy()->addDays(70) : null;
            $out[$aid] = [
                'last_meeting' => $latestDate?->toDateString(),
                'next_due' => $due?->toDateString(),
                'status' => $invalid
                    ? 'Evidence integrity needs checking'
                    : (! $due ? 'History to check' : ($due->lt(today()) ? 'Overdue tracked reference' : ($due->isToday() ? 'Due today' : 'Future tracked reference'))),
            ];
        }

        return $out;
    }

}
