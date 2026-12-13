<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\Employer;
use App\Models\EntryContextEvent;
use App\Models\HistoricalRetentionImport;
use App\Models\HistoricalRetentionObservation;
use App\Models\ProgrammeOutcome;
use App\Models\SignedReviewRecord;
use App\Models\SupportAction71;
use App\Models\SupportConcern;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Patch 07 FINAL: Extended Monthly Retention Insights analytics:
 * - Learner context (Employment, Support marker flag, Age band, IMD 2025 deprivation)
 * - Early exits by last recorded employer (with matched opening-cohort denominators)
 * - Progress signals (Attendance/Kept at work, Reviews/Warning-to-intervention, Assignment OTJ windows, Gateway/EPA waits)
 * - Apprentice progress against the individual plan (Active weeks, stage, OTJ & task shortfalls + month-on-month direction)
 * - Historical CSV/XLSX import preview, idempotent apply, reversal & opt-in RoL model trial
 */
class Patch07ExtendedInsights
{
    public const IMD_BANDS = [
        'deciles_1_2' => 'Deciles 1–2 (Most deprived 20%)',
        'deciles_3_10' => 'Deciles 3–10 (Other England)',
        'outside_england' => 'Outside England',
        'unmatched' => 'Missing or unmatched',
    ];

    public const AGE_BANDS = [
        '16-18' => '16–18',
        '19-24' => '19–24',
        '25+' => '25+',
        'unknown' => 'Unknown',
    ];

    public const EMPLOYMENT_STATUSES = [
        'employed' => 'Employed',
        'unemployed' => 'Unemployed',
        'unknown' => 'Unknown',
    ];

    public const SUPPORT_FLAGS = [
        'yes' => 'Active qualifying Support marker',
        'no' => 'No active qualifying Support marker',
        'unknown' => 'Unknown / incomplete history',
    ];

    public static function imdBandFromDecile(?int $decile, ?string $rawBand = null): string
    {
        if ($decile !== null && $decile >= 1 && $decile <= 10) {
            return $decile <= 2 ? 'deciles_1_2' : 'deciles_3_10';
        }
        $norm = strtolower(trim((string) $rawBand));
        if (str_contains($norm, 'outside') || in_array($norm, ['wales', 'scotland', 'ni', 'northern ireland'], true)) {
            return 'outside_england';
        }
        if (in_array($norm, ['1-2', '1–2', 'deciles_1_2', 'most_deprived'], true)) {
            return 'deciles_1_2';
        }
        if (in_array($norm, ['3-10', '3–10', 'deciles_3_10'], true)) {
            return 'deciles_3_10';
        }

        return 'unmatched';
    }

    public static function ageBandFor(Apprentice $a, array $ctx): string
    {
        $raw = trim((string) ($ctx['age'] ?? ''));
        if ($raw === '16–18' || $raw === '16-18') {
            return '16-18';
        }
        if ($raw === '19–24' || $raw === '19-24') {
            return '19-24';
        }
        if ($raw === '25+') {
            return '25+';
        }
        if (isset($a->date_of_birth) && $a->date_of_birth && $a->start_date) {
            $dob = CarbonImmutable::parse($a->date_of_birth);
            $start = CarbonImmutable::parse($a->start_date);
            if ($dob->lt($start)) {
                $years = $dob->diffInYears($start);

                return $years <= 18 ? '16-18' : ($years <= 24 ? '19-24' : '25+');
            }
        }

        return 'unknown';
    }

