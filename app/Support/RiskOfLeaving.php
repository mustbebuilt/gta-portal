<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ApprenticeEntryContext;
use App\Models\ProgrammeOutcome;
use App\Models\RolReviewAction;
use App\Models\RolRuleVersion;
use App\Models\RolScore;
use App\Models\SupportConcern;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * GTA Portal Patch 04: Risk of Leaving (RoL) scoring engine, versioned rules,
 * automatic Retention review queue management, and historical version comparison.
 */
final class RiskOfLeaving
{
    public const MAX_SCORE = 99;

    public const EXCLUDED_SUPPORT_CODES = ['IM18', 'IM19', 'IM27', 'IM28', 'IM32', 'IM33'];

    public const DEFAULT_WEIGHTS = [
        'attendance_below_80' => 25,
        'functional_skills_required' => 8,
        'previous_episodes_1' => 12,
        'previous_episodes_2_plus' => 22,
        'current_episode_under_4w' => 8,
        'current_episode_4_to_8w' => 15,
        'current_episode_8w_plus' => 24,
        'support_marker_active' => 6,
        'tutor_history_3_plus' => 4,
        'employer_history_3_plus' => 5,
        'family_relationship_confirmed' => 5,
    ];

    public const WEIGHT_LABELS = [
        'attendance_below_80' => 'Attendance below 80%',
        'functional_skills_required' => 'Functional Skills required (Maths, English, or both — counted once)',
        'previous_episodes_1' => 'Previous Retention episodes: 1 resolved in past 12 months',
        'previous_episodes_2_plus' => 'Previous Retention episodes: 2+ resolved in past 12 months',
        'current_episode_under_4w' => 'Current Retention episode: under 4 weeks',
        'current_episode_4_to_8w' => 'Current Retention episode: 4 to under 8 weeks',
        'current_episode_8w_plus' => 'Current Retention episode: 8 weeks or more',
        'support_marker_active' => 'Active qualifying Support needs marker (any duration)',
        'tutor_history_3_plus' => 'Tutor history: 3+ distinct formally assigned main tutors',
        'employer_history_3_plus' => 'Employer history: 3+ distinct employing organisations',
        'family_relationship_confirmed' => 'Confirmed family relationship to first employer',
    ];

    /**
     * Build the default 40-row IM1-IM40 marker configuration table.
     *
     * @return list<array<string, mixed>>
     */
    public static function defaultMarkerConfigs(): array
    {
        $codes = SupportRegister71::codes();
        $rows = [];
        foreach ($codes as $code => $label) {
            if ($code === 'IM34') {
                $treatment = 'immediate_review';
                $source = 'SupportConcern / Retention Register';
                $overlaps = 'Independent of weekly score; reuses any open Retention review action.';
            } elseif (in_array($code, ['IM35', 'IM36', 'IM37', 'IM39'], true)) {
                $treatment = 'retention_episode';
                $source = 'SupportConcern / Retention Register';
                $overlaps = $code === 'IM36'
                    ? 'Attendance percentage supplies attendance points; avoid double-counting absence.'
                    : 'Feeds continuous Retention episode count and duration.';
            } elseif ($code === 'IM40') {
                $treatment = 'assigned_register';
                $source = 'SupportConcern (explicit register_area)';
                $overlaps = 'Follows assigned Support or Retention register; zero standalone points.';
            } elseif (in_array($code, self::EXCLUDED_SUPPORT_CODES, true)) {
                $treatment = 'excluded';
                $source = 'Excluded (Prefer not to say / Not provided)';
                $overlaps = 'Adds zero points and never triggers a Support needs signal.';
            } else {
                $treatment = 'support_needs';
                $source = 'Support Register / apprentice_markers (code indicator only, no private notes)';
                $overlaps = 'Counts once under Support needs factor regardless of duration.';
            }

            $rows[] = [
                'code' => $code,
                'label' => $label,
                'treatment' => $treatment,
                'standalone_points' => 0,
                'data_source' => $source,
                'overlaps' => $overlaps,
            ];
        }

        return $rows;
    }

    public static function maxPossibleScore(array $weights, array $markerConfigs = []): int
    {
        $prevMax = max((int) ($weights['previous_episodes_1'] ?? 0), (int) ($weights['previous_episodes_2_plus'] ?? 0));
        $currMax = max(
            (int) ($weights['current_episode_under_4w'] ?? 0),
            (int) ($weights['current_episode_4_to_8w'] ?? 0),
            (int) ($weights['current_episode_8w_plus'] ?? 0)
        );
        $standaloneMax = 0;
        foreach ($markerConfigs as $row) {
            if (($row['treatment'] ?? 'excluded') !== 'excluded') {
                $standaloneMax += max(0, (int) ($row['standalone_points'] ?? 0));
            }
        }

        return (int) ($weights['attendance_below_80'] ?? 0)
            + (int) ($weights['functional_skills_required'] ?? 0)
            + $prevMax
            + $currMax
            + (int) ($weights['support_marker_active'] ?? 0)
            + (int) ($weights['tutor_history_3_plus'] ?? 0)
            + (int) ($weights['employer_history_3_plus'] ?? 0)
            + (int) ($weights['family_relationship_confirmed'] ?? 0)
            + $standaloneMax;
    }

    public static function validateRuleConfig(array $weights, array $markerConfigs, int $reviewThreshold, int $priorityThreshold): void
    {
        foreach (array_keys(self::DEFAULT_WEIGHTS) as $key) {
            if (! isset($weights[$key]) || ! is_numeric($weights[$key]) || (int) $weights[$key] < 0) {
                throw ValidationException::withMessages(['weights' => 'Provide non-negative integer weights for all scoring factors.']);
            }
        }
        if ((int) $weights['previous_episodes_2_plus'] < (int) $weights['previous_episodes_1']) {
            throw ValidationException::withMessages(['weights' => 'Two-or-more previous episodes weight must be at least the one-episode weight.']);
        }
        if ((int) $weights['current_episode_4_to_8w'] < (int) $weights['current_episode_under_4w']
            || (int) $weights['current_episode_8w_plus'] < (int) $weights['current_episode_4_to_8w']) {
            throw ValidationException::withMessages(['weights' => 'Longer current Retention episode bands must not score lower than shorter bands.']);
        }
        if ($reviewThreshold < 1 || $reviewThreshold > self::MAX_SCORE) {
            throw ValidationException::withMessages(['review_threshold' => 'Review threshold must be between 1 and 99.']);
        }
        if ($priorityThreshold < $reviewThreshold || $priorityThreshold > self::MAX_SCORE) {
            throw ValidationException::withMessages(['priority_threshold' => 'Priority threshold must be between the review threshold and 99.']);
        }
        $maxTotal = self::maxPossibleScore($weights, $markerConfigs);
        if ($maxTotal !== self::MAX_SCORE) {
            throw ValidationException::withMessages([
                'weights' => 'Eligible factor band maxima must total exactly 99 (currently '.$maxTotal.').',
            ]);
        }
    }

