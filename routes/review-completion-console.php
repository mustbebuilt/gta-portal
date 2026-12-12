<?php

use App\Models\ElectronicReviewPacket;
use App\Models\User;
use App\Support\ElectronicReviews;
use App\Support\LearningAccess;
use Illuminate\Support\Facades\Artisan;

/*
 * Reconciliation for progress reviews that were fully signed before automatic completion
 * at the third signature existed. Dry run by default: it lists the affected count and the
 * readiness check for each packet without changing anything. --apply requires a named
 * active manager account and, optionally, an explicit packet list approved by GTA.
 */
Artisan::command('gta:reviews-reconcile-signed {--apply : Complete the listed ready packets} {--actor= : Email of the active manager recording the reconciliation} {--packet=* : Limit to these packet IDs}', function () {
    $ids = array_values(array_filter(array_map('strval', (array) $this->option('packet')), 'filled'));
    $packets = ElectronicReviewPacket::where('state', 'All signed')
        ->when($ids, fn ($q) => $q->whereIn('id', $ids))
        ->orderBy('id')->get();

    $rows = $packets->map(fn (ElectronicReviewPacket $p) => [
        'packet_id' => $p->id,
        'review_id' => $p->progress_review_draft_id,
        'apprentice_id' => $p->apprentice_id,
        'signed' => $p->signers()->where('state', 'Signed')->count(),
        'blocker' => ElectronicReviews::completionBlocker($p),
    ])->values();

    $summary = [
        'mode' => $this->option('apply') ? 'apply' : 'preview',
        'affected' => $rows->count(),
        'ready' => $rows->whereNull('blocker')->count(),
        'blocked' => $rows->whereNotNull('blocker')->count(),
        'packets' => $rows->all(),
    ];

    if (! $this->option('apply')) {
        $this->line(json_encode($summary, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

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
        $results[] = ['packet_id' => $p->id, 'outcome' => $record ? 'completed' : 'held', 'record_id' => $record?->id, 'reason' => $problem];
    }
    $summary['results'] = $results;
    $this->line(json_encode($summary, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

    return 0;
})->purpose('Preview (default) or apply GTA-approved completion of reviews fully signed before automatic completion');
