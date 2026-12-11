<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\IndividualDeliveryPlan;
use App\Models\LearningTask;
use App\Models\ProgrammeSetupTemplate68;
use App\Models\TrainingPlanWorkspace;
use Carbon\CarbonImmutable;

class DeliveryPlan
{
    public static function identity(Apprentice $a): array
    {
        $p = ReportRead85::programme($a);

        return ['programme_id' => $a->programme_id, 'catalogue' => TaskCatalogue::keyFor($a), 'code' => $p?->standard_code, 'version' => $p?->version, 'active' => $p?->active, 'start' => $a->start_date?->toDateString(), 'employer_id' => $a->employer_id, 'employer' => $a->employerLabel()];
    }

    public static function identityMatches(Apprentice $apprentice, ?array $saved): bool
    {
        return $saved !== null && hash_equals(ReviewedImports::hash(self::identity($apprentice)), ReviewedImports::hash($saved));
    }

    public static function identityMismatchFields(Apprentice $apprentice, ?array $saved): array
    {
        if (! is_array($saved)) {
            return ['apprentice details'];
        }
        $current = self::identity($apprentice);
        $changed = [];
        if (($current['employer_id'] ?? null) !== ($saved['employer_id'] ?? null)
            || ($current['employer'] ?? null) !== ($saved['employer'] ?? null)) {
            $changed[] = 'employer';
        }
        if (($current['programme_id'] ?? null) !== ($saved['programme_id'] ?? null)
            || ($current['catalogue'] ?? null) !== ($saved['catalogue'] ?? null)
            || ($current['code'] ?? null) !== ($saved['code'] ?? null)
            || ($current['version'] ?? null) !== ($saved['version'] ?? null)
            || ($current['active'] ?? null) !== ($saved['active'] ?? null)) {
            $changed[] = 'programme';
        }
        if (($current['start'] ?? null) !== ($saved['start'] ?? null)) {
            $changed[] = 'start date';
        }

        return $changed;
    }

    public static function resolveReleaseArrangement(Apprentice $a, ?array $details = null): array
    {
        $setupDraft = \App\Models\ApprenticeSetupDraft68::where('apprentice_id', $a->id)
            ->orderByDesc('id')
            ->first();
        $workspace = TrainingPlanWorkspace::where('apprentice_id', $a->id)->first();
        $setupRpl = is_array($workspace?->setup_rpl) ? $workspace->setup_rpl : [];
        $setupPayload = is_array($setupDraft?->payload) ? $setupDraft->payload : [];
        $setupEmployer = is_array($setupPayload['employer'] ?? null) ? $setupPayload['employer'] : [];
        $setupFiles = is_array($setupPayload['evidence_files']['employer_rple'] ?? null)
            ? $setupPayload['evidence_files']['employer_rple']
            : [];

        $sourceUrl = $setupDraft
            ? route('setup68.show', [$setupDraft, $setupDraft->state === 'Draft' ? 5 : 7])
            : route('apprentices.edit', $a);
        $sourceLabel = $setupDraft ? 'Apprentice Setup (Employer agreement)' : 'Apprentice profile';

        $agreementRef = trim((string) ($setupEmployer['agreement_ref'] ?? $setupRpl['employer_agreement_ref'] ?? ''));
        if ($agreementRef !== '' && ! self::containsStagingPlaceholder($agreementRef)) {
            return [
                'value' => $agreementRef,
                'source' => 'setup_employer_agreement',
                'source_label' => 'Employer agreement linked in Apprentice Setup',
                'source_url' => $sourceUrl,
                'setup_draft_id' => $setupDraft?->id,
                'missing' => false,
            ];
        }
        if ($setupFiles !== []) {
            return [
                'value' => 'Employer agreement evidence uploaded in Apprentice Setup ('.count($setupFiles).' file'.(count($setupFiles) === 1 ? '' : 's').')',
                'source' => 'setup_employer_agreement',
                'source_label' => 'Employer agreement evidence in Apprentice Setup',
                'source_url' => $sourceUrl,
                'setup_draft_id' => $setupDraft?->id,
                'missing' => false,
            ];
        }

        $recorded = trim((string) ($details['release_ref'] ?? ''));
        if ($recorded !== '' && ! self::containsStagingPlaceholder($recorded)) {
            return [
                'value' => $recorded,
                'source' => 'recorded_plan',
                'source_label' => 'Recorded delivery plan reference',
                'source_url' => $sourceUrl,
                'setup_draft_id' => $setupDraft?->id,
                'missing' => false,
            ];
        }

        return [
            'value' => null,
            'source' => 'missing',
            'source_label' => $sourceLabel,
            'source_url' => $sourceUrl,
            'setup_draft_id' => $setupDraft?->id,
            'missing' => true,
        ];
    }