    public static function ensureActiveRuleVersion(?int $actorId = null): RolRuleVersion
    {
        $active = RolRuleVersion::where('status', RolRuleVersion::STATUS_ACTIVE)->latest('id')->first();
        if ($active) {
            return $active;
        }

        return RolRuleVersion::firstOrCreate(
            ['version_code' => 'v1.0-draft'],
            [
                'name' => 'Patch 04 Draft 99-point Scale',
                'status' => RolRuleVersion::STATUS_ACTIVE,
                'review_threshold' => 30,
                'priority_threshold' => 60,
                'max_score' => self::MAX_SCORE,
                'lookback_months' => 12,
                'min_attendance_sessions' => 1,
                'falling_score_policy' => 'keep_open',
                'weights' => self::DEFAULT_WEIGHTS,
                'marker_configs' => self::defaultMarkerConfigs(),
                'created_by' => $actorId,
                'activated_at' => now(),
                'change_notes' => 'Initial Patch 04 draft scoring configuration (99-point scale, 30% review threshold, 60% priority band).',
            ]
        );
    }

    public static function createVersion(User $actor, array $data, bool $activate = false): RolRuleVersion
    {
        abort_unless(LearningAccess::manager($actor), 403);
        $weights = [];
        foreach (self::DEFAULT_WEIGHTS as $k => $default) {
            $weights[$k] = (int) ($data['weights'][$k] ?? $default);
        }
        $markerConfigs = $data['marker_configs'] ?? self::defaultMarkerConfigs();
        $reviewThreshold = (int) ($data['review_threshold'] ?? 30);
        $priorityThreshold = (int) ($data['priority_threshold'] ?? 60);
        self::validateRuleConfig($weights, $markerConfigs, $reviewThreshold, $priorityThreshold);

        return DB::transaction(function () use ($actor, $data, $weights, $markerConfigs, $reviewThreshold, $priorityThreshold, $activate): RolRuleVersion {
            if ($activate) {
                RolRuleVersion::where('status', RolRuleVersion::STATUS_ACTIVE)
                    ->update(['status' => RolRuleVersion::STATUS_ARCHIVED]);
            }

            return RolRuleVersion::create([
                'version_code' => trim((string) $data['version_code']),
                'name' => trim((string) $data['name']),
                'status' => $activate ? RolRuleVersion::STATUS_ACTIVE : RolRuleVersion::STATUS_DRAFT,
                'review_threshold' => $reviewThreshold,
                'priority_threshold' => $priorityThreshold,
                'max_score' => self::MAX_SCORE,
                'lookback_months' => (int) ($data['lookback_months'] ?? 12),
                'min_attendance_sessions' => max(1, (int) ($data['min_attendance_sessions'] ?? 1)),
                'falling_score_policy' => in_array($data['falling_score_policy'] ?? 'keep_open', ['keep_open'], true)
                    ? ($data['falling_score_policy'] ?? 'keep_open')
                    : 'keep_open',
                'weights' => $weights,
                'marker_configs' => $markerConfigs,
                'created_by' => $actor->id,
                'approved_by' => $activate ? $actor->id : null,
                'approved_at' => $activate ? now() : null,
                'activated_at' => $activate ? now() : null,
                'change_notes' => trim((string) ($data['change_notes'] ?? '')),
            ]);
        });
    }

    public static function activateVersion(User $actor, RolRuleVersion $version): RolRuleVersion
    {
        abort_unless(LearningAccess::manager($actor), 403);
        self::validateRuleConfig($version->weights ?? [], $version->marker_configs ?? [], $version->review_threshold, $version->priority_threshold);

        return DB::transaction(function () use ($actor, $version): RolRuleVersion {
            RolRuleVersion::where('status', RolRuleVersion::STATUS_ACTIVE)
                ->where('id', '!=', $version->id)
                ->update(['status' => RolRuleVersion::STATUS_ARCHIVED]);

            $version->status = RolRuleVersion::STATUS_ACTIVE;
            $version->approved_by = $actor->id;
            $version->approved_at = now();
            $version->activated_at = now();
            $version->save();

            return $version;
        });
    }

