<?php

namespace App\Http\Controllers;

use App\Models\Apprentice;
use App\Models\CaseStudy;
use App\Models\LearningTask;
use App\Models\ProgrammeOutcome;
use App\Models\Qualification;
use App\Models\SmartAction;
use App\Models\SupportConcern;
use App\Models\SupportPlan;
use App\Models\TrainingTopic;
use App\Models\TutorGroup;
use App\Support\AttendanceLedger;
use App\Support\JourneyEvents;
use App\Support\LearningAccess as Access;
use App\Support\MarkingReminders;
use App\Support\PortalPdf;
use App\Support\Workday83;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(Request $r): View
    {
        abort_unless(in_array($r->user()->role,['admin','ceo','tutor','apprentice'],true),403);
        $r->validate(['group'=>['nullable','integer','min:1'],'apprentice'=>['nullable','integer','min:1']]);
        $data=$this->data($r,false);
        $filter = $r->query('priority', 'all');
        $type = $r->query('work_type', 'all');
        $page = $r->query('priority_page', '1');
        $types = Workday83::types($r->user());
        abort_unless(is_string($filter) && isset(Workday83::STATUSES[$filter]), 422, 'Choose a recognised work status.');
        abort_unless(is_string($type) && isset($types[$type]), 422, 'Choose a recognised work type.');
        abort_unless((is_string($page) || is_int($page)) && ctype_digit((string)$page) && (int)$page>=1 && (int)$page<=1000000,422,'Choose a valid work-list page.');
        // One bounded read-only frame: per-apprentice review, programme and link reads load once for the whole scope.
        return \App\Support\ReportRead85::run($data['apprentices'], fn () => $this->indexView($r, $data, $filter, $type, $page, $types));
    }

    private function indexView(Request $r, array $data, string $filter, string $type, $page, array $types): View
    {
        $reviewSummary=$r->user()->role==='apprentice'?null:\App\Support\ReviewFollowup::for($r->user(),$data['apprentices']);
        $registerSummary=null;
        if($r->user()->role!=='apprentice'){
            $registerAccess=\App\Support\RegisterFollowup::visible($r->user(), hydrateMarks: false);
            if(!$r->filled('group') || $registerAccess['groups']->contains('id',(int)$r->query('group'))){
                $visibleRegisters=$registerAccess['sessions'];
                if($r->filled('group')){$visibleRegisters=$visibleRegisters->where('tutor_group_id',(int)$r->query('group'));}
                if($r->filled('apprentice')){$visibleRegisters=$visibleRegisters->filter(fn($s)=>in_array((int)$r->query('apprentice'),\App\Support\RegisterFollowup::roster($s)['ids'],true));}
                $registerSummary=\App\Support\RegisterFollowup::for($visibleRegisters, $registerAccess['marksBySession']);
            }
        }
        $training=\App\Support\DashboardPriorities::for($r->user(),$data['apprentices'],$data['tasks'],$data['actions']);
        $priorities = Workday83::combine($r->user(), $training['rows'], $reviewSummary, $registerSummary);
        $typed = $type === 'all' ? $priorities['rows'] : $priorities['rows']->where('kind', $type);
        $workCounts = Workday83::counts($typed);
        $filtered = $filter === 'all' ? $typed : $typed->where('bucket', $filter);
        $filtered = $filtered->values();
        $page = min((int) $page, max(1, (int) ceil($filtered->count() / 15)));
        $workScope = Workday83::scope([...$r->query(), 'priority_page'=>$page], $r->user());
        $list = new \Illuminate\Pagination\LengthAwarePaginator($filtered->forPage($page, 15), $filtered->count(), 15, $page,
            ['path'=>$r->url(), 'query'=>\Illuminate\Support\Arr::except($workScope, ['priority_page']), 'pageName'=>'priority_page']);
        $weeklyReminderCount = in_array($r->user()->role, ['tutor', 'apprentice'], true)
            ? \App\Support\WeeklyRetention::currentReminderCount($r->user(), $data['apprentices']->pluck('id')->all())
            : 0;
        $staffOverview = null;
        if (MarkingReminders::allowed($r->user())) {
            $staffOverview = [
                'recent' => $data['tasks']->where('status', 'Awaiting marking')
                    ->filter(fn (LearningTask $task) => ! MarkingReminders::dateCheck($task))
                    ->sortByDesc('submitted_at')->take(5),
                'approvedCases' => CaseStudy::where('status', 'Approved')
                    ->when(! $data['manager'], fn ($query) => $query->where('author_id', $r->user()->id))
                    ->count(),
            ];
        }

        return view('dashboard.index',$data+['priorities'=>$priorities,'priorityFilter'=>$filter,'priorityList'=>$list,'reviewSummary'=>$reviewSummary,'registerSummary'=>$registerSummary,'weeklyReminderCount'=>$weeklyReminderCount,
            'workType'=>$type, 'workTypes'=>$types, 'workCounts'=>$workCounts, 'workScope'=>$workScope, 'staffOverview'=>$staffOverview]);
    }

    public function report(Request $r): View
    {
        $data = $this->data($r, true, false);
        $data['reviewCycles'] = \App\Support\SignedReviews::cyclesSummaryByApprentice($data['apprentices']->pluck('id')->all());

        return view('dashboard.report', $data);
    }

    public function pdf(Request $r): Response
    {
        return PortalPdf::response('pdf.operational', $this->data($r, true, false), 'GTA-Operational-Report-'.today()->format('Y-m-d'));
    }

    public function inspection(Request $r): View
    {
        abort_unless(Access::manager($r->user()), 403);

        return view('dashboard.inspection', [
            'apprentices' => Apprentice::count(),
            'concerns' => SupportConcern::where('status', '!=', 'Closed')->count(),
            'plans' => SupportPlan::where('status', 'Active')->count(),
            'tasks' => LearningTask::count(),
            'topics' => TrainingTopic::count(),
            'qualifications' => Qualification::count(),
            'outcomeRecords' => ProgrammeOutcome::count(),
            'achieved' => Qualification::whereIn('status', ['Achieved', 'Already held'])->count(),
            'cases' => CaseStudy::where('status', 'Approved')->get()->filter(fn ($c) => $c->currentApprovedCopy()),
            'missingSources' => \App\Support\InspectionEvidenceAudit::missingSources(),
        ]);
    }

    public function inspectionFieldAudit(Request $r): View
    {
        abort_unless(Access::manager($r->user()), 403);

        return view('dashboard.inspection-field-audit', [
            'audit' => \App\Support\InspectionEvidenceAudit::fieldTrace(),
        ]);
    }

    public function journey(Request $r, Apprentice $apprentice): Response
    {
        abort_unless(\App\Support\JourneyOverview::allowed($r->user(), $apprentice), 403);
        if (\Illuminate\Support\Facades\Gate::forUser($r->user())->allows('view', $apprentice)) {
            \App\Support\RecentPortalRecords::recordApprentice($r, $apprentice);
        }

        $html = \App\Support\ReportRead85::run(collect([$apprentice]), function () use ($r, $apprentice): string {
            return view('dashboard.journey', ['apprentice' => $apprentice] + \App\Support\JourneyOverview::for($r->user(), $apprentice))->render();
        });

        return response($html)->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    private function data(Request $r, bool $includeAttendance = true, bool $allTasks = true): array
    {
        abort_unless(in_array($r->user()->role, ['admin', 'ceo', 'tutor', 'apprentice'], true), 403);
        $visible = Apprentice::visibleTo($r->user())->with(['groupRecord', 'tutor', 'programmeRecord', 'employerRecord'])->orderBy('last_name')->get();
        $groups = TutorGroup::whereIn('id', $visible->pluck('tutor_group_id')->filter())->orderBy('name')->get();
        $scope = $visible;
        if ($r->filled('group')) {
            $scope = $scope->where('tutor_group_id', (int) $r->query('group'));
        }
        if ($r->filled('apprentice')) {
            $a = $scope->firstWhere('id', (int) $r->query('apprentice'));
            abort_unless($a, 404);
            $scope = collect([$a]);
        }
        $ids = $scope->pluck('id');
        $scopeById = $scope->keyBy('id');
        $taskChart = null;
        if ($allTasks) {
            $taskChartCounts = ['Approved' => 0, 'Awaiting marking' => 0, 'Referred' => 0, 'Draft / other' => 0, 'Source needs checking' => 0];
            if ($ids->isEmpty()) {
                $totalTasksCount = 0;
                $approvedTasksCount = 0;
                $tasks = collect();
                $waitingTasks = collect();
            } else {
                // Aggregate counts from the covering index without reading template JSON blobs.
                $aggRows = \Illuminate\Support\Facades\DB::table('learning_tasks')
                    ->whereIn('apprentice_id', $ids)
                    ->selectRaw("status, COALESCE(template_kind, 'source-pending') as kind, COUNT(*) as total")
                    ->groupBy('status', 'kind')
                    ->get();
                $totalTasksCount = 0;
                $approvedTasksCount = 0;
                foreach ($aggRows as $agg) {
                    $count = (int) $agg->total;
                    $totalTasksCount += $count;
                    if ($agg->status === 'Approved') {
                        $approvedTasksCount += $count;
                    }
                    $bucket = $agg->kind === 'source-pending'
                        ? 'Source needs checking'
                        : (array_key_exists($agg->status, $taskChartCounts) ? $agg->status : 'Draft / other');
                    $taskChartCounts[$bucket] += $count;
                }

                $today = today()->toDateString();
                // Dashboard needs actionable tasks and decision metadata only, not Approved or future Draft rows or template JSON blobs.
                // This projection is used only for read responses; task forms and writes fetch their original records.
                $tasks = LearningTask::whereIn('apprentice_id', $ids)
                    ->where(function ($q) use ($today): void {
                        $q->whereIn('status', ['Awaiting marking', 'Referred', 'Source required'])
                            ->orWhereNull('template_kind')
                            ->orWhere('template_kind', 'source-pending')
                            ->orWhere(fn ($q2) => $q2->where('status', 'Draft')
                                ->where(fn ($q3) => $q3->whereNull('due_date')->orWhereDate('due_date', '<=', $today)));
                    })
                    ->get(['id', 'apprentice_id', 'reference', 'block', 'title', 'theme', 'status', 'due_date', 'submitted_at', 'template_kind', 'template_catalogue_id']);
                foreach ($tasks as $task) {
                    $attributes = $task->getAttributes();
                    $attributes['template'] = json_encode(['kind' => $task->template_kind ?? 'source-pending', 'catalogueId' => $task->template_catalogue_id ?? 'autocare'], JSON_THROW_ON_ERROR);
                    unset($attributes['template_kind'], $attributes['template_catalogue_id']);
                    $task->setRawAttributes($attributes, true);
                    if ($person = $scopeById->get($task->apprentice_id)) {
                        $task->setRelation('apprentice', $person);
                    }
                }
                $waitingTasks = $tasks->where('status', 'Awaiting marking');
            }
            $taskChart = \App\Support\PortalVisuals::tasksFromCounts($taskChartCounts);
        } else {
            $statusCounts = $ids->isEmpty()
                ? collect()
                : \Illuminate\Support\Facades\DB::table('learning_tasks')
                    ->whereIn('apprentice_id', $ids)
                    ->selectRaw('status, COUNT(*) as total')
                    ->groupBy('status')
                    ->pluck('total', 'status');
            $totalTasksCount = (int) $statusCounts->sum();
            $approvedTasksCount = (int) ($statusCounts['Approved'] ?? 0);
            $tasks = $ids->isEmpty()
                ? collect()
                : LearningTask::whereIn('apprentice_id', $ids)
                    ->where('status', 'Awaiting marking')
                    ->get(['id', 'apprentice_id', 'reference', 'block', 'title', 'theme', 'status', 'due_date', 'submitted_at']);
            foreach ($tasks as $task) {
                if ($person = $scopeById->get($task->apprentice_id)) {
                    $task->setRelation('apprentice', $person);
                }
            }
            $waitingTasks = $tasks;
        }
        $topics = TrainingTopic::whereIn('apprentice_id', $ids)->get([
            'id', 'apprentice_id', 'subject', 'level', 'topic', 'area',
            'status', 'evidence_stage', 'planned_hours', 'completion_date', 'version',
        ]);
        $qualifications = Qualification::whereIn('apprentice_id', $ids)->get();
        $actions = SmartAction::with([
            'task' => fn ($q) => $q->select('id', 'apprentice_id', 'reference', 'block', 'title', 'status', 'due_date', 'submitted_at'),
        ])->whereIn('apprentice_id', $ids)->get();
        foreach ($actions as $action) {
            if ($person = $scopeById->get($action->apprentice_id)) {
                $action->setRelation('apprentice', $person);
            }
        }
        $metrics = ['apprentices' => $scope->count(), 'approved' => $approvedTasksCount, 'tasks' => $totalTasksCount, 'awaiting' => $waitingTasks->count(), 'overdue_marking' => $waitingTasks->filter(fn ($t) => $t->markingOverdue())->count(), 'marking_date_checks' => $waitingTasks->filter(fn ($t) => ! $t->submitted_at || $t->submitted_at->gt(now()))->count(), 'overdue_actions' => $actions->filter(fn ($a) => $a->overdue())->count(), 'qualifications_achieved' => $qualifications->filter(fn ($q) => $q->achieved())->count(), 'qualifications_overdue' => $qualifications->filter(fn ($q) => $q->position() === 'Overdue')->count(), 'qualification_date_checks' => $qualifications->filter(fn ($q) => $q->position() === 'Date check')->count()];

        $tutorMarking = [];
        if ($r->user()->role !== 'apprentice') {
            $waitingByApprentice = $waitingTasks->groupBy('apprentice_id');
            foreach ($scope->groupBy(fn ($a) => $a->tutor_id ?? 'unassigned') as $key => $people) {
                $waiting = $people->flatMap(fn ($p) => $waitingByApprentice->get($p->id, collect()));
                $overdue = $waiting->filter(fn ($t) => $t->markingOverdue());
                $checks = $waiting->filter(fn ($t) => ! $t->submitted_at || $t->submitted_at->gt(now()))->count();
                $tutorMarking[] = ['name' => $people->first()->tutor?->name ?? 'Main tutor not assigned', 'caseload' => $people->count(), 'waiting' => $waiting->count(), 'overdue' => $overdue->count(), 'checks' => $checks, 'oldest' => $waiting->whereNotNull('submitted_at')->min('submitted_at')?->format('d M Y H:i'), 'waiting_percent' => $waiting->count() && ! $checks ? round(100 * $overdue->count() / $waiting->count(), 1) : null, 'affected_apprentices' => $overdue->pluck('apprentice_id')->unique()->count()];
            }
        }

        return ['tutorMarking' => $tutorMarking, 'attendanceLedger' => $includeAttendance?AttendanceLedger::forIds($ids->all()):null, 'outcomeContexts' => Access::manager($r->user()) ? ProgrammeOutcome::whereIn('apprentice_id', $ids)->get()->keyBy('apprentice_id') : collect(), 'apprentices' => $scope, 'apprenticesById' => $scopeById, 'visible' => $visible, 'groups' => $groups, 'metrics' => $metrics, 'tasks' => $tasks, 'taskChart' => $taskChart, 'topics' => $topics, 'qualifications' => $qualifications, 'actions' => $actions, 'manager' => Access::manager($r->user())];
    }
}
