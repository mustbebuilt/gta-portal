<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\Programme;
use App\Models\ProgrammeOutcome;
use App\Models\RetentionPreventionAction;
use App\Models\RolRuleVersion;
use App\Models\RolScore;
use App\Models\SupportAction71;
use App\Models\SupportConcern;
use App\Models\TutorGroup;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Patch 07: Monthly Retention Insights calculation engine.
 *
 * Uses Europe/London calendar month boundaries, effective-dated outcomes,
 * CentreManagerAccess scope enforcement, default fictional-record exclusion,
 * aggregate-only pre-exit RoL early-warning coverage, structured early-leaver
 * reason taxonomy, and separate prevention-action tracking.
 */
class MonthlyRetentionInsights
{
    public const PRIMARY_REASONS = [
        'employment_ended' => 'Employment ended',
        'workplace_release' => 'Workplace or release difficulties',
        'programme_choice' => 'Programme or career choice',
        'training_assessment' => 'Training or assessment difficulties',
        'travel_practical' => 'Travel or practical barriers',
        'personal_circumstances' => 'Personal circumstances',
        'other_confirmed' => 'Other confirmed reason',
        'awaiting_confirmation' => 'Awaiting confirmation',
        'reason_unknown' => 'Reason unknown',
    ];

    public const SUB_REASONS = [
        'workplace_release' => [
            'missed_day_release' => 'Missed day release',
            'workplace_mentoring' => 'Workplace mentoring',
            'workload_hours' => 'Workload or shift pattern',
        ],
        'employment_ended' => [
            'redundancy' => 'Redundancy or business closure',
            'dismissal' => 'Dismissal or probation ended',
            'resigned' => 'Apprentice resigned from employer',
        ],
        'training_assessment' => [
            'functional_skills' => 'Functional Skills barrier',
            'coursework_pace' => 'Coursework or assessment pace',
        ],
    ];

    public const CONTRIBUTING_FACTORS = [
        'missed_day_release' => 'Missed day release',
        'workplace_mentoring' => 'Workplace mentoring gap',
        'attendance_pattern' => 'Attendance pattern',
        'functional_skills' => 'Functional Skills pressure',
        'travel_cost' => 'Travel or transport barrier',
        'personal_wellbeing' => 'Personal or wellbeing factor',
        'employer_change' => 'Employer change or instability',
    ];

    public const ROL_PRE_EXIT_WINDOW_DAYS = 90;

    public static function allowed(User $user): bool
    {
        return CentreManagerAccess::policy($user) !== null;
    }

    public static function isFictional(Apprentice $a): bool
    {
        $ref = strtoupper(trim((string) $a->reference));
        $name = strtolower(trim($a->first_name.' '.$a->last_name));
        foreach (['GTA-E2E-', 'GTAQA-', 'BW-EXEMPT-', 'DEMO-', 'P06-', 'P08-', 'P09-', 'P07-', 'FICT-'] as $prefix) {
            if (str_starts_with($ref, $prefix)) {
                return true;
            }
        }

        return str_contains($name, 'fictional') || str_contains($ref, 'FICTIONAL');
    }

    public static function mapLegacyReason(?string $legacyReason, ?string $reasonBasis): string
    {
        $r = trim((string) $legacyReason);
        if ($r === '' || $r === 'Not established') {
            return $reasonBasis === 'Not confirmed' ? 'awaiting_confirmation' : 'reason_unknown';
        }

        return match ($r) {
            'Employment ended' => 'employment_ended',
            'Changed career or programme' => 'programme_choice',
            'Personal circumstances' => 'personal_circumstances',
            'Attendance or engagement', 'Programme or employer fit' => 'workplace_release',
            'Provider delivery' => 'training_assessment',
            'Other' => 'other_confirmed',
            default => array_key_exists($r, self::PRIMARY_REASONS) ? $r : 'reason_unknown',
        };
    }

    public static function defaultMonths(): array
    {
        $tz = config('app.timezone', 'Europe/London');
        $now = CarbonImmutable::now($tz);
        $selected = $now->subMonthNoOverflow()->format('Y-m');
        $compare = $now->subMonthsNoOverflow(2)->format('Y-m');

        return [$selected, $compare];
    }