    /**
     * Evaluate an apprentice against $rule as of $asOf using Retention Insights sources.
     * Safeguarding records and private case notes are strictly excluded.
     */
    public static function evaluate(
        Apprentice $apprentice,
        RolRuleVersion $rule,
        ?CarbonImmutable $asOf = null,
        ?array $preloaded = null
    ): array {
        $asOf ??= CarbonImmutable::now('Europe/London');
        $asOfDate = $asOf->toDateString();
        $weights = array_merge(self::DEFAULT_WEIGHTS, $rule->weights ?? []);
        $markerConfigMap = collect($rule->marker_configs ?? self::defaultMarkerConfigs())->keyBy('code');

        // 1. Attendance from Retention Insights (AttendanceLedger / AttendanceMath)
        if ($preloaded !== null && array_key_exists('attendance', $preloaded)) {
            $attReport = $preloaded['attendance'];
        } else {
            $ledger = AttendanceLedger::forIds([$apprentice->id], false, null, $asOfDate);
            $attReport = $ledger[$apprentice->id]['report'] ?? ['percent' => null, 'expected' => 0, 'attended' => 0, 'missed' => 0];
        }
        $attCounted = (int) (($attReport['attended'] ?? 0) + ($attReport['missed'] ?? 0));
        $attRate = ($attCounted >= $rule->min_attendance_sessions && isset($attReport['percent']))
            ? (float) $attReport['percent']
            : null;

        // 2. Functional Skills required (Maths, English, or both -> counted once)
        $outcome = $preloaded !== null && array_key_exists('outcome', $preloaded)
            ? $preloaded['outcome']
            : ProgrammeOutcome::where('apprentice_id', $apprentice->id)->first();
        $context = $outcome?->context ?? [];
        $fsSetup = $context['functional_skills_setup82'] ?? [];
        $fsRequired = self::resolveFunctionalSkillsRequired($context, $fsSetup);

        // 3 & 4. Retention episodes (merged continuous intervals of Retention-routed markers)
        $concerns = $preloaded !== null && array_key_exists('concerns', $preloaded)
            ? $preloaded['concerns']
            : SupportConcern::where('apprentice_id', $apprentice->id)
                ->whereNotNull('code')
                ->where('created_at', '<=', $asOf->endOfDay())
                ->orderBy('created_at')
                ->get(['id', 'apprentice_id', 'code', 'register_area', 'status', 'created_at', 'closed_at']);

        $retentionMarkers = $concerns->filter(function (SupportConcern $c) use ($markerConfigMap): bool {
            $cfg = $markerConfigMap->get($c->code);
            if ($cfg && ($cfg['treatment'] ?? null) === 'excluded') {
                return false;
            }

            return SupportRegisterArea::forConcern($c) === SupportRegisterArea::RETENTION;
        });

        $episodes = self::mergeEpisodes($retentionMarkers, $asOfDate);
        $lookbackStart = $asOf->subMonthsNoOverflow($rule->lookback_months)->toDateString();

        $previousResolvedCount = 0;
        $currentEpisodeDays = null;
        foreach ($episodes as $ep) {
            if ($ep['end'] === null) {
                $days = (int) CarbonImmutable::parse($ep['start'])->diffInDays($asOf->startOfDay());
                $currentEpisodeDays = $currentEpisodeDays === null ? $days : max($currentEpisodeDays, $days);
            } elseif ($ep['end'] >= $lookbackStart && $ep['end'] <= $asOfDate) {
                $previousResolvedCount++;
            }
        }

        // 5. Active qualifying Support needs marker (indicator only; duration adds 0; no private notes)
        $activeSupportCodes = $concerns->filter(function (SupportConcern $c) use ($asOfDate, $markerConfigMap): bool {
            if ($c->status === 'Closed' && $c->closed_at && $c->closed_at->toDateString() <= $asOfDate) {
                return false;
            }
            if ($c->status === 'Closed' && ! $c->closed_at) {
                return false;
            }
            $cfg = $markerConfigMap->get($c->code);
            if ($cfg && ($cfg['treatment'] ?? null) === 'excluded') {
                return false;
            }
            if (in_array($c->code, self::EXCLUDED_SUPPORT_CODES, true)) {
                return false;
            }

            return SupportRegisterArea::forConcern($c) === SupportRegisterArea::SUPPORT;
        })->pluck('code')->unique()->values();

        $apprenticeMarkers = $preloaded !== null && array_key_exists('apprentice_markers', $preloaded)
            ? $preloaded['apprentice_markers']
            : DB::table('apprentice_markers')
                ->where('apprentice_id', $apprentice->id)
                ->where('created_at', '<=', $asOf->endOfDay())
                ->get(['code', 'register_area']);

        foreach ($apprenticeMarkers as $m) {
            $code = (string) $m->code;
            if (in_array($code, self::EXCLUDED_SUPPORT_CODES, true)) {
                continue;
            }
            $cfg = $markerConfigMap->get($code);
            if ($cfg && ($cfg['treatment'] ?? null) === 'excluded') {
                continue;
            }
            if (SupportRegisterArea::forCode($code, $m->register_area ?? null) === SupportRegisterArea::SUPPORT) {
                // Only count if no closed-only concern overrides it, or simply active marker on profile
                $hasClosedOnly = $concerns->where('code', $code)->isNotEmpty()
                    && $concerns->where('code', $code)->every(fn ($c) => $c->status === 'Closed');
                if (! $hasClosedOnly && ! $activeSupportCodes->contains($code)) {
                    $activeSupportCodes->push($code);
                }
            }
        }
        $hasActiveSupportMarker = $activeSupportCodes->isNotEmpty();

        // 6 & 7. Tutor & Employer distinct history (formal main tutors & distinct organisations only)
        $assignmentEvents = $preloaded !== null && array_key_exists('assignment_events', $preloaded)
            ? $preloaded['assignment_events']
            : DB::table('assignment_change_events')
                ->where('apprentice_id', $apprentice->id)
                ->where('created_at', '<=', $asOf->endOfDay())
                ->orderBy('id')
                ->get(['before_links', 'after_links']);

        $entryContext = $preloaded !== null && array_key_exists('entry_context', $preloaded)
            ? $preloaded['entry_context']
            : ApprenticeEntryContext::where('apprentice_id', $apprentice->id)->first();

        $distinctTutors = self::countDistinctAssignments($apprentice->tutor_id, $assignmentEvents, 'tutor_id');
        $distinctEmployers = self::countDistinctAssignments(
            $apprentice->employer_id,
            $assignmentEvents,
            'employer_id',
            $entryContext?->entry_employer_id
        );

        // 8. Confirmed family relationship to first employer (Yes -> +5 once; No/Unknown -> 0)
        $familyStatus = self::resolveFamilyRelationship($entryContext);

        // Track missing / unknown inputs
        $missingInputs = [];
        if ($attRate === null) {
            $missingInputs['attendance'] = 'No recorded attendance sessions (minimum '.$rule->min_attendance_sessions.' required)';
        }
        if ($fsRequired === 'unknown') {
            $missingInputs['functional_skills'] = 'Functional Skills requirement not recorded';
        }
        if ($distinctTutors === 0) {
            $missingInputs['tutor_history'] = 'Main tutor assignment history not recorded';
        }
        if ($distinctEmployers === 0) {
            $missingInputs['employer_history'] = 'Employer organisation history not recorded';
        }
        if ($familyStatus === 'unknown') {
            $missingInputs['family_relationship'] = 'Family relationship to employer unknown';
        }

        // Compute points per factor
        $points = [
            'attendance' => 0,
            'functional_skills' => 0,
            'previous_episodes' => 0,
            'current_episode' => 0,
            'support_marker' => 0,
            'tutor_history' => 0,
            'employer_history' => 0,
            'family_relationship' => 0,
            'marker_standalone' => 0,
        ];
        $reasons = [];

        if ($attRate !== null && $attRate < 80) {
            $points['attendance'] = (int) $weights['attendance_below_80'];
            $reasons[] = 'Attendance below 80% ('.round($attRate, 1).'%) (+'.$points['attendance'].')';
        }

        if ($fsRequired === 'yes') {
            $points['functional_skills'] = (int) $weights['functional_skills_required'];
            $reasons[] = 'Functional Skills required (+'.$points['functional_skills'].')';
        }

        if ($previousResolvedCount >= 2) {
            $points['previous_episodes'] = (int) $weights['previous_episodes_2_plus'];
            $reasons[] = $previousResolvedCount.' previous Retention episodes in past '.$rule->lookback_months.' months (+'.$points['previous_episodes'].')';
        } elseif ($previousResolvedCount === 1) {
            $points['previous_episodes'] = (int) $weights['previous_episodes_1'];
            $reasons[] = '1 previous Retention episode in past '.$rule->lookback_months.' months (+'.$points['previous_episodes'].')';
        }

        if ($currentEpisodeDays !== null) {
            if ($currentEpisodeDays >= 56) {
                $points['current_episode'] = (int) $weights['current_episode_8w_plus'];
                $reasons[] = 'Current Retention episode open 8 weeks or more ('.$currentEpisodeDays.' days) (+'.$points['current_episode'].')';
            } elseif ($currentEpisodeDays >= 28) {
                $points['current_episode'] = (int) $weights['current_episode_4_to_8w'];
                $reasons[] = 'Current Retention episode open 4 to under 8 weeks ('.$currentEpisodeDays.' days) (+'.$points['current_episode'].')';
            } else {
                $points['current_episode'] = (int) $weights['current_episode_under_4w'];
                $reasons[] = 'Current Retention episode open under 4 weeks ('.$currentEpisodeDays.' days) (+'.$points['current_episode'].')';
            }
        }

        if ($hasActiveSupportMarker) {
            $points['support_marker'] = (int) $weights['support_marker_active'];
            $reasons[] = 'Active qualifying Support needs marker (+'.$points['support_marker'].')';
        }

        if ($distinctTutors >= 3) {
            $points['tutor_history'] = (int) $weights['tutor_history_3_plus'];
            $reasons[] = $distinctTutors.' distinct formally assigned main tutors (+'.$points['tutor_history'].')';
        }

        if ($distinctEmployers >= 3) {
            $points['employer_history'] = (int) $weights['employer_history_3_plus'];
            $reasons[] = $distinctEmployers.' distinct employing organisations (+'.$points['employer_history'].')';
        }

        if ($familyStatus === 'yes') {
            $points['family_relationship'] = (int) $weights['family_relationship_confirmed'];
            $reasons[] = 'Confirmed family relationship to first employer (+'.$points['family_relationship'].')';
        }

        // Optional standalone marker points (all 0 in default draft; configurable per marker code)
        $openCodes = $concerns->filter(fn ($c) => $c->status !== 'Closed')->pluck('code')->unique();
        foreach ($openCodes as $code) {
            $cfg = $markerConfigMap->get($code);
            if ($cfg && ($cfg['treatment'] ?? 'excluded') !== 'excluded' && (int) ($cfg['standalone_points'] ?? 0) > 0) {
                $pts = (int) $cfg['standalone_points'];
                $points['marker_standalone'] += $pts;
                $reasons[] = $code.' standalone marker weight (+'.$pts.')';
            }
        }

        $rawTotal = array_sum($points);
        $hasUsableSignal = $attRate !== null || $rawTotal > 0;
        $assessed = $hasUsableSignal;
        $score = $assessed ? min(self::MAX_SCORE, $rawTotal) : null;

        if (! $assessed) {
            $band = RolScore::BAND_NOT_ASSESSED;
        } elseif ($score >= $rule->priority_threshold) {
            $band = RolScore::BAND_PRIORITY;
        } elseif ($score >= $rule->review_threshold) {
            $band = RolScore::BAND_REVIEW;
        } else {
            $band = RolScore::BAND_LOW;
        }

        return [
            'assessed' => $assessed,
            'score' => $score,
            'band' => $band,
            'points_by_factor' => $points,
            'reasons' => $reasons,
            'missing_inputs' => $missingInputs,
            'source_period_start' => $apprentice->start_date?->toDateString() ?? $lookbackStart,
            'source_period_end' => $asOfDate,
            'inputs_snapshot' => [
                'attendance_rate' => $attRate !== null ? round($attRate, 2) : null,
                'attendance_sessions' => $attCounted,
                'functional_skills_required' => $fsRequired,
                'previous_retention_episodes' => $previousResolvedCount,
                'current_retention_episode_days' => $currentEpisodeDays,
                'has_active_support_marker' => $hasActiveSupportMarker,
                'distinct_tutors' => $distinctTutors,
                'distinct_employers' => $distinctEmployers,
                'family_relationship' => $familyStatus,
                'employer_recruited_directly' => $entryContext?->employment_route ?? 'Unknown',
            ],
        ];
    }

