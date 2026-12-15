<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\DestinationSurveyStage;
use App\Models\Employer;
use App\Models\PostCompletionAccess;
use App\Models\Programme;
use App\Models\TutorGroup;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * Patch 08.2 Decision 6 (CN-37, QA-11):
 * Destination Outcomes report comparing completers vs early leavers separately,
 * labelling response-rate denominators explicitly, never equating silence with unemployment,
 * deriving sustained outcomes only across linked dated responses, and enforcing < 5 suppression.
 */
class DestinationOutcomesReportService
{
    public static function canView(User $user): bool
    {
        if (! $user->active || AccountLifecycle::blocked($user)) {
            return false;
        }

        return LearningAccess::manager($user)
            || CentreManagerAccess::policy($user) !== null
            || StaffDuties::has($user, 'careers_adviser');
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public static function build(User $viewer, array $filters = []): array
    {
        abort_unless(self::canView($viewer), 403);

        if (! Schema::hasTable('post_completion_access') || ! Schema::hasTable('destination_survey_stages')) {
            return [
                'filters' => $filters,
                'cohorts' => ['completer' => self::emptyCohort(), 'early_leaver' => self::emptyCohort()],
                'options' => ['programmes' => collect(), 'groups' => collect(), 'employers' => collect(), 'years' => []],
            ];
        }

        $policy = LearningAccess::manager($viewer) ? null : CentreManagerAccess::policy($viewer);
        $allowedGroupIds = $policy && ! ($policy['administrator'] ?? false) ? ($policy['groups'] ?? []) : null;

        $apprenticesQuery = Apprentice::with(['programmeRecord', 'groupRecord', 'employerRecord']);
        if ($allowedGroupIds !== null) {
            $apprenticesQuery->whereIn('tutor_group_id', $allowedGroupIds);
        } elseif (! LearningAccess::manager($viewer) && $policy === null && StaffDuties::has($viewer, 'careers_adviser')) {
            $apprenticesQuery->where('careers_adviser_id', $viewer->id);
        }

        if (! empty($filters['programme_id'])) {
            $apprenticesQuery->where('programme_id', (int) $filters['programme_id']);
        }
        if (! empty($filters['tutor_group_id'])) {
            $apprenticesQuery->where('tutor_group_id', (int) $filters['tutor_group_id']);
        }
        if (! empty($filters['employer_id'])) {
            $apprenticesQuery->where('employer_id', (int) $filters['employer_id']);
        }

        $scopedApprentices = $apprenticesQuery->orderBy('id')->get()->keyBy('id');
        $scopedIds = $scopedApprentices->keys()->all();

        $accessRows = $scopedIds !== []
            ? PostCompletionAccess::whereIn('apprentice_id', $scopedIds)->get()->keyBy('apprentice_id')
            : collect();

        if (! empty($filters['exit_year'])) {
            $targetYear = (int) $filters['exit_year'];
            $accessRows = $accessRows->filter(
                fn (PostCompletionAccess $a) => (int) $a->confirmed_exit_date->year === $targetYear
            );
        }

        $filteredApprenticeIds = $accessRows->keys()->all();
        $stageFilter = in_array($filters['stage'] ?? 'all', array_keys(DestinationSurveyService::STAGES), true)
            ? (string) $filters['stage']
            : 'all';

        $stagesQuery = $filteredApprenticeIds !== []
            ? DestinationSurveyStage::whereIn('apprentice_id', $filteredApprenticeIds)->orderBy('id')
            : DestinationSurveyStage::whereRaw('1 = 0');

        if ($stageFilter !== 'all') {
            $stagesQuery->where('stage', $stageFilter);
        }
        $stages = $stagesQuery->get();

        // Always load all stages per apprentice for linked longitudinal sustained outcomes.
        $allStagesByApprentice = $filteredApprenticeIds !== []
            ? DestinationSurveyStage::whereIn('apprentice_id', $filteredApprenticeIds)->orderBy('due_date')->get()->groupBy('apprentice_id')
            : collect();

        $applySuppression = ! array_key_exists('suppress', $filters) || (bool) $filters['suppress'];

        $cohorts = [
            DestinationSurveyService::OUTCOME_COMPLETER => self::summariseCohort(
                $accessRows->where('outcome_group', DestinationSurveyService::OUTCOME_COMPLETER),
                $stages->where('outcome_group', DestinationSurveyService::OUTCOME_COMPLETER),
                $allStagesByApprentice,
                $scopedApprentices,
                $applySuppression
            ),
            DestinationSurveyService::OUTCOME_EARLY_LEAVER => self::summariseCohort(
                $accessRows->where('outcome_group', DestinationSurveyService::OUTCOME_EARLY_LEAVER),
                $stages->where('outcome_group', DestinationSurveyService::OUTCOME_EARLY_LEAVER),
                $allStagesByApprentice,
                $scopedApprentices,
                $applySuppression
            ),
        ];

        $years = PostCompletionAccess::query()
            ->get(['confirmed_exit_date'])
            ->map(fn ($r) => (int) $r->confirmed_exit_date->year)
            ->unique()
            ->sortDesc()
            ->values()
            ->all();

        return [
            'filters' => [
                'programme_id' => $filters['programme_id'] ?? '',
                'tutor_group_id' => $filters['tutor_group_id'] ?? '',
                'employer_id' => $filters['employer_id'] ?? '',
                'exit_year' => $filters['exit_year'] ?? '',
                'stage' => $stageFilter,
            ],
            'cohorts' => $cohorts,
            'options' => [
                'programmes' => Programme::orderBy('name')->get(['id', 'name']),
                'groups' => TutorGroup::orderBy('name')->get(['id', 'name']),
                'employers' => Employer::orderBy('name')->get(['id', 'name']),
                'years' => $years,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function summariseCohort($accessCollection, $stageCollection, $allStagesByApprentice, $apprentices, bool $applySuppression): array
    {
        $eligible = $accessCollection->count();
        $contacted = $stageCollection->filter(fn (DestinationSurveyStage $s) => $s->sent_at !== null || in_array($s->status, ['sent', 'reminded', 'responded', 'declined'], true))->count();
        $delivered = $stageCollection->where('delivery_state', 'delivered')->count();
        $respondedRows = $stageCollection->where('status', 'responded');
        $responded = $respondedRows->count();
        $withheld = $respondedRows->where('prefer_not_to_say', true)->count();
        $declined = $stageCollection->whereIn('status', ['declined', 'opted_out'])->count();
        $unknown = max(0, $contacted - $responded - $declined);
        $rate = $contacted > 0 ? round(($responded / $contacted) * 100, 1) : null;

        $activityCounts = [
            'Working for apprenticeship employer' => $respondedRows->where('main_activity', 'same')->count(),
            'Working for different employer' => $respondedRows->where('main_activity', 'new')->count(),
            'Self-employed' => $respondedRows->where('main_activity', 'self')->count(),
            'Higher-level apprenticeship progression' => $respondedRows->where('main_activity', 'higher')->count(),
            'Other education or training' => $respondedRows->where('main_activity', 'study')->count(),
            'Looking for work (unemployment)' => $respondedRows->where('main_activity', 'seeking')->count(),
            'Something else' => $respondedRows->where('main_activity', 'other')->count(),
            'Prefer not to say (withheld)' => $withheld,
        ];

        $employedTotal = $respondedRows->whereIn('main_activity', DestinationSurveyService::WORK_ACTIVITIES)->count();
        $motorIndustryTotal = $respondedRows->where('in_motor_industry', true)->count();
        $promotedTotal = $respondedRows->where('promoted', true)->count();

        // Sustained outcomes across linked dated responses (>= 2 responded stages for same learner)
        $linkedLearners = 0;
        $sustainedPositive = 0;
        $sustainedMotor = 0;
        foreach ($accessCollection as $access) {
            $learnerResponses = ($allStagesByApprentice->get($access->apprentice_id) ?? collect())
                ->where('status', 'responded')
                ->sortBy('due_date')
                ->values();
            if ($learnerResponses->count() >= 2) {
                $linkedLearners++;
                $latest = $learnerResponses->last();
                if ($latest && in_array($latest->main_activity, ['same', 'new', 'self', 'higher', 'study'], true)) {
                    $sustainedPositive++;
                }
                if ($latest && $latest->in_motor_industry === true) {
                    $sustainedMotor++;
                }
            }
        }

        // Sub-breakdowns (programme, centre/group, employer, exit_year)
        $byProgramme = [];
        $byCentre = [];
        $byEmployer = [];
        $byYear = [];
        foreach ($accessCollection as $access) {
            $app = $apprentices->get($access->apprentice_id);
            $progName = $app?->programmeLabel() ?: 'Unknown programme';
            $centreName = $app?->groupLabel() ?: 'Unknown group';
            $empName = $app?->employerLabel() ?: 'Unknown employer';
            $yearName = (string) $access->confirmed_exit_date->year;

            foreach ([
                ['bucket' => &$byProgramme, 'key' => $progName],
                ['bucket' => &$byCentre, 'key' => $centreName],
                ['bucket' => &$byEmployer, 'key' => $empName],
                ['bucket' => &$byYear, 'key' => $yearName],
            ] as $spec) {
                $k = $spec['key'];
                if (! isset($spec['bucket'][$k])) {
                    $spec['bucket'][$k] = ['eligible' => 0, 'responded' => 0, 'employed' => 0, 'unemployed' => 0];
                }
            }
            $byProgramme[$progName]['eligible']++;
            $byCentre[$centreName]['eligible']++;
            $byEmployer[$empName]['eligible']++;
            $byYear[$yearName]['eligible']++;

            $latestStage = ($allStagesByApprentice->get($access->apprentice_id) ?? collect())->where('status', 'responded')->last();
            if ($latestStage) {
                $isEmployed = in_array($latestStage->main_activity, DestinationSurveyService::WORK_ACTIVITIES, true) ? 1 : 0;
                $isUnemployed = $latestStage->main_activity === 'seeking' ? 1 : 0;
                foreach ([&$byProgramme[$progName], &$byCentre[$centreName], &$byEmployer[$empName], &$byYear[$yearName]] as &$row) {
                    $row['responded']++;
                    $row['employed'] += $isEmployed;
                    $row['unemployed'] += $isUnemployed;
                }
                unset($row);
            }
        }

        $suppressedBreakdown = $applySuppression
            ? TrusteeReportBuilder::suppressBreakdown($activityCounts, TrusteeReportBuilder::SUPPRESSION_THRESHOLD)
            : TrusteeReportBuilder::suppressBreakdown($activityCounts, 1);

        $perStage = [];
        foreach (array_keys(DestinationSurveyService::STAGES) as $stageKey) {
            $slice = $stageCollection->where('stage', $stageKey);
            $sContacted = $slice->filter(fn (DestinationSurveyStage $s) => $s->sent_at !== null || in_array($s->status, ['sent', 'reminded', 'responded', 'declined'], true))->count();
            $sResponded = $slice->where('status', 'responded')->count();
            $perStage[$stageKey] = [
                'label' => DestinationSurveyService::STAGES[$stageKey],
                'contacted' => $sContacted,
                'responded' => $sResponded,
                'withheld' => $slice->where('status', 'responded')->where('prefer_not_to_say', true)->count(),
                'declined' => $slice->whereIn('status', ['declined', 'opted_out'])->count(),
                'unknown' => max(0, $sContacted - $sResponded - $slice->whereIn('status', ['declined', 'opted_out'])->count()),
                'response_rate' => $sContacted > 0 ? round(($sResponded / $sContacted) * 100, 1) : null,
            ];
        }

        return [
            'eligible' => $eligible,
            'contacted' => $contacted,
            'delivered' => $delivered,
            'responded' => $responded,
            'withheld' => $withheld,
            'declined' => $declined,
            'unknown' => $unknown,
            'response_rate' => $rate,
            'response_rate_label' => $contacted > 0 ? "{$responded} of {$contacted} contacted ({$rate}%)" : '0 contacted',
            'eligible_denominator_label' => "{$responded} of {$eligible} eligible learners",
            'employed_total' => $employedTotal,
            'motor_industry_total' => $motorIndustryTotal,
            'promoted_total' => $promotedTotal,
            'unemployed_total' => $activityCounts['Looking for work (unemployment)'],
            'raw_activities' => $activityCounts,
            'suppressed_breakdown' => $suppressedBreakdown,
            'sustained' => [
                'linked_learners' => $linkedLearners,
                'positive_count' => $sustainedPositive,
                'motor_industry_count' => $sustainedMotor,
            ],
            'per_stage' => $perStage,
            'breakdowns' => [
                'programme' => $byProgramme,
                'centre' => $byCentre,
                'employer' => $byEmployer,
                'exit_year' => $byYear,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function emptyCohort(): array
    {
        return self::summariseCohort(collect(), collect(), collect(), collect(), true);
    }
}