    /**
     * Build the full Monthly Retention Insights report for an authorised user.
     */
    public static function build(
        User $user,
        ?string $month = null,
        ?string $compareMonth = null,
        ?int $programmeId = null,
        ?int $groupId = null,
        string $scopeMode = 'live',
    ): array {
        $policy = CentreManagerAccess::policy($user);
        abort_unless($policy !== null, 403);

        [$defaultSelected, $defaultCompare] = self::defaultMonths();
        $selectedMonth = ($month && preg_match('/^\d{4}-\d{2}$/', $month)) ? $month : $defaultSelected;
        $tz = config('app.timezone', 'Europe/London');
        $selectedStart = CarbonImmutable::createFromFormat('Y-m-d', $selectedMonth.'-01', $tz)->startOfDay();
        $compare = ($compareMonth && preg_match('/^\d{4}-\d{2}$/', $compareMonth))
            ? $compareMonth
            : $selectedStart->subMonthNoOverflow()->format('Y-m');
        $compareStart = CarbonImmutable::createFromFormat('Y-m-d', $compare.'-01', $tz)->startOfDay();

        // Enforce Centre Manager group boundaries strictly
        $allowedGroupIds = $policy['administrator'] ? null : ($policy['groups'] ?? []);
        if ($groupId !== null && $allowedGroupIds !== null && ! in_array($groupId, $allowedGroupIds, true)) {
            abort(403, 'Selected teaching group is outside your authorised scope.');
        }

        $query = Apprentice::query()
            ->with(['programmeRecord', 'groupRecord', 'tutor'])
            ->when($allowedGroupIds !== null, fn ($q) => $q->whereIn('tutor_group_id', $allowedGroupIds))
            ->when($programmeId !== null, fn ($q) => $q->where('programme_id', $programmeId))
            ->when($groupId !== null, fn ($q) => $q->where('tutor_group_id', $groupId))
            ->orderBy('id');

        $allScoped = $query->get();
        $useFictional = $scopeMode === 'fictional';
        $apprentices = $allScoped->filter(fn (Apprentice $a) => $useFictional ? self::isFictional($a) : ! self::isFictional($a))->values();
        $excludedFictionalCount = $useFictional ? 0 : ($allScoped->count() - $apprentices->count());
        $ids = $apprentices->pluck('id')->all();

        $outcomes = $ids ? ProgrammeOutcome::whereIn('apprentice_id', $ids)->get()->keyBy('apprentice_id') : collect();
        $concerns = $ids ? SupportConcern::whereIn('apprentice_id', $ids)->get()->groupBy('apprentice_id') : collect();
        $actionsByApprentice = ($ids && Schema::hasTable('support_actions71'))
            ? SupportAction71::whereIn('apprentice_id', $ids)->get()->groupBy('apprentice_id')
            : collect();
        $rolScores = ($ids && Schema::hasTable('rol_scores'))
            ? RolScore::whereIn('apprentice_id', $ids)->orderByDesc('calculated_at')->get()->groupBy('apprentice_id')
            : collect();
        $activeRule = Schema::hasTable('rol_rule_versions')
            ? RolRuleVersion::where('status', RolRuleVersion::STATUS_ACTIVE)->latest('id')->first()
            : null;

        $selectedMetrics = self::evaluateMonth($apprentices, $outcomes, $concerns, $actionsByApprentice, $rolScores, $activeRule, $selectedStart);
        $compareMetrics = self::evaluateMonth($apprentices, $outcomes, $concerns, $actionsByApprentice, $rolScores, $activeRule, $compareStart);

        // 12-month trend ending at selectedMonth
        $trend = [];
        for ($i = 11; $i >= 0; $i--) {
            $mStart = $selectedStart->subMonthsNoOverflow($i);
            $m = self::evaluateMonth($apprentices, $outcomes, $concerns, $actionsByApprentice, $rolScores, $activeRule, $mStart, summaryOnly: true);
            $trend[] = [
                'month' => $mStart->format('Y-m'),
                'label' => $mStart->format('M Y'),
                'early_leavers' => $m['early_leavers'],
                'opening_cohort_exits' => $m['opening_cohort_exits'],
                'opening_active' => $m['opening_active'],
                'rate' => $m['opening_cohort_rate'],
                'new_retention' => $m['new_retention'],
                'open_caseload' => $m['open_caseload'],
                'overdue_actions' => $m['overdue_actions'],
            ];
        }

        // Primary reason & contributing factor deltas
        $reasonComparison = [];
        foreach (self::PRIMARY_REASONS as $code => $label) {
            $prev = $compareMetrics['reasons'][$code] ?? 0;
            $curr = $selectedMetrics['reasons'][$code] ?? 0;
            $reasonComparison[$code] = [
                'code' => $code,
                'label' => $label,
                'previous' => $prev,
                'current' => $curr,
                'delta' => $curr - $prev,
            ];
        }

        $subReasonComparison = [];
        $allSubCodes = array_unique(array_merge(array_keys($compareMetrics['sub_reasons']), array_keys($selectedMetrics['sub_reasons'])));
        foreach ($allSubCodes as $subCode) {
            $prev = $compareMetrics['sub_reasons'][$subCode] ?? 0;
            $curr = $selectedMetrics['sub_reasons'][$subCode] ?? 0;
            $subReasonComparison[$subCode] = [
                'code' => $subCode,
                'label' => self::subReasonLabel($subCode),
                'previous' => $prev,
                'current' => $curr,
                'delta' => $curr - $prev,
            ];
        }

        $factorComparison = [];
        foreach (self::CONTRIBUTING_FACTORS as $code => $label) {
            $prev = $compareMetrics['factors'][$code] ?? 0;
            $curr = $selectedMetrics['factors'][$code] ?? 0;
            $factorComparison[$code] = [
                'code' => $code,
                'label' => $label,
                'previous' => $prev,
                'current' => $curr,
                'delta' => $curr - $prev,
            ];
        }

        // Prevention actions in scope
        $preventionActions = Schema::hasTable('retention_prevention_actions')
            ? RetentionPreventionAction::with(['owner', 'creator', 'reviewer'])
                ->when($allowedGroupIds !== null, fn ($q) => $q->where(fn ($sub) => $sub->whereNull('scope_group_id')->orWhereIn('scope_group_id', $allowedGroupIds)))
                ->when($programmeId !== null, fn ($q) => $q->where(fn ($sub) => $sub->whereNull('scope_programme_id')->orWhere('scope_programme_id', $programmeId)))
                ->when($groupId !== null, fn ($q) => $q->where(fn ($sub) => $sub->whereNull('scope_group_id')->orWhere('scope_group_id', $groupId)))
                ->orderByDesc('created_at')
                ->get()
            : collect();

        $narrative = self::buildNarrative($selectedMonth, $compare, $selectedMetrics, $compareMetrics, $reasonComparison, $subReasonComparison, $preventionActions, $apprentices->count());

        $programmes = Programme::orderBy('name')->get(['id', 'name', 'standard_code', 'version']);
        $groups = TutorGroup::query()
            ->when($allowedGroupIds !== null, fn ($q) => $q->whereIn('id', $allowedGroupIds))
            ->orderBy('name')
            ->get(['id', 'name', 'reference', 'programme_id']);

        $scopeLabelParts = [];
        if ($allowedGroupIds !== null) {
            $scopeLabelParts[] = count($allowedGroupIds) === 1 ? 'Assigned group (fixed scope)' : 'Assigned groups ('.count($allowedGroupIds).')';
        } else {
            $scopeLabelParts[] = 'All provider records';
        }
        if ($programmeId) {
            $pName = $programmes->firstWhere('id', $programmeId)?->name;
            if ($pName) {
                $scopeLabelParts[] = $pName;
            }
        }
        if ($groupId) {
            $gName = $groups->firstWhere('id', $groupId)?->name;
            if ($gName) {
                $scopeLabelParts[] = $gName;
            }
        }
        if ($useFictional) {
            $scopeLabelParts[] = 'Fictional test scope';
        }

        return [
            'captured_at' => now()->utc()->toIso8601String(),
            'selected_month' => $selectedMonth,
            'selected_label' => $selectedStart->format('F Y'),
            'compare_month' => $compare,
            'compare_label' => $compareStart->format('F Y'),
            'scope_mode' => $useFictional ? 'fictional' : 'live',
            'scope_label' => implode(' · ', $scopeLabelParts),
            'excluded_fictional' => $excludedFictionalCount,
            'is_provider_wide' => $policy['administrator'],
            'allowed_group_ids' => $allowedGroupIds,
            'filters' => [
                'month' => $selectedMonth,
                'compare' => $compare,
                'programme_id' => $programmeId,
                'group_id' => $groupId,
                'scope' => $useFictional ? 'fictional' : 'live',
            ],
            'selected' => $selectedMetrics,
            'compare' => $compareMetrics,
            'deltas' => [
                'early_leavers' => $selectedMetrics['early_leavers'] - $compareMetrics['early_leavers'],
                'opening_cohort_exits' => $selectedMetrics['opening_cohort_exits'] - $compareMetrics['opening_cohort_exits'],
                'rate_pp' => ($selectedMetrics['opening_cohort_rate'] !== null && $compareMetrics['opening_cohort_rate'] !== null)
                    ? round($selectedMetrics['opening_cohort_rate'] - $compareMetrics['opening_cohort_rate'], 2)
                    : null,
                'new_retention' => $selectedMetrics['new_retention'] - $compareMetrics['new_retention'],
                'open_caseload' => $selectedMetrics['open_caseload'] - $compareMetrics['open_caseload'],
                'overdue_actions' => $selectedMetrics['overdue_actions'] - $compareMetrics['overdue_actions'],
                'overdue_apprentices' => $selectedMetrics['overdue_apprentices'] - $compareMetrics['overdue_apprentices'],
            ],
            'narrative' => $narrative,
            'reasons' => $reasonComparison,
            'sub_reasons' => $subReasonComparison,
            'factors' => $factorComparison,
            'trend' => $trend,
            'prevention_actions' => $preventionActions,
            'rol_rule_version' => $activeRule?->version_code ?? 'v1.0-draft',
            'rol_threshold' => $activeRule?->review_threshold ?? 30,
            'rol_window_days' => self::ROL_PRE_EXIT_WINDOW_DAYS,
            'programmes' => $programmes,
            'groups' => $groups,
            '_apprentices' => $apprentices,
            '_outcomes' => $outcomes,
            '_concerns' => $concerns,
            '_actions' => $actionsByApprentice,
        ];
    }