    /**
     * Batch-preload all Retention Insights inputs for a set of apprentice IDs in 6 queries total,
     * eliminating N+1 queries during weekly runs and cohort version comparisons.
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    public static function preloadBatch(array $ids, CarbonImmutable $asOf): array
    {
        if (! $ids) {
            return [];
        }
        $asOfDate = $asOf->toDateString();
        $asOfEnd = $asOf->endOfDay();

        $ledger = AttendanceLedger::reportPeriod($ids, '2000-01-01', $asOfDate) ?? [];
        $outcomes = ProgrammeOutcome::whereIn('apprentice_id', $ids)->get()->keyBy('apprentice_id');
        $concerns = SupportConcern::whereIn('apprentice_id', $ids)
            ->whereNotNull('code')
            ->where('created_at', '<=', $asOfEnd)
            ->orderBy('created_at')
            ->get(['id', 'apprentice_id', 'code', 'register_area', 'status', 'created_at', 'closed_at'])
            ->groupBy('apprentice_id');
        $markers = DB::table('apprentice_markers')
            ->whereIn('apprentice_id', $ids)
            ->where('created_at', '<=', $asOfEnd)
            ->get(['apprentice_id', 'code', 'register_area'])
            ->groupBy('apprentice_id');
        $events = DB::table('assignment_change_events')
            ->whereIn('apprentice_id', $ids)
            ->where('created_at', '<=', $asOfEnd)
            ->orderBy('id')
            ->get(['apprentice_id', 'before_links', 'after_links'])
            ->groupBy('apprentice_id');
        $entries = ApprenticeEntryContext::whereIn('apprentice_id', $ids)->get()->keyBy('apprentice_id');

        $out = [];
        foreach ($ids as $id) {
            $out[$id] = [
                'attendance' => $ledger[$id]['report'] ?? ['percent' => null, 'expected' => 0, 'attended' => 0, 'missed' => 0],
                'attendance_rows' => $ledger[$id]['rows'] ?? [],
                'outcome' => $outcomes->get($id),
                'concerns' => $concerns->get($id, collect()),
                'apprentice_markers' => $markers->get($id, collect()),
                'assignment_events' => $events->get($id, collect()),
                'entry_context' => $entries->get($id),
            ];
        }

        return $out;
    }

    public static function calculateAndPersist(
        Apprentice $apprentice,
        ?RolRuleVersion $rule = null,
        string $trigger = 'weekly_schedule',
        ?string $runKey = null,
        ?CarbonImmutable $asOf = null,
        ?User $actor = null,
        ?array $preloaded = null
    ): RolScore {
        $rule ??= self::ensureActiveRuleVersion($actor?->id);
        $asOf ??= CarbonImmutable::now('Europe/London');
        $runKey ??= $asOf->format('o-\WW');
        $result = self::evaluate($apprentice, $rule, $asOf, $preloaded);

        return DB::transaction(function () use ($apprentice, $rule, $trigger, $runKey, $asOf, $result): RolScore {
            $locked = Apprentice::whereKey($apprentice->id)->lockForUpdate()->firstOrFail();

            $scoreRow = RolScore::create([
                'apprentice_id' => $locked->id,
                'rule_version_id' => $rule->id,
                'rule_version_code' => $rule->version_code,
                'calculated_at' => $asOf,
                'source_period_start' => $result['source_period_start'],
                'source_period_end' => $result['source_period_end'],
                'run_key' => $runKey,
                'trigger_source' => $trigger,
                'assessed' => $result['assessed'],
                'score' => $result['score'],
                'band' => $result['band'],
                'points_by_factor' => $result['points_by_factor'],
                'reasons' => $result['reasons'],
                'missing_inputs' => $result['missing_inputs'],
                'inputs_snapshot' => $result['inputs_snapshot'],
            ]);

            $openAction = RolReviewAction::where('apprentice_id', $locked->id)
                ->where('concern_key', RolReviewAction::CONCERN_KEY_DEFAULT)
                ->where('status', RolReviewAction::STATUS_OPEN)
                ->lockForUpdate()
                ->first();

            if ($scoreRow->assessed && $scoreRow->score >= $rule->review_threshold) {
                $desiredPriority = $scoreRow->score >= $rule->priority_threshold
                    ? RolReviewAction::PRIORITY_HIGH
                    : RolReviewAction::PRIORITY_STANDARD;
                $reasonText = 'RoL score '.$scoreRow->score.'% (threshold '.$rule->review_threshold.'%): '.implode('; ', $scoreRow->reasons);

                if ($openAction) {
                    // Never downgrade an urgent employer-loss priority
                    if ($openAction->priority !== RolReviewAction::PRIORITY_URGENT) {
                        $openAction->priority = $desiredPriority;
                    }
                    $openAction->latest_rol_score_id = $scoreRow->id;
                    $openAction->latest_score = $scoreRow->score;
                    $openAction->last_triggered_at = $asOf;
                    $openAction->history = [...($openAction->history ?? []), [
                        'event' => 'score_refreshed',
                        'score' => $scoreRow->score,
                        'rule_version' => $rule->version_code,
                        'at' => $asOf->toIso8601String(),
                    ]];
                    $openAction->version++;
                    $openAction->save();
                } else {
                    RolReviewAction::create([
                        'apprentice_id' => $locked->id,
                        'concern_key' => RolReviewAction::CONCERN_KEY_DEFAULT,
                        'status' => RolReviewAction::STATUS_OPEN,
                        'priority' => $desiredPriority,
                        'latest_rol_score_id' => $scoreRow->id,
                        'latest_score' => $scoreRow->score,
                        'trigger_reason' => $reasonText,
                        'opened_at' => $asOf,
                        'last_triggered_at' => $asOf,
                        'version' => 1,
                        'history' => [[
                            'event' => 'opened_from_rol_threshold',
                            'score' => $scoreRow->score,
                            'rule_version' => $rule->version_code,
                            'at' => $asOf->toIso8601String(),
                        ]],
                    ]);
                }
            } elseif ($openAction) {
                // Falling score default policy ('keep_open'): update displayed score and retain open review for staff assessment.
                $openAction->latest_rol_score_id = $scoreRow->id;
                $openAction->latest_score = $scoreRow->score;
                $openAction->history = [...($openAction->history ?? []), [
                    'event' => 'score_fell_below_threshold_kept_open',
                    'score' => $scoreRow->score,
                    'rule_version' => $rule->version_code,
                    'at' => $asOf->toIso8601String(),
                ]];
                $openAction->version++;
                $openAction->save();
            }

            return $scoreRow;
        });
    }

    /**
     * Immediate Retention review when confirmed employer loss (IM34) is recorded,
     * independent of weekly score. Reuses any open automatic action for the apprentice.
     */
    public static function triggerImmediateEmployerLoss(
        Apprentice $apprentice,
        ?SupportConcern $concern = null,
        ?User $actor = null,
        ?CarbonImmutable $at = null
    ): RolReviewAction {
        $at ??= CarbonImmutable::now('Europe/London');

        return DB::transaction(function () use ($apprentice, $concern, $actor, $at): RolReviewAction {
            $locked = Apprentice::whereKey($apprentice->id)->lockForUpdate()->firstOrFail();
            $latestScore = RolScore::where('apprentice_id', $locked->id)->latest('calculated_at')->latest('id')->first();

            $openAction = RolReviewAction::where('apprentice_id', $locked->id)
                ->where('concern_key', RolReviewAction::CONCERN_KEY_DEFAULT)
                ->where('status', RolReviewAction::STATUS_OPEN)
                ->lockForUpdate()
                ->first();

            $urgentReason = 'Immediate Retention review: confirmed loss of employer (IM34).';

            if ($openAction) {
                $openAction->priority = RolReviewAction::PRIORITY_URGENT;
                $openAction->support_concern_id = $concern?->id ?? $openAction->support_concern_id;
                $openAction->trigger_reason = $urgentReason;
                $openAction->last_triggered_at = $at;
                $openAction->history = [...($openAction->history ?? []), [
                    'event' => 'urgent_employer_loss_surfaced',
                    'support_concern_id' => $concern?->id,
                    'by' => $actor?->id,
                    'at' => $at->toIso8601String(),
                ]];
                $openAction->version++;
                $openAction->save();

                return $openAction;
            }

            return RolReviewAction::create([
                'apprentice_id' => $locked->id,
                'concern_key' => RolReviewAction::CONCERN_KEY_DEFAULT,
                'status' => RolReviewAction::STATUS_OPEN,
                'priority' => RolReviewAction::PRIORITY_URGENT,
                'latest_rol_score_id' => $latestScore?->id,
                'latest_score' => $latestScore?->score,
                'support_concern_id' => $concern?->id,
                'trigger_reason' => $urgentReason,
                'opened_at' => $at,
                'last_triggered_at' => $at,
                'version' => 1,
                'history' => [[
                    'event' => 'opened_from_employer_loss',
                    'support_concern_id' => $concern?->id,
                    'by' => $actor?->id,
                    'at' => $at->toIso8601String(),
                ]],
            ]);
        });
    }

