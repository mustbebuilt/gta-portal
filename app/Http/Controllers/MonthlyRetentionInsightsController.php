<?php

namespace App\Http\Controllers;

use App\Models\HistoricalRetentionImport;
use App\Models\HistoricalRetentionObservation;
use App\Models\RetentionPreventionAction;
use App\Models\User;
use App\Support\CentreManagerAccess;
use App\Support\LearningAccess;
use App\Support\LeaverDestinations;
use App\Support\MonthlyRetentionInsights;
use App\Support\Patch07ExtendedInsights;
use App\Support\SpreadsheetSafeExport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class MonthlyRetentionInsightsController extends Controller
{
    public function index(Request $request)
    {
        abort_unless(MonthlyRetentionInsights::allowed($request->user()), 403);

        $data = $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'compare' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'programme_id' => ['nullable', 'integer', 'min:1'],
            'group_id' => ['nullable', 'integer', 'min:1'],
            'scope' => ['nullable', Rule::in(['live', 'fictional'])],
            'tab' => ['nullable', Rule::in(['overview', 'reasons', 'rol', 'context', 'signals', 'progress', 'import'])],
            'progress_status' => ['nullable', Rule::in(['on_track', 'behind_plan', 'on_break', 'unavailable'])],
            'export' => ['nullable', Rule::in(['csv'])],
        ]);

        $tab = $data['tab'] ?? 'overview';
        if ($tab === 'import') {
            abort_unless(LearningAccess::manager($request->user()), 403);
        }

        $report = MonthlyRetentionInsights::build(
            $request->user(),
            $data['month'] ?? null,
            $data['compare'] ?? null,
            isset($data['programme_id']) ? (int) $data['programme_id'] : null,
            isset($data['group_id']) ? (int) $data['group_id'] : null,
            $data['scope'] ?? 'live',
        );

        $apprentices = $report['_apprentices'];
        $outcomes = $report['_outcomes'];
        $concerns = $report['_concerns'];
        $actionsByApprentice = $report['_actions'];

        if (($data['export'] ?? null) === 'csv') {
            $contextData = Patch07ExtendedInsights::learnerContext($apprentices, $outcomes, $concerns, $report['selected_month'], $report['compare_month']);
            $progressData = Patch07ExtendedInsights::apprenticeProgress($apprentices, $outcomes, $report['selected_month'], $data['progress_status'] ?? null);

            return $this->exportCsv($request->user(), $report, $contextData, $progressData);
        }

        $extra = [
            'lastEmployers' => $tab === 'reasons'
                ? Patch07ExtendedInsights::lastEmployerBreakdown($apprentices, $outcomes, $report['selected_month'], $report['compare_month'])
                : [],
            'learnerContext' => $tab === 'context'
                ? Patch07ExtendedInsights::learnerContext($apprentices, $outcomes, $concerns, $report['selected_month'], $report['compare_month'])
                : null,
            'progressSignals' => $tab === 'signals'
                ? Patch07ExtendedInsights::progressSignals($apprentices, $outcomes, $concerns, $actionsByApprentice, $report['selected_month'], $report['compare_month'])
                : null,
            'apprenticeProgress' => $tab === 'progress'
                ? Patch07ExtendedInsights::apprenticeProgress($apprentices, $outcomes, $report['selected_month'], $data['progress_status'] ?? null)
                : null,
            'progressStatusFilter' => $data['progress_status'] ?? null,
            'imports' => ($tab === 'import' && Schema::hasTable('historical_retention_imports'))
                ? HistoricalRetentionImport::with('creator')->orderByDesc('created_at')->limit(20)->get()
                : collect(),
            'modelTrial' => $tab === 'import'
                ? Patch07ExtendedInsights::historicalModelTrial()
                : null,
        ];

        $owners = User::where('active', true)
            ->whereIn('role', ['admin', 'ceo', 'manager', 'tutor', 'inclusion_lead'])
            ->orderBy('name')
            ->get(['id', 'name', 'role']);

        return response()
            ->view('retention.monthly-insights', [
                'report' => $report,
                'tab' => $tab,
                'owners' => $owners,
                'canImport' => LearningAccess::manager($request->user()),
                'primaryReasons' => MonthlyRetentionInsights::PRIMARY_REASONS,
                'subReasons' => MonthlyRetentionInsights::SUB_REASONS,
                'contributingFactors' => MonthlyRetentionInsights::CONTRIBUTING_FACTORS,
                ...$extra,
            ])
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function storeAction(Request $request): RedirectResponse
    {
        $policy = CentreManagerAccess::policy($request->user());
        abort_unless($policy !== null, 403);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'what_will_change' => ['required', 'string', 'max:3000'],
            'primary_reason' => ['required', Rule::in(array_keys(MonthlyRetentionInsights::PRIMARY_REASONS))],
            'sub_reason' => ['nullable', 'string', 'max:80'],
            'contributing_factor' => ['nullable', Rule::in(array_keys(MonthlyRetentionInsights::CONTRIBUTING_FACTORS))],
            'baseline_month' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'baseline_compare_month' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'scope_programme_id' => ['nullable', 'integer', 'min:1'],
            'scope_group_id' => ['nullable', 'integer', 'min:1'],
            'scope_label' => ['required', 'string', 'max:200'],
            'owner_id' => ['required', 'integer', Rule::exists('users', 'id')->where('active', true)],
            'due_date' => ['required', 'date_format:Y-m-d'],
            'review_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:due_date'],
            'success_criterion' => ['required', 'string', 'max:2000'],
        ]);

        if (! $policy['administrator']) {
            $allowedGroups = $policy['groups'] ?? [];
            $targetGroup = isset($data['scope_group_id']) ? (int) $data['scope_group_id'] : null;
            if ($targetGroup === null || ! in_array($targetGroup, $allowedGroups, true)) {
                abort(403, 'Prevention actions must stay within your authorised group scope.');
            }
        }

        RetentionPreventionAction::create([
            ...$data,
            'delivery_status' => 'Planned',
            'created_by' => $request->user()->id,
            'version' => 1,
            'history' => [[
                'event' => 'created',
                'by' => $request->user()->id,
                'at' => now()->utc()->toIso8601String(),
            ]],
        ]);

        return back()->with('status', 'Prevention action for future apprentices recorded.');
    }

    public function updateAction(Request $request, RetentionPreventionAction $action): RedirectResponse
    {
        $policy = CentreManagerAccess::policy($request->user());
        abort_unless($policy !== null, 403);
        if (! $policy['administrator'] && ($action->scope_group_id === null || ! in_array($action->scope_group_id, $policy['groups'] ?? [], true))) {
            abort(403);
        }

        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'delivery_status' => ['required', Rule::in(RetentionPreventionAction::DELIVERY_STATUSES)],
            'review_decision' => ['nullable', Rule::in(RetentionPreventionAction::REVIEW_DECISIONS)],
            'review_result' => ['nullable', 'string', 'max:3000'],
            'review_evidence' => ['nullable', 'string', 'max:3000'],
        ]);

        DB::transaction(function () use ($request, $action, $data): void {
            $locked = RetentionPreventionAction::whereKey($action->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->version !== (int) $data['version'], 409, 'This prevention action changed. Reload before saving.');

            $locked->delivery_status = $data['delivery_status'];
            if ($data['delivery_status'] === 'Completed' && $locked->completed_at === null) {
                $locked->completed_at = now()->utc();
            }
            if (! empty($data['review_decision'])) {
                $locked->review_decision = $data['review_decision'];
                $locked->review_result = $data['review_result'] ?? $locked->review_result;
                $locked->review_evidence = $data['review_evidence'] ?? $locked->review_evidence;
                $locked->reviewed_at = now()->utc();
                $locked->reviewed_by = $request->user()->id;
            }
            $locked->version++;
            $locked->history = [...($locked->history ?? []), [
                'event' => 'updated',
                'delivery_status' => $locked->delivery_status,
                'review_decision' => $locked->review_decision,
                'by' => $request->user()->id,
                'at' => now()->utc()->toIso8601String(),
            ]];
            $locked->save();
        });

        return back()->with('status', 'Prevention action updated.');
    }

    public function uploadImport(Request $request): RedirectResponse
    {
        abort_unless(LearningAccess::manager($request->user()), 403);

        $data = $request->validate([
            'source_reference' => ['required', 'string', 'max:200'],
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'max:10240'],
        ]);

        $file = $request->file('file');
        $ext = $file->getClientOriginalExtension();
        $rows = Patch07ExtendedInsights::parseSpreadsheet($file->getRealPath(), $ext);
        $sha = hash_file('sha256', $file->getRealPath());

        $result = Patch07ExtendedInsights::applyHistoricalBatch(
            $request->user(),
            trim($data['source_reference']),
            $file->getClientOriginalName(),
            $sha,
            $rows,
        );

        $c = $result['counts'];

        return to_route('retention.monthly-insights', ['tab' => 'import'])
            ->with('status', "Historical batch {$result['batch']->batch_uuid} processed: {$c['ready']} matched/applied, {$c['unchanged']} unchanged, {$c['duplicate']} duplicate, {$c['conflicting']} staged conflicts, {$c['unmatched']} unmatched, {$c['aggregate']} aggregate baselines, {$c['invalid']} invalid.");
    }

    public function reverseImport(Request $request, HistoricalRetentionImport $import): RedirectResponse
    {
        abort_unless(LearningAccess::manager($request->user()), 403);

        DB::transaction(function () use ($request, $import): void {
            $locked = HistoricalRetentionImport::whereKey($import->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'reversed') {
                return;
            }
            HistoricalRetentionObservation::where('import_id', $locked->id)->update(['status' => 'reversed']);
            $locked->status = 'reversed';
            $locked->reversed_by = $request->user()->id;
            $locked->reversed_at = now()->utc();
            $locked->save();
        });

        return to_route('retention.monthly-insights', ['tab' => 'import'])
            ->with('status', 'Historical import batch reversed. Live records and saved packs remain unchanged.');
    }

    public function exampleCsv(Request $request)
    {
        abort_unless(LearningAccess::manager($request->user()), 403);

        return response()->streamDownload(function (): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'episode_reference', 'observation_type', 'effective_date', 'evidence_available_date',
                'outcome_status', 'programme', 'employment_status', 'employment_loss_date',
                'support_marker_flag', 'age_band', 'imd_decile', 'primary_reason', 'sub_reason',
                'last_employer_ref', 'last_employer_name', 'pre_exit_score', 'early_leavers', 'denominator',
            ], ',', '"', '');
            fputcsv($out, [
                'GTA-E2E-20261208-AUTO-01', 'episode_outcome', '2026-11-15', '2026-11-01',
                'Withdrawn', 'Autocare Level 2', 'unemployed', '2026-10-20',
                'yes', '16-18', '2', 'workplace_release', 'missed_day_release',
                '', 'BWFictional Garage', '22', '', '',
            ], ',', '"', '');
            fputcsv($out, [
                'AGG-2026-10', 'aggregate_baseline', '2026-10-31', '2026-11-01',
                '', 'All programmes', '', '', '', '', '', '', '', '', '', '', '3', '80',
            ], ',', '"', '');
            fclose($out);
        }, 'GTA-Historical-Retention-Import-Example.csv', [
            'Content-Type' => 'text/csv',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function exportCsv(User $actor, array $report, array $contextData, array $progressData = [])
    {
        $filename = 'GTA-Monthly-Retention-Insights-'.$report['selected_month'].'.csv';

        return SpreadsheetSafeExport::csvDownload($filename, function ($out) use ($report, $contextData, $progressData): void {
            fputcsv($out, SpreadsheetSafeExport::row(['Section', 'Measure / Category', $report['compare_label'], $report['selected_label'], 'Change', 'Scope', 'Captured UTC']), ',', '"', '');
            $s = $report['selected'];
            $c = $report['compare'];
            $d = $report['deltas'];
            $scope = $report['scope_label'];
            $cap = $report['captured_at'];

            $summaryRows = [
                ['Summary', 'Opening active eligible cohort', $c['opening_active'], $s['opening_active'], $s['opening_active'] - $c['opening_active']],
                ['Summary', 'Verified early leavers in month', $c['early_leavers'], $s['early_leavers'], $d['early_leavers']],
                ['Summary', 'Early leavers from opening active cohort', $c['opening_cohort_exits'], $s['opening_cohort_exits'], $d['opening_cohort_exits']],
                ['Summary', 'Same-month starters who withdrew', $c['same_month_starter_exits'], $s['same_month_starter_exits'], $s['same_month_starter_exits'] - $c['same_month_starter_exits']],
                ['Summary', 'Opening-cohort early-leaver rate % (internal)', $c['opening_cohort_rate'] ?? 'Unavailable', $s['opening_cohort_rate'] ?? 'Unavailable', $d['rate_pp'] !== null ? $d['rate_pp'].' pp' : 'Unavailable'],
                ['Summary', 'New or returning to Retention Register', $c['new_retention'], $s['new_retention'], $d['new_retention']],
                ['Summary', 'Open Retention caseload at month-end', $c['open_caseload'], $s['open_caseload'], $d['open_caseload']],
                ['Summary', 'Overdue Retention actions at month-end', $c['overdue_actions'], $s['overdue_actions'], $d['overdue_actions']],
                ['Summary', 'Distinct apprentices with overdue Retention actions', $c['overdue_apprentices'], $s['overdue_apprentices'], $d['overdue_apprentices']],
            ];
            foreach ($summaryRows as $row) {
                fputcsv($out, SpreadsheetSafeExport::row([...$row, $scope, $cap]), ',', '"', '');
            }
            foreach ($report['reasons'] as $r) {
                fputcsv($out, SpreadsheetSafeExport::row(['Primary reason', $r['label'], $r['previous'], $r['current'], $r['delta'], $scope, $cap]), ',', '"', '');
            }
            foreach ($report['factors'] as $f) {
                fputcsv($out, SpreadsheetSafeExport::row(['Contributing factor (separate)', $f['label'], $f['previous'], $f['current'], $f['delta'], $scope, $cap]), ',', '"', '');
            }
            foreach (Patch07ExtendedInsights::EMPLOYMENT_STATUSES as $k => $lbl) {
                $prev = $contextData['compare']['emp'][$k] ?? 0;
                $curr = $contextData['selected']['emp'][$k] ?? 0;
                fputcsv($out, SpreadsheetSafeExport::row(['Learner context · Employment', $lbl, $prev, $curr, $curr - $prev, $scope, $cap]), ',', '"', '');
            }
            foreach (Patch07ExtendedInsights::AGE_BANDS as $k => $lbl) {
                $prev = $contextData['compare']['age'][$k] ?? 0;
                $curr = $contextData['selected']['age'][$k] ?? 0;
                fputcsv($out, SpreadsheetSafeExport::row(['Learner context · Age band', $lbl, $prev, $curr, $curr - $prev, $scope, $cap]), ',', '"', '');
            }
            foreach (Patch07ExtendedInsights::IMD_BANDS as $k => $lbl) {
                $prev = $contextData['compare']['imd'][$k] ?? 0;
                $curr = $contextData['selected']['imd'][$k] ?? 0;
                fputcsv($out, SpreadsheetSafeExport::row(['Learner context · IMD 2025', $lbl, $prev, $curr, $curr - $prev, $scope, $cap]), ',', '"', '');
            }
            fputcsv($out, SpreadsheetSafeExport::row(['RoL pre-exit coverage (aggregate)', 'Flagged >= '.$report['rol_threshold'].'% ('.$report['rol_rule_version'].')', $c['rol_coverage']['flagged'], $s['rol_coverage']['flagged'], $s['rol_coverage']['flagged'] - $c['rol_coverage']['flagged'], $scope, $cap]), ',', '"', '');
            fputcsv($out, SpreadsheetSafeExport::row(['RoL pre-exit coverage (aggregate)', 'Assessed below threshold', $c['rol_coverage']['below_threshold'], $s['rol_coverage']['below_threshold'], $s['rol_coverage']['below_threshold'] - $c['rol_coverage']['below_threshold'], $scope, $cap]), ',', '"', '');
            fputcsv($out, SpreadsheetSafeExport::row(['RoL pre-exit coverage (aggregate)', 'No pre-exit score in '.$report['rol_window_days'].'-day window', $c['rol_coverage']['no_score'], $s['rol_coverage']['no_score'], $s['rol_coverage']['no_score'] - $c['rol_coverage']['no_score'], $scope, $cap]), ',', '"', '');

            if (! empty($progressData['rows'])) {
                fputcsv($out, SpreadsheetSafeExport::row(['Apprentice progress (month-end '.$report['selected_month'].')', 'Reference', 'Programme', 'Confirmed OTJ hours', 'Planned due OTJ hours', 'Planned stage', 'Overall status']), ',', '"', '');
                foreach ($progressData['rows'] as $row) {
                    fputcsv($out, SpreadsheetSafeExport::row([
                        'Apprentice progress',
                        $row['reference'],
                        $row['programme'],
                        $row['confirmed_hours'],
                        $row['planned_due_hours'] ?? 'Unavailable',
                        $row['planned_stage'],
                        ucfirst(str_replace('_', ' ', (string) ($row['status'] ?? ''))),
                    ]), ',', '"', '');
                }
            }
        });
    }
}