    /**
     * Compact aggregate summary for CEO Management Packs (no private notes or individual RoL scores).
     */
    public static function ceoSummary(User $user): array
    {
        $report = self::build($user);

        return [
            'captured_at' => $report['captured_at'],
            'selected_month' => $report['selected_month'],
            'selected_label' => $report['selected_label'],
            'compare_month' => $report['compare_month'],
            'compare_label' => $report['compare_label'],
            'scope_label' => $report['scope_label'],
            'early_leavers' => $report['selected']['early_leavers'],
            'early_leavers_delta' => $report['deltas']['early_leavers'],
            'opening_cohort_rate' => $report['selected']['opening_cohort_rate'],
            'rate_pp_delta' => $report['deltas']['rate_pp'],
            'new_retention' => $report['selected']['new_retention'],
            'new_retention_delta' => $report['deltas']['new_retention'],
            'open_caseload' => $report['selected']['open_caseload'],
            'open_caseload_delta' => $report['deltas']['open_caseload'],
            'overdue_actions' => $report['selected']['overdue_actions'],
            'overdue_apprentices' => $report['selected']['overdue_apprentices'],
            'headline' => $report['narrative']['headline'],
            'prevention_actions_open' => $report['prevention_actions']->where('delivery_status', '!=', 'Completed')->count(),
        ];
    }