    public static function closeAction(User $actor, RolReviewAction $action, string $note, int $version): RolReviewAction
    {
        abort_unless(SupportAccess::hasRetention($actor, $action->apprentice), 403);
        $note = trim($note);
        if ($note === '') {
            throw ValidationException::withMessages(['closure_note' => 'Record a review outcome before closing this automatic Retention review.']);
        }

        return DB::transaction(function () use ($actor, $action, $note, $version): RolReviewAction {
            $locked = RolReviewAction::whereKey($action->id)->lockForUpdate()->firstOrFail();
            if ($locked->version !== $version) {
                throw ValidationException::withMessages(['version' => 'This review action changed. Reload before closing.']);
            }
            if ($locked->status === RolReviewAction::STATUS_CLOSED) {
                return $locked;
            }
            $locked->status = RolReviewAction::STATUS_CLOSED;
            $locked->closed_at = now();
            $locked->closed_by = $actor->id;
            $locked->closure_note = $note;
            $locked->history = [...($locked->history ?? []), [
                'event' => 'closed_by_staff',
                'by' => $actor->id,
                'note' => $note,
                'at' => now()->toIso8601String(),
            ]];
            $locked->version++;
            $locked->save();

            return $locked;
        });
    }

    public static function isDesignatedFictional(Apprentice $apprentice): bool
    {
        $haystack = strtolower(trim($apprentice->first_name.' '.$apprentice->last_name.' '.$apprentice->reference));

        return str_contains($haystack, 'fictional')
            || str_contains($haystack, 'gtaqa-250-')
            || str_contains($haystack, 'fict')
            || str_contains($haystack, 'patch0');
    }

