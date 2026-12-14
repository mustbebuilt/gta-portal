<?php

use App\Models\Apprentice;
use App\Models\ElectronicReviewPacket;
use App\Models\ElectronicReviewSigner;
use App\Models\ProgressReviewDraft;
use App\Models\ReviewSigningAuthority;
use App\Models\SignedReviewRecord;
use App\Models\User;
use App\Support\DeliveryPlan;
use App\Support\ElectronicReviews;
use App\Support\LearningAccess;
use App\Support\PrivateEvidence;
use App\Support\ReviewedImports;
use App\Support\SignedReviews;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
 * Reconciliation for progress reviews that were fully signed before automatic completion
 * at the third signature existed. Dry run by default: it lists every check for each packet
 * without changing anything. --apply requires a named active manager account and an explicit
 * packet list approved by GTA. Apply never reopens a review, sends invitations or sends email.
 */
Artisan::command('gta:reviews-reconcile-signed {--apply : Complete the listed ready packets} {--actor= : Email of the active manager recording the reconciliation} {--packet=* : Limit to these packet IDs}', function () {
    $ids = array_values(array_filter(array_map('strval', (array) $this->option('packet')), 'filled'));
    $packets = ElectronicReviewPacket::where('state', 'All signed')
        ->when($ids, fn ($q) => $q->whereIn('id', $ids))
        ->orderBy('id')->get();

    // Initials only, so the preview can be shared without full participant names.
    $initials = fn (?string $name): ?string => filled($name)
        ? collect(preg_split('/\s+/u', trim((string) $name)))->filter()->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)).'.')->implode(' ')
        : null;

    $rows = $packets->map(function (ElectronicReviewPacket $p) use ($initials) {
        $review = ProgressReviewDraft::find($p->progress_review_draft_id);
        $apprentice = Apprentice::find($p->apprentice_id);
        $binding = $p->snapshot['binding'] ?? [];
        $authority = ReviewSigningAuthority::find($binding['authority_id'] ?? null);
        $plan = $apprentice ? DeliveryPlan::approved($apprentice) : null;
        $meeting = $review?->fields['reviewDate'] ?? null;

        return [
            'packet_id' => $p->id,
            'review_id' => $p->progress_review_draft_id,
            'apprentice_id' => $p->apprentice_id,
            'apprentice_reference' => $apprentice?->reference,
            'meeting_date' => $meeting,
            'expected_next_due' => $meeting ? Carbon::parse($meeting)->addDays(70)->toDateString() : null,
            'frozen_next_review_field' => $review?->fields['nextReview'] ?? null,
            'review_state' => $review?->state,
            'review_version_signed' => $binding['review_version'] ?? null,
            'review_version_current' => $review?->version,
            'packet_expires_on' => $p->expires_on?->toDateString(),
            'snapshot_hash' => $p->snapshot_hash,
            'snapshot_intact' => ElectronicReviews::intact($p),
            'signers' => ElectronicReviewSigner::where('packet_id', $p->id)->orderBy('role')->get()->map(fn (ElectronicReviewSigner $s) => [
                'role' => $s->role,
                'initials' => $initials($s->expected_name),
                'state' => $s->state,
                'signing_mode' => $s->signing_mode,
                'attested_at' => $s->attested_at?->toIso8601String(),
                'attestation_hash' => $s->attestation_hash,
                'attestation_valid' => ElectronicReviews::signerIntact($s, $p),
            ])->values()->all(),
            'plan_hash_matches' => $plan !== null && ($binding['plan_hash'] ?? null) === ($plan['hash'] ?? null),
            'authority' => $apprentice ? ElectronicReviews::authorityStatus($authority, $apprentice) : ['ok' => false, 'label' => 'Apprentice not found'],
            'binding_comparison' => ElectronicReviews::bindingComparison($p),
            'bindings_current' => ElectronicReviews::current($p),
            'mismatch_reason' => ElectronicReviews::currentMismatchReason($p),
            'existing_records_for_review' => $review ? SignedReviewRecord::where('progress_review_draft_id', $review->id)->whereNull('withdrawn_at')->count() : null,
            'existing_completed_records_same_meeting' => $meeting ? SignedReviewRecord::where('apprentice_id', $p->apprentice_id)->whereDate('meeting_date', $meeting)->whereNotNull('checked_at')->whereNull('withdrawn_at')->count() : null,
            'signature_reminder_rows' => DB::table('electronic_review_reminders')->where('electronic_review_packet_id', $p->id)->count(),
            'signed' => $p->signers()->where('state', 'Signed')->count(),
            'blocker' => ElectronicReviews::completionBlocker($p),
        ];
    })->values();

    // Requested packets that are not waiting for reconciliation: report their current position instead of skipping silently.
    $notSelected = collect(array_values(array_diff($ids, $packets->pluck('id')->map(fn ($v) => (string) $v)->all())))
        ->map(function (string $id) {
            $p = ElectronicReviewPacket::find($id);
            if (! $p) {
                return ['packet_id' => $id, 'status' => 'not_found'];
            }
            $record = $p->signed_review_record_id ? SignedReviewRecord::find($p->signed_review_record_id) : null;

            return [
                'packet_id' => $id,
                'status' => $record ? 'already_completed' : 'not_eligible',
                'state' => $p->state,
                'record_id' => $record?->id,
                'completed_at' => $record?->checked_at?->toIso8601String(),
                'meeting_date' => $record?->meeting_date?->toDateString(),
                'next_due' => $record?->meeting_date?->copy()->addDays(70)->toDateString(),
                'completion_trigger' => $record?->snapshot['completion_trigger'] ?? null,
                'completed_record_intact' => $record ? ElectronicReviews::completedIntact($p) : null,
            ];
        })->all();

    $summary = [
        'mode' => $this->option('apply') ? 'apply' : 'preview',
        'affected' => $rows->count(),
        'ready' => $rows->whereNull('blocker')->count(),
        'blocked' => $rows->whereNotNull('blocker')->count(),
        'packets' => $rows->all(),
        'requested_not_selected' => $notSelected,
    ];

    if (! $this->option('apply')) {
        $this->line(json_encode($summary, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return 0;
    }

    $actor = User::where('email', (string) $this->option('actor'))->first();
    if (! $actor || ! $actor->active || ! LearningAccess::manager($actor)) {
        $this->error('Provide --actor with the email of an active manager account.');

        return 1;
    }
    if (! $ids) {
        $this->error('Provide the GTA-approved --packet IDs explicitly when applying.');

        return 1;
    }

    $results = [];
    foreach ($packets as $p) {
        if (ElectronicReviews::completionBlocker($p) !== null) {
            $results[] = ['packet_id' => $p->id, 'outcome' => 'skipped', 'reason' => ElectronicReviews::completionBlocker($p)];

            continue;
        }
        [$record, $problem] = ElectronicReviews::reconcileLegacy($p, $actor);
        $results[] = ['packet_id' => $p->id, 'outcome' => $record ? 'completed' : 'held', 'record_id' => $record?->id, 'next_due' => $record?->meeting_date?->copy()->addDays(70)->toDateString(), 'reason' => $problem];
    }
    $summary['actor_role'] = $actor->role;
    $summary['results'] = $results;
    $this->line(json_encode($summary, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    return 0;
})->purpose('Preview (default) or apply GTA-approved completion of reviews fully signed before automatic completion');

/*
 * Read-only integrity report for one signed review record: shows each check used by the portal before it
 * treats the record as a completed review (dates, hashes, packet link, signatories, private PDF on storage).
 */
Artisan::command('gta:reviews-record-check {record : Signed review record ID}', function () {
    $r = SignedReviewRecord::find((int) $this->argument('record'));
    if (! $r) {
        $this->error('Signed review record not found.');

        return 1;
    }
    $s = is_array($r->snapshot) ? $r->snapshot : [];
    $file = is_array($r->file) ? $r->file : [];
    $p = ($s['origin'] ?? null) === 'electronic' ? ElectronicReviewPacket::find($s['electronic_packet_id'] ?? null) : null;

    $report = [
        'record_id' => $r->id,
        'apprentice_id' => $r->apprentice_id,
        'review_id' => $r->progress_review_draft_id,
        'origin' => $s['origin'] ?? null,
        'completion_basis' => $s['completion_basis'] ?? null,
        'completion_trigger' => $s['completion_trigger'] ?? null,
        'meeting_date' => $r->meeting_date?->toDateString(),
        'next_due_from_record' => $r->meeting_date?->copy()->addDays(70)->toDateString(),
        'checked_at' => $r->checked_at?->toIso8601String(),
        'withdrawn_at' => $r->withdrawn_at?->toIso8601String(),
        'checks' => [
            'snapshot_apprentice_matches' => ($s['apprentice_id'] ?? null) === $r->apprentice_id,
            'snapshot_review_matches' => ($s['review_id'] ?? null) === $r->progress_review_draft_id,
            'meeting_not_in_future' => $r->meeting_date !== null && ! $r->meeting_date->gt(today()),
            'snapshot_hash_matches' => ReviewedImports::hash($s) === $r->snapshot_hash,
            'file_sha_matches_snapshot' => ($file['sha256'] ?? null) === ($s['file_sha256'] ?? null),
            'review_version_matches' => ($s['review_version'] ?? null) === $r->review_version,
            'meeting_matches_review_fields' => ($s['fields']['reviewDate'] ?? null) === $r->meeting_date?->toDateString(),
        ],
    ];
    if ($p) {
        $report['packet'] = [
            'packet_id' => $p->id,
            'state' => $p->state,
            'links_this_record' => $p->signed_review_record_id === $r->id,
            'packet_hash_matches' => ($s['packet_hash'] ?? null) === $p->snapshot_hash,
            'completion_file_sha_matches' => ($p->completion['file_sha256'] ?? null) === ($file['sha256'] ?? null),
            'completed_intact' => ElectronicReviews::completedIntact($p),
            'record_intact_against_packet' => ElectronicReviews::recordIntact($p, $r),
        ];
    } elseif (($s['origin'] ?? null) === 'electronic') {
        $report['packet'] = ['found' => false];
    }
    $report['signed_review_intact'] = SignedReviews::intact($r);
    $report['file'] = ['disk' => $file['disk'] ?? null, 'bytes' => $file['bytes'] ?? null];
    try {
        $report['file']['exists'] = PrivateEvidence::exists($file);
        $report['file']['hash_matches'] = $report['file']['exists'] && PrivateEvidence::matchesHash($file);
    } catch (\Throwable $e) {
        $report['file']['exists'] = false;
        $report['file']['hash_matches'] = false;
        $report['file']['error'] = class_basename($e);
    }
    $apprentice = Apprentice::find($r->apprentice_id);
    $report['cycle'] = $apprentice ? collect(SignedReviews::cycle($apprentice))->only(['confirmed_count', 'integrity_checks', 'latest_record_id', 'last_meeting', 'next_due', 'status'])->all() : null;
    $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    return 0;
})->purpose('Read-only integrity report for one signed review record');
