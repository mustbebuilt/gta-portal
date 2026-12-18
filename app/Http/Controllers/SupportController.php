<?php

namespace App\Http\Controllers;

use App\Models\Apprentice;
use App\Models\RolReviewAction;
use App\Models\RolScore;
use App\Models\SupportConcern;
use App\Models\SupportMarkerSchedule71;
use App\Models\SupportSharedAction71;
use App\Models\SupportPlan;
use App\Models\SupportReferral;
use App\Models\SupportWeeklyMeetingEntry;
use App\Models\TeachingInstruction;
use App\Models\TrainingSession;
use App\Models\User;
use App\Support\AttendanceSupportHandoff;
use App\Support\EmployerAttendance;
use App\Support\ExecutiveAccess;
use App\Support\LearningAccess as Access;
use App\Support\MarkerHistory;
use App\Support\PortalPdf;
use App\Support\PrivateEvidence;
use App\Support\RetentionFollowupSignals;
use App\Support\RiskOfLeaving;
use App\Support\SpreadsheetSafeExport;
use App\Support\SupportAccess;
use App\Support\SupportCaseHistoryService;
use App\Support\SupportFollowup;
use App\Support\SupportRegister71;
use App\Support\SupportRegisterArea;
use App\Support\SupportReviewLimits;
use App\Support\SupportWeeklyMeetingService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SupportController extends Controller
{
    public const MARKER_WITHOUT_REASON = 'Marker added to the Support and Retention Register.';

    public const REFERRAL_TYPES = [
        'attendance_engagement' => 'Attendance & engagement',
        'learning_barrier' => 'Learning or assessment barrier',
        'workplace_issue' => 'Workplace or employer issue',
        'wellbeing_pastoral' => 'Wellbeing or pastoral concern',
        'otj_progress' => 'OTJ hours or progress gap',
        'other' => 'Other concern',
    ];

    public const URGENCY_LEVELS = [
        'standard' => 'Standard',
        'soon' => 'Soon (this week)',
        'urgent' => 'Urgent',
    ];

    private const PRIVATE_CACHE = ['Cache-Control'=>'private, no-store', 'Referrer-Policy'=>'same-origin'];
    private function team(Request $r, ?Apprentice $apprentice = null): bool
    {
        return SupportAccess::team($r->user(), $apprentice);
    }

    private function lead(Request $r, ?Apprentice $apprentice = null): bool
    {
        return SupportAccess::lead($r->user(), $apprentice);
    }

    private function raiseAllowed(Request $r, Apprentice $a): bool
    {
        return $this->team($r, $a) || Access::tutor($r->user(), $a) || Access::subject($r->user(), $a, 'maths') || Access::subject($r->user(), $a, 'english') || \App\Support\StaffDuties::assigned($r->user(),$a,'mentor') || \App\Support\StaffDuties::assigned($r->user(),$a,'careers_adviser');
    }

    private function codes(): array
    {
        return json_decode(file_get_contents(resource_path('data/inclusion-markers.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    private function recipients(Apprentice $a): array
    {
        return User::whereIn('id', array_filter([$a->tutor_id, $a->maths_tutor_id, $a->english_tutor_id]))->where('active', true)->get()->filter(fn ($u) => Access::tutor($u, $a) || (\App\Support\StaffDuties::assigned($u,$a,'maths_tutor') || \App\Support\StaffDuties::assigned($u,$a,'english_tutor')))->pluck('id')->all();
    }

    public function worklist(Request $r): Response
    {
        abort_unless(SupportAccess::anyRegister($r->user()), 403);
        $data = $r->validate([
            'register' => ['nullable', Rule::in([SupportRegisterArea::SUPPORT, SupportRegisterArea::RETENTION])],
            'meeting'=>['nullable','integer','min:1'],
            'search' => ['nullable', 'string', 'max:100'],
            'view' => ['nullable', Rule::in(array_keys(SupportRegister71::MEETING_VIEWS))],
            'group' => ['nullable', 'integer', 'min:1'],
            'tutor' => ['nullable', 'integer', 'min:1'],
            'by' => ['nullable','date_format:Y-m-d'],
            'marker' => ['nullable',Rule::in(array_keys($this->codes()))],
            'state' => ['nullable', Rule::in(SupportFollowup::CONCERN_VIEWS)],
            'plan_state' => ['nullable', Rule::in(SupportFollowup::PLAN_VIEWS)],
            'page' => ['nullable', 'integer', 'min:1'],
            'plan_page' => ['nullable', 'integer', 'min:1'],
            'apprentice_page' => ['nullable', 'integer', 'min:1'],
        ]);
        $registerArea = SupportRegisterArea::normalize($data['register'] ?? null)
            ?? SupportAccess::defaultRegister($r->user());
        abort_unless(SupportAccess::canAccessRegister($r->user(), $registerArea), 403);
        if ($registerArea !== null) {
            $data['register'] = $registerArea;
        }
        $canSupport = SupportAccess::hasSupport($r->user());
        $canRetention = SupportAccess::hasRetention($r->user());
        $search = trim($data['search'] ?? '');
        [$allScopePeople, $groupOptions, $tutorOptions] = $this->registerPeople($r, $data);
        $people = $allScopePeople;
        if ($search !== '') {
            $people = $people->filter(fn ($a) => Str::contains(Str::lower($a->first_name.' '.$a->last_name.' '.$a->reference), Str::lower($search)));
        }
        $concerns = SupportConcern::with(['apprentice', 'owner:id,name,role,active'])
            ->whereIn('apprentice_id', $people->pluck('id'))->oldest()->orderBy('id')
            ->get(['id', 'apprentice_id', 'owner_id', 'code', 'other_code', 'register_area', 'status', 'action_due', 'next_action', 'next_review', 'acknowledged_at', 'closed_at', 'outcome', 'created_at', 'version']);
        $plans = SupportPlan::whereIn('apprentice_id', $people->pluck('id'))->get(['id', 'apprentice_id', 'status', 'active_plan', 'reviews', 'activities']);
        if (!$r->hasAny(['state', 'plan_state', 'plan_page', 'apprentice_page']) || $r->filled('view') || $r->filled('meeting')) {
            $data['view'] ??= 'needs-review';
            $register = $this->registerData($r, $people, $concerns, $plans, $data, $registerArea);
            $meetingFilters = \Illuminate\Support\Arr::only($data, SupportRegister71::MEETING_FILTERS);
            $register += compact('meetingFilters', 'groupOptions', 'tutorOptions', 'registerArea', 'canSupport', 'canRetention');
            if (!empty($data['meeting'])) {
                $selected=$register['meetingRows']->first(fn($row)=>$row['person']->id===(int)$data['meeting']);
                $position=$register['meetingRows']->search(fn($row)=>$row['person']->id===(int)$data['meeting']);
                $next=$position===false ? $register['meetingRows']->first() : $register['meetingRows']->get($position+1);
                $remaining = $position === false ? null : $register['meetingRows']->count() - $position - 1;
                $record=$selected ? $this->recordData($r,$selected['person'],$registerArea) : [];
                $meetingDate = $r->query('meeting_date', today()->toDateString());
                if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $meetingDate)) {
                    $meetingDate = today()->toDateString();
                }
                $meetingEntries = $selected && \Illuminate\Support\Facades\Schema::hasTable('support_weekly_meeting_entries')
                    ? SupportWeeklyMeetingEntry::with('owner:id,name')->where('apprentice_id', $selected['person']->id)->whereDate('meeting_date', $meetingDate)->orderBy('register_scope')->get()->keyBy('register_scope')
                    : collect();
                return response()->view('support.meeting',$record+$register+['selected'=>$selected,'nextMeeting'=>$next,'remaining'=>$remaining,'search'=>$search,'meetingDate'=>$meetingDate,'meetingEntries'=>$meetingEntries],200,self::PRIVATE_CACHE);
            }

            $allAllowedIds = SupportAccess::ids($r->user());
            $registerApprentices = Apprentice::whereIn('id', $allAllowedIds)
                ->orderBy('last_name')->orderBy('first_name')
                ->get(['id', 'reference', 'first_name', 'last_name']);
            $registerCodes = SupportRegisterArea::codesForArea($registerArea, $this->codes());
            $staffOwners = User::where('active', true)
                ->whereNotIn('role', ['apprentice', 'employer'])
                ->orderBy('name')
                ->get(['id', 'name', 'role']);

            $pendingReferrals = ($canSupport && $registerArea !== SupportRegisterArea::RETENTION)
                ? SupportReferral::with(['apprentice', 'referrer:id,name', 'supportPlan', 'supportConcern'])
                    ->whereIn('apprentice_id', $allAllowedIds)
                    ->where('status', SupportReferral::STATUS_PENDING)
                    ->oldest('id')
                    ->get()
                : collect();

            $referralContext = [];
            if ($pendingReferrals->isNotEmpty()) {
                $refApprenticeIds = $pendingReferrals->pluck('apprentice_id')->unique()->all();
                $refPlans = SupportPlan::whereIn('apprentice_id', $refApprenticeIds)
                    ->where('status', '!=', 'Closed')
                    ->latest('id')
                    ->get()
                    ->groupBy('apprentice_id');
                $refConcerns = SupportConcern::whereIn('apprentice_id', $refApprenticeIds)
                    ->where('status', '!=', 'Closed')
                    ->whereNotNull('code')
                    ->whereNotIn('code', ['IM18', 'IM19', 'IM27', 'IM28', 'IM32', 'IM33'])
                    ->get()
                    ->groupBy('apprentice_id');
                foreach ($refApprenticeIds as $aid) {
                    $activeSupportMarker = $refConcerns->get($aid, collect())
                        ->first(fn (SupportConcern $c) => SupportRegisterArea::forConcern($c) === SupportRegisterArea::SUPPORT);
                    $referralContext[$aid] = [
                        'existing_plan' => $refPlans->get($aid, collect())->first(),
                        'active_support_marker' => $activeSupportMarker,
                    ];
                }
            }

            $unassignedIm40Concerns = SupportConcern::with(['apprentice', 'owner:id,name'])
                ->whereIn('apprentice_id', $allAllowedIds)
                ->where('code', SupportRegisterArea::OTHER_CODE)
                ->whereNull('register_area')
                ->where('status', '!=', 'Closed')
                ->oldest('id')
                ->get();

            return response()->view('support.register', $register + [
                'search' => $search,
                'employerMeeting' => ($data['view'] === 'needs-review' && $registerArea !== SupportRegisterArea::SUPPORT)
                    ? $this->employerMeeting($people->modelKeys())
                    : null,
                'registerApprentices' => $registerApprentices,
                'registerCodes' => $registerCodes,
                'supportMarkerOptions' => collect(SupportRegisterArea::codesForArea(SupportRegisterArea::SUPPORT, $this->codes()))
                    ->except(['IM18', 'IM19', 'IM27', 'IM28', 'IM32', 'IM33'])
                    ->all(),
                'staffOwners' => $staffOwners,
                'pendingReferrals' => $pendingReferrals,
                'referralContext' => $referralContext,
                'unassignedIm40Concerns' => $unassignedIm40Concerns,
                'lead' => $this->lead($r),
            ], 200, self::PRIVATE_CACHE);
        }

        $state = $data['state'] ?? 'open';
        $planState = $data['plan_state'] ?? 'all';
        $concernSummary = SupportFollowup::concerns($concerns);
        $planSummary = SupportFollowup::plans($plans, $people);
        return response()->view('support.worklist', ['supportPeople' => SupportFollowup::paginate($people->sortBy(fn ($a) => Str::lower($a->last_name.' '.$a->first_name.' '.$a->reference))->values(), $r, 'apprentice_page'), 'concernRows' => SupportFollowup::paginate($concernSummary['rows']->filter(fn ($row) => $row['flags'][$state])->values(), $r, 'page'), 'concernCounts' => $concernSummary['counts'], 'planRows' => SupportFollowup::paginate($planSummary['rows']->filter(fn ($row) => $row['flags'][$planState])->values(), $r, 'plan_page'), 'planCounts' => $planSummary['counts'], 'search' => $search, 'state' => $state, 'planState' => $planState, 'codes' => $this->codes()], 200, self::PRIVATE_CACHE);
    }

    private function registerPeople(Request $request, array $filters): array
    {
        $allowedIds = SupportAccess::ids($request->user());
        $people = Apprentice::whereIn('id', $allowedIds)->with(['groupRecord', 'tutor:id,name'])->get();
        $groupOptions = $people->pluck('groupRecord')->filter()->unique('id')->sortBy('name')->pluck('name', 'id');
        $tutorOptions = $people->pluck('tutor')->filter()->unique('id')->sortBy('name')->pluck('name', 'id');
        if (isset($filters['group'])) {
            $people = $people->where('tutor_group_id', (int) $filters['group']);
        }
        if (isset($filters['tutor'])) {
            $people = $people->where('tutor_id', (int) $filters['tutor']);
        }
        return [$people, $groupOptions, $tutorOptions];
    }

    private function employerMeeting(array $allowedIds): array
    {
        $monday = CarbonImmutable::now('Europe/London')->startOfWeek(CarbonImmutable::MONDAY);
        $from = $monday->subWeeks(4)->toDateString();
        $through = $monday->subDay()->toDateString();

        try {
            [$rows, $employers] = EmployerAttendance::keptAtWork($from, $through, $allowedIds);
        } catch (HttpException $exception) {
            if ($exception->getStatusCode() !== 422) {
                throw $exception;
            }

            return ['available' => false, 'from' => $from, 'through' => $through, 'items' => collect()];
        }

        $items = EmployerAttendance::groups($rows, $employers)
            ->filter(fn ($group) => $group['employer'] && $group['apprentices'] >= 2);

        return ['available' => true, 'from' => $from, 'through' => $through, 'items' => $items];
    }

    private function registerData(Request $request, $people, $concerns, $plans, array $filters, ?string $registerArea = null): array
    {
        $by = $filters['by'] ?? today()->toDateString();
        $ids = $people->pluck('id');
        $today = today()->toDateString();
        $schedules = SupportMarkerSchedule71::whereIn('apprentice_id', $ids)->get()->keyBy('support_concern_id');
        $shared = SupportSharedAction71::with('owner:id,name')->whereIn('apprentice_id', $ids)
            ->where('state', 'Open')->orderBy('due_date')->orderBy('id')->get()->groupBy('apprentice_id');
        $markers = DB::table('apprentice_markers')->whereIn('apprentice_id', $ids)
            ->get(['apprentice_id', 'code', 'register_area'])->groupBy('apprentice_id');
        $concernsById = $concerns->keyBy('id');
        $concerns = $concerns->groupBy('apprentice_id');
        $plans = $plans->groupBy('apprentice_id');
        $markerChoice = $filters['marker'] ?? null;
        $attendanceWarnings = $markerChoice === null
            && $request->routeIs('support.worklist')
            && $registerArea !== SupportRegisterArea::SUPPORT
            ? AttendanceSupportHandoff::forMeeting($people) : collect();

        $latestRolScores = $registerArea !== SupportRegisterArea::SUPPORT && $ids !== []
            ? RolScore::whereIn(
                'id',
                RolScore::selectRaw('MAX(id)')->whereIn('apprentice_id', $ids)->groupBy('apprentice_id')
            )->get()->keyBy('apprentice_id')
            : collect();
        $openRolActions = $registerArea !== SupportRegisterArea::SUPPORT
            ? RolReviewAction::whereIn('apprentice_id', $ids)
                ->where('status', RolReviewAction::STATUS_OPEN)
                ->get()
                ->keyBy('apprentice_id')
            : collect();

        $matchesArea = function (?string $code, ?string $recordedArea) use ($registerArea): bool {
            if ($registerArea === null) {
                return true;
            }

            return SupportRegisterArea::forCode($code, $recordedArea) === $registerArea;
        };

        $canSupportView = SupportAccess::hasSupport($request->user());
        $canRetentionView = SupportAccess::hasRetention($request->user());
        $weekEnd = \Carbon\CarbonImmutable::parse($today)->addDays(7)->toDateString();
        $pendingReferralsByApp = \Illuminate\Support\Facades\Schema::hasTable('support_referrals')
            ? SupportReferral::whereIn('apprentice_id', $ids)->where('status', SupportReferral::STATUS_PENDING)->get()->groupBy('apprentice_id')
            : collect();
        $recentMeetingEntriesByApp = \Illuminate\Support\Facades\Schema::hasTable('support_weekly_meeting_entries')
            ? SupportWeeklyMeetingEntry::whereIn('apprentice_id', $ids)->orderByDesc('meeting_date')->orderByDesc('id')->get()->groupBy('apprentice_id')
            : collect();

        $rows = $people->sortBy([['last_name','asc'], ['first_name','asc'], ['id','asc']])->map(function ($person) use ($concerns, $concernsById, $markers, $schedules, $shared, $plans, $by, $today, $weekEnd, $markerChoice, $attendanceWarnings, $registerArea, $matchesArea, $latestRolScores, $openRolActions, $pendingReferralsByApp, $recentMeetingEntriesByApp, $canSupportView, $canRetentionView) {
            $allCases = $concerns->get($person->id, collect());
            $cases = $registerArea === null
                ? $allCases
                : $allCases->filter(function (SupportConcern $c) use ($schedules, $registerArea, $matchesArea): bool {
                    if ($c->code === null) {
                        return $registerArea === SupportRegisterArea::SUPPORT;
                    }

                    return $matchesArea($c->code, $c->register_area ?? $schedules->get($c->id)?->register_area);
                })->values();
            $open = $cases->where('status', '!=', 'Closed')->values();
            $closed = $cases->where('status', 'Closed')->values();
            $personMarkers = $markers->get($person->id, collect())
                ->filter(fn ($m) => $matchesArea($m->code, $m->register_area ?? null));
            $codes = $open->pluck('code')->filter()->merge($personMarkers->pluck('code'))->unique()->values();
            $closedCodes = $closed->pluck('code')->filter()->unique()->values();
            $reviewable = $markerChoice ? $open->where('code', $markerChoice) : $open;
            $first = $reviewable->filter(function ($marker) use ($schedules) {
                $schedule = $schedules->get($marker->id);

                return $schedule ? ! $schedule->first_review_completed : $marker->status === 'New';
            });
            $due = $reviewable->filter(function ($marker) use ($schedules, $by) {
                $schedule = $schedules->get($marker->id);
                return $schedule
                    ? (!$schedule->first_review_completed || !$schedule->next_due_date || $schedule->next_due_date->toDateString() <= $by)
                    : ($marker->status === 'New' || !$marker->next_review || $marker->next_review->toDateString() <= $by);
            });
            $reviewDate = fn ($marker) => ($schedules->get($marker->id)?->next_due_date ?? $marker->next_review)?->toDateString();
            $oldest = $due->map($reviewDate)->filter()->sort()->first();
            $overdue = $oldest !== null && $oldest < $today;
            $dueThisWeek = $oldest !== null && $oldest >= $today && $oldest <= $weekEnd;
            $unlinked = $codes->diff($cases->pluck('code'))->reject(fn ($code) =>
                in_array($code, ['IM18','IM19','IM27','IM28','IM32','IM33'], true))
                ->when($markerChoice, fn ($codes) => $codes->filter(fn ($code) => $code === $markerChoice));
            $allPersonShared = $shared->get($person->id, collect());
            $personShared = $allPersonShared->filter(function (SupportSharedAction71 $action) use ($registerArea, $concernsById, $schedules): bool {
                if ($registerArea === null) {
                    return true;
                }
                if ($action->support_concern_id && $concernsById->has($action->support_concern_id)) {
                    $linked = $concernsById->get($action->support_concern_id);

                    return SupportRegisterArea::forConcern($linked, $schedules->get($linked->id)) === $registerArea;
                }
                if (! empty($action->details['attendance_warning'])) {
                    return $registerArea === SupportRegisterArea::RETENTION;
                }
                $leadTeam = $action->details['lead_team'] ?? null;
                if ($leadTeam === 'marketing') {
                    return $registerArea === SupportRegisterArea::RETENTION;
                }
                if ($leadTeam === 'inclusion') {
                    return $registerArea === SupportRegisterArea::SUPPORT;
                }

                return $registerArea === SupportRegisterArea::SUPPORT;
            });
            $actions = $open->filter(fn ($marker) => filled($marker->next_action))->map(fn ($marker) => [
                'title' => $marker->next_action, 'owner' => $marker->owner?->name, 'due' => $marker->action_due?->toDateString(),
            ])->values()->concat($personShared->map(fn ($action) => [
                'title' => $action->details['summary'] ?? 'Follow-up action', 'owner' => $action->owner?->name, 'due' => $action->due_date->toDateString(),
            ]));
            if ($registerArea !== SupportRegisterArea::RETENTION) {
                foreach ($plans->get($person->id, collect())->where('status', 'Active') as $plan) {
                    foreach ($plan->activities ?? [] as $activity) {
                        $followup = $activity['followup'] ?? null;
                        if ($followup && empty($followup['completed_at'])) {
                            $actions->push(['title'=>$followup['note'], 'owner'=>$followup['owner_name'], 'due'=>$followup['due']]);
                        }
                    }
                }
            }

            $warning = $attendanceWarnings->get($person->id);
            $rolScore = ($canRetentionView && $registerArea !== SupportRegisterArea::SUPPORT) ? $latestRolScores->get($person->id) : null;
            $rolAction = ($canRetentionView && $registerArea !== SupportRegisterArea::SUPPORT && $markerChoice === null) ? $openRolActions->get($person->id) : null;
            $personPendingReferrals = ($registerArea !== SupportRegisterArea::RETENTION) ? $pendingReferralsByApp->get($person->id, collect()) : collect();
            $hasPendingConcernReferral = $open->contains(fn (SupportConcern $c) => $c->acknowledged_at === null);
            $hasReferrals = $personPendingReferrals->isNotEmpty() || $hasPendingConcernReferral;
            $activePlansForApp = ($canSupportView && $registerArea !== SupportRegisterArea::RETENTION)
                ? $plans->get($person->id, collect())->where('status', '!=', 'Closed')
                : collect();
            $retentionActions = $allPersonShared->filter(fn (SupportSharedAction71 $a) => ($a->details['lead_team'] ?? null) === 'marketing' || ! empty($a->details['attendance_warning']));
            $supportActionsList = $allPersonShared->reject(fn (SupportSharedAction71 $a) => ($a->details['lead_team'] ?? null) === 'marketing' || ! empty($a->details['attendance_warning']));
            $guidance = SupportReviewLimits::caseGuidance(
                $open,
                $schedules,
                $personShared,
                $rolScore,
                $rolAction,
                $today,
                $recentMeetingEntriesByApp->get($person->id, collect())
            );
            $isUrgent = ($rolAction?->priority === RolReviewAction::PRIORITY_URGENT)
                || $open->contains(fn (SupportConcern $c) => ($c->urgency ?? null) === 'urgent' || $c->code === 'IM34')
                || ! empty($guidance['escalated']);
            $hasActiveInArea = $open->isNotEmpty() || $unlinked->isNotEmpty() || $warning !== null || $rolAction !== null || $activePlansForApp->isNotEmpty() || $personPendingReferrals->isNotEmpty() || $personShared->isNotEmpty();

            $rowBase = ['person' => $person, 'attendance_warning' => $warning, 'rol_score' => $rolScore, 'rol_action' => $rolAction, 'open' => $open, 'closed' => $closed, 'codes' => $codes, 'closed_codes' => $closedCodes, 'due' => $due, 'unlinked' => $unlinked,
                'next_action' => $actions->sortBy(fn ($action) => $action['due'] ?? '9999-12-31')->first(),
                'needs_review' => $due->isNotEmpty() || $unlinked->isNotEmpty() || $warning !== null || $rolAction !== null, 'overdue' => $overdue, 'due_this_week' => $dueThisWeek, 'urgent' => $isUrgent,
                'has_referrals' => $hasReferrals, 'high_risk' => $rolScore && $rolScore->assessed && ($rolScore->score ?? 0) >= 30,
                'support_plan_summary' => $canSupportView ? ['count' => $activePlansForApp->count(), 'open_actions' => $supportActionsList->count(), 'next_due' => $activePlansForApp->map(fn ($p) => $p->nextReview())->filter()->sort()->first()] : null,
                'retention_plan_summary' => $canRetentionView ? ['open_actions' => $retentionActions->count(), 'next_due' => $retentionActions->map(fn ($a) => $a->due_date?->toDateString())->filter()->sort()->first(), 'rol_score' => $rolScore?->score] : null,
                'case_guidance' => $guidance,
                'first_review' => $first->isNotEmpty(), 'oldest_review' => $oldest,
                'has_markers' => $reviewable->isNotEmpty() || $unlinked->isNotEmpty() || $warning !== null || $rolAction !== null,
                'has_open_markers' => $reviewable->contains(fn (SupportConcern $c) => filled($c->code)) || $unlinked->isNotEmpty(),
                'has_active_in_area' => $hasActiveInArea,
                'has_closed' => $closed->isNotEmpty()];
            $rowBase['agenda_reasons'] = SupportWeeklyMeetingService::agendaReasons($rowBase, $personPendingReferrals, null, $guidance, $today);

            return $rowBase;
        })->when(isset($filters['marker']), fn ($rows) => $rows->filter(fn ($row) => $row['codes']->contains($filters['marker']) || $row['closed_codes']->contains($filters['marker'])));

        $activeRows = $rows->where('has_active_in_area', true)->values();
        $openMarkerRows = $activeRows->where('has_open_markers', true)->values();
        $closedRows = $rows->where('has_closed', true)->values();

        $closedCount = $closedRows->count();
        $dueCount = $activeRows->where('needs_review', true)->count();
        $statusCounts = [
            'needs-review' => $dueCount,
            'overdue' => $activeRows->where('overdue', true)->count(),
            'first-review' => $activeRows->where('first_review', true)->count(),
            'all' => $openMarkerRows->count(),
        ];
        $allCount = $openMarkerRows->count();
        $reportRows = $rows;
        $actionRows = $activeRows->filter(fn ($row) => filled($row['next_action']['due'] ?? null) && $row['next_action']['due'] < $today)
            ->sortBy('next_action.due')->values();
        $overdueActions = $actionRows->count();
        $statusCounts['overdue-actions'] = $overdueActions;
        if ($registerArea !== null) {
            $statusCounts['closed'] = $closedCount;
        }
        $c2Counts = [
            'needs-review' => $dueCount,
            'urgent' => $activeRows->where('urgent', true)->count(),
            'overdue' => $statusCounts['overdue'],
            'due-this-week' => $activeRows->where('due_this_week', true)->count(),
            'first-review' => $statusCounts['first-review'],
            'overdue-actions' => $overdueActions,
            'high-risk' => $activeRows->where('high_risk', true)->count(),
            'referrals' => $activeRows->where('has_referrals', true)->count(),
            'all' => $allCount,
            'closed' => $closedCount,
        ];
        $view = $filters['view'] ?? 'all';
        $rows = match ($view) {
            'needs-review' => $activeRows->where('needs_review', true),
            'urgent' => $activeRows->where('urgent', true),
            'overdue' => $activeRows->where('overdue', true),
            'due-this-week' => $activeRows->where('due_this_week', true),
            'first-review' => $activeRows->where('first_review', true),
            'overdue-actions' => $actionRows,
            'high-risk' => $activeRows->where('high_risk', true),
            'referrals' => $activeRows->where('has_referrals', true),
            'closed' => $closedRows,
            default => $openMarkerRows,
        };
        $meetingRows = $rows->where('has_markers', true)->sortBy(fn ($row) => [
            ($row['rol_action']?->priority === RolReviewAction::PRIORITY_URGENT) ? 0
                : (($row['rol_action']?->priority === RolReviewAction::PRIORITY_HIGH) ? 1 : 2),
            $row['urgent'] ? 0 : 1,
            $row['overdue'] ? 0 : ($row['first_review'] ? 1 : ($row['needs_review'] ? 2 : 3)),
            -($row['rol_score']?->score ?? -1),
            $row['oldest_review'] ?? '9999-12-31', $row['person']->last_name, $row['person']->first_name, $row['person']->id,
        ])->values();
        if (in_array($view, ['overdue-actions', 'closed'], true)) {
            $meetingRows = collect();
        } elseif ($view !== 'all') {
            $rows = $meetingRows;
        }

        return ['meetingRows'=>$meetingRows, 'statusCounts'=>$statusCounts, 'c2Counts'=>$c2Counts, 'closedCount'=>$closedCount, 'rows' => SupportFollowup::paginate($rows->values(), $request, 'page'), 'allCount' => $allCount,
            'dueCount' => $dueCount, 'by' => $by, 'codes' => $this->codes(), 'view' => $filters['view'] ?? 'all',
            'overdueActions' => $overdueActions, 'reportRows' => $reportRows];
    }

    public function registerReport(Request $request): Response|StreamedResponse
    {
        abort_unless($this->team($request), 403);
        $filters = $request->validate([
            'group' => ['nullable', 'integer', 'min:1'],
            'tutor' => ['nullable', 'integer', 'min:1'],
            'by' => ['nullable', 'date_format:Y-m-d'],
            'export' => ['nullable', Rule::in(['csv'])],
        ]);
        [$people, $groupOptions, $tutorOptions] = $this->registerPeople($request, $filters);
        $ids = $people->pluck('id');
        $concerns = SupportConcern::with('owner:id,name')->whereIn('apprentice_id', $ids)
            ->get(['id', 'apprentice_id', 'owner_id', 'code', 'status', 'next_action', 'action_due', 'next_review']);
        $plans = SupportPlan::whereIn('apprentice_id', $ids)
            ->get(['id', 'apprentice_id', 'status', 'activities', 'reviews']);
        $data = $this->registerData($request, $people, $concerns, $plans, $filters);
        $activeSupport = $plans->where('status', 'Active')->pluck('apprentice_id')->unique();
        $registerCount = $data['reportRows']->filter(fn ($row) =>
            $row['open']->isNotEmpty() || $row['unlinked']->isNotEmpty() || $row['next_action'] ||
            $activeSupport->contains($row['person']->id))->count();
        $markers = $data['reportRows']->flatMap(fn ($row) =>
            $row['open']->pluck('code')->filter()->merge($row['unlinked'])->unique())
            ->countBy()->sortDesc();

        $end = today()->toDateString();
        $start = today()->subDays(27)->toDateString();
        $delivery = \App\Support\SupportReportActivity::forPeriod($plans, $start, $end);
        $improvement = SupportCaseHistoryService::improvementReport($people, null);
        $codes = $data['codes'];

        if (($filters['export'] ?? null) === 'csv') {
            $slug = 'GTA-Support-Retention-Report-'.today()->toDateString().'.csv';

            return SpreadsheetSafeExport::csvDownload($slug, function ($out) use ($registerCount, $data, $activeSupport, $markers, $codes, $improvement, $start, $end): void {
                fputcsv($out, SpreadsheetSafeExport::row(['Report', 'GTA Support and Retention Report (Aggregate Only — Private Narratives Excluded)']), ',', '"', '');
                fputcsv($out, SpreadsheetSafeExport::row(['Period', $start.' to '.$end, 'Reviews due by', $data['by']]), ',', '"', '');
                fputcsv($out, SpreadsheetSafeExport::row(['Metric', 'Count', 'Notes']), ',', '"', '');
                fputcsv($out, SpreadsheetSafeExport::row(['Current support and retention caseload', $registerCount, 'Distinct apprentices']), ',', '"', '');
                fputcsv($out, SpreadsheetSafeExport::row(['Need review or marker check', $registerCount ? $data['statusCounts']['needs-review'] : 0, '']), ',', '"', '');
                fputcsv($out, SpreadsheetSafeExport::row(['First marker review', $registerCount ? ($data['statusCounts']['first-review'] ?? 0) : 0, '']), ',', '"', '');
                fputcsv($out, SpreadsheetSafeExport::row(['Overdue marker review', $registerCount ? $data['statusCounts']['overdue'] : 0, '']), ',', '"', '');
                fputcsv($out, SpreadsheetSafeExport::row(['Overdue support action', $registerCount ? $data['statusCounts']['overdue-actions'] : 0, '']), ',', '"', '');
                fputcsv($out, SpreadsheetSafeExport::row(['Active support plans', $activeSupport->count(), '']), ',', '"', '');
                fputcsv($out, SpreadsheetSafeExport::row(['Observed improvement rate', ($improvement['improvement_percent'] !== null ? $improvement['improvement_percent'].'%' : 'Unavailable'), $improvement['improved_numerator'].' of '.$improvement['assessed_denominator'].' assessed (Too early: '.$improvement['too_early_count'].')']), ',', '"', '');
                foreach (SupportReviewLimits::IMPACT_RATINGS as $rKey => $rLabel) {
                    fputcsv($out, SpreadsheetSafeExport::row(['Impact rating: '.$rLabel, $improvement['impact_counts'][$rKey] ?? 0, '']), ',', '"', '');
                }
                foreach ($markers as $mCode => $mCount) {
                    fputcsv($out, SpreadsheetSafeExport::row(['Open marker '.$mCode.' - '.($codes[$mCode] ?? 'Check'), $mCount, 'Distinct apprentices']), ',', '"', '');
                }
            });
        }

        return response()->view('reports.support', [
            'summary' => $data['statusCounts'], 'codes' => $codes, 'by' => $data['by'],
            ...compact('registerCount', 'markers', 'activeSupport', 'filters', 'groupOptions', 'tutorOptions', 'start', 'end', 'delivery', 'improvement'),
        ], 200, self::PRIVATE_CACHE);
    }


    public function trackMarker(Request $request, Apprentice $apprentice): RedirectResponse
    {
        abort_unless($this->lead($request, $apprentice), 403);
        $needsOtherDescription = $request->input('code') === 'IM40' && ! $request->filled('other');
        $data = $request->validate([
            'code' => ['required', Rule::in(array_keys($this->codes()))],
            'reason' => ['nullable', Rule::requiredIf($needsOtherDescription), 'string', $needsOtherDescription ? 'max:250' : 'max:2000'],
            'other' => ['nullable', 'string', 'max:250'],
            'frequency' => ['required', 'in:weekly,fortnightly,monthly,quarterly,six-monthly'],
            'register_area' => ['nullable', Rule::in([SupportRegisterArea::SUPPORT, SupportRegisterArea::RETENTION])],
            'expected_area' => ['nullable', Rule::in([SupportRegisterArea::SUPPORT, SupportRegisterArea::RETENTION])],
        ]);
        $registerArea = SupportRegisterArea::resolveForAssignment(
            $data['code'],
            $data['register_area'] ?? null,
            $data['expected_area'] ?? null
        );
        $markerId = DB::transaction(function () use ($request, $apprentice, $data, $registerArea): int {
            $profile = Apprentice::whereKey($apprentice->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->lead($request, $profile), 403);
            if (SupportConcern::where('apprentice_id',$profile->id)->where('code',$data['code'])->where('status','!=','Closed')->exists()) {
                throw ValidationException::withMessages(['code'=>'This marker already has an open review record.']);
            }
            $marker = new SupportConcern(['apprentice_id'=>$profile->id,'raised_by'=>$request->user()->id,'initial_note'=>$data['reason'] ?? self::MARKER_WITHOUT_REASON]);
            $marker->code = $data['code'];
            $marker->other_code = $data['code'] === 'IM40' ? ($data['other'] ?? $data['reason']) : null;
            $marker->register_area = $registerArea;
            $marker->owner_id = $request->user()->id;
            $marker->history = [['event'=>'marker_review_frequency_set','frequency'=>$data['frequency'],
                'register_area'=>$registerArea,'by'=>$request->user()->id,'at'=>now()->toIso8601String()]];
            $marker->save();
            $before = MarkerHistory::codes($profile->id);
            DB::table('apprentice_markers')->insertOrIgnore(['apprentice_id'=>$profile->id,'code'=>$marker->code,
                'register_area'=>$registerArea,'recorded_by'=>$request->user()->id,'created_at'=>now(),'updated_at'=>now()]);
            if ($marker->code === SupportRegisterArea::OTHER_CODE) {
                DB::table('apprentice_markers')->where('apprentice_id', $profile->id)->where('code', SupportRegisterArea::OTHER_CODE)
                    ->update(['register_area' => $registerArea, 'updated_at' => now()]);
            }
            MarkerHistory::record($profile->id,$request->user()->id,'register_marker',$before);
            $this->audit($request,$profile->id,$marker->id,'register_marker_added');
            if ($marker->code === 'IM34') {
                RiskOfLeaving::triggerImmediateEmployerLoss($profile, $marker, $request->user());
            }

            return $marker->id;
        });

        if ($request->boolean('return_to_meeting')) {
            return back()->with('status', 'Marker added for a first review.');
        }

        $redirectParams = [$apprentice, 'target_marker' => $markerId];
        if (! empty($data['expected_area'])) {
            $redirectParams['register'] = $data['expected_area'];
        }

        return redirect()->to(route('support.index', $redirectParams).'#support-actions')
            ->with('status', 'Marker saved. Add a target if one is needed.');
    }

    public function formalMarkerReview(Request $request, SupportConcern $concern): RedirectResponse
    {
        abort_unless(SupportAccess::canAccessRegister($request->user(), SupportRegisterArea::forConcern($concern), $concern->apprentice), 403);
        $periods = ['weekly','fortnightly','monthly','quarterly','six-monthly'];
        $data = $request->validate([
            'version' => ['required','integer'],
            'date' => ['required','date_format:Y-m-d','before_or_equal:today'],
            'frequency' => ['required', Rule::in($periods)],
            'review_outcome_code' => ['nullable', Rule::in(array_keys(\App\Support\ReportedChoices::SUPPORT_REVIEW))],
            'outcome' => ['nullable', 'required_without:review_outcome_code', 'required_if:review_outcome_code,other', 'string', 'max:1000'],
            'action' => ['nullable','string','max:1000'],
            'owner' => ['nullable','required_with:action,due','integer'],
            'due' => ['nullable','required_with:action,owner','date_format:Y-m-d','after_or_equal:date'],
            ...SupportRegister71::reviewTargetRules(),
        ]);
        DB::transaction(function () use ($request, $concern, $data): void {
            $marker = SupportConcern::whereKey($concern->id)->lockForUpdate()->firstOrFail();
            abort_unless(SupportAccess::canAccessRegister($request->user(), SupportRegisterArea::forConcern($marker), $marker->apprentice), 403);
            $this->version($request, $marker);
            $history = $marker->history ?? [];
            $previous = collect($history)->last(fn ($event) => ($event['event'] ?? '') === 'formal_marker_review');
            if (SupportMarkerSchedule71::where('support_concern_id', $marker->id)->exists()) {
                throw ValidationException::withMessages(['date' => 'Use the scheduled marker review on the support record.']);
            }
            if ($marker->status === 'Closed' || !$marker->code || $data['date'] < $marker->created_at->toDateString()
                || ($previous && $data['date'] < $previous['date'])) {
                throw ValidationException::withMessages(['date' => 'Use a current open marker and a date within its review history.']);
            }
            $date = \Carbon\CarbonImmutable::parse($data['date']);
            $next = match ($data['frequency']) {
                'weekly' => $date->addWeek(), 'fortnightly' => $date->addWeeks(2), 'monthly' => $date->addMonthNoOverflow(),
                'quarterly' => $date->addMonthsNoOverflow(3), 'six-monthly' => $date->addMonthsNoOverflow(6),
            };
            if (filled($data['action'] ?? null) && filled($data['summary'] ?? null)) {
                throw ValidationException::withMessages(['summary' => 'Choose one follow-up action.']);
            }
            SupportRegister71::saveReviewTarget($request->user(), $marker, $data, $data['date']);
            if (filled($data['action'] ?? null)) {
                if (!SupportAccess::owners($marker->apprentice)->contains('id', (int) $data['owner'])) {
                    throw ValidationException::withMessages(['owner' => 'Choose an eligible owner for this apprentice.']);
                }
                if (filled($marker->next_action)) {
                    throw ValidationException::withMessages(['action' => 'Complete the open action before replacing it. You can still save the review by itself.']);
                }
                $marker->owner_id = $data['owner'];
                $marker->action_due = $data['due'];
                $marker->next_action = $data['action'];
            } elseif (filled($data['owner'] ?? null) || filled($data['due'] ?? null)) {
                throw ValidationException::withMessages(['action' => 'Enter the follow-up action or clear its owner and due date.']);
            }
            $history[] = ['event' => 'formal_marker_review', 'date' => $data['date'], 'frequency' => $data['frequency'],
                'outcome' => $data['outcome'] ?? \App\Support\ReportedChoices::SUPPORT_REVIEW[$data['review_outcome_code']],
                'review_outcome_code' => $data['review_outcome_code'] ?? null, 'next_review' => $next->toDateString(), 'by' => $request->user()->id, 'at' => now()->toIso8601String()];
            $marker->history = $history;
            $marker->acknowledged_at ??= now();
            if ($marker->status === 'New') {
                $marker->status = 'Open';
            }
            $marker->next_review = $next;
            $marker->version++;
            $marker->save();
            $this->audit($request, $marker->apprentice_id, $marker->id, 'formal_marker_review');
        });

        return SupportRegister71::reviewReturn($request, $data)->with('status', 'Formal marker review saved.');
    }

    public function completeMarkerAction(Request $request, SupportConcern $concern): RedirectResponse
    {
        abort_unless(SupportAccess::canAccessRegister($request->user(), SupportRegisterArea::forConcern($concern), $concern->apprentice), 403);
        $request->validate([
            'version' => ['required', 'integer'],
            'outcome' => ['required', 'string', 'max:1000'],
            'impact_rating' => ['nullable', Rule::in(array_keys(SupportReviewLimits::IMPACT_RATINGS))],
        ]);
        DB::transaction(function () use ($request, $concern): void {
            $marker = SupportConcern::whereKey($concern->id)->lockForUpdate()->firstOrFail();
            abort_unless(SupportAccess::canAccessRegister($request->user(), SupportRegisterArea::forConcern($marker), $marker->apprentice), 403);
            $this->version($request, $marker);
            if ($marker->status === 'Closed' || !filled($marker->next_action)) {
                throw ValidationException::withMessages(['outcome' => 'Choose a marker with an open action.']);
            }
            $impactRating = $request->input('impact_rating');
            $marker->history = [...($marker->history ?? []), ['event'=>'marker_action_completed',
                'before'=>$marker->only('next_action','owner_id','action_due'), 'outcome'=>$request->input('outcome'),
                ...($impactRating ? ['impact_rating' => $impactRating] : []),
                'by'=>$request->user()->id,'at'=>now()->toIso8601String()]];
            $marker->next_action = null;
            $marker->action_due = null;
            $marker->version++;
            $marker->save();
            $this->audit($request, $marker->apprentice_id, $marker->id, 'marker_action_completed');
        });

        return back()->with(['status' => 'Action completed.', 'support_record_area' => 'actions']);
    }

    public function index(Request $r, Apprentice $apprentice): Response
    {
        $registerArea = SupportRegisterArea::normalize($r->query('register'));
        $record = $this->recordData($r, $apprentice, $registerArea);
        if ($record['team'] && $registerArea !== SupportRegisterArea::RETENTION) {
            $record['progress'] = \App\Support\SupportRecordProgress::forApprentice($r->user(), $apprentice);
        }

        return response()->view('support.index', $record, 200, self::PRIVATE_CACHE);
    }

    private function recordData(Request $r, Apprentice $apprentice, ?string $registerArea = null): array
    {
        $canSupport = SupportAccess::hasSupport($r->user(), $apprentice);
        $canRetention = SupportAccess::hasRetention($r->user(), $apprentice);
        if ($registerArea === SupportRegisterArea::RETENTION) {
            abort_unless($canRetention, 403);
        } elseif ($registerArea === SupportRegisterArea::SUPPORT) {
            abort_unless($canSupport, 403);
        } else {
            if ($canRetention && ! $canSupport) {
                abort(403);
            }
            abort_unless($this->raiseAllowed($r, $apprentice), 403);
        }
        $team = $registerArea === SupportRegisterArea::RETENTION ? $canRetention : $canSupport;
        $allConcerns = SupportConcern::with('owner')->where('apprentice_id', $apprentice->id)->when(! $team, fn ($q) => $q->where('raised_by', $r->user()->id))->orderByDesc('created_at')->get();
        $allSchedules = $team ? SupportMarkerSchedule71::where('apprentice_id', $apprentice->id)->get()->keyBy('support_concern_id') : collect();
        $allSharedActions = $team ? SupportSharedAction71::with('owner:id,name')->where('apprentice_id', $apprentice->id)->orderBy('due_date')->get() : collect();
        $allMarkerRows = $team ? DB::table('apprentice_markers')->where('apprentice_id', $apprentice->id)->get(['code', 'register_area']) : collect();

        $concernsById = $allConcerns->keyBy('id');
        if ($registerArea !== null) {
            $concerns = $allConcerns->filter(function (SupportConcern $c) use ($allSchedules, $registerArea): bool {
                if ($c->code === null) {
                    return $registerArea === SupportRegisterArea::SUPPORT;
                }

                return SupportRegisterArea::forConcern($c, $allSchedules->get($c->id)) === $registerArea;
            })->values();
            $concernIds = $concerns->pluck('id')->all();
            $schedules = $allSchedules->only($concernIds);
            $markers = $allMarkerRows
                ->filter(fn ($m) => SupportRegisterArea::forCode($m->code, $m->register_area ?? null) === $registerArea)
                ->pluck('code')->all();
            $sharedActions = $allSharedActions->filter(function (SupportSharedAction71 $action) use ($registerArea, $concernsById, $allSchedules): bool {
                if ($action->support_concern_id && $concernsById->has($action->support_concern_id)) {
                    $linked = $concernsById->get($action->support_concern_id);

                    return SupportRegisterArea::forConcern($linked, $allSchedules->get($linked->id)) === $registerArea;
                }
                if (! empty($action->details['attendance_warning'])) {
                    return $registerArea === SupportRegisterArea::RETENTION;
                }
                $leadTeam = $action->details['lead_team'] ?? null;
                if ($leadTeam === 'marketing') {
                    return $registerArea === SupportRegisterArea::RETENTION;
                }
                if ($leadTeam === 'inclusion') {
                    return $registerArea === SupportRegisterArea::SUPPORT;
                }

                return $registerArea === SupportRegisterArea::SUPPORT;
            })->values();
        } else {
            $concerns = $allConcerns;
            $schedules = $allSchedules;
            $markers = $allMarkerRows->pluck('code')->all();
            $sharedActions = $allSharedActions;
        }

        $allPlans = ($team && $registerArea !== SupportRegisterArea::RETENTION)
            ? SupportPlan::where('apprentice_id', $apprentice->id)->get()
            : collect();
        $allInstructions = ($team && $registerArea !== SupportRegisterArea::RETENTION)
            ? TeachingInstruction::where('apprentice_id', $apprentice->id)->get()
            : collect();

        $apprenticeReferrals = $team
            ? SupportReferral::with(['referrer:id,name', 'reviewer:id,name', 'supportPlan', 'supportConcern'])
                ->where('apprentice_id', $apprentice->id)
                ->latest('id')
                ->get()
            : collect();
        $retentionReferrals = $apprenticeReferrals->map(fn (SupportReferral $ref) => $ref->retentionSummary())->values();
        $unassignedIm40Concerns = $team
            ? $allConcerns->filter(fn (SupportConcern $c) => $c->status !== 'Closed' && SupportRegisterArea::isHistoricalUnassignedIm40($c->code, $c->register_area ?? $allSchedules->get($c->id)?->register_area))->values()
            : collect();
        $rolHistory = ($canRetention && $registerArea !== SupportRegisterArea::SUPPORT)
            ? RolScore::where('apprentice_id', $apprentice->id)->orderByDesc('calculated_at')->orderByDesc('id')->limit(15)->get()
            : collect();
        $rolActions = ($canRetention && $registerArea !== SupportRegisterArea::SUPPORT)
            ? RolReviewAction::with('closedByUser:id,name')->where('apprentice_id', $apprentice->id)->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")->orderByDesc('opened_at')->get()
            : collect();
        $apprentice->loadMissing(['employerRecord:id,name', 'tutor:id,name', 'programmeRecord:id,name,standard_code,version', 'groupRecord:id,name']);
        $fromSessionId = $r->query('from_session');
        $fromSession = ($fromSessionId && ctype_digit((string) $fromSessionId))
            ? TrainingSession::with('group:id,name')->find((int) $fromSessionId)
            : null;
        if ($fromSession && ! in_array($apprentice->id, array_map('intval', $fromSession->members ?? []), true)) {
            $fromSession = null;
        }
        $retentionSignals = ($canRetention && $registerArea !== SupportRegisterArea::SUPPORT)
            ? RetentionFollowupSignals::forApprentice($apprentice, $rolHistory, $rolActions->firstWhere('status', RolReviewAction::STATUS_OPEN), $allSharedActions, $allConcerns)
            : null;
        $caseGuidance = $team
            ? SupportReviewLimits::caseGuidance($concerns, $schedules, $sharedActions, $rolHistory->first(), $rolActions->firstWhere('status', RolReviewAction::STATUS_OPEN), today()->toDateString())
            : null;
        $chronology = SupportCaseHistoryService::chronology($apprentice, $r->user(), $registerArea);

        return [
            'apprentice' => $apprentice,
            'registerArea' => $registerArea,
            'canSupport' => $canSupport,
            'canRetention' => $canRetention,
            'rolHistory' => $rolHistory,
            'rolActions' => $rolActions,
            'retentionSignals' => $retentionSignals,
            'caseGuidance' => $caseGuidance,
            'chronology' => $chronology,
            'fromSession' => $fromSession,
            'referralTypes' => self::REFERRAL_TYPES,
            'urgencyLevels' => self::URGENCY_LEVELS,
            'registerCodes' => SupportRegisterArea::codesForArea($registerArea, $this->codes()),
            'supportMarkerOptions' => collect(SupportRegisterArea::codesForArea(SupportRegisterArea::SUPPORT, $this->codes()))
                ->except(['IM18', 'IM19', 'IM27', 'IM28', 'IM32', 'IM33'])
                ->all(),
            'schedules' => $schedules,
            'sharedActions' => $sharedActions,
            'team' => $team,
            'lead' => $this->lead($r, $apprentice),
            'concerns' => $concerns,
            'codes' => $this->codes(),
            'markers' => $markers,
            'markerHistory' => $team ? DB::table('marker_change_events')->where('apprentice_id', $apprentice->id)->orderByDesc('id')->get() : collect(),
            'owners' => $team ? SupportAccess::owners($apprentice) : collect(),
            'instructionWriter' => $registerArea !== SupportRegisterArea::RETENTION && (SupportAccess::writer($r->user(), $apprentice) || ExecutiveAccess::enabled($r)),
            'instructionApprover' => $registerArea !== SupportRegisterArea::RETENTION && (SupportAccess::approver($r->user(), $apprentice) || ExecutiveAccess::enabled($r)),
            'instructions' => $allInstructions,
            'plans' => $allPlans,
            'recipients' => $team ? User::whereIn('id', $this->recipients($apprentice))->where('active', true)->get() : collect(),
            'apprenticeReferrals' => $registerArea === SupportRegisterArea::RETENTION ? collect() : $apprenticeReferrals,
            'retentionReferrals' => $retentionReferrals,
            'unassignedIm40Concerns' => $unassignedIm40Concerns,
        ];
    }

    public function raise(Request $r, Apprentice $apprentice): RedirectResponse
    {
        abort_unless($this->raiseAllowed($r, $apprentice), 403);
        $data = $r->validate([
            'initial_note' => ['required', 'string', 'max:10000'],
            'referral_type' => ['nullable', Rule::in(array_keys(self::REFERRAL_TYPES))],
            'urgency' => ['nullable', Rule::in(array_keys(self::URGENCY_LEVELS))],
            'action_taken' => ['nullable', 'string', 'max:4000'],
            'request_token' => ['nullable', 'string', 'max:64'],
            'training_session_id' => ['nullable', 'integer', 'exists:training_sessions,id'],
            'code' => ['prohibited'],
            'owner_id' => ['prohibited'],
        ]);
        $result = DB::transaction(function () use ($r, $apprentice, $data): string {
            $fresh = Apprentice::whereKey($apprentice->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->raiseAllowed($r, $fresh), 403);

            $token = filled($data['request_token'] ?? null) ? trim((string) $data['request_token']) : null;
            if ($token !== null && SupportConcern::where('apprentice_id', $fresh->id)->where('request_token', $token)->exists()) {
                return 'duplicate';
            }

            $trimmedNote = trim((string) $data['initial_note']);
            $duplicateOpen = SupportConcern::where('apprentice_id', $fresh->id)
                ->where('raised_by', $r->user()->id)
                ->whereNull('acknowledged_at')
                ->where('status', '!=', 'Closed')
                ->where('initial_note', $trimmedNote)
                ->exists();
            if ($duplicateOpen) {
                return 'duplicate';
            }

            $sessionId = isset($data['training_session_id']) ? (int) $data['training_session_id'] : null;
            if ($sessionId !== null) {
                $sess = TrainingSession::find($sessionId);
                if (! $sess || ! in_array($fresh->id, array_map('intval', $sess->members ?? []), true)) {
                    $sessionId = null;
                }
            }

            $c = SupportConcern::create([
                'apprentice_id' => $fresh->id,
                'raised_by' => $r->user()->id,
                'initial_note' => $trimmedNote,
                'referral_type' => $data['referral_type'] ?? null,
                'urgency' => $data['urgency'] ?? 'standard',
                'action_taken' => filled($data['action_taken'] ?? null) ? trim((string) $data['action_taken']) : null,
                'request_token' => $token,
                'training_session_id' => $sessionId,
            ]);
            $this->audit($r, $fresh->id, $c->id, 'concern_raised');

            return 'created';
        });

        return back()->with('status', $result === 'duplicate'
            ? 'Referral already received and queued for review. No duplicate concern was created.'
            : 'Concern raised for acknowledgement. No marker was allocated automatically.');
    }

    public function syncRetentionIntervention(Request $r, Apprentice $apprentice): RedirectResponse
    {
        abort_unless(SupportAccess::hasRetention($r->user(), $apprentice), 403);
        $data = $r->validate([
            'issue_key' => ['required', 'string', 'max:40'],
            'summary' => ['required', 'string', 'max:2000'],
            'owner_id' => ['required', 'integer', 'exists:users,id'],
            'due_date' => ['required', 'date_format:Y-m-d'],
        ]);

        RetentionFollowupSignals::recordOrReuseIntervention(
            $r->user(),
            $apprentice,
            $data['issue_key'],
            $data['summary'],
            (int) $data['owner_id'],
            $data['due_date']
        );

        return back()->with('status', 'Linked Retention follow-up updated without creating a duplicate marker or action.');
    }

    public function saveWeeklyMeetingEntry(Request $r, Apprentice $apprentice): RedirectResponse
    {
        $data = $r->validate([
            'meeting_date' => ['required', 'date_format:Y-m-d'],
            'register_scope' => ['required', Rule::in([SupportRegisterArea::SUPPORT, SupportRegisterArea::RETENTION])],
            'request_token' => ['nullable', 'string', 'max:64'],
            'agenda_reasons' => ['nullable', 'array'],
            'agenda_reasons.*' => ['string', 'max:80'],
            'outcome_code' => ['required', Rule::in(array_keys(SupportWeeklyMeetingService::OUTCOMES))],
            'impact_rating' => ['nullable', Rule::in(array_keys(SupportReviewLimits::IMPACT_RATINGS))],
            'next_review_date' => ['nullable', 'date_format:Y-m-d'],
            'owner_id' => ['nullable', 'integer', 'exists:users,id'],
            'action_summary' => ['nullable', 'string', 'max:2000'],
            'action_due_date' => ['nullable', 'required_with:action_summary', 'date_format:Y-m-d'],
            'shareable_summary' => ['nullable', 'string', 'max:1000'],
            'private_notes' => ['nullable', 'string', 'max:5000'],
            'closure_reason' => ['nullable', 'string', 'max:2000'],
            'after_save' => ['nullable', Rule::in(['stay', 'next'])],
            'next_meeting' => ['nullable', 'integer', 'min:1'],
            'meeting_filters' => ['nullable', 'array:'.implode(',', SupportRegister71::MEETING_FILTERS)],
            'meeting_filters.register' => ['nullable', Rule::in([SupportRegisterArea::SUPPORT, SupportRegisterArea::RETENTION])],
            'meeting_filters.view' => ['nullable', Rule::in(array_keys(SupportRegister71::MEETING_VIEWS))],
            'meeting_filters.group' => ['nullable', 'integer', 'min:1'],
            'meeting_filters.tutor' => ['nullable', 'integer', 'min:1'],
            'meeting_filters.search' => ['nullable', 'string', 'max:100'],
            'meeting_filters.by' => ['nullable', 'date_format:Y-m-d'],
            'meeting_filters.marker' => ['nullable', 'string', 'max:8'],
        ]);

        SupportWeeklyMeetingService::saveEntry($r->user(), $apprentice, $data);

        if (($data['after_save'] ?? 'stay') === 'next' && ! empty($data['next_meeting'])) {
            return to_route('support.worklist', [
                'meeting' => (int) $data['next_meeting'],
                ...($data['meeting_filters'] ?? []),
            ])->with('status', 'Weekly meeting entry saved. Opened next apprentice.');
        }

        return back()->with('status', 'Weekly meeting entry saved.');
    }

    public function remindWeeklyMeetingEntry(Request $r, SupportWeeklyMeetingEntry $entry): RedirectResponse
    {
        SupportWeeklyMeetingService::retryReminder($r->user(), $entry);

        return back()->with('status', 'Owner reminder retry logged after checking reminder history.');
    }

    public function weeklyMeetingMinutes(Request $r): Response
    {
        $date = $r->query('meeting_date', today()->toDateString());
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date)) {
            $date = today()->toDateString();
        }
        $minutes = SupportWeeklyMeetingService::scopedMinutes($r->user(), (string) $date);

        return response()->view('support.meeting-minutes', ['minutes' => $minutes], 200, self::PRIVATE_CACHE);
    }

    public function classify(Request $r, SupportConcern $concern): RedirectResponse
    {
        abort_unless($this->lead($r, $concern->apprentice), 403);
        $data = $r->validate(['version' => ['required', 'integer'], 'code' => ['required', Rule::in(array_keys($this->codes()))], 'other_code' => ['nullable', 'required_if:code,IM40', 'string', 'max:250'], 'register_area' => ['nullable', Rule::in([SupportRegisterArea::SUPPORT, SupportRegisterArea::RETENTION])], 'owner_id' => ['required', 'integer', Rule::in(SupportAccess::owners($concern->apprentice)->pluck('id')->all())], 'next_action' => ['required', 'string', 'max:5000'], 'action_due' => ['required', 'date_format:Y-m-d'], 'next_review' => ['required', 'date_format:Y-m-d'], 'referrer_status_note' => ['nullable', 'string', 'max:500']]);
        SupportReviewLimits::assertWithinSixMonths(today()->toDateString(), $data['next_review'], 'next_review');
        $registerArea = SupportRegisterArea::resolveForAssignment($data['code'], $data['register_area'] ?? null);
        DB::transaction(function () use ($r, $concern, $data, $registerArea): void {
            $profile = Apprentice::whereKey($concern->apprentice_id)->lockForUpdate()->firstOrFail();
            $c = SupportConcern::whereKey($concern->id)->lockForUpdate()->firstOrFail();
            $this->version($r, $c);
            if ($c->status === 'Closed') {
                throw ValidationException::withMessages(['code' => 'Closed concerns retain their history. Raise a new concern for a new episode.']);
            }$h = $c->history ?? [];
            $h[] = ['event' => 'classified', 'before' => $c->only('code', 'register_area', 'owner_id', 'next_action', 'action_due', 'next_review'), 'by' => $r->user()->id, 'at' => now()->toIso8601String()];
            $c->history = $h;
            $c->code = $data['code'];
            $c->other_code = $data['code'] === 'IM40' ? $data['other_code'] : null;
            $c->register_area = $registerArea;
            abort_unless(SupportAccess::team(User::findOrFail($data['owner_id']), $profile), 403);
            $c->owner_id = $data['owner_id'];
            $c->next_action = $data['next_action'];
            $c->action_due = $data['action_due'];
            $c->next_review = $data['next_review'];
            if (filled($data['referrer_status_note'] ?? null)) {
                $c->referrer_status_note = trim((string) $data['referrer_status_note']);
            }
            $c->acknowledged_at ??= now();
            $c->acknowledged_by ??= $r->user()->id;
            $c->status = 'Monitoring';
            $c->version++;
            $c->save();
            $beforeMarkers = MarkerHistory::codes($profile->id);
            DB::table('apprentice_markers')->insertOrIgnore(['apprentice_id' => $c->apprentice_id, 'code' => $c->code, 'register_area' => $registerArea, 'recorded_by' => $r->user()->id, 'created_at' => now(), 'updated_at' => now()]);
            if ($c->code === SupportRegisterArea::OTHER_CODE) {
                DB::table('apprentice_markers')->where('apprentice_id', $c->apprentice_id)->where('code', SupportRegisterArea::OTHER_CODE)
                    ->update(['register_area' => $registerArea, 'updated_at' => now()]);
            }
            MarkerHistory::record($profile->id, $r->user()->id, 'concern_classification', $beforeMarkers, 'Concern '.$c->id);
            $profile->version++;
            $profile->save();
            $this->audit($r, $c->apprentice_id, $c->id, 'acknowledged_classified');
            if ($c->code === 'IM34') {
                RiskOfLeaving::triggerImmediateEmployerLoss($profile, $c, $r->user());
            }
        });

        return back()->with('status', 'Concern acknowledged, coded and assigned.');
    }

    public function followup(Request $r, SupportConcern $concern): RedirectResponse
    {
        abort_unless($this->team($r, $concern->apprentice), 403);
        $data = $r->validate(['version' => ['required', 'integer'], 'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], 'note' => ['required', 'string', 'max:10000'], 'target' => ['required', 'string', 'max:5000'], 'measure' => ['required', 'string', 'max:5000'], 'owner' => ['required', 'string', 'max:150'], 'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:date'], 'next_review' => ['required', 'date_format:Y-m-d', 'after_or_equal:date'], 'outcome' => ['required', Rule::in(['Progress made', 'More support needed', 'No progress yet', 'Target completed'])], 'impact_rating' => ['nullable', Rule::in(array_keys(SupportReviewLimits::IMPACT_RATINGS))], 'referrer_status_note' => ['nullable', 'string', 'max:500'], 'agreed' => ['accepted']]);
        SupportReviewLimits::assertWithinSixMonths($data['date'], $data['next_review'], 'next_review');
        DB::transaction(function () use ($r, $concern, $data): void {
            $c = SupportConcern::whereKey($concern->id)->lockForUpdate()->firstOrFail();
            $this->version($r, $c);
            if (! $c->acknowledged_at || $c->status === 'Closed') {
                throw ValidationException::withMessages(['note' => 'Acknowledge the concern before recording weekly follow-up.']);
            }$h = $c->followups ?? [];
            if ($data['date'] < $c->created_at->toDateString() || ($h && $data['date'] < end($h)['date'])) {
                throw ValidationException::withMessages(['date' => 'Use a follow-up date within this concern, not before its previous follow-up.']);
            }$h[] = [...collect($data)->except('version', 'referrer_status_note')->all(), 'by' => $r->user()->id, 'recorded_at' => now()->toIso8601String()];
            $c->followups = $h;
            $c->next_action = $data['target'];
            $c->action_due = $data['due_date'];
            if (filled($data['referrer_status_note'] ?? null)) {
                $c->referrer_status_note = trim((string) $data['referrer_status_note']);
            }
            if (!collect($c->history ?? [])->contains('event', 'formal_marker_review')) {
                $c->next_review = $data['next_review'];
            }
            $c->version++;
            $c->save();
            $this->audit($r, $c->apprentice_id, $c->id, 'weekly_followup');
        });

        return back()->with('status', 'Weekly follow-up saved chronologically.');
    }

    public function close(Request $r, SupportConcern $concern): RedirectResponse
    {
        abort_unless($this->lead($r, $concern->apprentice), 403);
        $r->validate([
            'version' => ['required', 'integer'],
            'outcome' => ['required', 'string', 'max:10000'],
            'referrer_status_note' => ['nullable', 'string', 'max:500'],
        ]);
        DB::transaction(function () use ($r, $concern): void {
            $c = SupportConcern::whereKey($concern->id)->lockForUpdate()->firstOrFail();
            $this->version($r, $c);
            if ($c->status === 'Closed') {
                throw ValidationException::withMessages(['outcome' => 'This concern is already closed.']);
            }$c->status = 'Closed';
            $c->outcome = $r->input('outcome');
            if ($r->filled('referrer_status_note')) {
                $c->referrer_status_note = trim((string) $r->input('referrer_status_note'));
            }
            $c->closed_at = now();
            $c->version++;
            $c->save();
            $this->audit($r, $c->apprentice_id, $c->id, 'closed');
        });

        return back()->with('status', 'Concern closed; history and markers retained.');
    }

    public function markers(Request $r, Apprentice $apprentice): RedirectResponse
    {
        abort_unless($this->lead($r, $apprentice), 403);
        $data = $r->validate(['version' => ['required', 'integer'], 'marker_reason' => ['nullable', 'string', 'max:2000'], 'codes' => ['nullable', 'array', 'max:40'], 'codes.*' => ['required', Rule::in(array_keys($this->codes()))], 'register_area' => ['nullable', Rule::in([SupportRegisterArea::SUPPORT, SupportRegisterArea::RETENTION])], 'confirmed' => ['accepted']]);
        DB::transaction(function () use ($r, $apprentice, $data): void {
            $locked = Apprentice::whereKey($apprentice->id)->lockForUpdate()->firstOrFail();
            $this->version($r, $locked);
            $selected = array_values(array_unique($data['codes'] ?? []));
            $im40Area = null;
            if (in_array(SupportRegisterArea::OTHER_CODE, $selected, true)) {
                $existingIm40Area = DB::table('apprentice_markers')
                    ->where('apprentice_id', $apprentice->id)
                    ->where('code', SupportRegisterArea::OTHER_CODE)
                    ->value('register_area');
                $im40Area = SupportRegisterArea::resolveForAssignment(
                    SupportRegisterArea::OTHER_CODE,
                    $data['register_area'] ?? $existingIm40Area
                );
            }
            $locked->inclusion_status68 = count($selected) > 0 ? 'selected' : 'none';
            $locked->version++;
            $locked->save();
            $before = MarkerHistory::codes($apprentice->id);
            DB::table('apprentice_markers')->where('apprentice_id', $apprentice->id)->whereNotIn('code', $selected)->delete();
            foreach (array_diff($selected, $before) as $code) {
                $area = SupportRegisterArea::forCode($code, $code === SupportRegisterArea::OTHER_CODE ? $im40Area : null);
                DB::table('apprentice_markers')->insert(['apprentice_id' => $apprentice->id, 'code' => $code, 'register_area' => $area, 'recorded_by' => $r->user()->id, 'created_at' => now(), 'updated_at' => now()]);
            }
            if ($im40Area !== null) {
                DB::table('apprentice_markers')->where('apprentice_id', $apprentice->id)->where('code', SupportRegisterArea::OTHER_CODE)
                    ->update(['register_area' => $im40Area, 'updated_at' => now()]);
            }
            MarkerHistory::record($apprentice->id, $r->user()->id, 'manual_selection', $before, $data['marker_reason'] ?? null);
            $this->audit($r, $apprentice->id, 0, 'markers_updated');
        });

        return back()->with('status', 'Inclusion markers saved. A support-plan requirement is separate from an approved active plan.');
    }

    public function instruction(Request $r, Apprentice $apprentice): RedirectResponse
    {
        abort_unless(SupportAccess::writer($r->user(), $apprentice) || ExecutiveAccess::enabled($r), 403);
        $data = $r->validate(['draft_text' => ['required', 'string', 'max:10000'], 'private_note' => ['nullable', 'string', 'max:10000'], 'recipient_ids' => ['required', 'array', 'min:1'], 'recipient_ids.*' => ['required', 'integer', Rule::in($this->recipients($apprentice))]]);
        DB::transaction(function () use ($r, $apprentice, $data): void {
            $fresh = Apprentice::whereKey($apprentice->id)->lockForUpdate()->firstOrFail();
            abort_unless(SupportAccess::writer($r->user(), $fresh) || ExecutiveAccess::enabled($r), 403);
            $i = TeachingInstruction::create([...$data, 'recipient_ids' => array_map('intval', array_unique($data['recipient_ids'])), 'apprentice_id' => $apprentice->id]);
            $this->audit($r, $apprentice->id, $i->id, 'instruction_drafted');
        });

        return back()->with('status', 'Instruction draft saved. Tutors cannot see it until approved.');
    }

    public function amendInstruction(Request $r, TeachingInstruction $instruction): RedirectResponse
    {
        abort_unless(SupportAccess::writer($r->user(), $instruction->apprentice) || ExecutiveAccess::enabled($r), 403);
        $data = $r->validate(['version' => ['required', 'integer'], 'draft_text' => ['required', 'string', 'max:10000'], 'private_note' => ['nullable', 'string', 'max:10000'], 'recipient_ids' => ['required', 'array', 'min:1'], 'recipient_ids.*' => ['integer', Rule::in($this->recipients($instruction->apprentice))]]);
        DB::transaction(function () use ($r, $instruction, $data): void {
            $i = TeachingInstruction::whereKey($instruction->id)->lockForUpdate()->firstOrFail();
            $this->version($r, $i);
            $h = $i->history ?? [];
            $h[] = ['event' => 'Draft amended', 'draft_revision' => $i->draft_revision, 'before' => $i->only('draft_text', 'private_note', 'recipient_ids'), 'by' => $r->user()->id, 'at' => now()->toIso8601String()];
            $i->fill(collect($data)->except('version')->all());
            $i->recipient_ids = array_map('intval', array_unique($data['recipient_ids']));
            $i->draft_revision++;
            $i->version++;
            $i->history = $h;
            $i->save();
            $this->audit($r, $i->apprentice_id, $i->id, 'instruction_draft_amended');
        });

        return back()->with('status', 'Instruction draft amended. Any currently approved copy remains unchanged until a new version is approved.');
    }

    public function withdrawInstruction(Request $r, TeachingInstruction $instruction): RedirectResponse
    {
        abort_unless(SupportAccess::approver($r->user(), $instruction->apprentice) || ExecutiveAccess::enabled($r), 403);
        $data = $r->validate(['version' => ['required', 'integer'], 'release_version' => ['required', 'integer'], 'reason' => ['required', 'string', 'max:5000']]);
        DB::transaction(function () use ($r, $instruction, $data): void {
            $i = TeachingInstruction::whereKey($instruction->id)->lockForUpdate()->firstOrFail();
            $this->version($r, $i);
            $release = $i->currentRelease();
            if (! $release || $release['version'] !== $r->integer('release_version')) {
                throw ValidationException::withMessages(['release_version' => 'The approved instruction changed or was already withdrawn. Reopen it.']);
            }
            $release['withdrawn_at'] = now()->toIso8601String();
            $release['withdrawn_by'] = $r->user()->id;
            $release['withdrawal_reason'] = $data['reason'];
            $i->release = $release;
            $h = $i->history ?? [];
            $h[] = ['event' => 'Release withdrawn', 'release' => $release, 'by' => $r->user()->id, 'at' => now()->toIso8601String()];
            $i->history = $h;
            $i->version++;
            $i->save();
            $this->audit($r, $i->apprentice_id, $i->id, 'instruction_withdrawn');
        });

        return back()->with('status', 'Approved instruction withdrawn. It is no longer shown to tutors; its history remains restricted.');
    }

    public function release(Request $r, TeachingInstruction $instruction): RedirectResponse
    {
        abort_unless(SupportAccess::approver($r->user(), $instruction->apprentice) || ExecutiveAccess::enabled($r), 403);
        $r->validate(['version' => ['required', 'integer'], 'confirmed' => ['accepted']]);
        DB::transaction(function () use ($r, $instruction): void {
            $i = TeachingInstruction::whereKey($instruction->id)->lockForUpdate()->firstOrFail();
            $this->version($r, $i);
            if (! $i->hasUnreleasedDraft()) {
                throw ValidationException::withMessages(['confirmed' => 'This instruction is already approved.']);
            }$allowed = $this->recipients($i->apprentice);
            if (array_diff($i->recipient_ids, $allowed)) {
                throw ValidationException::withMessages(['confirmed' => 'A recipient assignment changed. Draft a new instruction for the current recipients.']);
            }if ($i->release) {
                $history = $i->history ?? [];
                $history[] = ['event' => 'Release replaced', 'release' => $i->release, 'acknowledgements' => $i->acknowledgements, 'by' => $r->user()->id, 'at' => now()->toIso8601String()];
                $i->history = $history;
            }
            $i->acknowledgements = [];
            $i->release = ['draft_revision' => $i->draft_revision, 'version' => $i->version, 'text' => $i->draft_text, 'recipient_ids' => $i->recipient_ids, 'approved_by' => $r->user()->id, 'approved_at' => now()->toIso8601String()];
            $i->version++;
            $i->save();
            $this->audit($r, $i->apprentice_id, $i->id, 'instruction_approved');
        });

        return back()->with('status', 'Teaching instruction approved for its named linked tutors. Private notes remain restricted.');
    }

    public function instructions(Request $r, Apprentice $apprentice): View
    {
        abort_unless(Access::tutor($r->user(), $apprentice) || Access::subject($r->user(), $apprentice, 'maths') || Access::subject($r->user(), $apprentice, 'english'), 403);
        $instructions = TeachingInstruction::where('apprentice_id', $apprentice->id)->get()->filter(fn ($i) => $i->currentRelease() && in_array($r->user()->id, $i->release['recipient_ids'], true));

        return view('support.instructions', ['apprentice' => $apprentice, 'instructions' => $instructions]);
    }

    public function acknowledgeInstruction(Request $r, TeachingInstruction $instruction): RedirectResponse
    {
        $a = $instruction->apprentice;
        abort_unless((Access::tutor($r->user(), $a) || Access::subject($r->user(), $a, 'maths') || Access::subject($r->user(), $a, 'english')) && $instruction->currentRelease() && in_array($r->user()->id, $instruction->release['recipient_ids'], true), 403);
        $r->validate(['version' => ['required', 'integer'], 'confirmed' => ['accepted']]);
        DB::transaction(function () use ($r, $instruction): void {
            $i = TeachingInstruction::whereKey($instruction->id)->lockForUpdate()->firstOrFail();
            $this->version($r, $i);
            abort_unless($i->currentRelease() && in_array($r->user()->id, $i->release['recipient_ids'], true), 403);
            $acks = $i->acknowledgements ?? [];
            $acks[(string) $r->user()->id] = now()->toIso8601String();
            $i->acknowledgements = $acks;
            $i->version++;
            $i->save();
            $this->audit($r, $i->apprentice_id, $i->id, 'instruction_read');
        });

        return back()->with('status', 'Instruction acknowledged.');
    }

    public function planPdf(Request $r, SupportPlan $plan): Response
    {
        abort_unless($this->team($r, $plan->apprentice), 403);
        abort_unless($plan->active_plan, 409, 'No approved support-plan snapshot exists.');

        return PortalPdf::response('pdf.support', ['plan' => $plan, 'codes' => $this->codes()], 'GTA-Private-ASP-'.$plan->apprentice->reference.'-'.$plan->id);
    }

    public function plan(Request $r, Apprentice $apprentice, ?SupportPlan $plan = null): View
    {
        abort_unless($this->team($r, $apprentice), 403);
        if ($plan) {
            abort_unless($plan->apprentice_id === $apprentice->id, 404);
        }

        return view('support.plan', ['apprentice' => $apprentice, 'plan' => $plan ?? new SupportPlan, 'concerns' => SupportConcern::where('apprentice_id', $apprentice->id)->whereNotNull('code')->whereNotIn('code', ['IM18', 'IM19', 'IM27', 'IM28', 'IM32', 'IM33'])->get(), 'lead' => $this->lead($r, $apprentice), 'activityStaff' => User::where('active', true)->whereNotIn('role', ['apprentice', 'employer'])->get(['id', 'name']), 'codes' => $this->codes()]);
    }

    public function savePlan(Request $r, Apprentice $apprentice, ?SupportPlan $plan = null): RedirectResponse
    {
        abort_unless($this->team($r, $apprentice), 403);
        if (\App\Support\RoutineSupport::is($plan)) {
            throw ValidationException::withMessages(['fields' => 'Use the routine-support form for this plan. Its non-funded basis is retained.']);
        }
        if ($plan) {
            abort_unless($plan->apprentice_id === $apprentice->id, 404);
        }
        $data = $r->validate(['version' => $plan ? ['required', 'integer'] : ['prohibited'], 'concern_ids' => ['required', 'array', 'min:1'], 'concern_ids.*' => ['required', 'integer', Rule::exists('support_concerns', 'id')->where('apprentice_id', $apprentice->id)->whereNotNull('code')->whereNotIn('code', ['IM18', 'IM19', 'IM27', 'IM28', 'IM32', 'IM33'])], 'fields' => ['required', 'array'], 'fields.type' => ['nullable', Rule::in(['full', 'light_touch'])], 'fields.frequency' => ['nullable', Rule::in(['Every 4 weeks', 'Every 6 weeks', 'Every 8 weeks', 'Quarterly'])], 'fields.funding' => ['nullable', Rule::in(['not_funded', 'awaiting_assessment', 'als_funded'])], 'fields.referral' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'], 'fields.review' => ['nullable', 'date_format:Y-m-d'], 'fields.referred' => ['nullable', 'string', 'max:500'], 'fields.source' => ['nullable', 'string', 'max:1000'], 'fields.barriers' => ['nullable', 'string', 'max:10000'], 'fields.strengths' => ['nullable', 'string', 'max:10000'], 'fields.view' => ['nullable', 'string', 'max:10000'], 'fields.support' => ['nullable', 'string', 'max:10000'], 'fields.rationale' => ['nullable', 'string', 'max:10000']]);
        $saved = DB::transaction(function () use ($r, $apprentice, $plan, $data) {
            $fresh = Apprentice::whereKey($apprentice->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->team($r, $fresh), 403);
            if (! $plan && SupportPlan::where('apprentice_id', $apprentice->id)->where('status', '!=', 'Closed')->exists()) {
                throw ValidationException::withMessages(['fields' => 'A current plan already exists. Open that plan to update it.']);
            }
            $p = $plan ? SupportPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail() : new SupportPlan(['apprentice_id' => $apprentice->id]);
            if ($p->exists) {
                $this->version($r, $p);
                if ($p->status === 'Closed') {
                    throw ValidationException::withMessages(['fields' => 'Closed support history cannot be edited. Start a new plan.']);
                }
            }$ids = array_map('intval', array_unique($data['concern_ids']));
            $codes = SupportConcern::whereIn('id', $ids)->pluck('code', 'id')->all();
            $history = $p->history ?? [];
            $history[] = ['event' => 'draft_saved', 'fields' => $data['fields'], 'codes' => $codes, 'concern_ids' => $ids, 'by' => $r->user()->id, 'at' => now()->toIso8601String()];
            $allowedFields = ['type', 'frequency', 'funding', 'referral', 'review', 'referred', 'source', 'barriers', 'strengths', 'view', 'support', 'rationale'];
            $p->draft = ['fields' => collect($data['fields'])->only($allowedFields)->all(), 'codes' => $codes];
            $p->concern_ids = $ids;
            $p->history = $history;
            if ($p->exists) {
                $p->version++;
            }$p->save();
            $this->audit($r, $apprentice->id, $p->id, 'plan_draft_saved');

            return $p;
        });

        return to_route('support.plan', [$apprentice, $saved])->with('status', 'Support-plan draft saved privately. An existing active version remains unchanged until approval.');
    }

    public function approvePlan(Request $r, SupportPlan $plan): RedirectResponse
    {
        abort_unless($this->lead($r, $plan->apprentice), 403);
        if (\App\Support\RoutineSupport::is($plan)) {
            throw ValidationException::withMessages(['fields' => 'Use the routine-support form for this plan. Its non-funded basis is retained.']);
        }
        $r->validate(['version' => ['required', 'integer'], 'confirmed' => ['accepted'], 'reason' => ['required', 'string', 'max:2000']]);
        DB::transaction(function () use ($r, $plan): void {
            $p = SupportPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $this->version($r, $p);
            if ($p->status === 'Closed' || ($p->active_plan['draft_hash'] ?? null) === hash('sha256', json_encode($p->draft))) {
                throw ValidationException::withMessages(['confirmed' => 'This draft is closed or already active.']);
            }$f = $p->draft['fields'];
            if (($f['funding'] ?? null) === 'als_funded' && ! filled($f['rationale'] ?? null)) {
                throw ValidationException::withMessages(['fields' => 'Record the ALS claim rationale before approval.']);
            }
            foreach (['type', 'referral', 'barriers', 'strengths', 'view', 'support', 'review'] as $key) {
                if (! filled($f[$key] ?? null)) {
                    throw ValidationException::withMessages(['fields' => 'Complete the draft before approval: '.$key]);
                }
            }if ($f['review'] < today()->toDateString() || $f['referral'] > today()->toDateString()) {
                throw ValidationException::withMessages(['fields' => 'Check the referral date and set the next review to today or later.']);
            }$latest = SupportConcern::where('apprentice_id', $p->apprentice_id)->whereIn('id', $p->concern_ids)->lockForUpdate()->pluck('code', 'id')->all();
            if (count($latest) !== count($p->concern_ids) || array_diff(array_values($latest), array_keys($this->codes())) || array_intersect(array_values($latest), ['IM18', 'IM19', 'IM27', 'IM28', 'IM32', 'IM33']) || $latest !== $p->draft['codes']) {
                throw ValidationException::withMessages(['fields' => 'A linked concern code changed. Save a checked draft before approval.']);
            }$active = ['fields' => $f, 'concern_ids' => $p->concern_ids, 'codes' => $latest, 'draft_hash' => hash('sha256', json_encode($p->draft)), 'approved_at' => now()->toIso8601String(), 'approved_by' => $r->user()->id, 'reason' => $r->input('reason')];
            $h = $p->history ?? [];
            $h[] = ['event' => 'approved', 'release' => $active, 'at' => now()->toIso8601String()];
            $p->history = $h;
            $p->active_plan = $active;
            $p->status = 'Active';
            $p->version++;
            $p->save();
            $this->audit($r, $p->apprentice_id, $p->id, 'plan_approved');
        });

        return back()->with('status', 'Exact support-plan version approved. No employer sharing, funding claim or OTJ hours were generated.');
    }

    public const ACTIVITY_TYPES = ['Specialist 1:1 Coaching', 'In-Class Teaching Adjustment', 'Assistive Tech Setup & Support', 'Pastoral & Wellbeing Check-in', 'Workplace Mentor Consultation', 'Assessment & Exam Preparation'];

    public function supportObjective(Request $r, SupportPlan $plan): RedirectResponse
    {
        abort_unless($this->team($r, $plan->apprentice), 403);
        $data = $r->validate(['version'=>['required','integer'],'objective'=>['required','string','max:250']]);
        DB::transaction(function () use ($r, $plan, $data): void {
            $p = SupportPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->team($r, $p->apprentice), 403);
            $this->version($r, $p);
            if ($p->status !== 'Active' || !$p->active_plan) {
                throw ValidationException::withMessages(['objective'=>'Use an active support plan.']);
            }
            $existing = collect($p->activeObjectives())->contains(fn ($item) => strcasecmp($item['title'], $data['objective']) === 0);
            if ($existing) {
                throw ValidationException::withMessages(['objective'=>'This objective is already recorded on the plan.']);
            }
            $p->history = [...($p->history ?? []), [
                'event'=>'support_objective_added', 'approval'=>$p->objectiveApproval(),
                'objective'=>['id'=>(string) Str::uuid(), 'title'=>$data['objective']],
                'by'=>$r->user()->id, 'at'=>now()->toIso8601String(),
            ]];
            $p->version++;
            $p->save();
            $this->audit($r, $p->apprentice_id, $p->id, 'support_objective_added');
        });
        return back()->with('status', 'Support objective saved.');
    }

    public function completeActivityFollowup(Request $r, SupportPlan $plan, string $activity): RedirectResponse
    {
        abort_unless($this->team($r, $plan->apprentice), 403);
        $data = $r->validate(['version'=>['required','integer'],'outcome'=>['required','string','max:1000']]);
        DB::transaction(function () use ($r, $plan, $activity, $data): void {
            $p = SupportPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->team($r, $p->apprentice), 403);
            $this->version($r, $p);
            $items = $p->activities ?? [];
            $index = collect($items)->search(fn ($item) => $item['id'] === $activity);
            $followup = $index === false ? null : ($items[$index]['followup'] ?? null);
            if ($p->status !== 'Active' || !$followup || isset($followup['completed_at'])) {
                throw ValidationException::withMessages(['outcome'=>'This follow-up is unavailable or already complete.']);
            }
            $items[$index]['followup'] = [...$followup, 'completed_at'=>now()->toIso8601String(),
                'completed_by'=>$r->user()->id, 'outcome'=>$data['outcome']];
            $p->activities = $items;
            $p->version++;
            $p->save();
            $this->audit($r, $p->apprentice_id, $p->id, 'support_activity_followup_completed');
        });
        return back()->with(['status' => 'Support activity follow-up completed.', 'support_record_area' => 'actions']);
    }

    public function supportActivity(Request $r, SupportPlan $plan): RedirectResponse
    {
        abort_unless($this->team($r, $plan->apprentice), 403);
        $data = $r->validate(['version' => ['required', 'integer'], 'approved_at' => ['required', 'string'], 'request_id' => ['required', 'uuid'], 'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], 'type' => ['required', Rule::in(self::ACTIVITY_TYPES)], 'minutes' => ['nullable', 'integer', 'min:1', 'max:1440'], 'who' => ['required', 'string'], 'other_name' => ['nullable', 'required_if:who,other', 'string', 'max:250'], 'delivered' => ['required', 'string', 'max:10000'], 'response' => ['nullable', 'string', 'max:10000'], 'impact' => ['nullable', 'string', 'max:10000'],
            'objective_id'=>['nullable','uuid'], 'followup_note'=>['nullable','required_with:followup_due,followup_owner','string','max:1000'],
            'followup_due'=>['nullable','required_with:followup_note','date_format:Y-m-d','after_or_equal:date'],
            'followup_owner'=>['nullable','required_with:followup_note','integer']]);
        DB::transaction(function () use ($r, $plan, $data): void {
            $p = SupportPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->team($r, $p->apprentice), 403);
            $this->version($r, $p);
            if ($p->status !== 'Active' || ! $p->active_plan || $p->active_plan['approved_at'] !== $data['approved_at']) {
                throw ValidationException::withMessages(['approved_at' => 'Open the current active support plan before recording delivered support.']);
            }
            if ($data['date'] < substr($p->active_plan['approved_at'], 0, 10)) {
                throw ValidationException::withMessages(['date' => 'Use an actual support date within the current active plan.']);
            }
            if (collect($p->activities ?? [])->contains('request_id', $data['request_id'])) {
                throw ValidationException::withMessages(['request_id' => 'This activity form was already saved. Open a new form for another activity.']);
            }
            $person = $data['who'] === 'other' ? null : User::whereKey($data['who'])->where('active', true)->whereNotIn('role', ['apprentice', 'employer'])->first();
            if (! $person && $data['who'] !== 'other') {
                throw ValidationException::withMessages(['who' => 'Choose an active named staff member or Other named person.']);
            }
            $objective = $p->activeObjectives()[$data['objective_id'] ?? ''] ?? null;
            if (filled($data['objective_id'] ?? null) && !$objective) {
                throw ValidationException::withMessages(['objective_id'=>'Choose an objective from the current active support plan.']);
            }
            $followup = null;
            if (filled($data['followup_note'] ?? null)) {
                $owner = SupportAccess::owners($p->apprentice)->firstWhere('id', (int) $data['followup_owner']);
                if (!$owner) {
                    throw ValidationException::withMessages(['followup_owner'=>'Choose an authorised support team member.']);
                }
                $followup = ['note'=>$data['followup_note'],'due'=>$data['followup_due'],
                    'owner_id'=>$owner->id,'owner_name'=>$owner->name];
            }
            $activity = [...collect($data)->except('version', 'who', 'other_name','objective_id','followup_note','followup_due','followup_owner')->all(), 'id' => (string) Str::uuid(), 'delivered_by' => ['id' => $person?->id, 'name' => $person?->name ?? $data['other_name'], 'reported' => $person === null], 'recorded_at' => now()->toIso8601String(), 'recorded_by' => $r->user()->id];
            $items = $p->activities ?? [];
            $items[] = [...$activity, 'objective'=>$objective, 'followup'=>$followup];
            $p->activities = $items;
            $p->version++;
            $p->save();
            $this->audit($r, $p->apprentice_id, $p->id, 'delivered_support_recorded');
        });

        return back()->with('status', 'Support activity saved.');
    }

    public function uploadPlanEvidence(Request $r, SupportPlan $plan): RedirectResponse
    {
        abort_unless($this->team($r, $plan->apprentice), 403);
        $data = $r->validate(['version' => ['required', 'integer'], 'file' => PrivateEvidence::rules(), 'purpose' => ['required', 'string', 'max:2000'], 'activity_id' => ['nullable', 'uuid']]);
        $entry = null;
        try {
            DB::transaction(function () use ($r, $plan, $data, &$entry): void {
                $p = SupportPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
                $this->version($r, $p);
                if (! in_array($p->status, ['Draft', 'Active'], true)) {
                    throw ValidationException::withMessages(['file' => 'Closed support records cannot receive new evidence.']);
                }
                if (filled($data['activity_id'] ?? null) && ! collect($p->activities ?? [])->contains('id', $data['activity_id'])) {
                    throw ValidationException::withMessages(['activity_id' => 'Choose an existing activity from this support plan.']);
                }
                $entry = PrivateEvidence::store($r->file('file'), 'support-plan-evidence', $r->user()->id);
                $files = $p->files ?? [];
                $files[] = [...$entry, 'purpose' => $data['purpose'], 'activity_id' => $data['activity_id'] ?? null];
                $p->files = $files;
                $p->version++;
                $p->save();
                $this->audit($r, $p->apprentice_id, $p->id, 'support_evidence_uploaded');
            });
        } catch (\Throwable $error) {
            if ($entry) {
                PrivateEvidence::delete($entry);
            } throw $error;
        }

        return back()->with('status', 'Evidence saved in the restricted support record. No tutor or employer disclosure was made.');
    }

    public function downloadPlanEvidence(Request $r, SupportPlan $plan, string $file): StreamedResponse
    {
        abort_unless($this->team($r, $plan->apprentice), 403);
        $entry = collect($plan->files ?? [])->firstWhere('id', $file);
        abort_unless($entry && PrivateEvidence::exists($entry), 404);

        return PrivateEvidence::download($entry);
    }

    public function reviewPlan(Request $r, SupportPlan $plan): RedirectResponse
    {
        abort_unless($this->team($r, $plan->apprentice), 403);
        $data = $r->validate(['version' => ['required', 'integer'], 'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], 'baseline' => ['required', 'string', 'max:10000'], 'delivered' => ['required', 'string', 'max:10000'], 'impact' => ['required', 'string', 'max:10000'], 'evidence' => ['required', 'string', 'max:10000'], 'direction' => ['required', Rule::in(['continue', 'adjust_support', 'escalate', 'step_down_close'])], 'next' => ['required', 'date_format:Y-m-d', 'after_or_equal:date'], 'notes' => ['nullable', 'string', 'max:10000']]);
        SupportReviewLimits::assertWithinSixMonths($data['date'], $data['next'], 'next');
        DB::transaction(function () use ($r, $plan, $data): void {
            $p = SupportPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $this->version($r, $p);
            if ($p->status !== 'Active' || ! $p->active_plan) {
                throw ValidationException::withMessages(['date' => 'Formal support reviews require an active plan.']);
            }$h = $p->reviews ?? [];
            $last = collect($h)->last();
            if ($data['date'] < substr($p->active_plan['approved_at'], 0, 10) || ($last && $data['date'] < $last['date'])) {
                throw ValidationException::withMessages(['date' => 'A review cannot precede the active plan or previous review.']);
            }$h[] = [...collect($data)->except('version')->all(), 'active_snapshot' => $p->active_plan, 'previous_due' => $p->nextReview(), 'by' => $r->user()->id, 'recorded_at' => now()->toIso8601String()];
            $p->reviews = $h;
            $p->version++;
            $p->save();
            $this->audit($r, $p->apprentice_id, $p->id, 'support_impact_review');
        });

        return back()->with('status', 'Support-impact review saved. Draft changes and funding decisions remain separate.');
    }

    public function closePlan(Request $r, SupportPlan $plan): RedirectResponse
    {
        abort_unless($this->lead($r, $plan->apprentice), 403);
        $r->validate(['version' => ['required', 'integer'], 'outcome' => ['required', 'string', 'max:10000'], 'confirmed' => ['accepted']]);
        DB::transaction(function () use ($r, $plan): void {
            $p = SupportPlan::whereKey($plan->id)->lockForUpdate()->firstOrFail();
            $this->version($r, $p);
            if ($p->status !== 'Active') {
                throw ValidationException::withMessages(['outcome' => 'Only an active plan can be closed.']);
            }$p->status = 'Closed';
            $p->closure_outcome = $r->input('outcome');
            $p->closed_at = now();
            $p->version++;
            $p->save();
            $this->audit($r, $p->apprentice_id, $p->id, 'plan_closed');
        });

        return back()->with('status', 'Support plan closed. History is retained; future support uses a new plan.');
    }

    private function version(Request $r, Model $row): void
    {
        $a = $row instanceof Apprentice ? $row : $row->apprentice;
        $route = $r->route()->getName();
        if ($row instanceof SupportConcern) {
            abort_unless(in_array($route, ['support.classify', 'support.close'], true) ? $this->lead($r, $a) : $this->team($r, $a), 403);
        } elseif ($row instanceof SupportPlan) {
            abort_unless(in_array($route, ['support.plan.approve', 'support.plan.close'], true) ? $this->lead($r, $a) : $this->team($r, $a), 403);
        } elseif ($row instanceof Apprentice) {
            abort_unless($this->lead($r, $a), 403);
        } elseif ($row instanceof TeachingInstruction && $route !== 'support.instruction.ack') {
            abort_unless((in_array($route, ['support.release', 'support.instruction.withdraw'], true) ? SupportAccess::approver($r->user(), $a) : SupportAccess::writer($r->user(), $a)) || ExecutiveAccess::enabled($r), 403);
        }

        if ($row->version !== $r->integer('version')) {
            throw ValidationException::withMessages(['version' => 'This record changed. Reopen before saving.']);
        }
    }

    private function audit(Request $r, int $a, int $id, string $event): void
    {
        if (ExecutiveAccess::enabled($r)) {
            ExecutiveAccess::record($r, $event, 'apprentice:'.$a.'/support:'.$id);
        }
        DB::table('learning_events')->insert(['user_id' => $r->user()->id, 'apprentice_id' => $a, 'kind' => 'support', 'record_id' => $id, 'event' => $event, 'created_at' => now()]);
    }
}