    /**
     * Weekly calculation across eligible active apprentices (including those without a Retention marker).
     * When $fictionalOnly is true, restricts execution to designated fictional learners until GTA approves production scoring.
     */
    public static function runWeekly(?User $actor = null, ?string $runKey = null, ?CarbonImmutable $asOf = null, ?array $apprenticeIds = null, bool $fictionalOnly = false): array
    {
        $asOf ??= CarbonImmutable::now('Europe/London');
        $runKey ??= $asOf->format('o-\WW');
        $rule = self::ensureActiveRuleVersion($actor?->id);

        $endedIds = ProgrammeOutcome::all(['apprentice_id', 'context'])
            ->filter(fn ($o) => in_array($o->context['status'] ?? null, ['Completed', 'Withdrawn', 'Transferred'], true))
            ->pluck('apprentice_id')
            ->all();

        $query = Apprentice::query()->orderBy('id');
        if ($apprenticeIds !== null) {
            $query->whereIn('id', $apprenticeIds);
        } elseif ($endedIds) {
            $query->whereNotIn('id', $endedIds);
        }

        $processed = 0;
        $assessed = 0;
        $flagged = 0;
        $priority = 0;
        $notAssessed = 0;
        $skippedDuplicates = 0;

        $query->chunkById(100, function ($people) use ($rule, $runKey, $asOf, $actor, $fictionalOnly, &$processed, &$assessed, &$flagged, &$priority, &$notAssessed, &$skippedDuplicates): void {
            if ($fictionalOnly) {
                $people = $people->filter(fn (Apprentice $a) => self::isDesignatedFictional($a))->values();
                if ($people->isEmpty()) {
                    return;
                }
            }
            $ids = $people->pluck('id')->all();
            $alreadyScheduledIds = [];
            if ($actor === null && $ids !== []) {
                $alreadyScheduledIds = RolScore::whereIn('apprentice_id', $ids)
                    ->where('rule_version_id', $rule->id)
                    ->where('run_key', $runKey)
                    ->where('trigger_source', 'weekly_schedule')
                    ->pluck('apprentice_id')
                    ->flip()
                    ->all();
            }
            $batch = self::preloadBatch($ids, $asOf);
            foreach ($people as $apprentice) {
                if ($actor === null && isset($alreadyScheduledIds[$apprentice->id])) {
                    $skippedDuplicates++;
                    continue;
                }
                $score = self::calculateAndPersist(
                    $apprentice,
                    $rule,
                    $actor ? 'manual_run' : 'weekly_schedule',
                    $runKey,
                    $asOf,
                    $actor,
                    $batch[$apprentice->id] ?? null
                );
                $processed++;
                if ($score->assessed) {
                    $assessed++;
                    if ($score->score >= $rule->priority_threshold) {
                        $priority++;
                    }
                    if ($score->score >= $rule->review_threshold) {
                        $flagged++;
                    }
                } else {
                    $notAssessed++;
                }
            }
        });

        return [
            'rule_version' => $rule->version_code,
            'run_key' => $runKey,
            'fictional_only' => $fictionalOnly,
            'calculated_at' => $asOf->toIso8601String(),
            'processed' => $processed,
            'skipped_duplicates' => $skippedDuplicates,
            'assessed' => $assessed,
            'not_assessed' => $notAssessed,
            'flagged_for_review' => $flagged,
            'priority_band' => $priority,
        ];
    }

