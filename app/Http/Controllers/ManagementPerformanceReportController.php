<?php

namespace App\Http\Controllers;

use App\Models\ManagementReportCommentary;
use App\Models\SavedReportFilter;
use App\Models\User;
use App\Support\LearningAccess;
use App\Support\ManagementPerformanceReportService;
use App\Support\PortalPdf;
use App\Support\ReportTargetsService;
use App\Support\SpreadsheetSafeExport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ManagementPerformanceReportController extends Controller
{
    public function index(Request $request)
    {
        $report = ManagementPerformanceReportService::build($request->user(), $request->query());

        return response()
            ->view('reports.performance', compact('report'))
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function export(Request $request, string $format)
    {
        $report = ManagementPerformanceReportService::build($request->user(), $request->query());
        $slug = 'GTA-Management-Performance-'.$report['filters']['from'].'-to-'.$report['filters']['to'];

        if ($format === 'pdf') {
            return PortalPdf::response('pdf.management-performance', compact('report'), $slug);
        }

        $filterSummary = $report['active_filter_labels'] !== []
            ? implode('; ', $report['active_filter_labels'])
            : 'All authorised records (no extra sub-filters)';

        if ($format === 'excel') {
            $summaryRows = self::summaryExportRows($report);
            $detailRows = self::detailExportRows($report);
            $xml = SpreadsheetSafeExport::excelXml(
                $report['branding'].' — '.$report['title'],
                [
                    'Period: '.$report['period'],
                    'Filters: '.$filterSummary,
                    'Scope: '.$report['auth']['scope_label'],
                    'Total records: '.$report['overall_totals']['overall_count'],
                ],
                [
                    [
                        'name' => 'Headline & Commentary',
                        'headers' => ['Area', 'Metric / Status', 'Target', 'Evaluation / Notes', 'Commentary Reason', 'Action & Owner', 'Expected Improvement'],
                        'rows' => $summaryRows,
                    ],
                    [
                        'name' => 'Apprentice Records',
                        'headers' => ['Reference', 'Apprentice', 'Centre / Group', 'Programme', 'Tutor', 'Employer', 'Status', 'BRAG', 'Risk', 'Attendance %', 'Attended', 'Expected', 'Unmarked', 'OTJ Recorded h', 'OTJ Due h', 'Awaiting Marking', 'Overdue Marking', 'Review Due'],
                        'rows' => $detailRows,
                    ],
                ]
            );

            return response($xml, 200, [
                'Content-Type' => 'application/vnd.ms-excel; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$slug.'.xls"',
                'Cache-Control' => 'no-store, private',
                'Referrer-Policy' => 'no-referrer',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return SpreadsheetSafeExport::csvDownload($slug.'.csv', function ($out) use ($report, $filterSummary): void {
            fputcsv($out, SpreadsheetSafeExport::row(['Report', $report['branding'].' — '.$report['title']]), ',', '"', '');
            fputcsv($out, SpreadsheetSafeExport::row(['Period', $report['period'], 'Filters', $filterSummary, 'Generated', $report['generated_at'], 'Total records', $report['overall_totals']['overall_count']]), ',', '"', '');
            fputcsv($out, SpreadsheetSafeExport::row(['Area', 'Metric / Status', 'Target', 'Evaluation / Notes', 'Commentary Reason', 'Action & Owner', 'Expected Improvement']), ',', '"', '');
            foreach (self::summaryExportRows($report) as $summaryRow) {
                fputcsv($out, SpreadsheetSafeExport::row($summaryRow), ',', '"', '');
            }
            fputcsv($out, [], ',', '"', '');
            fputcsv($out, SpreadsheetSafeExport::row(['Reference', 'Apprentice', 'Centre / Group', 'Programme', 'Tutor', 'Employer', 'Status', 'BRAG', 'Risk', 'Attendance %', 'Attended', 'Expected', 'Unmarked', 'OTJ Recorded h', 'OTJ Due h', 'Awaiting Marking', 'Overdue Marking', 'Review Due']), ',', '"', '');
            foreach (self::detailExportRows($report) as $detailRow) {
                fputcsv($out, SpreadsheetSafeExport::row($detailRow), ',', '"', '');
            }
        });
    }

    public function updateTarget(Request $request): RedirectResponse
    {
        abort_unless(LearningAccess::manager($request->user()), 403);

        $data = $request->validate([
            'metric_key' => ['required', Rule::in(array_keys(ReportTargetsService::DEFAULTS))],
            'target_value' => ['required', 'numeric', 'min:0', 'max:100'],
            'amber_floor' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        ReportTargetsService::update(
            $request->user(),
            $data['metric_key'],
            (float) $data['target_value'],
            isset($data['amber_floor']) ? (float) $data['amber_floor'] : null,
            $data['reason']
        );

        return back()->with('status', 'Reporting target updated and logged.');
    }

    public function storeFavourite(Request $request): RedirectResponse
    {
        ManagementPerformanceReportService::authorise($request->user());

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'group' => ['nullable', 'integer', 'min:1'],
            'programme' => ['nullable', 'string', 'max:180'],
            'tutor' => ['nullable', 'integer', 'min:1'],
            'employer' => ['nullable', 'integer', 'min:1'],
            'apprentice' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::in(['Active', 'Break in learning', 'Completed', 'Withdrawn', 'Transferred', 'Unknown'])],
            'brag' => ['nullable', Rule::in(['Blue', 'Green', 'Amber', 'Red', 'Grey', 'Unknown'])],
            'risk' => ['nullable', Rule::in(['High', 'Medium', 'Low', 'Not scored'])],
        ]);

        $scoped = ManagementPerformanceReportService::validateAndScopeFilters($request->user(), $data);
        unset($scoped['page']);

        SavedReportFilter::create([
            'user_id' => $request->user()->id,
            'report_key' => 'management_performance',
            'name' => trim($data['name']),
            'filters' => $scoped,
        ]);

        return back()->with('status', 'Favourite report filter saved.');
    }

    public function applyFavourite(Request $request, SavedReportFilter $favourite): RedirectResponse
    {
        abort_unless($favourite->user_id === $request->user()->id, 403);
        $scoped = ManagementPerformanceReportService::validateAndScopeFilters($request->user(), $favourite->filters ?? []);

        return to_route('management-performance.index', array_filter($scoped, fn ($v) => $v !== null && $v !== ''));
    }

    public function destroyFavourite(Request $request, SavedReportFilter $favourite): RedirectResponse
    {
        abort_unless($favourite->user_id === $request->user()->id, 403);
        $favourite->delete();

        return back()->with('status', 'Saved favourite filter removed.');
    }

    public function storeCommentary(Request $request): RedirectResponse
    {
        abort_unless(LearningAccess::manager($request->user()), 403);

        $data = $request->validate([
            'management_pack_id' => ['nullable', 'integer', 'exists:management_packs,id'],
            'period_key' => ['required', 'string', 'max:32'],
            'area_key' => ['required', Rule::in(array_keys(ManagementPerformanceReportService::AREAS))],
            'reason_for_change' => ['required', 'string', 'max:3000'],
            'action_text' => ['required', 'string', 'max:3000'],
            'owner_id' => ['required', 'integer', 'exists:users,id'],
            'expected_improvement_date' => ['required', 'date_format:Y-m-d'],
        ]);

        $owner = User::whereKey((int) $data['owner_id'])->firstOrFail();

        DB::transaction(function () use ($request, $data, $owner): void {
            $existing = ManagementReportCommentary::query()
                ->when(
                    empty($data['management_pack_id']),
                    fn ($q) => $q->whereNull('management_pack_id')->where('period_key', $data['period_key']),
                    fn ($q) => $q->where('management_pack_id', (int) $data['management_pack_id'])
                )
                ->where('area_key', $data['area_key'])
                ->lockForUpdate()
                ->first();

            $comment = $existing ?? new ManagementReportCommentary([
                'management_pack_id' => $data['management_pack_id'] ?? null,
                'period_key' => $data['period_key'],
                'area_key' => $data['area_key'],
                'version' => 0,
                'history' => [],
            ]);

            $comment->reason_for_change = trim($data['reason_for_change']);
            $comment->action_text = trim($data['action_text']);
            $comment->owner_id = $owner->id;
            $comment->expected_improvement_date = $data['expected_improvement_date'];
            $comment->recorded_by = $request->user()->id;
            $comment->version++;
            $comment->history = [
                ...($comment->history ?? []),
                [
                    'event' => $existing ? 'updated' : 'created',
                    'by' => $request->user()->id,
                    'owner_id' => $owner->id,
                    'expected_improvement_date' => $data['expected_improvement_date'],
                    'at' => now()->utc()->toIso8601String(),
                ],
            ];
            $comment->save();
        });

        return back()->with('status', 'Management commentary saved.');
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<int, array<int, mixed>>
     */
    private static function summaryExportRows(array $report): array
    {
        $rows = [];
        $areas = $report['areas'];
        $targets = $report['targets'];

        foreach ($areas as $key => $area) {
            $comment = $area['commentary'] ?? null;
            $reason = $comment['reason_for_change'] ?? '';
            $actionOwner = $comment ? $comment['action_text'].' (Owner: '.$comment['owner_name'].')' : '';
            $expectedDate = $comment['expected_improvement_date'] ?? '';

            $metricText = match ($key) {
                'apprentices' => $area['summary'],
                'attendance' => $area['display'].' · '.$area['note'],
                'progress' => 'On track: '.($area['on_track_percent'] !== null ? $area['on_track_percent'].'%' : 'Unknown').' · OTJ behind >= '.($targets['otj_behind_plan_flag']['target'] ?? 10).'%: '.$area['otj_behind_count'],
                'achievement' => 'Achievers: '.$area['achievers_count'].', Early leavers: '.$area['early_leavers_count'],
                'support_retention' => 'Active support plans: '.$area['active_support_plans'].', Open concerns: '.$area['open_concerns'],
                'quality_delivery' => $area['marking_subset_note'].'; Reviews on time: '.($area['reviews_on_time_percent'] !== null ? $area['reviews_on_time_percent'].'%' : 'Withheld / Unknown').' ('.($area['reviews_denominator_note'] ?? ('Known: '.$area['reviews_known'])).'); Registers unmarked: '.$area['registers_unmarked'],
                default => '',
            };

            $targetText = match ($key) {
                'attendance' => $targets['attendance_rate']['target'].'%',
                'progress' => $targets['apprentices_on_track']['target'].'%',
                'quality_delivery' => 'Reviews '.$targets['reviews_on_time']['target'].'% / Marking 7d '.$targets['marking_within_7_days']['target'].'% / Registers '.$targets['registers_on_time']['target'].'%',
                default => '—',
            };

            $evalText = match ($key) {
                'attendance' => $area['eval']['label'],
                'progress' => $area['eval']['label'].' (Blue '.$area['brag_counts']['Blue'].', Green '.$area['brag_counts']['Green'].', Amber '.$area['brag_counts']['Amber'].', Red '.$area['brag_counts']['Red'].', Grey '.($area['brag_counts']['Grey'] ?? 0).')',
                'achievement' => $area['note'],
                'support_retention' => $area['note'],
                'quality_delivery' => 'Distinct workload items: '.$area['distinct_workload_items'].' (overdue subset not double-counted)',
                default => 'Active cohort breakdown',
            };

            $rows[] = [
                $area['title'],
                $metricText,
                $targetText,
                $evalText,
                $reason,
                $actionOwner,
                $expectedDate,
            ];
        }

        if (isset($report['wave7_measures'])) {
            $w7 = $report['wave7_measures'];
            $mv = $w7['movement'];
            $st = $w7['stretch'];
            $epa = $w7['epa_outcomes'];
            $rows[] = [
                'BRAG movement & milestones',
                'Improved: '.$mv['improved'].', Unchanged: '.$mv['unchanged'].', Declined: '.$mv['declined'].', Preserved Blue milestones: '.$mv['preserved_blue_milestones'],
                '—',
                'Tracked across Tutor, programme, group/centre, and employer dimensions',
                '',
                '',
                '',
            ];
            $rows[] = [
                'Stretch & challenge participation',
                'Offered: '.$st['offered'].', Accepted: '.$st['accepted'].', Declined: '.$st['declined'].', Submitted: '.$st['submitted'].', Completed: '.$st['completed'],
                '—',
                'Green apprentices without stretch offer: '.$st['green_without_offer'].' of '.$st['green_total'],
                '',
                '',
                '',
            ];
            $rows[] = [
                'Subsequent EPA outcomes (separate)',
                'Recorded EPA/achievement outcomes: '.$epa['total_recorded'],
                '—',
                $epa['disclaimer'],
                '',
                '',
                '',
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<int, array<int, mixed>>
     */
    private static function detailExportRows(array $report): array
    {
        $rows = [];
        foreach ($report['all_rows'] as $r) {
            $rows[] = [
                $r['reference'],
                $r['name'],
                $r['group'],
                $r['programme'],
                $r['tutor'],
                $r['employer'],
                $r['status'],
                $r['brag'],
                $r['risk'],
                $r['attendance_percent'] ?? ($r['attendance_expected'] + $r['attendance_unmarked'] === 0 ? 'No scheduled sessions' : 'Withheld'),
                $r['attendance_attended'],
                $r['attendance_expected'],
                $r['attendance_unmarked'],
                $r['otj_recorded_hours'],
                $r['otj_due_hours'] ?? 'Unavailable',
                $r['tasks_awaiting'],
                $r['tasks_overdue'],
                $r['review_due'] ?? 'Not recorded',
            ];
        }

        return $rows;
    }
}