    private static function evaluateMonth(
        Collection $apprentices,
        Collection $outcomes,
        Collection $concernsByApprentice,
        Collection $actionsByApprentice,
        Collection $rolScoresByApprentice,
        ?RolRuleVersion $activeRule,
        CarbonImmutable $monthStart,
        bool $summaryOnly = false,
    ): array {
        $startStr = $monthStart->toDateString();
        $endDate = $monthStart->endOfMonth();
        $endStr = $endDate->toDateString();
        $threshold = $activeRule?->review_threshold ?? 30;

        $openingActive = 0;
        $earlyLeavers = 0;
        $openingCohortExits = 0;
        $sameMonthStarterExits = 0;
        $reasons = array_fill_keys(array_keys(self::PRIMARY_REASONS), 0);
        $subReasons = [];
        $factors = array_fill_keys(array_keys(self::CONTRIBUTING_FACTORS), 0);
        $exitCases = [];
        $rolCoverage = ['flagged' => 0, 'below_threshold' => 0, 'no_score' => 0];

        $openingCaseloadIds = [];
        $closingCaseloadIds = [];
        $newRetentionIds = [];
        $joinedStillOpenIds = [];
        $openingClosedStillClosedIds = [];
        $intraMonthOpenedClosedIds = [];
        $overdueActionsCount = 0;
        $overdueApprenticeIds = [];

        foreach ($apprentices as $a) {
            $outcomeRow = $outcomes->get($a->id);
            $ctx = is_array($outcomeRow?->context) ? $outcomeRow->context : [];
            $outcome = CohortInsights::outcome($a, $ctx);
            $startDateStr = $a->start_date?->toDateString();

            // Active at month start (opening active cohort)
            $startedBeforeMonth = $startDateStr !== null && $startDateStr < $startStr;
            $endedBeforeMonth = $outcome['end_date'] !== null && $outcome['end_date'] < $startStr;
            $isOpeningActive = $startedBeforeMonth && ! $endedBeforeMonth && in_array($outcome['status'], ['Active', 'Break in learning', 'Completed', 'Withdrawn', 'Transferred'], true);
            if ($isOpeningActive) {
                $openingActive++;
            }

            // Verified early leaver effective in this closed month (distinct from Completed / Transferred / Break)
            $timing = RetentionAnalysis::withdrawalTiming($a, $ctx);
            $isEarlyLeaverInMonth = $timing === 'Early leaver'
                && $outcome['end_date'] !== null
                && $outcome['end_date'] >= $startStr
                && $outcome['end_date'] <= $endStr;

            if ($isEarlyLeaverInMonth) {
                $earlyLeavers++;
                if ($isOpeningActive) {
                    $openingCohortExits++;
                } elseif ($startDateStr !== null && $startDateStr >= $startStr && $startDateStr <= $endStr) {
                    $sameMonthStarterExits++;
                }

                $primary = isset($ctx['primary_reason']) && array_key_exists($ctx['primary_reason'], self::PRIMARY_REASONS)
                    ? $ctx['primary_reason']
                    : self::mapLegacyReason($ctx['reason'] ?? null, $ctx['reasonBasis'] ?? null);
                $reasons[$primary] = ($reasons[$primary] ?? 0) + 1;

                $sub = is_string($ctx['sub_reason'] ?? null) && trim($ctx['sub_reason']) !== '' ? trim($ctx['sub_reason']) : null;
                if ($sub !== null) {
                    $subReasons[$sub] = ($subReasons[$sub] ?? 0) + 1;
                }

                $caseFactors = array_unique(array_filter(
                    is_array($ctx['contributing_factors'] ?? null) ? $ctx['contributing_factors'] : [],
                    fn ($f) => is_string($f) && array_key_exists($f, self::CONTRIBUTING_FACTORS)
                ));
                foreach ($caseFactors as $fCode) {
                    $factors[$fCode]++;
                }

                // Pre-exit RoL coverage (strictly before effective leaving date, within window)
                $exitMoment = CarbonImmutable::parse($outcome['end_date'], config('app.timezone', 'Europe/London'))->startOfDay();
                $windowStart = $exitMoment->subDays(self::ROL_PRE_EXIT_WINDOW_DAYS);
                $preExitScores = $rolScoresByApprentice->get($a->id, collect())->filter(function (RolScore $s) use ($windowStart, $exitMoment): bool {
                    if (! $s->assessed || $s->score === null || ! $s->calculated_at) {
                        return false;
                    }
                    $calc = CarbonImmutable::instance($s->calculated_at)->timezone(config('app.timezone', 'Europe/London'));

                    return $calc->gte($windowStart) && $calc->lt($exitMoment);
                });
                if ($preExitScores->isEmpty()) {
                    $rolCoverage['no_score']++;
                } elseif ($preExitScores->contains(fn (RolScore $s) => (int) $s->score >= $threshold)) {
                    $rolCoverage['flagged']++;
                } else {
                    $rolCoverage['below_threshold']++;
                }

                if (! $summaryOnly) {
                    $exitCases[] = [
                        'apprentice_id' => $a->id,
                        'reference' => $a->reference,
                        'name' => $a->first_name.' '.$a->last_name,
                        'programme' => $a->programmeRecord?->name ?? 'Unknown',
                        'group' => $a->groupRecord?->name ?? 'Unassigned',
                        'end_date' => $outcome['end_date'],
                        'primary_reason' => $primary,
                        'primary_reason_label' => self::PRIMARY_REASONS[$primary] ?? 'Reason unknown',
                        'sub_reason' => $sub,
                        'sub_reason_label' => $sub ? self::subReasonLabel($sub) : null,
                        'factors' => array_map(fn ($c) => self::CONTRIBUTING_FACTORS[$c] ?? $c, $caseFactors),
                        'reason_confirmed_on' => $ctx['reason_confirmed_on'] ?? null,
                        'reason_source' => $ctx['reason_source'] ?? ($ctx['reasonBasis'] ?? 'Not confirmed'),
                        'owner' => $a->tutor?->name ?? 'Unassigned',
                    ];
                }
            }

            // Retention Register caseload & bridge (qualifying Retention concerns only — IM34-37, IM39, Retention IM40)
            $retConcerns = $concernsByApprentice->get($a->id, collect())->filter(
                fn (SupportConcern $c) => SupportRegisterArea::forConcern($c) === SupportRegisterArea::RETENTION
            );
            $openAtStart = false;
            $openAtEnd = false;
            $openedInMonth = false;
            $closedInMonth = false;
            foreach ($retConcerns as $c) {
                $openedDate = $c->created_at?->timezone(config('app.timezone', 'Europe/London'))->toDateString();
                $closedDate = $c->closed_at?->timezone(config('app.timezone', 'Europe/London'))->toDateString();
                if ($openedDate && $openedDate < $startStr && ($closedDate === null || $closedDate >= $startStr)) {
                    $openAtStart = true;
                }
                if ($openedDate && $openedDate <= $endStr && ($closedDate === null || $closedDate > $endStr)) {
                    $openAtEnd = true;
                }
                if ($openedDate && $openedDate >= $startStr && $openedDate <= $endStr) {
                    $openedInMonth = true;
                }
                if ($closedDate && $closedDate >= $startStr && $closedDate <= $endStr) {
                    $closedInMonth = true;
                }
            }
            if ($openAtStart) {
                $openingCaseloadIds[$a->id] = true;
            }
            if ($openAtEnd) {
                $closingCaseloadIds[$a->id] = true;
            }
            if (! $openAtStart && $openedInMonth) {
                $newRetentionIds[$a->id] = true;
                if ($openAtEnd) {
                    $joinedStillOpenIds[$a->id] = true;
                } elseif ($closedInMonth) {
                    $intraMonthOpenedClosedIds[$a->id] = true;
                }
            }
            if ($openAtStart && ! $openAtEnd) {
                $openingClosedStillClosedIds[$a->id] = true;
            }

            // Overdue Retention actions as at month-end cut-off
            $retActions = $actionsByApprentice->get($a->id, collect())->filter(
                fn (SupportAction71 $act) => ($act->register_area ?? 'support') === SupportRegisterArea::RETENTION
            );
            foreach ($retActions as $act) {
                $createdStr = $act->created_at?->timezone(config('app.timezone', 'Europe/London'))->toDateString();
                $completedStr = $act->completed_at?->timezone(config('app.timezone', 'Europe/London'))->toDateString();
                $dueStr = $act->due_on?->toDateString();
                if ($createdStr && $createdStr > $endStr) {
                    continue;
                }
                $stillOpenAtEnd = $completedStr === null || $completedStr > $endStr;
                if ($stillOpenAtEnd && $dueStr !== null && $dueStr < $endStr) {
                    $overdueActionsCount++;
                    $overdueApprenticeIds[$a->id] = true;
                }
            }
        }

        $rate = $openingActive > 0 ? round(100 * $openingCohortExits / $openingActive, 2) : null;

        return [
            'opening_active' => $openingActive,
            'early_leavers' => $earlyLeavers,
            'opening_cohort_exits' => $openingCohortExits,
            'same_month_starter_exits' => $sameMonthStarterExits,
            'opening_cohort_rate' => $rate,
            'new_retention' => count($newRetentionIds),
            'opening_caseload' => count($openingCaseloadIds),
            'open_caseload' => count($closingCaseloadIds),
            'joined_still_open' => count($joinedStillOpenIds),
            'opening_closed_still_closed' => count($openingClosedStillClosedIds),
            'intra_month_opened_closed' => count($intraMonthOpenedClosedIds),
            'overdue_actions' => $overdueActionsCount,
            'overdue_apprentices' => count($overdueApprenticeIds),
            'reasons' => $reasons,
            'sub_reasons' => $subReasons,
            'factors' => $factors,
            'rol_coverage' => $rolCoverage,
            'exit_cases' => $exitCases,
        ];
    }