    public static function draftPreparers(?IndividualDeliveryPlan $row): array
    {
        $draft = is_array($row?->draft) ? $row->draft : [];
        $authorIds = array_values(array_unique(array_filter(array_map('intval', (array) ($draft['authors'] ?? [])), fn (int $id) => $id > 0)));
        if ($authorIds === []) {
            return [];
        }
        $users = \App\Models\User::whereIn('id', $authorIds)->pluck('name', 'id');
        $authorLog = is_array($draft['author_log'] ?? null) ? $draft['author_log'] : [];
        $historyDates = [];
        foreach ((array) ($row?->history ?? []) as $h) {
            if (! is_array($h)) {
                continue;
            }
            $uid = (int) ($h['by'] ?? 0);
            if ($uid > 0 && in_array($h['event'] ?? null, ['calendar_saved', 'plan_details_saved', 'curriculum_scope_saved', 'plan_refreshed', 'setup68_plan_draft_created', 'setup68_plan_confirmed'], true) && filled($h['at'] ?? null)) {
                $historyDates[$uid] = (string) $h['at'];
            }
        }
        $list = [];
        foreach ($authorIds as $uid) {
            $at = $authorLog[(string) $uid] ?? $authorLog[$uid] ?? $historyDates[$uid] ?? null;
            $list[] = [
                'id' => $uid,
                'name' => $users[$uid] ?? ('User '.$uid),
                'at' => $at,
                'date_label' => $at ? CarbonImmutable::parse($at)->timezone(config('app.timezone'))->format('j M Y') : null,
            ];
        }

        return $list;
    }