    /**
     * P07-15: Learner context breakdown for selected & comparison closed months.
     */
    public static function learnerContext(
        Collection $apprentices,
        Collection $outcomes,
        Collection $concerns,
        string $selectedMonth,
        string $compareMonth,
    ): array {
        $tz = config('app.timezone', 'Europe/London');
        $selStart = CarbonImmutable::createFromFormat('Y-m-d', $selectedMonth.'-01', $tz)->startOfDay();
        $cmpStart = CarbonImmutable::createFromFormat('Y-m-d', $compareMonth.'-01', $tz)->startOfDay();

        $eval = function (CarbonImmutable $mStart) use ($apprentices, $outcomes, $concerns): array {
            $sStr = $mStart->toDateString();
            $eStr = $mStart->endOfMonth()->toDateString();
            $emp = array_fill_keys(array_keys(self::EMPLOYMENT_STATUSES), 0);
            $sup = array_fill_keys(array_keys(self::SUPPORT_FLAGS), 0);
            $age = array_fill_keys(array_keys(self::AGE_BANDS), 0);
            $imd = array_fill_keys(array_keys(self::IMD_BANDS), 0);
            $total = 0;

            foreach ($apprentices as $a) {
                $ctx = is_array($outcomes->get($a->id)?->context) ? $outcomes->get($a->id)->context : [];
                $outcome = CohortInsights::outcome($a, $ctx);
                if (RetentionAnalysis::withdrawalTiming($a, $ctx) !== 'Early leaver'
                    || ! $outcome['end_date'] || $outcome['end_date'] < $sStr || $outcome['end_date'] > $eStr) {
                    continue;
                }
                $total++;

                // Employment status at exit (unrecorded employer stays 'unknown', distinct from confirmed 'unemployed')
                $exitEmp = strtolower(trim((string) ($ctx['exitEmployment'] ?? '')));
                $empKey = match ($exitEmp) {
                    'employed' => 'employed',
                    'not employed', 'unemployed' => 'unemployed',
                    default => $a->employer_id ? 'employed' : 'unknown',
                };
                $emp[$empKey]++;

                // Qualifying active Support marker flag at exit (Patch 04 classification; excludes IM18/19/27/28/32/33)
                $appConcerns = $concerns->get($a->id, collect());
                $hadActiveQualifying = $appConcerns->contains(function (SupportConcern $c) use ($outcome): bool {
                    if (! $c->code || in_array($c->code, RiskOfLeaving::EXCLUDED_SUPPORT_CODES, true)) {
                        return false;
                    }
                    if (SupportRegisterArea::forConcern($c) !== SupportRegisterArea::SUPPORT) {
                        return false;
                    }
                    $opened = $c->created_at?->toDateString();
                    $closed = $c->closed_at?->toDateString();

                    return $opened !== null && $opened <= $outcome['end_date'] && ($closed === null || $closed > $outcome['end_date']);
                });
                $sup[$hadActiveQualifying ? 'yes' : 'no']++;

                // Age band at apprenticeship start (exact DOB excluded)
                $age[self::ageBandFor($a, $ctx)]++;

                // Home-area IMD 2025 decile band (full postcodes excluded)
                $decile = isset($ctx['imd_decile']) && is_numeric($ctx['imd_decile']) ? (int) $ctx['imd_decile'] : null;
                $imd[self::imdBandFromDecile($decile, $ctx['imd_band'] ?? null)]++;
            }

            return compact('total', 'emp', 'sup', 'age', 'imd');
        };

        return [
            'selected' => $eval($selStart),
            'compare' => $eval($cmpStart),
        ];
    }

    /**
     * P07-17: Early exits by last recorded employer (using effective-dated history <= exit date).
     */
    public static function lastEmployerBreakdown(
        Collection $apprentices,
        Collection $outcomes,
        string $selectedMonth,
        string $compareMonth,
    ): array {
        $tz = config('app.timezone', 'Europe/London');
        $selStart = CarbonImmutable::createFromFormat('Y-m-d', $selectedMonth.'-01', $tz)->startOfDay();
        $cmpStart = CarbonImmutable::createFromFormat('Y-m-d', $compareMonth.'-01', $tz)->startOfDay();
        $ids = $apprentices->pluck('id')->all();

        $empEvents = $ids ? EntryContextEvent::whereIn('apprentice_id', $ids)
            ->where('kind', 'Employment')
            ->whereNotNull('effective_on')
            ->orderBy('effective_on')
            ->orderBy('id')
            ->get()
            ->groupBy('apprentice_id') : collect();

        $employers = Employer::pluck('name', 'id');

        $resolveEmployerAt = function (Apprentice $a, string $atDate) use ($empEvents, $employers): array {
            $events = $empEvents->get($a->id, collect())->filter(fn ($e) => $e->effective_on->toDateString() <= $atDate);
            if ($events->isNotEmpty()) {
                $last = $events->last();
                $eid = $last->payload['after']['entry_employer_id'] ?? null;
                if ($eid) {
                    return ['key' => 'emp:'.$eid, 'label' => $employers[$eid] ?? 'Employer #'.$eid];
                }
            }
            if ($a->employer_id) {
                return ['key' => 'emp:'.$a->employer_id, 'label' => $employers[$a->employer_id] ?? ($a->employer ?? 'Employer #'.$a->employer_id)];
            }

            return ['key' => 'none', 'label' => 'No employer recorded'];
        };

        $byEmp = [];
        $eval = function (CarbonImmutable $mStart, string $bucket) use ($apprentices, $outcomes, $resolveEmployerAt, &$byEmp): void {
            $sStr = $mStart->toDateString();
            $eStr = $mStart->endOfMonth()->toDateString();

            foreach ($apprentices as $a) {
                $ctx = is_array($outcomes->get($a->id)?->context) ? $outcomes->get($a->id)->context : [];
                $outcome = CohortInsights::outcome($a, $ctx);
                $startStr = $a->start_date?->toDateString();
                $isOpening = $startStr !== null && $startStr < $sStr && ($outcome['end_date'] === null || $outcome['end_date'] >= $sStr);

                if ($bucket === 'selected' && $isOpening) {
                    $startEmp = $resolveEmployerAt($a, $sStr);
                    $byEmp[$startEmp['key']] ??= ['label' => $startEmp['label'], 'previous' => 0, 'current' => 0, 'opening_denom' => 0, 'opening_exits' => 0, 'reasons' => []];
                    $byEmp[$startEmp['key']]['opening_denom']++;
                }

                if (RetentionAnalysis::withdrawalTiming($a, $ctx) === 'Early leaver'
                    && $outcome['end_date'] && $outcome['end_date'] >= $sStr && $outcome['end_date'] <= $eStr) {
                    $exitEmp = $resolveEmployerAt($a, $outcome['end_date']);
                    $byEmp[$exitEmp['key']] ??= ['label' => $exitEmp['label'], 'previous' => 0, 'current' => 0, 'opening_denom' => 0, 'opening_exits' => 0, 'reasons' => []];
                    $byEmp[$exitEmp['key']][$bucket === 'selected' ? 'current' : 'previous']++;

                    if ($bucket === 'selected') {
                        $pReason = $ctx['primary_reason'] ?? MonthlyRetentionInsights::mapLegacyReason($ctx['reason'] ?? null, $ctx['reasonBasis'] ?? null);
                        $rLabel = MonthlyRetentionInsights::PRIMARY_REASONS[$pReason] ?? 'Reason unknown';
                        $byEmp[$exitEmp['key']]['reasons'][$rLabel] = ($byEmp[$exitEmp['key']]['reasons'][$rLabel] ?? 0) + 1;
                        if ($isOpening) {
                            $startEmp = $resolveEmployerAt($a, $sStr);
                            $byEmp[$startEmp['key']]['opening_exits']++;
                        }
                    }
                }
            }
        };

        $eval($cmpStart, 'compare');
        $eval($selStart, 'selected');

        $rows = [];
        foreach ($byEmp as $row) {
            if ($row['previous'] === 0 && $row['current'] === 0) {
                continue;
            }
            $row['delta'] = $row['current'] - $row['previous'];
            $row['opening_rate'] = $row['opening_denom'] > 0 ? round(100 * $row['opening_exits'] / $row['opening_denom'], 1) : null;
            $rows[] = $row;
        }
        usort($rows, fn ($a, $b) => ($b['current'] <=> $a['current']) ?: strcmp($a['label'], $b['label']));

        return $rows;
    }

