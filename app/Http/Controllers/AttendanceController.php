<?php

namespace App\Http\Controllers;

use App\Models\Apprentice;
use App\Models\AttendanceMark;
use App\Models\ExtraTraining;
use App\Models\MonthlyScorecard;
use App\Models\RegisterTrainingRecord;
use App\Models\TrainingSession;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\ApprenticeReviewData;
use App\Support\AttendanceLedger;
use App\Support\AttendanceMath as Math;
use App\Support\LearningAccess as Access;
use App\Support\MonthlyDevelopment;
use App\Support\RegisterCreation;
use App\Support\RegisterFollowup;
use App\Support\RegisterPayload;
use App\Support\RegisterTraining;
use App\Support\SessionPlanning;
use App\Support\Workday83;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AttendanceController extends Controller
{
    private function groupAllowed(Request $r, TutorGroup $group): bool
    {
        return Access::manager($r->user()) || ($r->user()->role === 'tutor' && $group->tutor_id === $r->user()->id);
    }

    private function latestSavedOtjDecision(TrainingSession $session): array
    {
        $events = ['register_saved', 'register_draft_saved', 'attendance_saved', 'submitted', 'attendance_corrected'];
        $last = collect($session->history ?? [])
            ->filter(fn ($event) => is_array($event) && in_array($event['event'] ?? null, $events, true))
            ->last();

        $basis = $last['otj_basis'] ?? null;

        return [
            'basis' => is_string($basis) && in_array($basis, ['planned', 'mixed', 'none', 'individual'], true) ? $basis : null,
            'group_minutes' => isset($last['group_otj_minutes']) && is_numeric($last['group_otj_minutes']) ? (int) $last['group_otj_minutes'] : null,
        ];
    }

    private function latestCommittedOtjBasis(TrainingSession $session): ?string
    {
        $events = ['register_saved', 'attendance_saved', 'submitted', 'attendance_corrected'];
        $last = collect($session->history ?? [])
            ->filter(fn ($event) => is_array($event) && in_array($event['event'] ?? null, $events, true))
            ->last();

        $basis = $last['otj_basis'] ?? null;

        return is_string($basis) && in_array($basis, ['planned', 'mixed', 'none', 'individual'], true) ? $basis : null;
    }

    private function sessionAllowed(Request $r, TrainingSession $s): bool
    {
        return RegisterFollowup::canOpen($r->user(), $s);
    }

    public function index(Request $r): View
    {
        $visible = RegisterFollowup::visible($r->user(), includeInactive: true);
        $groups = $visible['groups'];
        $sessions = $visible['sessions'];
        $input = $r->validate(['view' => ['nullable', 'string', Rule::in(RegisterFollowup::VIEWS)], 'group' => ['nullable', 'integer', 'min:1'], 'apprentice' => ['nullable', 'integer', 'min:1'], 'search' => ['nullable', 'string', 'max:250'], 'plan_date' => ['nullable', 'date_format:Y-m-d']]);
        if ($r->filled('group')) {
            abort_unless($groups->contains('id', (int) $input['group']), 404);
            $sessions = $sessions->where('tutor_group_id', (int) $input['group']);
        }
        if ($r->filled('apprentice')) {
            abort_unless(Apprentice::visibleTo($r->user())->whereKey((int) $input['apprentice'])->exists(), 404);
            $sessions = $sessions->filter(fn ($s) => in_array((int) $input['apprentice'], RegisterFollowup::roster($s)['ids'], true));
        }
        $monthlyOutstanding = MonthlyDevelopment::outstanding(
            $r->user(), $groups, $visible['sessions'], isset($input['group']) ? (int) $input['group'] : null,
            isset($input['apprentice']) ? (int) $input['apprentice'] : null
        );
        $search = trim($input['search'] ?? '');
        if ($search !== '') {
            $sessions = $sessions->filter(fn ($s) => mb_stripos($s->name, $search) !== false || mb_stripos($s->group->name, $search) !== false);
        }
        $followup = RegisterFollowup::for($sessions);
        $view = $input['view'] ?? 'all';
        $filtered = ($view === 'all' ? $followup['rows'] : $followup['rows']->where('bucket', $view))->values();
        $page = min(Paginator::resolveCurrentPage(), max(1, (int) ceil($filtered->count() / 25)));
        $registerRows = new LengthAwarePaginator($filtered->forPage($page, 25)->values(), $filtered->count(), 25, $page, ['path' => $r->url(), 'query' => $r->except('page')]);

        $scheduledThisWeek = collect();
        if (! $r->filled('apprentice') && ! $r->filled('search') && $view === 'all') {
            $selectedGroups = $groups->when(isset($input['group']), fn ($all) => $all->where('id', (int) $input['group']));
            $scheduled = $selectedGroups->map(fn ($group) => ['group' => $group, 'occurrence' => \App\Support\WeeklyRegisters::thisWeek($group)])
                ->filter(fn ($row) => $row['occurrence'] !== null);
            if ($scheduled->isNotEmpty()) {
                $opened = TrainingSession::whereIn('tutor_group_id', $scheduled->pluck('group.id'))
                    ->where('regular_week', $scheduled->first()['occurrence']['week'])->pluck('tutor_group_id');
                $memberGroups = Apprentice::whereIn('tutor_group_id', $scheduled->pluck('group.id'))->distinct()->pluck('tutor_group_id');
                $scheduledThisWeek = $scheduled->reject(fn ($row) => $opened->contains($row['group']->id))
                    ->filter(fn ($row) => $memberGroups->contains($row['group']->id)
                        && \App\Support\RegisterCreation::allowed($r->user(), $row['group']))
                    ->sortBy(fn ($row) => [$row['occurrence']['date'], $row['occurrence']['settings']['start'], $row['group']->name])->values();
            }
        }
        $cancelledHistories = $view === 'cancelled' && $filtered->isNotEmpty()
            ? TrainingSession::whereIn('id', $filtered->pluck('session.id'))->get(['id', 'history'])->keyBy('id')
            : collect();
        $cancellationCounts = $view === 'cancelled' ? $filtered->countBy(function (array $row) use ($cancelledHistories) {
            $event = collect($cancelledHistories->get($row['session']->id)?->history ?? [])->last(
                fn ($item) => ($item['event'] ?? null) === 'session_cancelled'
            );

            return \App\Support\ReportedChoices::REGISTER_CANCELLATION[$event['cancellation_reason_code'] ?? '']
                ?? 'No standard reason recorded';
        })->sortKeys() : collect();
        $activeGroups = $groups->where('active', true);
        $plannerGroup = $groups->firstWhere('id', (int) $r->old('tutor_group_id',
            $input['group'] ?? ($activeGroups->count() === 1 ? $activeGroups->first()->id : 0)));
        $plannerDate = $r->old('session_date', $input['plan_date'] ?? today()->toDateString());
        $plannerDate = is_string($plannerDate) ? $plannerDate : '';
        $plannerOptions = $plannerGroup?->active && RegisterCreation::allowed($r->user(), $plannerGroup)
            ? $this->sessionOptions($plannerGroup, preg_match('/^\d{4}-\d{2}-\d{2}$/D', $plannerDate) && strtotime($plannerDate) ? $plannerDate : null)
            : ['subjects' => [], 'timing' => null];

        return view('attendance.index', ['cancellationCounts' => $cancellationCounts, 'plannerDate' => $plannerDate, 'plannerGroupId' => $plannerGroup?->id, 'plannerOptions' => $plannerOptions, 'scheduledThisWeek' => $scheduledThisWeek, 'nextScope83' => Workday83::registerScope($input), 'nextRegister83' => Workday83::nextRegister($r->user(), null, $input), 'groups' => $groups, 'sessions' => $registerRows->getCollection()->pluck('session'), 'weeklyGroupSessions' => $sessions->whereNotNull('regular_week')->groupBy('tutor_group_id'), 'monthlyOutstanding' => $monthlyOutstanding, 'todayRegisterRows' => $followup['rows']->filter(fn ($row) => $row['session']->session_date->isToday())->values(), 'registerRows' => $registerRows, 'registerCounts' => $followup['counts'], 'registerView' => $view, 'registerSearch' => $search]);
    }

    public function planOptions(Request $r, TutorGroup $group): JsonResponse
    {
        abort_unless($group->active && RegisterCreation::allowed($r->user(), $group), 403);
        $date = $r->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? null;
        return response()->json($this->sessionOptions($group, $date))
            ->header('Cache-Control', 'no-store, private');
    }

    private function sessionOptions(TutorGroup $group, ?string $date): array
    {
        $members = Apprentice::where('tutor_group_id', $group->id)->get();
        $timing = $date ? SessionPlanning::weekly($group, $date)['settings'] ?? null : null;

        return [
            'subjects' => array_values(SessionPlanning::options($members, $group, forPlanner: true)),
            'timing' => $timing ? Arr::only($timing, ['start', 'end', 'breaks']) : null,
        ];
    }

    private function planFromSubjects(Request $r): RedirectResponse
    {
        $data = $r->validate([
            'tutor_group_id' => ['required', 'integer'],
            'session_date' => ['required', 'date_format:Y-m-d'],
            'subjects' => ['required_without:other_subject', 'nullable', 'array', 'list', 'min:1', 'max:50'],
            'other_subject' => ['required_without:subjects', 'nullable', 'string', 'max:250'],
            'subjects.*' => ['required', 'string', 'distinct', 'max:120'],
            'timing' => ['required', Rule::in(['weekly', 'custom'])],
            'start_time' => ['exclude_unless:timing,custom', 'required', 'date_format:H:i'],
            'end_time' => ['exclude_unless:timing,custom', 'required', 'date_format:H:i', 'after:start_time'],
            'room_id' => ['nullable', 'integer', Rule::exists('timetable_rooms', 'id')->where('active', true)],
            'breaks_checked' => ['exclude_unless:timing,custom', 'accepted'],
            'breaks' => ['exclude_unless:timing,custom', 'nullable', 'array', 'max:10'],
            'breaks.*.start' => ['nullable', 'required_with:breaks.*.end', 'date_format:H:i'],
            'breaks.*.end' => ['nullable', 'required_with:breaks.*.start', 'date_format:H:i'],
        ]);

        $session = DB::transaction(function () use ($r, $data) {
            $actor = User::whereKey($r->user()->id)->lockForUpdate()->firstOrFail();
            \App\Support\TeachingAllocationChecks::lock();
            $group = TutorGroup::whereKey($data['tutor_group_id'])->lockForUpdate()->firstOrFail();
            $auth = (int) $r->session()->get('auth_version');
            abort_unless($actor->auth_version === $auth && $group->active && RegisterCreation::allowed($actor, $group), 403);
            $members = Apprentice::where('tutor_group_id', $group->id)->orderBy('id')->lockForUpdate()->get();
            $options = SessionPlanning::options($members, $group);
            $ids = $data['subjects'] ?? [];
            if (array_diff($ids, array_keys($options))) {
                throw ValidationException::withMessages(['subjects' => 'Select subjects from this group’s current scheme of work or training plan.']);
            }
            $subjects = array_map(fn ($id) => Arr::only($options[$id], ['subjectId', 'label', 'area']), $ids);
            $labels = array_column($subjects, 'label');
            if (filled($data['other_subject'] ?? null)) {
                $labels[] = $data['other_subject'];
            }

            $weekly = $data['timing'] === 'weekly' ? SessionPlanning::weekly($group, $data['session_date']) : null;
            if ($data['timing'] === 'weekly' && !$weekly) {
                throw ValidationException::withMessages(['timing' => 'Weekly times are unavailable for this date. Check the schedule or use different times.']);
            }
            $timing = $weekly['settings'] ?? ['start' => $data['start_time'], 'end' => $data['end_time']];
            $breaks = $weekly ? $timing['breaks'] : array_values(array_filter($data['breaks'] ?? [], fn ($break) => filled($break['start'] ?? null)));
            if ($weekly && TrainingSession::where('tutor_group_id', $group->id)->where('regular_week', $weekly['week'])->exists()) {
                throw ValidationException::withMessages(['session_date' => 'A weekly register already exists. Open it from Weekly group registers.']);
            }
            $session = RegisterCreation::store($actor, $auth, $group, [
                'name' => Str::limit($labels[0].(count($labels) > 1 ? ' + '.(count($labels) - 1).' more' : ''), 250),
                'planned_learning' => implode("\n", $labels),
                'session_date' => $data['session_date'],
                'start_time' => $timing['start'],
                'end_time' => $timing['end'],
                'room_id' => $data['room_id'] ?? null,
            ], $breaks);
            $session->history = [SessionPlanning::plannedSubjectsEvent($actor, $subjects, $data['other_subject'] ?? null)];
            $session->regular_week = $weekly['week'] ?? null;
            $session->save();

            return $session;
        }, 3);

        return to_route('attendance.show', $session)->with('status', 'Session planned.');
    }

    public function create(Request $r): RedirectResponse
    {
        abort_unless(Access::manager($r->user()) || $r->user()->role === 'tutor', 403);
        if ($r->input('planner') === 'subjects') {
            return $this->planFromSubjects($r);
        }
        $data = $r->validate(['repeat_weeks' => ['nullable', 'integer', 'min:1', 'max:52'], 'tutor_group_id' => ['required', 'integer', Rule::exists('tutor_groups', 'id')->where('active', true)], 'room_id' => ['nullable', 'integer', Rule::exists('timetable_rooms', 'id')->where('active', true)], 'name' => ['required', 'string', 'max:250'], 'session_date' => ['required', 'date_format:Y-m-d'], 'start_time' => ['required', 'date_format:H:i'], 'end_time' => ['required', 'date_format:H:i', 'after:start_time'], 'planned_learning' => ['required', 'string', 'max:10000'], 'breaks_checked' => ['accepted'], 'breaks' => ['nullable', 'array', 'max:10'], 'breaks.*.start' => ['nullable', 'required_with:breaks.*.end', 'date_format:H:i'], 'breaks.*.end' => ['nullable', 'required_with:breaks.*.start', 'date_format:H:i']]);
        $group = TutorGroup::findOrFail($data['tutor_group_id']);
        abort_unless($this->groupAllowed($r, $group), 403);
        $members = Apprentice::where('tutor_group_id', $group->id)->orderBy('id')->get();
        if ($members->isEmpty()) {
            throw ValidationException::withMessages(['tutor_group_id' => 'This group has no apprentices. Assign members first.']);
        }
        if (! Access::manager($r->user()) && $members->contains(fn ($a) => $a->tutor_id !== $r->user()->id)) {
            throw ValidationException::withMessages(['tutor_group_id' => 'Some group members have a different main tutor. An administrator must check the apprentice list.']);
        }
        $breaks = Math::validateBreaks($data['start_time'], $data['end_time'], $data['breaks'] ?? []);
        $s = DB::transaction(function () use ($r, $data, $breaks, $group) {
            $currentActor = User::whereKey($r->user()->id)->lockForUpdate()->firstOrFail();
            \App\Support\TeachingAllocationChecks::lock();
            abort_unless($currentActor->active && $currentActor->auth_version === (int) $r->session()->get('auth_version'), 403);
            $locked = TutorGroup::whereKey($group->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->active && $this->groupAllowed($r, $locked), 403);
            $current = Apprentice::where('tutor_group_id', $group->id)->orderBy('id')->lockForUpdate()->get();
            if ($current->isEmpty() || (! Access::manager($r->user()) && $current->contains(fn ($a) => $a->tutor_id !== $r->user()->id))) {
                throw ValidationException::withMessages(['tutor_group_id' => 'The apprentice list changed. Check the group before planning.']);
            }
            $first = null;
            for ($week = 0; $week < ($data['repeat_weeks'] ?? 1); $week++) {
                $date = Carbon::parse($data['session_date'])->addWeeks($week)->toDateString();
                if (TrainingSession::where('tutor_group_id', $group->id)->whereDate('session_date', $date)->where('state', '!=', 'Cancelled')->where('start_time', '<', $data['end_time'])->where('end_time', '>', $data['start_time'])->exists()) {
                    throw ValidationException::withMessages(['session_date' => 'A planned session already overlaps this group on '.$date.'. No sessions in this request were saved.']);
                }
                $s = RegisterCreation::store($r->user(), (int) $r->session()->get('auth_version'), $locked, array_merge($data, ['session_date' => $date]), $breaks);
                $first ??= $s;
            }

            return $first;
        }, 3);

        return to_route('attendance.show', $s)->with('status', 'Session plan saved. Repeated weeks keep separate registers; no attendance, delivery or OTJ hours inferred.');
    }

    public function show(Request $r, TrainingSession $session): View
    {
        if (! RegisterFollowup::roster($session)['shape']) {
            abort_unless(Access::manager($r->user()), 403);
            abort(422, 'An administrator must check the saved apprentice list before this register can open.');
        }
        abort_unless($this->sessionAllowed($r, $session), 403);

        $session->load('marks');
        $readiness = RegisterFollowup::readiness($session);
        abort_unless($readiness['can_open'], 422, 'The saved session timing needs an administrator source check before this register can open.');
        $members = Apprentice::whereIn('id', $session->members)->orderBy('last_name')->get();
        $month = $session->session_date->format('Y-m');
        $monthlyCards = MonthlyScorecard::whereIn('apprentice_id', $members->pluck('id'))->where('month', $month)->get()->keyBy('apprentice_id');
        $training = RegisterTrainingRecord::find($session->id)?->details ?? [];
        $deliveryDraft = !$training && $session->marks->isEmpty() && $session->delivered_learning === null
            ? ($session->planned_subjects ?? []) : [];

        $sowCatalogue = \App\Support\SchemeOfWork120::catalogue($session->group, $members);
        $sowResolution = \App\Support\SowWeekResolver::resolve($session->group, $session->session_date->toDateString(), $members);
        $sowSuggested = \App\Support\SchemeOfWork120::suggestedNext($sowCatalogue, $session->tutor_group_id, $session->id, $session->session_date->toDateString());
        $plannedWeeks = array_intersect(array_column($sowCatalogue['weeks'], 'id'), array_column($session->planned_subjects, 'subjectId'));
        $plannedWeek = $session->planned_sow_week_id ?: reset($plannedWeeks);
        $sowDefault = $plannedWeek
            ? \App\Support\SchemeOfWork120::findWeek($sowCatalogue, (string) $plannedWeek)
            : ($sowResolution['week'] ?? $sowSuggested);
        $memberProgress = \App\Support\SchemeOfWork120::progressIndicators($members);
        $markerCounts = \App\Support\RegisterMarkerBadges::countsForApprentices($members->pluck('id')->map(fn ($id) => (int) $id)->all());
        $savedOtj = $this->latestSavedOtjDecision($session);

        return view('attendance.session', [
            'session' => $session,
            'savedOtjBasis' => $savedOtj['basis'],
            'savedGroupOtjMinutes' => $savedOtj['group_minutes'],
            'nextScope83' => Workday83::registerScope($r->query()),
            'nextRegister83' => Workday83::nextRegister($r->user(), $session->id, Workday83::registerScope($r->query())),
            'structuredTraining' => $training,
            'trainingOptions' => \App\Support\RegisterTopicChoices::options($sowCatalogue['weeks']) + SessionPlanning::deliveryOptions($session, $members, $training),
            'deliveryDraft' => $deliveryDraft,
            'plannedOtherSubject' => !$training && $session->marks->isEmpty() && $session->delivered_learning === null
                ? collect($session->history ?? [])->firstWhere('event', 'session_planned_subjects')['other_subject'] ?? null : null,
            'members' => $members,
            'registerReadiness' => $readiness,
            'monthlyCards' => $monthlyCards,
            'monthlyDevelopment' => $monthlyCards,
            'sessionMonth' => $month,
            'sowCatalogue' => $sowCatalogue,
            'sowResolution' => $sowResolution,
            'plannedLessonPlan' => $session->planned_lesson_plan ?? $sowResolution['lesson_plan'],
            'sowSuggested' => $sowSuggested,
            'sowDefault' => $sowDefault,
            'plannedSowWeek' => $plannedWeek ? \App\Support\SchemeOfWork120::findWeek($sowCatalogue, (string) $plannedWeek) : null,
            'usePlannedOtjByDefault' => isset($sowDefault['planned_otj_minutes'])
                && (! $session->planned_subjects || (count($session->planned_subjects) === 1 && $plannedWeek))
                && ! collect($session->history ?? [])->contains(fn ($event) => filled($event['other_subject'] ?? null)),
            'memberProgress' => $memberProgress,
            'markerCounts' => $markerCounts,
            'reflectionStarts' => \App\Support\BlockReflection::registerStarts(
                $session, $training['scheme_of_work'] ?? [...($sowDefault ?? []), 'catalogue' => $sowCatalogue['key']], $members, $r->user()
            ),
            'edPrompts' => \App\Support\SchemeOfWork120::edDiscussionPrompts(),
            'tutors' => User::where('active', true)->where('role', 'tutor')->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function newsSuggestions(Request $r, TrainingSession $session): \Illuminate\Http\JsonResponse
    {
        abort_unless($this->sessionAllowed($r, $session), 403);

        return response()->json(\App\Support\RegisterNews::suggestions());
    }

    public function save(Request $r, TrainingSession $session): RedirectResponse
    {
        abort_unless($this->sessionAllowed($r, $session), 403);
        $nextScope83 = Workday83::registerScope($r->input('next_scope', []));
        $data = $r->validate(['save_mode' => ['nullable', 'in:submit,draft'], 'version' => ['required', 'integer'], 'correction_reason' => ['nullable', 'string', 'max:2000'], 'delivered_learning' => ['nullable', 'string', 'max:10000'], 'breaks' => ['sometimes', 'array', 'max:10'], 'breaks.*.start' => ['nullable', 'required_with:breaks.*.end', 'date_format:H:i'], 'breaks.*.end' => ['nullable', 'required_with:breaks.*.start', 'date_format:H:i'], 'marks' => ['required', 'array'], 'marks.*.code' => ['nullable', Rule::in(array_keys(Math::CODES))], 'marks.*.arrival' => ['nullable', 'date_format:H:i'], 'marks.*.departure' => ['nullable', 'date_format:H:i'], 'marks.*.otj_confirmed' => ['nullable', 'boolean'], 'marks.*.minutes' => ['nullable', 'integer', 'min:0'], 'marks.*.comment' => ['nullable', 'string', 'max:2000'], 'marks.*.adjustment' => ['nullable', 'string', 'max:2000'], 'monthly_dev' => ['nullable', 'array'], 'otj_basis' => ['nullable', 'in:individual,planned,mixed,none'], 'group_otj_minutes' => ['nullable', 'integer', 'min:1']]);
        $isDraft = ($data['save_mode'] ?? 'submit') === 'draft';
        $r->validate(array_fill_keys(['training_subjects', 'training_coverage', 'training_confirmed', 'training_custom', 'training_custom_coverage', 'training_note', 'training_exceptions'], ['prohibited']));
        $training = $r->validate([
            'training' => ['sometimes', 'array:vocational,functional_skills,maths,english,embedded_maths_example,embedded_english_example,themes,exceptions,subjects,topic_exceptions,topic_exceptions_present,sow_week,sow_outcome,sow_reason,flexible_day,individual_activities'],
            'training.subjects' => ['nullable', 'array', 'list', 'max:300'],
            'training.subjects.*' => ['required', 'string', 'max:120'],
            'training.topic_exceptions_present' => ['nullable', 'boolean'],
            'training.topic_exceptions' => ['nullable', 'array'],
            'training.topic_exceptions.*' => ['array', 'max:300'],
            'training.topic_exceptions.*.*' => ['nullable', 'in:missed,partial'],
            'training.vocational' => ['nullable', 'string', 'max:3000'],
            'training.functional_skills' => ['nullable', 'string', 'max:3000'],
            'training.maths' => ['nullable', 'string', 'max:3000'],
            'training.english' => ['nullable', 'string', 'max:3000'],
            'training.embedded_maths_example' => ['nullable', 'string', 'max:1000'],
            'training.embedded_english_example' => ['nullable', 'string', 'max:1000'],
            'training.themes' => ['nullable', 'string', 'max:3000'],
            'training.exceptions' => ['nullable', 'array'],
            'training.exceptions.*' => ['array:vocational,functional_skills,themes'],
            'training.exceptions.*.*' => ['nullable', 'in:missed,partial'],
            'training.sow_week' => ['nullable', 'string', 'max:80'],
            'training.sow_outcome' => ['nullable', Rule::in(array_keys(\App\Support\SchemeOfWork120::OUTCOMES))],
            'training.sow_reason' => ['nullable', 'string', 'max:500'],
            'training.flexible_day' => ['nullable', 'boolean'],
            'training.individual_activities' => ['nullable', 'array'],
            'training.individual_activities.*' => ['array:subject,block,ksbs,notes'],
            'training.individual_activities.*.subject' => ['nullable', 'string', 'max:250'],
            'training.individual_activities.*.block' => ['nullable', 'integer', 'between:1,12'],
            'training.individual_activities.*.ksbs' => ['nullable', 'string', 'max:250'],
            'training.individual_activities.*.notes' => ['nullable', 'string', 'max:1000'],
        ])['training'] ?? null;
        $selection = $r->validate([
            'development' => ['nullable', 'array'],
            'development.*' => ['array:enabled,version,ratings,comment'],
            'development.*.enabled' => ['nullable', 'boolean'],
        ]);
        $monthly = array_filter($selection['development'] ?? [], static fn (array $entry): bool => (bool) ($entry['enabled'] ?? false));
        foreach (array_keys($monthly) as $id) {
            if (! is_int($id) || $id <= 0) {
                throw ValidationException::withMessages(['development' => 'A snapshot was supplied for an apprentice who is not on this register.']);
            }
            $prefix = 'development.'.$id.'.';
            $areas = array_keys(ApprenticeReviewData::DEVELOPMENT_AREAS);
            $rules = [
                $prefix.'version' => ['required', 'integer', 'min:0'],
                $prefix.'ratings' => ['required', 'array:'.implode(',', $areas)],
                $prefix.'comment' => ['nullable', 'string', 'max:1000'],
            ];
            foreach ($areas as $area) {
                $rules[$prefix.'ratings.'.$area] = ['required', Rule::in(ApprenticeReviewData::RATINGS)];
            }
            $monthly[$id] = $r->validate($rules)['development'][$id];
        }
        $savedChanges = false;
        DB::transaction(function () use ($r, $session, $data, $monthly, $training, $isDraft, &$savedChanges): void {
            $s = TrainingSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            $this->version($r, $s);
            if ($s->state === 'Cancelled' || ! $s->ended()) {
                throw ValidationException::withMessages(['marks' => 'Save the actual register after this session has ended. Cancelled sessions cannot be marked.']);
            }
            $breaks = $r->has('breaks')
                ? Math::validateBreaks($s->start_time, $s->end_time, $data['breaks'] ?? [])
                : ($s->breaks ?? []);
            $breaksChanged = $r->has('breaks') && $breaks !== ($s->breaks ?? []);
            $ids = $s->members;
            sort($ids);
            $apprentices = Apprentice::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if (array_diff(array_keys($monthly), $apprentices->keys()->all())) {
                throw ValidationException::withMessages(['development' => 'A snapshot was supplied for an apprentice who is not on this register.']);
            }
            if (array_diff(array_map('intval', array_keys($data['marks'])), $ids)) {
                throw ValidationException::withMessages(['marks' => 'A mark was supplied for an apprentice who is not on this register.']);
            }
            abort_unless($this->sessionAllowed($r, $s), 403);
            $trainingRecord = RegisterTrainingRecord::whereKey($s->id)->lockForUpdate()->first();
            if ($training !== null && empty($training['topic_exceptions_present']) && ! isset($training['topic_exceptions'])) {
                $prior = $trainingRecord?->details['topicExceptions'] ?? [];
                $selections = array_flip($training['subjects'] ?? []);
                $training['topic_exceptions'] = array_map(fn ($topics) => array_intersect_key($topics, $selections), $prior);
            }
            $sowCatalogue = $training !== null ? \App\Support\SchemeOfWork120::catalogue($s->group, $apprentices) : null;
            $matchedWeek = null;
            if ($training !== null && filled($training['sow_week'] ?? null)) {
                $sowSuggested = \App\Support\SchemeOfWork120::suggestedNext($sowCatalogue, $s->tutor_group_id, $s->id, $s->session_date->toDateString());
                $sowWeekId = (string) $training['sow_week'];
                $sowOutcome = (string) ($training['sow_outcome'] ?? 'full');
                $sowReason = trim((string) ($training['sow_reason'] ?? ''));
                $matchedWeek = $sowWeekId === 'outside' ? null : \App\Support\SchemeOfWork120::findWeek($sowCatalogue, $sowWeekId);
                $savedSow = $trainingRecord?->details['scheme_of_work'] ?? [];
                $sameWeek = $sowWeekId === ($savedSow['week_id'] ?? null);
                if ($sowWeekId !== 'outside' && ! $matchedWeek && ! $sameWeek) {
                    throw ValidationException::withMessages(['training.sow_week' => 'Choose a valid Scheme of Work block and week for this group.']);
                }
                $needsReason = $sowWeekId === 'outside' || (! $sameWeek && $sowSuggested && $sowWeekId !== $sowSuggested['id']) || $sowOutcome !== 'full';
                if ($needsReason && $sowReason === '') {
                    throw ValidationException::withMessages(['training.sow_reason' => 'Record a short reason when delivery is partial, out of sequence, or outside the scheme of work.']);
                }
                $weekSnapshot = $sameWeek ? $savedSow : [
                    'week_id' => $sowWeekId,
                    'catalogue' => $sowCatalogue['key'],
                    'block' => $matchedWeek['block'] ?? null,
                    'week' => $matchedWeek['week'] ?? null,
                    'subject' => $matchedWeek['subject'] ?? 'Outside scheme of work',
                    'description' => $matchedWeek['description'] ?? '',
                    ...array_intersect_key($matchedWeek ?? [], array_flip(['block_week', 'session'])),
                ];
                $training['scheme_of_work'] = [
                    ...$weekSnapshot,
                    'outcome' => $sowOutcome,
                    'reason' => $sowReason !== '' ? $sowReason : null,
                ];
            } elseif ($training !== null && ! empty($trainingRecord?->details['scheme_of_work']) && ! array_key_exists('sow_week', $training)) {
                $training['scheme_of_work'] = $trainingRecord->details['scheme_of_work'];
            }
            $details = $training === null ? $trainingRecord?->details : RegisterTraining::details($training, $ids, empty($training['subjects']) ? []
                : \App\Support\RegisterTopicChoices::options($sowCatalogue['weeks']) + SessionPlanning::deliveryOptions($s, $apprentices, $trainingRecord?->details ?? []));
            $trainingChanged = $details !== null && ($trainingRecord
                ? $trainingRecord->details !== $details : ((bool) $details['items'] || ! empty($details['scheme_of_work']) || ! empty($details['individual_activities']) || ! empty($details['embedded_maths_example']) || ! empty($details['embedded_english_example'])));
            if (! $isDraft && $trainingChanged && $s->regular_week === null) {
                $r->validate(['weekly_confirmed' => ['accepted']]);
            }
            $before = $s->marks()->get()->toArray();
            $basis = $data['otj_basis'] ?? 'individual';
            $sow = $details['scheme_of_work'] ?? [];
            $groupMinutes = match ($basis) {
                'planned' => $matchedWeek['planned_otj_minutes'] ?? null,
                'mixed' => isset($data['group_otj_minutes']) ? (int) $data['group_otj_minutes'] : null,
                'none' => 0,
                default => null,
            };
            $sessionParts = Math::parts($s->start_time, $s->end_time, $s->start_time, $s->end_time, $breaks);
            $sessionMinutes = array_sum(array_map(fn ($part) => $part[1] - $part[0], $sessionParts));
            if (! $isDraft && $basis !== 'individual') {
                $r->validate(['weekly_confirmed' => ['accepted']]);
                if ($basis === 'planned' && ($groupMinutes === null || $groupMinutes > $sessionMinutes || ($sow['outcome'] ?? null) !== 'full'
                    || in_array('functional_skills', array_column($details['items'] ?? [], 'area'), true))) {
                    throw ValidationException::withMessages(['otj_basis' => 'Use actual eligible group minutes if the full scheme of work session was not delivered within the available time, or English or maths was recorded separately.']);
                }
                if ($basis === 'mixed' && ($groupMinutes === null || $groupMinutes > $sessionMinutes)) {
                    throw ValidationException::withMessages(['group_otj_minutes' => 'Enter eligible group minutes within the session time after breaks.']);
                }
                if ($groupMinutes > 0 && ! filled($data['delivered_learning'] ?? null) && isset($sow['block']) && ($sow['outcome'] ?? null) === 'full') {
                    $data['delivered_learning'] = $sow['subject'];
                }
            }
            $vocationalTopics = array_column(array_filter($details['items'] ?? [], fn ($item) => $item['area'] === 'vocational'), 'subjectId');
            $writes = [];
            foreach ($ids as $id) {
                $v = $data['marks'][$id] ?? [];
                $code = $v['code'] ?? null;
                $attended = in_array($code, ['O', 'T'], true);
                $confirmed = ! $isDraft && ($basis === 'individual' ? (bool) ($v['otj_confirmed'] ?? false) : ($attended && $groupMinutes > 0));
                $parts = [];
                $minutes = null;
                $otjDecision = null;
                if (! $isDraft && $basis === 'individual' && $confirmed && $details && array_diff(array_column($details['items'], 'area'), ['vocational'])
                    && ! isset($v['minutes'])) {
                    throw ValidationException::withMessages(['marks.'.$id.'.minutes' => 'Enter eligible OTJ minutes separately for mixed training.']);
                }
                if ($attended) {
                    if (($basis !== 'individual' || $isDraft) && $code === 'O' && ! filled($v['arrival'] ?? null) && ! filled($v['departure'] ?? null)) {
                        $v['arrival'] = substr($s->start_time, 0, 5);
                        $v['departure'] = substr($s->end_time, 0, 5);
                    }
                    if (! filled($v['arrival'] ?? null) || ! filled($v['departure'] ?? null) || $v['departure'] <= $v['arrival']) {
                        throw ValidationException::withMessages(['marks' => 'Record actual arrival and departure for attended training.']);
                    }
                    $parts = Math::parts($v['arrival'], $v['departure'], $s->start_time, $s->end_time, $breaks);
                    if (! $parts) {
                        throw ValidationException::withMessages(['marks' => 'Attendance must overlap the session and leave eligible time after exclusions.']);
                    }
                    if ($isDraft) {
                        $confirmed = false;
                        $minutes = null;
                        $otjDecision = null;
                    } elseif ($confirmed) {
                        if (! filled($data['delivered_learning'] ?? null)) {
                            throw ValidationException::withMessages(['delivered_learning' => 'Record the eligible learning delivered before confirming OTJ.']);
                        }
                        $attendanceMinutes = array_sum(array_map(fn ($part) => $part[1] - $part[0], $parts));
                        $proposal = $groupMinutes === null ? $attendanceMinutes : min($groupMinutes, $attendanceMinutes);
                        $trainingException = ! empty($details['exceptions'][$id]['vocational'])
                            || array_intersect(array_keys($details['topicExceptions'][$id] ?? []), $vocationalTopics);
                        if ($basis !== 'individual' && ($code === 'T' || $parts !== $sessionParts || $trainingException)
                            && (! filled($v['minutes'] ?? null) || ! filled($v['adjustment'] ?? null))) {
                            throw ValidationException::withMessages(['marks.'.$id.'.minutes' => 'Enter the eligible minutes this apprentice received and give a short reason, including where zero applies.']);
                        }
                        $minutes = filled($v['minutes'] ?? null) ? (int) $v['minutes'] : $proposal;
                        if ($minutes > $proposal) {
                            throw ValidationException::withMessages(['marks' => 'Confirmed minutes cannot exceed actual eligible attendance.']);
                        }
                        if ($minutes < $proposal && ! filled($v['adjustment'] ?? null)) {
                            throw ValidationException::withMessages(['marks' => 'Explain the reduction from proposed eligible minutes.']);
                        }
                        $otjDecision = $minutes === 0 ? 'explicit_none' : 'eligible';
                        if ($minutes > 0) {
                            $extras = ExtraTraining::where('apprentice_id', $id)->whereDate('training_date', $s->session_date)->whereNull('withdrawn_at')->whereNotNull('approval')->get();
                            foreach ($extras as $extra) {
                                if (Math::overlap($parts, $extra->parts)) {
                                    throw ValidationException::withMessages(['marks' => 'This time overlaps approved extra-training OTJ for the apprentice.']);
                                }
                            }
                        }
                        $existing = AttendanceMark::with('session')->where('apprentice_id', $id)->where('otj_confirmed', true)->where('otj_minutes', '>', 0)->where('training_session_id', '!=', $s->id)->whereHas('session', fn ($q) => $q->whereDate('session_date', $s->session_date)->where('state', '!=', 'Cancelled'))->get();
                        foreach ($existing as $other) {
                            if ($minutes > 0 && Math::overlap($parts, $other->parts ?? [])) {
                                throw ValidationException::withMessages(['marks' => 'This time overlaps another confirmed OTJ entry for the apprentice.']);
                            }
                        }
                    } elseif ($basis === 'none') {
                        $minutes = 0;
                        $otjDecision = 'explicit_none';
                    }
                } else {
                    if ($confirmed || (int) ($v['minutes'] ?? 0) > 0) {
                        throw ValidationException::withMessages(['marks' => 'This attendance code cannot generate OTJ hours.']);
                    }
                    $minutes = $code ? 0 : null;
                }
                $writes[$id] = ['code' => $code, 'arrival' => in_array($code, ['O', 'T'], true) ? $v['arrival'] : null, 'departure' => in_array($code, ['O', 'T'], true) ? $v['departure'] : null, 'parts' => $parts, 'otj_minutes' => $minutes, 'otj_confirmed' => $confirmed, 'otj_decision' => $otjDecision, 'recorded_by' => $r->user()->id, 'comment' => $v['comment'] ?? null, 'adjustment' => $v['adjustment'] ?? null];
            }
            if (! $isDraft && $s->regular_week !== null) {
                foreach ($writes as $id => $mark) {
                    if (! $mark['code']) {
                        throw ValidationException::withMessages(['marks.'.$id.'.code' => 'Mark every apprentice before submitting the weekly register.']);
                    }
                }
                $r->validate(['weekly_confirmed' => ['accepted']]);
            }
            $previousCommittedBasis = $this->latestCommittedOtjBasis($s);
            $otjBasisChanged = $previousCommittedBasis !== null && $previousCommittedBasis !== $basis;
            $unchanged = ! $isDraft && ! $breaksChanged && ! $trainingChanged && ! $otjBasisChanged && $before && RegisterPayload::same($before, $writes, $s->delivered_learning, $data['delivered_learning'] ?? null);
            if (! $unchanged) {
                if (! $isDraft && $before && ! filled($data['correction_reason'] ?? null)) {
                    throw ValidationException::withMessages(['correction_reason' => 'Explain the correction to this saved register.']);
                }
                foreach ($writes as $id => $values) {
                    AttendanceMark::updateOrCreate(['training_session_id' => $s->id, 'apprentice_id' => $id], $values);
                }
                if ($breaksChanged) {
                    $s->breaks = $breaks;
                }
                $h = $s->history ?? [];
                $eventName = $isDraft ? 'register_draft_saved' : 'register_saved';
                $h[] = ['event' => $eventName, 'by' => $r->user()->id, 'at' => now()->toIso8601String(), 'correction_reason' => $data['correction_reason'] ?? null, 'before_marks' => $before, 'before_delivered' => $s->delivered_learning, 'otj_basis' => $basis, 'group_otj_minutes' => $groupMinutes];
                $s->history = $h;
                $s->delivered_learning = $data['delivered_learning'] ?? null;
                $s->version++;
                $s->save();
                $this->audit($r, $s, $eventName);
                $savedChanges = true;
            }
            if ($details !== null) {
                RegisterTraining::save($trainingRecord, $s, $details, $r->user()->id, $data['correction_reason'] ?? null);
            }
            if (! $isDraft) {
                \App\Support\VocationalFsExamples::syncFromRegister($s, RegisterTrainingRecord::whereKey($s->id)->first(), $r->user()->id, $data['correction_reason'] ?? null);
            }
            foreach ($ids as $id) {
                if (isset($monthly[$id])) {
                    $entry = $monthly[$id];
                    MonthlyDevelopment::save($r->user(), $apprentices[$id], $s, (int) $entry['version'], $entry['ratings'], $entry['comment'] ?? '');
                }
            }
            foreach ((array) ($data['monthly_dev'] ?? []) as $aid => $payload) {
                if (empty($payload['save'])) {
                    continue;
                }
                $target = Apprentice::findOrFail((int) $aid);
                try {
                    MonthlyDevelopment::save(
                        $r->user(),
                        $target,
                        $s,
                        (int) ($payload['version'] ?? 0),
                        (array) ($payload['ratings'] ?? []),
                        (string) ($payload['comment'] ?? '')
                    );
                } catch (\InvalidArgumentException $ex) {
                    throw ValidationException::withMessages(['development' => $ex->getMessage()]);
                }
            }
        });

        if ($savedChanges && ! $isDraft) {
            \App\Support\AttendanceFollowup::syncAfterRegisterSave($session->fresh(), $r->user());
        }

        if ($isDraft) {
            return back()->with('status', 'Register draft saved. No OTJ hours are confirmed until the register is submitted.');
        }

        if ($r->input('after_save') === 'next') {
            $next = Workday83::nextRegister($r->user(), $session->id, $nextScope83);

            if ($next) {
                return to_route('attendance.show', ['session'=>$next['session'], ...$nextScope83, ...Workday83::returnParameters($r)])
                    ->with('status', 'Register saved.');
            }

            return redirect()->to(Workday83::returnUrl($r) ?? route('attendance.index', $nextScope83))
                ->with('status', 'Register saved. No further due registers.');
        }

        return back()->with('status', 'Register saved. Only explicitly confirmed eligible minutes enter the session OTJ subtotal.');
    }

    public function cancel(Request $r, TrainingSession $session): RedirectResponse
    {
        abort_unless($this->sessionAllowed($r, $session), 403);
        $data = $r->validate([
            'version' => ['required', 'integer'],
            'cancellation_reason_code' => ['nullable', Rule::in(array_keys(\App\Support\ReportedChoices::REGISTER_CANCELLATION))],
            'reason' => ['nullable', 'required_without:cancellation_reason_code', 'required_if:cancellation_reason_code,other', 'string', 'max:2000'],
        ]);
        $code = $data['cancellation_reason_code'] ?? null;
        $reason = $data['reason'] ?? \App\Support\ReportedChoices::REGISTER_CANCELLATION[$code];
        $cancelled = DB::transaction(function () use ($r, $session, $code, $reason): bool {
            $s = TrainingSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->sessionAllowed($r, $s), 403);
            if ($s->state === 'Cancelled') {
                return false;
            }
            $this->version($r, $s);
            $h = $s->history ?? [];
            $h[] = ['event' => 'session_cancelled', 'by' => $r->user()->id, 'at' => now()->toIso8601String(), 'reason' => $reason, 'cancellation_reason_code' => $code, 'before_state' => $s->state];
            $s->history = $h;
            $s->state = 'Cancelled';
            $s->cancellation_reason = $reason;
            $s->version++;
            $s->save();
            $this->audit($r, $s, 'cancelled');

            return true;
        });

        if ($cancelled) {
            \App\Support\SaveAndNotifyService::recordExternalCancellation($session->fresh(), $r->user(), $reason);
        }

        return back()->with('status', $cancelled
            ? 'Session cancelled. Attendance and OTJ totals exclude this session.'
            : 'This session was already cancelled.');
    }

    public function assignCoverTutor(Request $r, TrainingSession $session): RedirectResponse
    {
        abort_unless(Access::manager($r->user()), 403);
        $data = $r->validate([
            'version' => ['required', 'integer'],
            'cover_tutor_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where(fn ($q) => $q->where('active', true)->where('role', 'tutor'))],
            'cover_reason' => ['nullable', 'required_with:cover_tutor_id', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($r, $session, $data): void {
            $s = TrainingSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            $this->version($r, $s);
            $coverId = filled($data['cover_tutor_id'] ?? null) ? (int) $data['cover_tutor_id'] : null;
            if ($coverId !== null) {
                $coverClash = TrainingSession::query()
                    ->where('id', '!=', $s->id)
                    ->whereDate('session_date', $s->session_date->toDateString())
                    ->where('state', '!=', 'Cancelled')
                    ->where('start_time', '<', $s->end_time)
                    ->where('end_time', '>', $s->start_time)
                    ->where(fn ($q) => $q->where('cover_tutor_id', $coverId)
                        ->orWhere(fn ($q2) => $q2->whereNull('cover_tutor_id')->whereHas('group', fn ($gq) => $gq->where('tutor_id', $coverId))))
                    ->first();
                if ($coverClash) {
                    throw ValidationException::withMessages([
                        'cover_tutor_id' => 'This cover tutor already has an overlapping session on '.$s->session_date->toDateString().' (Register #'.$coverClash->id.').',
                    ]);
                }
            }
            $s->cover_tutor_id = $coverId;
            $s->cover_authorized_by = $coverId ? $r->user()->id : null;
            $s->cover_authorized_at = $coverId ? now() : null;
            $s->cover_reason = $coverId ? trim((string) ($data['cover_reason'] ?? '')) : null;
            $h = $s->history ?? [];
            $h[] = [
                'event' => $coverId ? 'cover_tutor_assigned' : 'cover_tutor_cleared',
                'by' => $r->user()->id,
                'at' => now()->toIso8601String(),
                'cover_tutor_id' => $coverId,
                'reason' => $s->cover_reason,
            ];
            $s->history = $h;
            $s->version++;
            $s->save();
            $this->audit($r, $s, $coverId ? 'cover_tutor_assigned' : 'cover_tutor_cleared');
        });

        return back()->with('status', filled($data['cover_tutor_id'] ?? null)
            ? 'Session-scoped cover tutor authorised for this register only.'
            : 'Cover tutor authorisation cleared for this session.');
    }

    public function apprentice(Request $r, Apprentice $apprentice): View
    {
        abort_unless(Access::training($r->user(), $apprentice), 403);
        $ledger = AttendanceLedger::forIds([$apprentice->id])[$apprentice->id];

        return view('attendance.apprentice', ['apprentice' => $apprentice, 'otjHeadline' => \App\Support\OtjPosition::headline(\App\Support\OtjPosition::forApprentice($apprentice)), ...$ledger]);
    }

    private function version(Request $r, TrainingSession $s): void
    {
        if ($s->version !== $r->integer('version')) {
            throw ValidationException::withMessages(['version' => 'This session changed. Reopen before saving.']);
        }
    }

    private function audit(Request $r, TrainingSession $s, string $event): void
    {
        foreach ($s->members as $id) {
            DB::table('learning_events')->insert(['user_id' => $r->user()->id, 'apprentice_id' => $id, 'kind' => 'session', 'record_id' => $s->id, 'event' => $event, 'created_at' => now()]);
        }
    }
}
