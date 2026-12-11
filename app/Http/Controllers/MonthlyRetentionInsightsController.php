<?php

namespace App\Http\Controllers;

use App\Models\RetentionPreventionAction;
use App\Models\User;
use App\Support\CentreManagerAccess;
use App\Support\LeaverDestinations;
use App\Support\MonthlyRetentionInsights;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
            'tab' => ['nullable', Rule::in(['overview', 'reasons', 'rol'])],
            'export' => ['nullable', Rule::in(['csv'])],
        ]);

        $report = MonthlyRetentionInsights::build(
            $request->user(),
            $data['month'] ?? null,
            $data['compare'] ?? null,
            isset($data['programme_id']) ? (int) $data['programme_id'] : null,
            isset($data['group_id']) ? (int) $data['group_id'] : null,
            $data['scope'] ?? 'live',
        );

        if (($data['export'] ?? null) === 'csv') {
            return $this->exportCsv($request->user(), $report);
        }

        $tab = $data['tab'] ?? 'overview';
        $owners = User::where('active', true)
            ->whereIn('role', ['admin', 'ceo', 'manager', 'tutor', 'inclusion_lead'])
            ->orderBy('name')
            ->get(['id', 'name', 'role']);

        return response()
            ->view('retention.monthly-insights', [
                'report' => $report,
                'tab' => $tab,
                'owners' => $owners,
                'primaryReasons' => MonthlyRetentionInsights::PRIMARY_REASONS,
                'subReasons' => MonthlyRetentionInsights::SUB_REASONS,
                'contributingFactors' => MonthlyRetentionInsights::CONTRIBUTING_FACTORS,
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

    private function exportCsv(User $actor, array $report)
    {
        $filename = 'GTA-Monthly-Retention-Insights-'.$report['selected_month'].'.csv';

        return response()->streamDownload(function () use ($report): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Section', 'Measure / Category', $report['compare_label'], $report['selected_label'], 'Change', 'Scope', 'Captured UTC'], ',', '"', '');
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
                fputcsv($out, array_map([LeaverDestinations::class, 'csvCell'], [...$row, $scope, $cap]), ',', '"', '');
            }
            foreach ($report['reasons'] as $r) {
                fputcsv($out, array_map([LeaverDestinations::class, 'csvCell'], ['Primary reason', $r['label'], $r['previous'], $r['current'], $r['delta'], $scope, $cap]), ',', '"', '');
            }
            foreach ($report['factors'] as $f) {
                fputcsv($out, array_map([LeaverDestinations::class, 'csvCell'], ['Contributing factor (separate)', $f['label'], $f['previous'], $f['current'], $f['delta'], $scope, $cap]), ',', '"', '');
            }
            fputcsv($out, array_map([LeaverDestinations::class, 'csvCell'], ['RoL pre-exit coverage (aggregate)', 'Flagged >= '.$report['rol_threshold'].'% ('.$report['rol_rule_version'].')', $c['rol_coverage']['flagged'], $s['rol_coverage']['flagged'], $s['rol_coverage']['flagged'] - $c['rol_coverage']['flagged'], $scope, $cap]), ',', '"', '');
            fputcsv($out, array_map([LeaverDestinations::class, 'csvCell'], ['RoL pre-exit coverage (aggregate)', 'Assessed below threshold', $c['rol_coverage']['below_threshold'], $s['rol_coverage']['below_threshold'], $s['rol_coverage']['below_threshold'] - $c['rol_coverage']['below_threshold'], $scope, $cap]), ',', '"', '');
            fputcsv($out, array_map([LeaverDestinations::class, 'csvCell'], ['RoL pre-exit coverage (aggregate)', 'No pre-exit score in '.$report['rol_window_days'].'-day window', $c['rol_coverage']['no_score'], $s['rol_coverage']['no_score'], $s['rol_coverage']['no_score'] - $c['rol_coverage']['no_score'], $scope, $cap]), ',', '"', '');
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv',
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