    /**
     * P07-18: Progress signals (Attendance/Kept at work, Reviews & Warning-to-Intervention,
     * Employer/Tutor change 28-day OTJ windows, and Gateway/EPA waits).
     */
    public static function progressSignals(
        Collection $apprentices,
        Collection $outcomes,
        Collection $concerns,
        Collection $actionsByApprentice,
        string $selectedMonth,
        string $compareMonth,
    ): array {
        $tz = config('app.timezone', 'Europe/London');
        $selStart = CarbonImmutable::createFromFormat('Y-m-d', $selectedMonth.'-01', $tz)->startOfDay();
        $cmpStart = CarbonImmutable::createFromFormat('Y-m-d', $compareMonth.'-01', $tz)->startOfDay();
        $ids = $apprentices->pluck('id')->all();

        // 1. Attendance & Kept at work (W) for selected & comparison months
        $attForMonth = function (CarbonImmutable $mStart) use ($ids): array {
            if (! $ids) {
                return ['attended' => 0, 'eligible' => 0, 'rate' => null, 'unmarked' => 0, 'kept_at_work' => 0, 'repeated_kept_at_work' => 0];
            }
            $ledger = AttendanceLedger::forIds($ids, false, $mStart->toDateString(), $mStart->endOfMonth()->toDateString());
            $attended = 0;
            $eligible = 0;
            $unmarked = 0;
            $keptAtWork = 0;
            $repeatedKept = 0;
            foreach ($ledger as $entry) {
                $wCount = 0;
                foreach ($entry['rows'] as $row) {
                    if ($row['cancelled']) {
                        continue;
                    }
                    $code = $row['code'];
                    if ($code === 'O' || $code === 'T') {
                        $attended++;
                        $eligible++;
                    } elseif ($code === 'A' || $code === 'H' || $code === 'S' || $code === 'W') {
                        $eligible++;
                        if ($code === 'W') {
                            $keptAtWork++;
                            $wCount++;
                        }
                    } elseif ($code === null || $code === '') {
                        $unmarked++;
                    }
                }
                if ($wCount >= 2) {
                    $repeatedKept++;
                }
            }

            return [
                'attended' => $attended,
                'eligible' => $eligible,
                'rate' => $eligible > 0 ? round(100 * $attended / $eligible, 1) : null,
                'unmarked' => $unmarked,
                'kept_at_work' => $keptAtWork,
                'repeated_kept_at_work' => $repeatedKept,
            ];
        };

        $attSel = $attForMonth($selStart);
        $attCmp = $attForMonth($cmpStart);
        $attDeltaPp = ($attSel['rate'] !== null && $attCmp['rate'] !== null) ? round($attSel['rate'] - $attCmp['rate'], 1) : null;

        // 2. Reviews & Warning-to-Intervention (pre-exit only)
        $selEndStr = $selStart->endOfMonth()->toDateString();
        $reviews = $ids ? SignedReviewRecord::whereIn('apprentice_id', $ids)
            ->whereNotNull('checked_at')
            ->whereNull('withdrawn_at')
            ->whereDate('meeting_date', '<=', $selEndStr)
            ->get()
            ->groupBy('apprentice_id') : collect();

        $withReview = 0;
        $missingReview = 0;
        $warningDays = [];
        $noWarningExits = 0;
        $warningNoIntervention = 0;

        foreach ($apprentices as $a) {
            $hasRev = $reviews->get($a->id, collect())->isNotEmpty();
            $hasRev ? $withReview++ : $missingReview++;

            $ctx = is_array($outcomes->get($a->id)?->context) ? $outcomes->get($a->id)->context : [];
            $outcome = CohortInsights::outcome($a, $ctx);
            if (RetentionAnalysis::withdrawalTiming($a, $ctx) === 'Early leaver'
                && $outcome['end_date'] && $outcome['end_date'] >= $selStart->toDateString() && $outcome['end_date'] <= $selEndStr) {
                $firstWarning = $concerns->get($a->id, collect())
                    ->filter(fn (SupportConcern $c) => $c->created_at && $c->created_at->toDateString() <= $outcome['end_date'])
                    ->sortBy('created_at')
                    ->first();
                if (! $firstWarning) {
                    $noWarningExits++;
                } else {
                    $warnDate = $firstWarning->created_at->toDateString();
                    $firstIntervention = $actionsByApprentice->get($a->id, collect())
                        ->filter(fn (SupportAction71 $act) => $act->created_at && $act->created_at->toDateString() >= $warnDate && $act->created_at->toDateString() <= $outcome['end_date'])
                        ->sortBy('created_at')
                        ->first();
                    if (! $firstIntervention) {
                        $warningNoIntervention++;
                    } else {
                        $warningDays[] = (int) CarbonImmutable::parse($warnDate)->diffInDays(CarbonImmutable::parse($firstIntervention->created_at->toDateString()));
                    }
                }
            }
        }

        // 3. Employer & Tutor assignment changes (28-day window comparison)
        $windowEvents = $ids ? EntryContextEvent::whereIn('apprentice_id', $ids)
            ->whereIn('kind', ['Employment', 'Tutor'])
            ->whereNotNull('effective_on')
            ->whereDate('effective_on', '>=', $selStart->subDays(28)->toDateString())
            ->whereDate('effective_on', '<=', $selEndStr)
            ->orderByDesc('effective_on')
            ->limit(25)
            ->get() : collect();
        $changeWindows = [];
        foreach ($windowEvents as $ev) {
            $eff = CarbonImmutable::parse($ev->effective_on);
            $fullWindow = $eff->addDays(28)->lte(CarbonImmutable::parse($selEndStr));
            $changeWindows[] = [
                'apprentice_id' => $ev->apprentice_id,
                'kind' => $ev->kind,
                'effective_on' => $eff->toDateString(),
                'window_status' => $fullWindow ? 'Full 28-day before/after window' : 'Incomplete post-change window (within 28 days of cut-off)',
            ];
        }

        // 4. Gateway & EPA waits (open at cut-off vs completed in month)
        $openGatewayWaits = 0;
        $completedGatewayDays = [];
        $openEpaWaits = 0;
        $completedEpaDays = [];
        foreach ($apprentices as $a) {
            $ctx = is_array($outcomes->get($a->id)?->context) ? $outcomes->get($a->id)->context : [];
            $flow = is_array($ctx['close_down'] ?? null) ? $ctx['close_down'] : [];
            $gwConfirmed = $flow['gateway']['confirmed_on'] ?? null;
            $epaBooked = $flow['booking']['assessment_date'] ?? null;
            $archivedAt = isset($ctx['epa_closure']['archived_at']) ? substr((string) $ctx['epa_closure']['archived_at'], 0, 10) : null;

            if ($gwConfirmed && $gwConfirmed <= $selEndStr && (! $epaBooked || $epaBooked > $selEndStr)) {
                $openGatewayWaits++;
            }
            if ($gwConfirmed && $epaBooked && $epaBooked >= $selStart->toDateString() && $epaBooked <= $selEndStr) {
                $completedGatewayDays[] = (int) CarbonImmutable::parse($gwConfirmed)->diffInDays(CarbonImmutable::parse($epaBooked));
            }
            if ($epaBooked && $epaBooked <= $selEndStr && (! $archivedAt || $archivedAt > $selEndStr)) {
                $openEpaWaits++;
            }
            if ($epaBooked && $archivedAt && $archivedAt >= $selStart->toDateString() && $archivedAt <= $selEndStr) {
                $completedEpaDays[] = (int) CarbonImmutable::parse($epaBooked)->diffInDays(CarbonImmutable::parse($archivedAt));
            }
        }

        return [
            'attendance_selected' => $attSel,
            'attendance_compare' => $attCmp,
            'attendance_delta_pp' => $attDeltaPp,
            'reviews' => [
                'with_review' => $withReview,
                'missing_review' => $missingReview,
                'warning_to_intervention_avg_days' => $warningDays ? round(array_sum($warningDays) / count($warningDays), 1) : null,
                'warning_to_intervention_count' => count($warningDays),
                'no_warning_exits' => $noWarningExits,
                'warning_no_intervention' => $warningNoIntervention,
            ],
            'change_windows' => $changeWindows,
            'gateway_epa' => [
                'open_gateway_to_booking' => $openGatewayWaits,
                'completed_gateway_to_booking_avg' => $completedGatewayDays ? round(array_sum($completedGatewayDays) / count($completedGatewayDays), 1) : null,
                'open_booking_to_result' => $openEpaWaits,
                'completed_booking_to_result_avg' => $completedEpaDays ? round(array_sum($completedEpaDays) / count($completedEpaDays), 1) : null,
            ],
        ];
    }