    public static function approvalStatus(\App\Models\User $user, Apprentice $a, ?IndividualDeliveryPlan $row, bool $lock = false): array
    {
        $draft = is_array($row?->draft) ? $row->draft : [];
        $details = is_array($draft['details'] ?? null) ? $draft['details'] : [];
        $preparers = self::draftPreparers($row);
        $release = self::resolveReleaseArrangement($a, $details);
        $draftHash = $draft !== [] ? self::draftHash($draft) : null;

        $base = [
            'can_approve' => false,
            'blocker' => null,
            'reason_code' => null,
            'needs_refresh' => false,
            'stale_fields' => [],
            'already_approved' => false,
            'missing_release' => $release['missing'],
            'release' => $release,
            'preparers' => $preparers,
            'draft_hash' => $draftHash,
        ];

        if (! $row?->exists || $draft === []) {
            return [...$base, 'reason_code' => 'no_draft', 'blocker' => 'Save a complete draft delivery plan before confirming it.'];
        }

        // 1. Check out-of-date details FIRST (before independent-approver check)
        $catalogueKey = TaskCatalogue::keyFor($a);
        $identityOk = self::identityMatches($a, $draft['identity'] ?? null);
        $catalogueOk = $catalogueKey !== null && ($draft['catalogue_hash'] ?? null) === self::catalogueHash($catalogueKey);
        if (! $identityOk || ! $catalogueOk) {
            $changed = self::identityMismatchFields($a, $draft['identity'] ?? null);
            if (! $catalogueOk && ! in_array('programme', $changed, true)) {
                $changed[] = 'programme task source';
            }
            $label = match (count($changed)) {
                0 => 'The apprentice details have changed',
                1 => 'The '.$changed[0].' has changed',
                default => 'The '.implode(', ', array_slice($changed, 0, -1)).' and '.end($changed).' have changed',
            };

            return [
                ...$base,
                'needs_refresh' => true,
                'stale_fields' => $changed,
                'reason_code' => 'stale_identity',
                'blocker' => $label.' since this draft was saved. Refresh the plan from the current apprentice details before it can be confirmed.',
            ];
        }

        if ($draft['rpl_binding'] ?? null) {
            $position = self::rplPosition($a, $draft['rpl_binding'], $lock);
            if (! $position || ! self::targetMatches($position, $details['target_hours'] ?? null)) {
                return [
                    ...$base,
                    'reason_code' => 'stale_rpl',
                    'blocker' => 'The prior learning (RPL) assessment changed since this draft was prepared. Reconcile the plan before confirming it.',
                ];
            }
        }

        // 2. Check if this exact draft is already confirmed
        if ($row->active && ($row->approved['draft_hash'] ?? null) === $draftHash) {
            return [
                ...$base,
                'already_approved' => true,
                'reason_code' => 'already_approved',
                'blocker' => 'This exact draft revision is already confirmed as the current delivery plan.',
            ];
        }

        // 3. Check completeness, employer release (D4), placeholders and finish dates
        $blocks = is_array($draft['blocks'] ?? null) ? $draft['blocks'] : [];
        $detailsMissing = ! filled($details['source_ref'] ?? null)
            || ! filled($details['ksb_ref'] ?? null)
            || ! filled($details['qualifications_ref'] ?? null)
            || ! isset($details['target_hours']);
        if ($detailsMissing) {
            $hasRecoverableSource = is_array($row->approved['details'] ?? null)
                || ProgrammeSetupTemplate68::where('programme_id', $a->programme_id)->where('active', true)->exists();
            if ($hasRecoverableSource) {
                return [
                    ...$base,
                    'needs_refresh' => true,
                    'stale_fields' => ['plan details and controlled references'],
                    'reason_code' => 'missing_details',
                    'blocker' => 'The draft plan references and occupational target hours are missing (for example after an earlier calendar save following a profile change). Refresh the plan to restore the controlled references, agreed dates and planned hours before confirming.',
                ];
            }
        }
        if (count($blocks) !== 12
            || collect($blocks)->contains(fn ($b) => ! filled($b['start'] ?? null) || ! filled($b['end'] ?? null) || ($b['hours'] ?? null) === null)
            || ! $a->start_date
            || ! filled($a->employerLabel())
            || $detailsMissing
            || abs(array_sum(array_column($blocks, 'hours')) - (float) $details['target_hours']) > 0.001) {
            return [
                ...$base,
                'reason_code' => 'incomplete',
                'blocker' => 'Complete all twelve dated blocks and hours and check the programme references before confirming. Planned hours must equal the occupational target, and first day in learning and employer must be recorded.',
            ];
        }

        if ($release['missing']) {
            return [
                ...$base,
                'missing_release' => true,
                'reason_code' => 'missing_release',
                'blocker' => 'Employer release arrangements are missing from the linked employer agreement in Apprentice Setup. Complete them at the source before confirming this plan.',
            ];
        }

        $effectiveDetails = [...$details, 'release_ref' => $release['value']];
        if (self::hasStagingPlaceholderDetails($effectiveDetails)) {
            return [
                ...$base,
                'reason_code' => 'placeholder',
                'blocker' => 'Staging or importer placeholder wording cannot be confirmed as a live source reference. Refresh from approved live references first.',
            ];
        }

        if (isset($details['practical_end_date'], $details['apprenticeship_end_date'])) {
            $practical = $details['practical_end_date'];
            $practicalMatches = $practical === $blocks[10]['end']
                || ($practical >= $blocks[9]['end'] && $practical < $blocks[10]['start']);
            if (! $practicalMatches || $details['apprenticeship_end_date'] !== $blocks[11]['end']) {
                return [
                    ...$base,
                    'reason_code' => 'finish_dates',
                    'blocker' => 'The agreed finish dates must match the practical training and EPA phases of the block schedule.',
                ];
            }
        }

        // 4. Independent approver & role check
        if (! LearningAccess::manager($user)) {
            return [
                ...$base,
                'reason_code' => 'role',
                'blocker' => 'Only an Administrator or CEO can confirm a delivery plan.',
            ];
        }

        $authors = array_map('intval', (array) ($draft['authors'] ?? []));
        if (in_array((int) $user->id, $authors, true)) {
            $selfEntry = collect($preparers)->firstWhere('id', (int) $user->id);
            $when = $selfEntry['date_label'] ?? null;
            $message = $when
                ? 'You prepared or edited this draft version on '.$when.', so another eligible Administrator or CEO must confirm it.'
                : 'You prepared or edited this draft version, so another eligible Administrator or CEO must confirm it.';

            return [
                ...$base,
                'reason_code' => 'preparer',
                'blocker' => $message,
            ];
        }

        return [...$base, 'can_approve' => true];
    }