    /**
     * Patch 05.2: Compare minimum attendance evidence of 1 recorded session vs 3 recorded sessions
     * using the same fictional cohort, scoring rules, and source date.
     */
    public static function compareMinAttendanceEvidence(RolRuleVersion $rule, ?string $asOfDate = null, bool $fictionalOnly = true): array
    {
        $asOf = $asOfDate ? CarbonImmutable::parse($asOfDate, 'Europe/London') : CarbonImmutable::now('Europe/London');
        $apprentices = Apprentice::orderBy('id')->get();
        if ($fictionalOnly) {
            $apprentices = $apprentices->filter(fn (Apprentice $a) => self::isDesignatedFictional($a))->values();
        }
        $ids = $apprentices->pluck('id')->all();
        $batch = self::preloadBatch($ids, $asOf);

        $rule1 = $rule->replicate();
        $rule1->min_attendance_sessions = 1;
        $rule3 = $rule->replicate();
        $rule3->min_attendance_sessions = 3;

        $summary = [
            'one_session' => ['assessed' => 0, 'not_assessed' => 0, 'review_actions' => 0],
            'three_sessions' => ['assessed' => 0, 'not_assessed' => 0, 'review_actions' => 0],
        ];
        $differences = [];

        foreach ($apprentices as $apprentice) {
            $pre = $batch[$apprentice->id] ?? null;
            $res1 = self::evaluate($apprentice, $rule1, $asOf, $pre);
            $res3 = self::evaluate($apprentice, $rule3, $asOf, $pre);

            foreach (['one_session' => $res1, 'three_sessions' => $res3] as $k => $r) {
                if ($r['assessed']) {
                    $summary[$k]['assessed']++;
                    if ($r['score'] >= $rule->review_threshold) {
                        $summary[$k]['review_actions']++;
                    }
                } else {
                    $summary[$k]['not_assessed']++;
                }
            }

            if ($res1['assessed'] !== $res3['assessed'] || $res1['score'] !== $res3['score']) {
                $differences[] = [
                    'reference' => $apprentice->reference,
                    'sessions' => $res1['inputs_snapshot']['attendance_sessions'] ?? 0,
                    'one_session_result' => $res1['assessed'] ? $res1['score'].'%' : 'Not yet assessed',
                    'three_sessions_result' => $res3['assessed'] ? $res3['score'].'%' : 'Not yet assessed',
                ];
            }
        }

        return [
            'cohort_size' => $apprentices->count(),
            'fictional_only' => $fictionalOnly,
            'rule_version' => $rule->version_code,
            'as_of' => $asOf->toDateString(),
            'one_session' => $summary['one_session'],
            'three_sessions' => $summary['three_sessions'],
            'differences_count' => count($differences),
            'differences' => array_slice($differences, 0, 25),
        ];
    }