    /**
     * P07-19: Apprentice progress against the individual plan at selected month-end cut-off.
     */
    public static function apprenticeProgress(
        Collection $apprentices,
        Collection $outcomes,
        string $selectedMonth,
        ?string $statusFilter = null,
    ): array {
        $tz = config('app.timezone', 'Europe/London');
        $cutoff = CarbonImmutable::createFromFormat('Y-m-d', $selectedMonth.'-01', $tz)->endOfMonth();
        $cutoffStr = $cutoff->toDateString();
        $ids = $apprentices->pluck('id')->all();

        $tasksByApprentice = $ids ? DB::table('learning_tasks')
            ->whereIn('apprentice_id', $ids)
            ->get(['apprentice_id', 'status', 'due_date'])
            ->groupBy('apprentice_id') : collect();

        $rows = [];
        $summary = ['on_track' => 0, 'behind_plan' => 0, 'on_break' => 0, 'unavailable' => 0];

        ReportRead85::run($apprentices, function () use ($apprentices, $outcomes, $tasksByApprentice, $cutoff, $cutoffStr, &$rows, &$summary): void {
            foreach ($apprentices as $a) {
                $ctx = is_array($outcomes->get($a->id)?->context) ? $outcomes->get($a->id)->context : [];
                $outcome = CohortInsights::outcome($a, $ctx);
                if (! in_array($outcome['status'], ['Active', 'Break in learning', 'Unknown'], true)) {
                    continue;
                }
                if ($a->start_date && $a->start_date->toDateString() > $cutoffStr) {
                    continue;
                }

                $plan = DeliveryPlan::approved($a);
                $otj = OtjPosition::forApprentice($a, $cutoffStr)['summary'];
                $tasks = $tasksByApprentice->get($a->id, collect());
                $dueTasks = $tasks->filter(fn ($t) => $t->due_date && substr((string) $t->due_date, 0, 10) <= $cutoffStr);
                $approvedDue = $dueTasks->where('status', 'Approved')->count();
                $awaitingDue = $dueTasks->where('status', 'Awaiting marking')->count();
                $referredDue = $dueTasks->where('status', 'Referred')->count();
                $outstandingDue = max(0, $dueTasks->count() - $approvedDue - $awaitingDue - $referredDue);
                $unapprovedDue = $dueTasks->count() - $approvedDue;

                $elapsedWeeks = $a->start_date ? (int) floor(CarbonImmutable::parse($a->start_date)->diffInDays($cutoff) / 7) : null;
                $onBreak = $outcome['status'] === 'Break in learning';
                $plannedStage = CohortInsights::stage($plan, $cutoffStr);

                $confirmedHours = round(($otj['recorded_minutes'] ?? 0) / 60, 2);
                $plannedDueHours = null;
                if ($plan && ! empty($plan['blocks'])) {
                    $dueSum = 0.0;
                    foreach ($plan['blocks'] as $blk) {
                        $bEnd = $blk['end'] ?? null;
                        $bStart = $blk['start'] ?? null;
                        $bHours = (float) ($blk['hours'] ?? 0);
                        if ($bEnd && $bEnd <= $cutoffStr) {
                            $dueSum += $bHours;
                        } elseif ($bStart && $bEnd && $bStart <= $cutoffStr && $bEnd > $cutoffStr) {
                            $span = max(1, CarbonImmutable::parse($bStart)->diffInDays(CarbonImmutable::parse($bEnd)));
                            $done = CarbonImmutable::parse($bStart)->diffInDays($cutoff);
                            $dueSum += $bHours * min(1, $done / $span);
                        }
                    }
                    $plannedDueHours = round($dueSum, 2);
                }

                $otjShortfall = ($plannedDueHours !== null) ? round(max(0, $plannedDueHours - $confirmedHours), 2) : null;
                $otjShortfallPct = ($plannedDueHours !== null && $plannedDueHours > 0) ? round(100 * $otjShortfall / $plannedDueHours, 1) : null;

                if ($onBreak) {
                    $status = 'on_break';
                } elseif (! $plan || $plannedDueHours === null) {
                    $status = 'unavailable';
                } elseif (($otjShortfallPct !== null && $otjShortfallPct >= 10.0) || $unapprovedDue > 0) {
                    $status = 'behind_plan';
                } else {
                    $status = 'on_track';
                }
                $summary[$status]++;

                $ownerNext = $awaitingDue > 0 ? 'With tutor (marking)' : ($referredDue > 0 || $outstandingDue > 0 ? 'With apprentice' : 'Up to date');

                $rows[] = [
                    'apprentice_id' => $a->id,
                    'reference' => $a->reference,
                    'programme' => $a->programmeRecord?->name ?? 'Unknown',
                    'group' => $a->groupRecord?->name ?? 'Unassigned',
                    'start_date' => $a->start_date?->toDateString(),
                    'elapsed_weeks' => $elapsedWeeks,
                    'status' => $status,
                    'planned_stage' => $plannedStage,
                    'confirmed_hours' => $confirmedHours,
                    'planned_due_hours' => $plannedDueHours,
                    'otj_shortfall' => $otjShortfall,
                    'otj_shortfall_pct' => $otjShortfallPct,
                    'tasks_due' => $dueTasks->count(),
                    'tasks_approved' => $approvedDue,
                    'tasks_awaiting' => $awaitingDue,
                    'tasks_referred' => $referredDue,
                    'tasks_outstanding' => $outstandingDue,
                    'responsible' => $ownerNext,
                ];
            }
        });

        if ($statusFilter && array_key_exists($statusFilter, $summary)) {
            $rows = array_values(array_filter($rows, fn ($r) => $r['status'] === $statusFilter));
        }

        return ['summary' => $summary, 'rows' => array_slice($rows, 0, 100), 'total_rows' => count($rows)];
    }