    public static function catalogueHash(string $key): string
    {
        return hash('sha256', file_get_contents(resource_path('data/'.$key.'-tasks.json')).file_get_contents(resource_path('data/'.$key.'-catalogue.json')));
    }

    public static function containsStagingPlaceholder(?string $value): bool
    {
        if ($value === null || trim($value) === '') {
            return false;
        }

        return (bool) preg_match('/\b(staging only|staging review|staging baseline|importer testing)\b/i', $value);
    }

    public static function hasStagingPlaceholderDetails(?array $details): bool
    {
        if (! is_array($details)) {
            return false;
        }
        foreach (['source_ref', 'ksb_ref', 'qualifications_ref', 'release_ref'] as $field) {
            if (self::containsStagingPlaceholder(is_string($details[$field] ?? null) ? $details[$field] : null)) {
                return true;
            }
        }

        return false;
    }

    public static function draftHash(array $draft): string
    {
        return hash('sha256', json_encode($draft, JSON_THROW_ON_ERROR));
    }

    public static function approved(Apprentice $a): ?array
    {
        return ReportRead85::remember('approved_plan:'.$a->id, function () use ($a): ?array {
            $frameIds = ReportRead85::ids();
            if ($frameIds !== null && in_array($a->id, $frameIds, true)) {
                $rawByApprentice = ReportRead85::remember('approved_plans_raw', function () use ($frameIds): array {
                    $map = [];
                    $rows = \Illuminate\Support\Facades\DB::table('individual_delivery_plans')
                        ->whereIn('apprentice_id', $frameIds)
                        ->where('active', true)
                        ->whereNotNull('approved')
                        ->orderBy('id')
                        ->get(['apprentice_id', 'approved']);
                    foreach ($rows as $row) {
                        $aid = (int) $row->apprentice_id;
                        if (! array_key_exists($aid, $map)) {
                            $decoded = is_string($row->approved) ? json_decode($row->approved, true) : $row->approved;
                            $map[$aid] = is_array($decoded) ? $decoded : null;
                        }
                    }

                    return $map;
                });
                $approved = $rawByApprentice[$a->id] ?? null;
            } else {
                $row = IndividualDeliveryPlan::where('apprentice_id', $a->id)->first();
                $approved = ($row?->active && is_array($row->approved)) ? $row->approved : null;
            }

            if (! $approved || ! self::identityMatches($a, $approved['identity'] ?? null)) {
                return null;
            }

            if ($binding = $approved['rpl_binding'] ?? null) {
                $position = self::rplPosition($a, $binding);
                if (! $position || ! self::targetMatches($position, $approved['details']['target_hours'] ?? null)) {
                    return null;
                }
            }

            // A later blank-task release does not rewrite an already approved individual plan.
            return $approved;
        });
    }

