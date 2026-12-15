<?php

namespace App\Support;

use App\Models\Apprentice;
use App\Models\ProgrammeOutcome;
use App\Models\Qualification;
use App\Models\SmartAction;
use App\Models\TrainingTopic;
use App\Models\TutorGroup;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PortalVisualReport
{
    private static function restrictedCentrePolicy(User $u): ?array
    {
        if (in_array($u->role, ['admin', 'ceo', 'apprentice'], true)) {
            return null;
        }

        $policy = CentreManagerAccess::policy($u);

        return ($policy !== null && ! $policy['administrator']
            && (in_array('attendance', $policy['areas'], true) || in_array('training', $policy['areas'], true)))
            ? $policy
            : null;
    }

    public static function allowed(User $u): bool
    {
        if (! $u->active) {
            return false;
        }
        if (in_array($u->role, ['admin', 'ceo', 'tutor', 'apprentice'], true)) {
            return true;
        }

        return self::restrictedCentrePolicy($u) !== null;
    }

    public static function scopedQuery(User $u): Builder
    {
        $policy = self::restrictedCentrePolicy($u);
        if ($policy !== null) {
            return Apprentice::query()->whereIn('tutor_group_id', $policy['groups']);
        }

        return Apprentice::visibleTo($u);
    }

    public static function capture(Request $r, bool $exportAll = false): array
    {
        $u = PortalActions::actor($r->user());
        abort_unless(self::allowed($u), 403);
        $policy = self::restrictedCentrePolicy($u);
        if ($u->role === 'apprentice') {
            abort_unless(ApprenticeExperience::profile($u), 409, 'Ask GTA to check your single linked apprentice profile.');
        }

        $data = $r->validate([
            'group' => ['nullable', 'integer', 'min:1'],
            'apprentice' => ['nullable', 'integer', 'min:1'],
            'reference' => ['nullable', 'string', 'max:40'],
            'from' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'to' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $from = $data['from'] ?? today()->subWeeks(11)->startOfWeek()->toDateString();
        $to = $data['to'] ?? today()->toDateString();
        abort_unless($from <= $to && Carbon::parse($from)->diffInDays(Carbon::parse($to)) <= 366, 422, 'Choose an attendance interval of up to one year.');

        if ($policy !== null && ! empty($data['group']) && ! $policy['administrator'] && ! in_array((int) $data['group'], $policy['groups'], true)) {
            abort(403);
        }

        $baseScope = self::scopedQuery($u);
        $scope = (clone $baseScope)
            ->when($data['group'] ?? null, fn (Builder $q, $id) => $q->where('tutor_group_id', $id))
            ->when($data['apprentice'] ?? null, fn (Builder $q, $id) => $q->whereKey($id));

        if (! empty($data['reference'])) {
            $reference = strtoupper(trim($data['reference']));
            $person = (clone $scope)->where('reference', $reference)->first(['id']);
            if (! $person && $policy !== null && Apprentice::where('reference', $reference)->exists()) {
                abort(403);
            }
            abort_unless($person, 422, 'No matching apprentice was found in this selection. Check the reference and tutor group.');
            $scope->whereKey($person->id);
            $data['apprentice'] = $person->id;
        }
        if ($data['apprentice'] ?? null) {
            $existsInScope = (clone $scope)->exists();
            if (! $existsInScope && $policy !== null && Apprentice::whereKey((int) $data['apprentice'])->exists()) {
                abort(403);
            }
            abort_unless($existsInScope, 404);
        }

        $groups = $u->role === 'apprentice'
            ? collect()
            : TutorGroup::query()
                ->whereIn('id', (clone $baseScope)->whereNotNull('tutor_group_id')->select('tutor_group_id'))
                ->orderBy('name')
                ->get(['id', 'name']);

        // Compute totals and charts across the ENTIRE authorised selection, and paginate only the detail rows.
        $allPeople = (clone $scope)->with('programmeRecord')->orderBy('last_name')->orderBy('id')->get();
        $count = $allPeople->count();
        $requestedPage = isset($data['page']) ? (int) $data['page'] : null;
        $perPage = 200;
        $totalPages = max(1, (int) ceil($count / $perPage));
        $page = min($requestedPage ?? 1, $totalPages);
        $pagePeople = $exportAll
            ? $allPeople
            : $allPeople->slice(($page - 1) * $perPage, $perPage)->values();
        $showingFrom = $count === 0 ? 0 : (($exportAll ? 0 : ($page - 1) * $perPage) + 1);
        $showingTo = $count === 0 ? 0 : ($showingFrom + $pagePeople->count() - 1);

        $allIds = $allPeople->pluck('id')->all();
        $pageIds = $pagePeople->pluck('id')->all();
        $pageIdLookup = array_flip($pageIds);

        $report = [];

        ReportRead85::run($allPeople, function () use (
            $u,
            $policy,
            $allPeople,
            $allIds,
            $pagePeople,
            $pageIds,
            $pageIdLookup,
            $exportAll,
            $count,
            $page,
            $totalPages,
            $perPage,
            $requestedPage,
            $showingFrom,
            $showingTo,
            $groups,
            $data,
            $from,
            $to,
            &$report
        ): void {
            $taskCountsByApprentice = [];
            $taskChartCounts = ['Approved' => 0, 'Awaiting marking' => 0, 'Referred' => 0, 'Draft / other' => 0, 'Source needs checking' => 0];
            if ($allIds !== []) {
                $aggRows = DB::table('learning_tasks')
                    ->whereIn('apprentice_id', $allIds)
                    ->selectRaw("apprentice_id, status, COALESCE(template_kind, 'source-pending') as kind, COUNT(*) as total")
                    ->groupBy('apprentice_id', 'status', 'kind')
                    ->get();
                foreach ($aggRows as $agg) {
                    $aid = (int) $agg->apprentice_id;
                    $cnt = (int) $agg->total;
                    $bucket = $agg->kind === 'source-pending'
                        ? 'Source needs checking'
                        : (array_key_exists($agg->status, $taskChartCounts) ? $agg->status : 'Draft / other');
                    $taskChartCounts[$bucket] += $cnt;
                    $taskCountsByApprentice[$aid] ??= ['total' => 0, 'approved' => 0];
                    $taskCountsByApprentice[$aid]['total'] += $cnt;
                    if ($bucket === 'Approved') {
                        $taskCountsByApprentice[$aid]['approved'] += $cnt;
                    }
                }
            }

            $topics = $allIds === [] ? collect() : TrainingTopic::whereIn('apprentice_id', $allIds)->get(['id', 'subject', 'status', 'planned_hours']);
            $ledger = AttendanceLedger::reportPeriod($allIds, $from, $to);
            $charts = [PortalVisuals::tasksFromCounts($taskChartCounts), PortalVisuals::topics($topics)];

            $programmes = [];
            $allAttendanceRows = [];
            $pageAttendanceRows = [];
            $allDetails = [];
            $pageDetails = [];

            foreach ($allPeople as $a) {
                $p = $a->programmeLabel() ?? 'Programme not recorded';
                $programmes[$p] = ($programmes[$p] ?? 0) + 1;
                $rows = $ledger[$a->id]['rows'] ?? [];
                foreach ($rows as $row) {
                    $allAttendanceRows[] = $row;
                    if (isset($pageIdLookup[$a->id])) {
                        $pageAttendanceRows[] = $row;
                    }
                }
                $attendance = $ledger === null ? null : AttendanceMath::report($rows);
                $position = OtjPosition::forApprentice($a);
                $otj = $position['summary'];
                $headline = OtjPosition::headline($position);
                $cycle = SignedReviews::cycle($a);
                $taskCounts = $taskCountsByApprentice[$a->id] ?? ['total' => 0, 'approved' => 0];

                $detailRow = [
                    'id' => $a->id,
                    'reference' => $a->reference,
                    'name' => $a->first_name.' '.$a->last_name,
                    'programme' => $p,
                    'tasks' => $taskCounts['total'],
                    'approved' => $taskCounts['approved'],
                    'attendance' => $attendance,
                    'recorded_hours' => $headline['recorded_hours'],
                    'target_hours' => $headline['target_hours'],
                    'planned_due_hours' => $otj['planned_due_hours'],
                    'progressive_expected_hours' => $headline['expected_hours'],
                    'progressive_gap_hours' => $headline['gap_hours'],
                    'otj_pending' => $otj['pending_sources'],
                    'otj_checks' => $otj['invalid_sources'],
                    'review_due' => $cycle['next_due'],
                ];
                $allDetails[] = $detailRow;
                if (isset($pageIdLookup[$a->id])) {
                    $pageDetails[] = $detailRow;
                }
            }

            $otjFollowup = [];
            if ($u->role !== 'apprentice' && $allDetails !== []) {
                $open = SmartAction::whereIn('apprentice_id', $allIds)
                    ->where('relevance', SmartAction::OTJ_CATCHUP)
                    ->where('status', '!=', 'Completed')
                    ->orderBy('due_date')
                    ->orderBy('id')
                    ->get(['id', 'apprentice_id', 'owner', 'due_date'])
                    ->groupBy('apprentice_id');
                foreach ($allDetails as $row) {
                    $action = $open->get($row['id'])?->first();
                    if (($row['progressive_gap_hours'] ?? 0) > 0 || $action) {
                        $row['catchup'] = $action ? ['id' => $action->id, 'owner' => $action->owner, 'due' => $action->due_date?->toDateString()] : null;
                        $otjFollowup[] = $row;
                    }
                }
                usort($otjFollowup, fn ($a, $b) => ($b['progressive_gap_hours'] ?? 0) <=> ($a['progressive_gap_hours'] ?? 0));
            }

            ksort($programmes);
            $charts[] = [
                'key' => 'programmes',
                'title' => 'Apprentices by programme',
                'type' => 'bars',
                'unit' => 'apprentices',
                'note' => 'Current selected scope. Programme labels reflect source records; non-automotive programmes are retained. Charts group entries after the first 13; the exact table lists every programme.',
                'rows' => PortalVisuals::rows($programmes),
            ];

            $weekly = [];
            $week = Carbon::parse($from)->startOfWeek();
            $end = Carbon::parse($to);
            while ($week->lte($end)) {
                $start = max($from, $week->toDateString());
                $finish = min($to, $week->copy()->endOfWeek()->toDateString());
                $rows = array_values(array_filter($allAttendanceRows, fn ($row) => $row['date'] >= $start && $row['date'] <= $finish));
                $a = $ledger === null ? null : AttendanceMath::report($rows);
                $weekly[] = [
                    'label' => $week->format('d M'),
                    'value' => isset($a['percent']) ? round($a['percent'], 1) : null,
                    'from' => $start,
                    'to' => $finish,
                    'attended' => $a['attended'] ?? null,
                    'expected' => $a['expected'] ?? null,
                    'unmarked' => $a['unmarked'] ?? null,
                ];
                $week->addWeek();
            }

            $charts[] = [
                'key' => 'attendance-trend',
                'title' => 'Weekly apprentice-session attendance',
                'type' => 'line',
                'max' => 100,
                'unit' => '% of expected apprentice-session records',
                'note' => 'Completed sessions with saved registers in the selected attendance period across the entire authorised selection. Aggregate attended / expected, not an average of individual percentages. Missing marks or no expected records give Unknown and a break in the line.',
                'rows' => $weekly,
            ];

            if (count($allDetails) === 1) {
                $a = $allDetails[0];
                $charts[] = [
                    'key' => 'otj',
                    'title' => 'Recorded main-aim training and approved plan',
                    'type' => 'bars',
                    'unit' => 'hours',
                    'note' => 'Current loaded source records, separate from the attendance date filter. Recorded hours, approved target and planned hours in blocks already ended are different measures. No daily interpolation or historical completeness is inferred. Maths/English topic hours are not added.',
                    'rows' => [
                        ['label' => 'Recorded loaded-source hours', 'value' => $a['recorded_hours']],
                        ['label' => 'Current approved total target', 'value' => $a['target_hours']],
                        ['label' => 'Approved blocks ended to date', 'value' => $a['planned_due_hours']],
                    ],
                ];
            }

            $outcomes = $allIds === [] ? collect() : ProgrammeOutcome::whereIn('apprentice_id', $allIds)->get(['apprentice_id', 'context'])->keyBy('apprentice_id');
            $charts = [...ReportComparisons::charts(collect($allDetails), $outcomes), ...$charts];

            $qualIds = $exportAll ? $allIds : $pageIds;
            $peopleById = ($exportAll ? $allPeople : $pagePeople)->keyBy('id');
            $quals = $qualIds === []
                ? []
                : Qualification::whereIn('apprentice_id', $qualIds)->get()->map(fn ($q) => [
                    'reference' => $peopleById->get($q->apprentice_id)?->reference,
                    'subject' => $q->subject,
                    'title' => $q->title,
                    'status' => $q->status,
                    'result' => $q->result ?? 'Not recorded',
                ])->values()->all();

            $overallAttendance = $ledger === null ? null : AttendanceMath::report($allAttendanceRows);
            $pageAttendance = $ledger === null ? null : AttendanceMath::report($pageAttendanceRows);

            $title = match (true) {
                $u->role === 'apprentice' => 'My report',
                $policy !== null => 'Centre attendance and visual report',
                LearningAccess::manager($u) => 'Full portal report',
                default => 'My caseload report',
            };
            $scopeLabel = match (true) {
                $u->role === 'apprentice' => 'Your linked apprentice record',
                $policy !== null => 'Selected authorised centre scope',
                LearningAccess::manager($u) => 'Selected authorised management scope',
                default => 'Current assigned main-tutor scope',
            };

            $report = [
                'attendance_total' => $overallAttendance,
                'page_attendance_total' => $pageAttendance,
                'attendance_blocked' => $ledger === null,
                'title' => $title,
                'captured_at' => now()->toIso8601String(),
                'scope_label' => $scopeLabel,
                'filters' => [
                    'group' => $data['group'] ?? null,
                    'apprentice' => $data['apprentice'] ?? null,
                    'reference' => $data['reference'] ?? null,
                    'from' => $from,
                    'to' => $to,
                    'page' => $requestedPage,
                ],
                'groups' => $groups,
                'attendance_from' => $from,
                'attendance_to' => $to,
                'record_count' => $count,
                'page_record_count' => count($pageDetails),
                'overall_totals' => [
                    'apprentices' => $count,
                    'attendance' => $overallAttendance,
                    'otj_pending_apprentices' => collect($allDetails)->where('otj_pending', '>', 0)->count(),
                    'otj_checks_apprentices' => collect($allDetails)->where('otj_checks', '>', 0)->count(),
                ],
                'page_totals' => [
                    'apprentices' => count($pageDetails),
                    'showing_from' => $showingFrom,
                    'showing_to' => $showingTo,
                    'attendance' => $pageAttendance,
                ],
                'pagination' => [
                    'overall_count' => $count,
                    'page_count' => count($pageDetails),
                    'current_page' => $page,
                    'last_page' => $totalPages,
                    'per_page' => $perPage,
                    'showing_from' => $showingFrom,
                    'showing_to' => $showingTo,
                ],
                'charts' => $charts,
                'details' => $pageDetails,
                'otj_followup' => $otjFollowup,
                'qualifications' => $quals,
                'attendance_weekly' => $weekly,
                'definitions' => [
                    'Task decisions are current allocated records. Source-pending content is separate; task approval is not full apprenticeship or KSB achievement.',
                    'Attendance uses the existing portal rules: O/T attended; A/H/S/W missed; C/B/E excluded; missing/unknown marks prevent a final percentage. Cancelled sessions are excluded. The unit is an apprentice-session record, not a unique apprentice.',
                    'Maths/English positive-hour topic completion and qualification results are separate; topic hours are not added to main-aim OTJ.',
                    'OTJ uses the existing confirmed session, approved extra-training and checked historical ledger. Missing sources and approved-plan gaps remain visible. The attendance date filter does not reconstruct past OTJ plans.',
                    'Review dates are checked-cycle due references, not booked appointments. No official QAR, compliance score, staff efficiency or sample threshold is inferred.',
                    'Current task/topic/plan/outcome context is captured now. Only the attendance trend uses the stated period. Tables provide exact values; unknown is not zero.',
                ],
            ];
        });

        return $report;
    }
}