    /**
     * ROL-04: Compare an active/current rule version against a proposed draft version on the same
     * historical cohort using information known as of each apprentice's score/outcome date,
     * plus Sheffield vs Doncaster cohort comparison (centre adds 0 points to individual scores).
     */
    public static function compareVersions(RolRuleVersion $current, RolRuleVersion $proposed, ?string $asOfDate = null): array
    {
        $defaultAsOf = $asOfDate ? CarbonImmutable::parse($asOfDate, 'Europe/London') : CarbonImmutable::now('Europe/London');
        $apprentices = Apprentice::with('groupRecord')->orderBy('id')->get();
        $ids = $apprentices->pluck('id')->all();
        $batch = self::preloadBatch($ids, $defaultAsOf);
        $outcomes = ProgrammeOutcome::whereIn('apprentice_id', $ids)->get()->keyBy('apprentice_id');

        $stats = [
            'current' => ['flagged' => 0, 'early_leavers_flagged' => 0, 'early_leavers_missed' => 0, 'not_assessed' => 0, 'lead_days' => []],
            'proposed' => ['flagged' => 0, 'early_leavers_flagged' => 0, 'early_leavers_missed' => 0, 'not_assessed' => 0, 'lead_days' => []],
        ];
        $centres = [
            'Sheffield' => ['starters' => 0, 'early_leavers' => 0, 'flagged_current' => 0, 'flagged_proposed' => 0],
            'Doncaster' => ['starters' => 0, 'early_leavers' => 0, 'flagged_current' => 0, 'flagged_proposed' => 0],
            'Other / Unrecorded' => ['starters' => 0, 'early_leavers' => 0, 'flagged_current' => 0, 'flagged_proposed' => 0],
        ];
        $earlyLeavers = 0;

        foreach ($apprentices as $apprentice) {
            $outcome = $outcomes->get($apprentice->id);
            $ctx = $outcome?->context ?? [];
            $isEarlyLeaver = RetentionAnalysis::withdrawalTiming($apprentice, $ctx) === 'Early leaver';
            if ($isEarlyLeaver) {
                $earlyLeavers++;
            }

            $evalDate = $isEarlyLeaver && ! empty($ctx['endDate'])
                ? CarbonImmutable::parse($ctx['endDate'], 'Europe/London')->subDay()
                : $defaultAsOf;

            $pre = $batch[$apprentice->id] ?? null;
            if ($pre !== null && $evalDate->toDateString() !== $defaultAsOf->toDateString()) {
                $evalDateStr = $evalDate->toDateString();
                $pre['attendance'] = RetentionAnalysis::registerAttendance($pre['attendance_rows'] ?? [], null, $evalDateStr);
                $pre['concerns'] = $pre['concerns']->filter(fn ($c) => $c->created_at && $c->created_at->toDateString() <= $evalDateStr)->values();
            }

            $curRes = self::evaluate($apprentice, $current, $evalDate, $pre);
            $propRes = self::evaluate($apprentice, $proposed, $evalDate, $pre);

            $curFlagged = $curRes['assessed'] && $curRes['score'] >= $current->review_threshold;
            $propFlagged = $propRes['assessed'] && $propRes['score'] >= $proposed->review_threshold;

            foreach (['current' => [$curRes, $curFlagged], 'proposed' => [$propRes, $propFlagged]] as $key => [$res, $flagged]) {
                if (! $res['assessed']) {
                    $stats[$key]['not_assessed']++;
                }
                if ($flagged) {
                    $stats[$key]['flagged']++;
                }
                if ($isEarlyLeaver) {
                    if ($flagged) {
                        $stats[$key]['early_leavers_flagged']++;
                    } else {
                        $stats[$key]['early_leavers_missed']++;
                    }
                }
            }

            $centre = self::resolveCentre($apprentice, $ctx);
            $centres[$centre]['starters']++;
            if ($isEarlyLeaver) {
                $centres[$centre]['early_leavers']++;
            }
            if ($curFlagged) {
                $centres[$centre]['flagged_current']++;
            }
            if ($propFlagged) {
                $centres[$centre]['flagged_proposed']++;
            }
        }

        foreach ($centres as $name => $c) {
            $centres[$name]['early_leaver_rate'] = $c['starters'] > 0
                ? round(($c['early_leavers'] / $c['starters']) * 100, 1)
                : null;
        }

        return [
            'cohort_size' => $apprentices->count(),
            'early_leavers' => $earlyLeavers,
            'as_of' => $defaultAsOf->toDateString(),
            'current_version' => $current->version_code,
            'proposed_version' => $proposed->version_code,
            'current' => $stats['current'],
            'proposed' => $stats['proposed'],
            'centres' => $centres,
        ];
    }

    private static function resolveCentre(Apprentice $apprentice, array $context): string
    {
        $raw = (string) ($context['centre'] ?? $context['epa_closure']['centre'] ?? '');
        if ($raw === 'Sheffield' || $raw === 'Doncaster') {
            return $raw;
        }
        $groupName = strtolower((string) ($apprentice->groupRecord?->name ?? $apprentice->group_name ?? ''));
        if (str_contains($groupName, 'sheffield')) {
            return 'Sheffield';
        }
        if (str_contains($groupName, 'doncaster')) {
            return 'Doncaster';
        }

        return 'Other / Unrecorded';
    }

    private static function resolveFunctionalSkillsRequired(array $context, array $fsSetup): string
    {
        $anyYes = false;
        $allNo = true;
        foreach (['maths', 'english'] as $subject) {
            $status82 = $fsSetup[$subject]['qualification_status'] ?? null;
            $legacy = $context[$subject] ?? null;
            if ($status82 === 'required' || $legacy === 'Yes') {
                $anyYes = true;
                $allNo = false;
            } elseif ($status82 === 'exempt' || $legacy === 'No') {
                // explicitly not required
            } else {
                $allNo = false;
            }
        }
        if ($anyYes) {
            return 'yes';
        }

        return $allNo ? 'no' : 'unknown';
    }

    /**
     * Merge overlapping Retention marker intervals into distinct continuous episodes.
     *
     * @return list<array{start: string, end: ?string}>
     */
    public static function mergeEpisodes(Collection $retentionMarkers, string $asOfDate): array
    {
        $intervals = [];
        foreach ($retentionMarkers as $m) {
            $start = $m->created_at?->toDateString();
            if (! $start || $start > $asOfDate) {
                continue;
            }
            $closed = $m->status === 'Closed'
                ? ($m->closed_at?->toDateString() ?? $start)
                : null;
            if ($closed !== null && $closed > $asOfDate) {
                $closed = null; // still open as of $asOfDate
            }
            $intervals[] = ['start' => $start, 'end' => $closed];
        }
        if (! $intervals) {
            return [];
        }
        usort($intervals, fn ($a, $b) => strcmp($a['start'], $b['start']));

        $merged = [$intervals[0]];
        for ($i = 1; $i < count($intervals); $i++) {
            $next = $intervals[$i];
            $lastIdx = count($merged) - 1;
            $last = $merged[$lastIdx];
            if ($last['end'] === null || $next['start'] <= $last['end']) {
                $merged[$lastIdx]['end'] = ($last['end'] === null || $next['end'] === null)
                    ? null
                    : max($last['end'], $next['end']);
            } else {
                $merged[] = $next;
            }
        }

        return $merged;
    }

    private static function countDistinctAssignments(?int $currentId, Collection $events, string $key, ?int $entryId = null): int
    {
        $ids = [];
        if ($currentId) {
            $ids[] = (int) $currentId;
        }
        if ($entryId) {
            $ids[] = (int) $entryId;
        }
        foreach ($events as $event) {
            foreach (['before_links', 'after_links'] as $side) {
                $data = json_decode($event->$side ?? 'null', true);
                if (is_array($data) && ! empty($data[$key])) {
                    $ids[] = (int) $data[$key];
                }
            }
        }

        return count(array_unique($ids));
    }

    private static function resolveFamilyRelationship(?ApprenticeEntryContext $entry): string
    {
        if (! $entry) {
            return 'unknown';
        }
        if ($entry->family_owner_manager === 'Yes' || $entry->family_supervisor === 'Yes') {
            return 'yes';
        }
        if (in_array($entry->family_owner_manager, ['No', 'Prefer not to say'], true)
            && in_array($entry->family_supervisor, ['No', 'Prefer not to say'], true)) {
            return 'no';
        }

        return 'unknown';
    }
}