    private static function buildNarrative(
        string $selectedMonth,
        string $compareMonth,
        array $selected,
        array $compare,
        array $reasonComparison,
        array $subReasonComparison,
        Collection $preventionActions,
        int $scopedCount,
    ): array {
        if ($scopedCount === 0) {
            return [
                'headline' => 'No apprentices in the selected scope for '.$selectedMonth.'.',
                'findings' => ['Adjust the programme, teaching group or fictional scope filter to review recorded activity.'],
                'linked_action' => null,
                'prompt_review' => false,
            ];
        }

        $exitDelta = $selected['early_leavers'] - $compare['early_leavers'];
        $deltaText = $exitDelta === 0 ? 'unchanged' : ($exitDelta > 0 ? 'up by '.$exitDelta : 'down by '.abs($exitDelta));

        // Highest positive mover among sub-reasons or primary reasons (handling ties accurately)
        $topMovers = [];
        $maxDelta = 0;
        foreach ($subReasonComparison as $row) {
            if ($row['delta'] > $maxDelta) {
                $maxDelta = $row['delta'];
                $topMovers = [$row['label'].' ('.$row['previous'].' → '.$row['current'].')'];
            } elseif ($row['delta'] === $maxDelta && $maxDelta > 0) {
                $topMovers[] = $row['label'].' ('.$row['previous'].' → '.$row['current'].')';
            }
        }
        $topReasonCode = null;
        if ($maxDelta === 0) {
            foreach ($reasonComparison as $code => $row) {
                if ($row['delta'] > $maxDelta) {
                    $maxDelta = $row['delta'];
                    $topMovers = [$row['label'].' ('.$row['previous'].' → '.$row['current'].')'];
                    $topReasonCode = $code;
                } elseif ($row['delta'] === $maxDelta && $maxDelta > 0) {
                    $topMovers[] = $row['label'].' ('.$row['previous'].' → '.$row['current'].')';
                }
            }
        }

        $headline = 'Verified early leavers: '.$compare['early_leavers'].' → '.$selected['early_leavers'].' ('.$deltaText.')';
        if ($maxDelta > 0) {
            $headline .= ' · Largest rise: '.implode(' & ', $topMovers);
        }

        $findings = [
            'Early leavers: '.$selected['early_leavers'].' in '.$selectedMonth.' vs '.$compare['early_leavers'].' in '.$compareMonth.($selected['same_month_starter_exits'] > 0 ? ' (includes '.$selected['same_month_starter_exits'].' same-month starter/leaver).' : '.'),
            'Open Retention caseload at month-end: '.$compare['open_caseload'].' → '.$selected['open_caseload'].' ('.$selected['new_retention'].' new/returning in month).',
            'Overdue Retention actions at month-end: '.$selected['overdue_actions'].' affecting '.$selected['overdue_apprentices'].' distinct apprentices.',
        ];
        if ($selected['exit_cases'] !== []) {
            $where = collect($selected['exit_cases'])->pluck('group')->countBy()->map(fn ($c, $g) => $g.' ('.$c.')')->values()->implode(', ');
            $findings[] = 'Where exits occurred: '.$where.'.';
        }

        $linked = $preventionActions->first(fn (RetentionPreventionAction $a) => $topReasonCode === null || $a->primary_reason === $topReasonCode);

        return [
            'headline' => $headline,
            'findings' => $findings,
            'linked_action' => $linked,
            'prompt_review' => $selected['early_leavers'] > 0 && $linked === null,
        ];
    }

    public static function subReasonLabel(string $code): string
    {
        foreach (self::SUB_REASONS as $subs) {
            if (isset($subs[$code])) {
                return $subs[$code];
            }
        }

        return ucfirst(str_replace('_', ' ', $code));
    }
}