    public static function rplPosition(Apprentice $apprentice, string $binding, bool $lock = false): ?array
    {
        if (! $lock && ReportRead85::ids() !== null) {
            $workspace = ReportRead85::rows(TrainingPlanWorkspace::class, $apprentice->id, fn () => TrainingPlanWorkspace::where('apprentice_id', $apprentice->id)->get())->first();
        } else {
            $query = TrainingPlanWorkspace::where('apprentice_id', $apprentice->id);
            $workspace = ($lock ? $query->lockForUpdate() : $query)->first();
        }
        if (! $workspace) {
            return null;
        }
        // Guided setup and the earlier assessed Autocare workflow issue different bindings.
        if (class_exists(Rpl68::class) && $workspace->getRawOriginal('setup_rpl') !== null) {
            $setup = $workspace->setup_rpl;
            if (is_array($setup) && hash_equals($binding, Rpl68::hash($setup))) {
                $tid = (int) ($setup['template_id'] ?? 0);
                $template = ReportRead85::remember('setup_template_68:'.$tid, fn () => ProgrammeSetupTemplate68::find($tid));
                if (! $template || $template->programme_id !== $apprentice->programme_id) {
                    return null;
                }
                $position = Rpl68::position($workspace);

                return $position['approved'] ? $position : null;
            }
        }

        $position = TrainingPlanSource::position($workspace);

        return $position['approved'] && hash_equals($binding, $position['binding']) ? $position : null;
    }

    public static function targetMatches(array $position, mixed $target): bool
    {
        return is_numeric($target) && is_numeric($position['remaining_hours'] ?? null)
            && abs((float) $target - (float) $position['remaining_hours']) <= 0.005001;
    }

    public static function blocks(Apprentice $a): array
    {
        $key = TaskCatalogue::keyFor($a);
        $tasks = $key ? collect(TaskCatalogue::tasks($key)) : collect();

        return collect(range(1, 12))->map(fn ($n) => ['number' => $n, 'title' => $n <= 10 ? ($tasks->firstWhere('block', $n)['theme'] ?? 'Source not loaded') : ($n === 11 ? 'Gateway readiness - content approval separate' : 'EPA window - assessment, no training hours'), 'start' => null, 'end' => null, 'hours' => $n === 12 ? '0' : null])->all();
    }

    public static function taskBinding(Apprentice $a): string
    {
        return hash('sha256', json_encode(LearningTask::where('apprentice_id', $a->id)->orderBy('id')->get(['id', 'reference', 'version', 'status', 'due_date', 'template'])->toArray(), JSON_THROW_ON_ERROR));
    }

    public static function deadline(LearningTask $t, array $plan): ?string
    {
        if (! in_array($t->status, ['Draft', 'Referred'], true) || $t->due_date || TaskCatalogue::savedKey($t) !== $plan['identity']['catalogue'] || ($t->template['kind'] ?? null) === 'source-pending' || ! preg_match('/(?:^|-)b(\d+)-t([1-5])$/', $t->reference, $m) || (int) $m[1] !== $t->block) {
            return null;
        }
        $b = collect($plan['blocks'])->firstWhere('number', $t->block);
        if (! $b || $t->block > 10) {
            return null;
        }
        $start = CarbonImmutable::parse($b['start']);
        $end = CarbonImmutable::parse($b['end']);
        $fraction = in_array((int) $m[2], [1, 5], true) ? 1 : ((int) $m[2] - 1) / 4;

        return $start->addDays((int) floor($start->diffInDays($end) * $fraction))->toDateString();
    }

    public static function preview(Apprentice $a, ?array $plan): array
    {
        if (! $plan) {
            return [];
        }

        return LearningTask::where('apprentice_id', $a->id)->orderBy('block')->orderBy('reference')->get()->map(fn ($t) => ['id' => $t->id, 'reference' => $t->reference, 'title' => $t->title, 'due' => self::deadline($t, $plan)])->filter(fn ($t) => $t['due'] !== null)->values()->all();
    }
}