    /**
     * P07-16 & P07-17: Parse CSV or XLSX rows using PHP stdlib (ZipArchive + SimpleXML for .xlsx).
     *
     * @return list<array<string, string>>
     */
    public static function parseSpreadsheet(string $path, string $extension): array
    {
        $ext = strtolower($extension);
        if ($ext === 'xlsx') {
            return self::parseXlsx($path);
        }

        $rows = [];
        $fh = fopen($path, 'rb');
        if (! $fh) {
            return [];
        }
        $headers = fgetcsv($fh, 0, ',', '"', '');
        if (! is_array($headers)) {
            fclose($fh);

            return [];
        }
        $headers = array_map(fn ($h) => strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $headers);
        while (($line = fgetcsv($fh, 0, ',', '"', '')) !== false) {
            if (count(array_filter($line, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $assoc = [];
            foreach ($headers as $idx => $h) {
                if ($h !== '') {
                    $assoc[$h] = trim((string) ($line[$idx] ?? ''));
                }
            }
            $rows[] = $assoc;
        }
        fclose($fh);

        return $rows;
    }

    private static function parseXlsx(string $path): array
    {
        if (! class_exists(\ZipArchive::class)) {
            return [];
        }
        $zip = new \ZipArchive;
        if ($zip->open($path) !== true) {
            return [];
        }
        $shared = [];
        if (($ssXml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
            $sx = @simplexml_load_string($ssXml);
            if ($sx) {
                foreach ($sx->si as $si) {
                    $text = '';
                    if (isset($si->t)) {
                        $text = (string) $si->t;
                    } elseif (isset($si->r)) {
                        foreach ($si->r as $r) {
                            $text .= (string) $r->t;
                        }
                    }
                    $shared[] = $text;
                }
            }
        }
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        if ($sheetXml === false) {
            return [];
        }
        $sheet = @simplexml_load_string($sheetXml);
        if (! $sheet || ! isset($sheet->sheetData->row)) {
            return [];
        }
        $matrix = [];
        foreach ($sheet->sheetData->row as $row) {
            $vals = [];
            foreach ($row->c as $cell) {
                $ref = (string) $cell['r'];
                preg_match('/^[A-Z]+/', $ref, $m);
                $col = $m[0] ?? 'A';
                $idx = 0;
                for ($i = 0; $i < strlen($col); $i++) {
                    $idx = $idx * 26 + (ord($col[$i]) - 64);
                }
                $type = (string) $cell['t'];
                $v = isset($cell->v) ? (string) $cell->v : '';
                if ($type === 's' && isset($shared[(int) $v])) {
                    $v = $shared[(int) $v];
                } elseif ($type === 'inlineStr' && isset($cell->is->t)) {
                    $v = (string) $cell->is->t;
                }
                $vals[$idx - 1] = trim($v);
            }
            if ($vals) {
                $max = max(array_keys($vals));
                $line = [];
                for ($i = 0; $i <= $max; $i++) {
                    $line[] = $vals[$i] ?? '';
                }
                $matrix[] = $line;
            }
        }
        if (count($matrix) < 2) {
            return [];
        }
        $headers = array_map(fn ($h) => strtolower(trim((string) $h)), array_shift($matrix));
        $out = [];
        foreach ($matrix as $line) {
            if (count(array_filter($line, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $assoc = [];
            foreach ($headers as $idx => $h) {
                if ($h !== '') {
                    $assoc[$h] = trim((string) ($line[$idx] ?? ''));
                }
            }
            $out[] = $assoc;
        }

        return $out;
    }

    /**
     * P07-16 & P07-17: Preview & apply idempotent historical retention batch.
     */
    public static function applyHistoricalBatch(
        User $actor,
        string $sourceRef,
        string $filename,
        string $fileSha256,
        array $rows,
    ): array {
        abort_unless(LearningAccess::manager($actor), 403);

        $apprenticesByRef = Apprentice::get(['id', 'reference'])->keyBy(fn ($a) => strtoupper(trim($a->reference)));
        $employersByRef = Employer::get(['id', 'reference', 'name']);
        $empByRefKey = $employersByRef->keyBy(fn ($e) => strtoupper(trim((string) $e->reference)));
        $empByNameKey = $employersByRef->keyBy(fn ($e) => strtolower(trim((string) $e->name)));

        $counts = ['ready' => 0, 'unchanged' => 0, 'duplicate' => 0, 'conflicting' => 0, 'unmatched' => 0, 'invalid' => 0, 'aggregate' => 0];
        $rowResults = [];
        $seenInBatch = [];

        $import = DB::transaction(function () use ($actor, $sourceRef, $filename, $fileSha256, $rows, $apprenticesByRef, $empByRefKey, $empByNameKey, &$counts, &$rowResults, &$seenInBatch): HistoricalRetentionImport {
            $batch = HistoricalRetentionImport::create([
                'batch_uuid' => (string) Str::uuid(),
                'source_reference' => $sourceRef,
                'filename' => $filename,
                'file_sha256' => $fileSha256,
                'status' => 'applied',
                'row_counts' => $counts,
                'created_by' => $actor->id,
                'applied_by' => $actor->id,
                'applied_at' => now()->utc(),
            ]);

            foreach ($rows as $idx => $raw) {
                $rowNum = $idx + 2;
                $obsType = strtolower(trim($raw['observation_type'] ?? 'episode_outcome'));
                $effDate = trim($raw['effective_date'] ?? ($raw['date'] ?? ''));
                $epRef = strtoupper(trim($raw['episode_reference'] ?? ($raw['reference'] ?? '')));

                if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $effDate)) {
                    $counts['invalid']++;
                    $rowResults[] = ['row' => $rowNum, 'state' => 'invalid', 'detail' => 'Invalid or missing effective_date (expected YYYY-MM-DD).'];

                    continue;
                }

                if ($obsType === 'aggregate_baseline') {
                    $counts['aggregate']++;
                    $aggPayload = [
                        'period' => substr($effDate, 0, 7),
                        'scope' => $raw['centre'] ?? ($raw['scope'] ?? 'Provider'),
                        'early_leavers' => (int) ($raw['early_leavers'] ?? 0),
                        'denominator' => (int) ($raw['denominator'] ?? 0),
                    ];
                    $rHash = hash('sha256', json_encode([$epRef ?: 'AGG', $obsType, $effDate, $aggPayload], JSON_THROW_ON_ERROR));
                    HistoricalRetentionObservation::create([
                        'import_id' => $batch->id,
                        'episode_reference' => $epRef ?: 'AGG-'.substr($effDate, 0, 7),
                        'observation_type' => 'aggregate_baseline',
                        'effective_date' => $effDate,
                        'aggregate_payload' => $aggPayload,
                        'row_hash' => $rHash,
                        'status' => 'active',
                    ]);
                    $rowResults[] = ['row' => $rowNum, 'state' => 'aggregate', 'detail' => 'Aggregate baseline stored without creating fictional episodes.'];

                    continue;
                }

                if ($epRef === '') {
                    $counts['invalid']++;
                    $rowResults[] = ['row' => $rowNum, 'state' => 'invalid', 'detail' => 'Missing episode_reference.'];

                    continue;
                }

                $batchKey = $epRef.'|'.$obsType.'|'.$effDate;
                if (isset($seenInBatch[$batchKey])) {
                    $counts['duplicate']++;
                    $rowResults[] = ['row' => $rowNum, 'state' => 'duplicate', 'detail' => 'Duplicate row within upload batch skipped.'];

                    continue;
                }
                $seenInBatch[$batchKey] = true;

                $apprentice = $apprenticesByRef->get($epRef);
                $evAvail = trim($raw['evidence_available_date'] ?? '');
                $evAvail = preg_match('/^\d{4}-\d{2}-\d{2}$/', $evAvail) ? $evAvail : null;
                $empStatus = strtolower(trim($raw['employment_status'] ?? 'unknown'));
                if (! in_array($empStatus, ['employed', 'unemployed', 'unknown'], true)) {
                    $empStatus = 'unknown';
                }
                $empLossDate = trim($raw['employment_loss_date'] ?? '');
                $empLossDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $empLossDate) ? $empLossDate : null;
                $supFlag = strtolower(trim($raw['support_marker_flag'] ?? 'unknown'));
                if (! in_array($supFlag, ['yes', 'no', 'unknown'], true)) {
                    $supFlag = 'unknown';
                }
                $ageBand = trim($raw['age_band'] ?? 'unknown');
                if (! array_key_exists($ageBand, self::AGE_BANDS)) {
                    $ageBand = 'unknown';
                }
                $imdDecile = (isset($raw['imd_decile']) && is_numeric($raw['imd_decile']) && (int) $raw['imd_decile'] >= 1 && (int) $raw['imd_decile'] <= 10)
                    ? (int) $raw['imd_decile'] : null;
                $imdBand = self::imdBandFromDecile($imdDecile, $raw['imd_band'] ?? null);

                // Resolve last employer against Employer Directory (blank is safe; never overwrites verified link)
                $lastEmpRef = strtoupper(trim($raw['last_employer_ref'] ?? ''));
                $lastEmpName = trim($raw['last_employer_name'] ?? '');
                $resolvedEmp = null;
                if ($lastEmpRef !== '') {
                    $resolvedEmp = $empByRefKey->get($lastEmpRef);
                }
                if (! $resolvedEmp && $lastEmpName !== '') {
                    $resolvedEmp = $empByNameKey->get(strtolower($lastEmpName));
                }

                $preScore = (isset($raw['pre_exit_score']) && is_numeric($raw['pre_exit_score']))
                    ? max(0, min(99, (int) $raw['pre_exit_score'])) : null;

                $payload = [
                    'apprentice_id' => $apprentice?->id,
                    'episode_reference' => $epRef,
                    'observation_type' => $obsType,
                    'effective_date' => $effDate,
                    'evidence_available_date' => $evAvail,
                    'outcome_status' => trim($raw['outcome_status'] ?? 'Withdrawn'),
                    'programme_label' => trim($raw['programme'] ?? ''),
                    'employment_status' => $empStatus,
                    'employment_loss_date' => $empLossDate,
                    'support_marker_flag' => $supFlag,
                    'age_band' => $ageBand,
                    'imd_decile' => $imdDecile,
                    'imd_band' => $imdBand,
                    'imd_lookup_version' => 'IMD2025',
                    'primary_reason' => trim($raw['primary_reason'] ?? '') ?: null,
                    'sub_reason' => trim($raw['sub_reason'] ?? '') ?: null,
                    'last_employer_id' => $resolvedEmp?->id,
                    'last_employer_raw' => $lastEmpName !== '' ? $lastEmpName : ($lastEmpRef !== '' ? $lastEmpRef : null),
                    'pre_exit_score' => $preScore,
                ];
                $rowHash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));

                $existing = HistoricalRetentionObservation::where('episode_reference', $epRef)
                    ->where('observation_type', $obsType)
                    ->whereDate('effective_date', $effDate)
                    ->where('status', 'active')
                    ->first();

                if ($existing) {
                    if (hash_equals($existing->row_hash, $rowHash)) {
                        $counts['unchanged']++;
                        $rowResults[] = ['row' => $rowNum, 'state' => 'unchanged', 'detail' => 'Already imported identically (idempotent skip).'];

                        continue;
                    }
                    $counts['conflicting']++;
                    HistoricalRetentionObservation::create([...$payload, 'import_id' => $batch->id, 'row_hash' => $rowHash, 'status' => 'conflict_staged']);
                    $rowResults[] = ['row' => $rowNum, 'state' => 'conflicting', 'detail' => 'Disagrees with existing recorded observation; staged for review (existing record preserved).'];

                    continue;
                }

                if (! $apprentice) {
                    $counts['unmatched']++;
                } else {
                    $counts['ready']++;
                }

                HistoricalRetentionObservation::create([...$payload, 'import_id' => $batch->id, 'row_hash' => $rowHash, 'status' => 'active']);
                $rowResults[] = ['row' => $rowNum, 'state' => $apprentice ? 'ready' : 'unmatched', 'detail' => $apprentice ? 'Matched episode #'.$apprentice->id.' and applied.' : 'Unmatched episode reference stored for Admin review.'];
            }

            $batch->row_counts = $counts;
            $batch->save();

            return $batch;
        });

        return ['batch' => $import, 'counts' => $counts, 'rows' => $rowResults];
    }

    /**
     * P07-16: Opt-in Historical RoL model trial (non-production, zero alerts, excludes post-exit evidence).
     * Candidate weights: ongoing confirmed unemployment >= 14 days (+12), age (0), IMD deciles 1-2 (+3),
     * capped at 99 against existing 30-point threshold.
     */
    public static function historicalModelTrial(): array
    {
        if (! Schema::hasTable('historical_retention_observations')) {
            return ['evaluated' => 0, 'excluded_post_exit' => 0, 'baseline_flagged' => 0, 'trial_flagged' => 0, 'extra_reviews' => 0];
        }

        $obs = HistoricalRetentionObservation::where('status', 'active')
            ->where('observation_type', 'episode_outcome')
            ->get();

        $evaluated = 0;
        $excludedPostExit = 0;
        $baselineFlagged = 0;
        $trialFlagged = 0;

        foreach ($obs as $o) {
            // Strictly exclude observations where evidence was only available AFTER the effective exit date
            if ($o->evidence_available_date && $o->evidence_available_date->gt($o->effective_date)) {
                $excludedPostExit++;

                continue;
            }
            if ($o->pre_exit_score === null) {
                continue;
            }
            $evaluated++;
            $base = (int) $o->pre_exit_score;
            if ($base >= 30) {
                $baselineFlagged++;
            }

            $add = 0;
            if ($o->employment_status === 'unemployed' && $o->employment_loss_date) {
                $daysUnemployed = $o->employment_loss_date->diffInDays($o->effective_date, false);
                if ($daysUnemployed >= 14) {
                    $add += 12;
                }
            }
            // Age band contributes 0 points in trial
            if ($o->imd_band === 'deciles_1_2') {
                $add += 3;
            }
            $trial = min(99, $base + $add);
            if ($trial >= 30) {
                $trialFlagged++;
            }
        }

        return [
            'evaluated' => $evaluated,
            'excluded_post_exit' => $excludedPostExit,
            'baseline_flagged' => $baselineFlagged,
            'trial_flagged' => $trialFlagged,
            'extra_reviews' => max(0, $trialFlagged - $baselineFlagged),
        ];
    }
}
