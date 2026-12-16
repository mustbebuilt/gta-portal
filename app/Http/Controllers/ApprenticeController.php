<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveApprenticeRequest;
use App\Models\Apprentice;
use App\Models\Employer;
use App\Models\LearningTask;
use App\Models\MonthlyScorecard;
use App\Models\Programme;
use App\Models\TutorGroup;
use App\Models\User;
use App\Support\ApprenticeList;
use App\Support\AssignmentHistory;
use App\Support\DirectoryCatalog;
use App\Support\EmployerActions;
use App\Support\EntryContext;
use App\Support\LearningAccess;
use App\Support\MonthlyDevelopment;
use App\Support\OtjPosition;
use App\Support\TaskCatalogue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ApprenticeController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        Gate::authorize('viewAny', Apprentice::class);
        $filters = ApprenticeList::filters($request->query());
        $search = $filters['search'] ?? '';
        $scope = Apprentice::visibleTo($request->user())
            ->whereNotIn('id', \App\Models\ProgrammeOutcome::closed()->select('apprentice_id'));

        if ($request->boolean('direct') && trim($search) !== '') {
            $trimmed = trim($search);
            $exactRef = (clone $scope)
                ->whereRaw('LOWER(reference) = ?', [mb_strtolower($trimmed)])
                ->first();
            if ($exactRef && Gate::forUser($request->user())->allows('view', $exactRef)) {
                return to_route('apprentices.show', $exactRef);
            }
        }

        $options = [
            'group' => TutorGroup::whereIn('id', (clone $scope)->select('tutor_group_id'))->orderBy('name')->pluck('name', 'id'),
            'programme' => Programme::whereIn('id', (clone $scope)->select('programme_id'))->orderBy('name')->pluck('name', 'id'),
        ];
        if (LearningAccess::manager($request->user())) {
            $options['tutor'] = User::whereIn('id', (clone $scope)->select('tutor_id'))->orderBy('name')->pluck('name', 'id');
        } else {
            unset($filters['tutor']);
        }

        $query = $scope->with(['tutor', 'programmeRecord', 'groupRecord']);
        foreach (['group' => 'tutor_group_id', 'programme' => 'programme_id', 'tutor' => 'tutor_id'] as $key => $field) {
            if (isset($filters[$key])) {
                $query->where($field, $filters[$key]);
            }
        }
        foreach (preg_split('/\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY) as $term) {
            $query->where(fn ($q) => $q->where('reference', 'like', '%'.$term.'%')
                ->orWhere('first_name', 'like', '%'.$term.'%')
                ->orWhere('last_name', 'like', '%'.$term.'%'));
        }

        $query->orderBy('last_name')->orderBy('first_name')->orderBy('id');
        if ($request->boolean('direct') && trim($search) !== '' && (clone $query)->count() === 1) {
            $singleMatch = (clone $query)->first();
            if ($singleMatch && Gate::forUser($request->user())->allows('view', $singleMatch)) {
                return to_route('apprentices.show', $singleMatch);
            }
        }
        $records = (clone $query)->paginate(15);
        if ($records->currentPage() > $records->lastPage()) {
            $records = $query->paginate(15, ['*'], 'page', $records->lastPage());
        }
        unset($filters['page']);
        $records->appends($filters);
        $returnFilters = $filters + ($records->currentPage() > 1 ? ['page' => $records->currentPage()] : []);

        $rolScoresByApprentice = collect();
        if (\App\Support\SupportAccess::hasRetention($request->user())) {
            $pageIds = $records->getCollection()->pluck('id')->all();
            $allowedRetentionIds = array_values(array_intersect($pageIds, \App\Support\SupportAccess::ids($request->user())));
            if ($allowedRetentionIds !== []) {
                $rolScoresByApprentice = \App\Models\RolScore::whereIn(
                    'id',
                    \App\Models\RolScore::selectRaw('MAX(id)')->whereIn('apprentice_id', $allowedRetentionIds)->groupBy('apprentice_id')
                )->get()->keyBy('apprentice_id');
            }
        }

        return view('apprentices.index', compact('records', 'search', 'filters', 'returnFilters', 'options', 'rolScoresByApprentice'));
    }

    public function create(): View
    {
        Gate::authorize('create', Apprentice::class);

        return view('apprentices.form', ['apprentice' => new Apprentice, 'recruitmentChoices' => array_intersect_key(EntryContext::choices(), EntryContext::RECRUITMENT_FIELDS), 'tutors' => $this->tutors(), 'linkedOptions' => $this->linkedOptions()]);
    }

    public function store(SaveApprenticeRequest $request): RedirectResponse
    {
        $record = DB::transaction(function () use ($request) {
            if ($request->filled('tutor_group_id')) \App\Support\TeachingAllocationChecks::lock();
            $recruitmentFields = array_keys(EntryContext::RECRUITMENT_FIELDS);
            $record = Apprentice::create($request->safe()->except(['version', ...$recruitmentFields, ...\App\Support\ApprenticeAlerts::INPUTS]));
            \App\Support\TeachingAllocationChecks::checkAssignment($record);
            $recruitment = array_filter($request->safe()->only($recruitmentFields), fn ($value) => $value !== null);
            if ($recruitment !== []) {
                EntryContext::save($request->user(), $record, ['stage' => 'Application', ...$recruitment], 0);
            }
            if($request->boolean('change_alert_preferences')) { \App\Support\ApprenticeAlerts::apply($record,$request->user(),$request->session()->get('auth_version'),$request->validated());$record->save(); }
            AssignmentHistory::record($record, $request->user()->id, null);
            $this->audit($request, $record, 'created');

            return $record;
        }, 3);

        \App\Support\DestinationMilestones::sync($record);
        return to_route('apprentices.show', $record)->with('status', 'Apprentice record saved.');
    }

    public function show(Request $request, Apprentice $apprentice): View
    {
        Gate::authorize('view', $apprentice);
        \App\Support\EmployerTransferService::applyDue($apprentice->id);
        $apprentice->refresh();
        \App\Support\RecentPortalRecords::recordApprentice($request, $apprentice);
        $listOrigin = ApprenticeList::origin($request);
        $workContext = \App\Support\Workday83::returnParameters($request);
        $approvedPlan = \App\Support\DeliveryPlan::approved($apprentice);
        $archived = \App\Models\ProgrammeOutcome::closed()->where('apprentice_id', $apprentice->id)->exists();
        $monthly = LearningAccess::training($request->user(), $apprentice)
            ? MonthlyScorecard::where('apprentice_id', $apprentice->id)->whereNotNull('development')->orderByDesc('month')->first()
            : null;

        $trainingAccess = LearningAccess::training($request->user(), $apprentice);
        $receipts = $trainingAccess ? \App\Support\RegisterTraining::receipts($apprentice->id) : [];
        $coverage = $trainingAccess
            ? \App\Support\RegisterTraining::coverage($apprentice, $receipts, $approvedPlan)
            : [];
        $canRetention = \App\Support\SupportAccess::hasRetention($request->user(), $apprentice);
        $rolScores = $canRetention
            ? \App\Models\RolScore::where('apprentice_id', $apprentice->id)->orderByDesc('calculated_at')->orderByDesc('id')->limit(5)->get()
            : collect();
        $rolScore = $rolScores->first();
        $rolMovement = $canRetention ? \App\Support\RetentionFollowupSignals::scoreMovement($rolScores) : null;
        $rolAction = $canRetention
            ? \App\Models\RolReviewAction::where('apprentice_id', $apprentice->id)->where('status', \App\Models\RolReviewAction::STATUS_OPEN)->first()
            : null;

        return view('apprentices.show', [
            'overview83' => \App\Support\Workday83::apprentice($request->user(), $apprentice, $approvedPlan),
            'listUrl' => route('apprentices.index', $listOrigin['list'] ?? []),
            'progressUrl' => route('progress66.index', ['apprentice'=>$apprentice->id, 'from_record'=>1, ...$listOrigin, ...$workContext]),
            'approvedPlan' => $approvedPlan,
            'planStatus' => \App\Support\DeliveryPlan::statusSummary($apprentice),
            'archived' => $archived,
            'otjHeadline' => $trainingAccess ? OtjPosition::headline(OtjPosition::forApprentice($apprentice)) : null,
            'apprentice' => $apprentice->load(['tutor', 'programmeRecord', 'employerRecord', 'groupRecord', 'mentor', 'careersAdviser', 'mathsTutor', 'englishTutor']),
            'developmentMonth' => $monthly?->month,
            'trainingReceipts' => $receipts,
            'canRetention' => $canRetention,
            'rolScore' => $rolScore,
            'rolMovement' => $rolMovement,
            'rolAction' => $rolAction,
            'trainingCoverage' => $coverage,
            'latestDevelopment' => $monthly ? MonthlyDevelopment::read($monthly) : null,
        ]);
    }

    public function edit(Request $request, Apprentice $apprentice): View|\Illuminate\Http\Response
    {
        Gate::authorize('update', $apprentice);

        if ($request->filled('link_employer')) {
            abort_if(\App\Models\ProgrammeOutcome::closed()->where('apprentice_id', $apprentice->id)->exists(), 404);
            $target = $request->validate(['link_employer'=>['required','integer','min:1']]);
            $employer = Employer::where('active', true)->findOrFail($target['link_employer']);
            $access = $apprentice->employer_id === $employer->id ? EmployerActions::directoryContact($apprentice, $employer) : null;
            $directoryState = EmployerActions::directoryState($apprentice, $employer);
            $transferPreview = $apprentice->employer_id !== $employer->id
                ? \App\Support\EmployerTransferService::preview($apprentice, $employer, today()->toDateString())
                : null;

            return response()->view('setup68.link-employer', compact('apprentice', 'employer', 'access', 'directoryState', 'transferPreview'))
                ->header('Cache-Control', 'no-store, private');
        }

        return view('apprentices.form', ['apprentice' => $apprentice, 'tutors' => $this->tutors($apprentice), 'linkedOptions' => $this->linkedOptions($apprentice)]);
    }

    public function update(SaveApprenticeRequest $request, Apprentice $apprentice): RedirectResponse
    {
        DB::transaction(function () use ($request, $apprentice) {
            \App\Support\TeachingAllocationChecks::lock();
            $locked = Apprentice::whereKey($apprentice->id)->lockForUpdate()->firstOrFail();
            if ($locked->version !== (int) $request->validated('version')) {
                throw ValidationException::withMessages(['version' => 'This record changed while you were editing. Reopen it before making further changes.']);
            }
            $beforeLinks = $locked->only(AssignmentHistory::KEYS);
            $locked->fill($request->safe()->except(['version',...\App\Support\ApprenticeAlerts::INPUTS]));
            if ($locked->isDirty(['employer_id', 'employer'])) {
                throw ValidationException::withMessages(['employer_id' => 'Use Change employer to save the link and its effective date together.']);
            }
            if ($locked->isDirty('programme_id') && LearningTask::where('apprentice_id', $locked->id)->exists() && ! TaskCatalogue::historyMatches($locked)) {
                throw ValidationException::withMessages(['programme_id' => 'Assigned programme task history cannot be transferred to another programme automatically. Keep the current mapping until a controlled programme transfer is available.']);
            }
            if($request->boolean('change_alert_preferences')) { \App\Support\ApprenticeAlerts::apply($locked,$request->user(),$request->session()->get('auth_version'),$request->validated()); }
            $recheckAllocation = $locked->isDirty(['tutor_group_id', 'programme_id', 'start_date']);
            $locked->version++;
            $locked->save();
            if ($recheckAllocation) \App\Support\TeachingAllocationChecks::checkAssignment($locked);
            AssignmentHistory::record($locked, $request->user()->id, $beforeLinks);
            $this->audit($request, $locked, 'updated');
        }, 3);

        \App\Support\DestinationMilestones::sync($apprentice);
        if ($apprentice->tutor_group_id) {
            \App\Support\GroupRegisterSync::syncUpcomingRegisters(TutorGroup::findOrFail($apprentice->tutor_group_id));
        }
        return to_route('apprentices.show', $apprentice)->with('status', 'Changes saved.');
    }

    public function assignGroup(Request $request, Apprentice $apprentice): RedirectResponse
    {
        Gate::authorize('update', $apprentice);
        $data = $request->validate([
            'tutor_group_id' => ['required', 'integer', 'exists:tutor_groups,id'],
        ]);
        $group = TutorGroup::where('active', true)->findOrFail((int) $data['tutor_group_id']);
        $synced = \App\Support\GroupRegisterSync::assignApprentice($apprentice, $group);
        $this->audit($request, $apprentice, 'group_assigned');

        return to_route('apprentices.show', $apprentice)
            ->with('status', 'Assigned to '.$group->name.($synced > 0 ? ' and added to '.$synced.' upcoming register(s).' : '.'));
    }

    public function changeTutorForm(Request $request, Apprentice $apprentice): View
    {
        Gate::authorize('update', $apprentice);
        abort_if(\App\Models\ProgrammeOutcome::closed()->where('apprentice_id', $apprentice->id)->exists(), 404);
        $apprentice->loadMissing(['tutor', 'groupRecord.tutor', 'programmeRecord']);

        $impact = [
            'current_tutor' => $apprentice->tutor?->name ?? 'Not assigned',
            'group_label' => $apprentice->groupLabel() ?? 'Not assigned',
            'group_tutor' => $apprentice->groupRecord?->tutor?->name ?? 'Not assigned',
            'programme_label' => $apprentice->programmeLabel() ?? 'Programme not recorded',
            'awaiting_marking_count' => LearningTask::where('apprentice_id', $apprentice->id)->where('status', 'Awaiting marking')->count(),
            'open_reviews_count' => \App\Models\ProgressReviewDraft::where('apprentice_id', $apprentice->id)->whereNotIn('state', ['Completed', 'Cancelled', 'Superseded'])->count(),
            'upcoming_appointments_count' => \App\Models\ReviewAppointment::where('apprentice_id', $apprentice->id)->where('state', 'Published')->where('starts_at', '>=', now())->count(),
            'open_tutor_actions_count' => \App\Models\SmartAction::where('apprentice_id', $apprentice->id)->where('owner', 'Tutor')->get()->reject(fn ($a) => in_array($a->currentStatus(), ['Completed', 'Closed'], true))->count(),
        ];

        $tutors = $this->tutors($apprentice)->reject(fn (User $t): bool => (int) $t->id === (int) $apprentice->tutor_id)->values();

        return view('apprentices.change-tutor', compact('apprentice', 'impact', 'tutors'));
    }

    public function changeTutorSave(Request $request, Apprentice $apprentice): RedirectResponse
    {
        Gate::authorize('update', $apprentice);
        abort_if(\App\Models\ProgrammeOutcome::closed()->where('apprentice_id', $apprentice->id)->exists(), 404);

        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'tutor_id' => ['required', 'integer', 'exists:users,id'],
            'reason' => ['nullable', 'string', 'max:500'],
            'confirm_tutor_change' => ['accepted'],
        ], [
            'confirm_tutor_change.accepted' => 'Confirm that you have checked the Tutor reassignment impact preview before saving.',
        ]);

        $newTutor = User::where('active', true)->where('role', 'tutor')->findOrFail((int) $data['tutor_id']);
        if ((int) $newTutor->id === (int) $apprentice->tutor_id) {
            throw ValidationException::withMessages(['tutor_id' => 'Choose a different Tutor from the current main Tutor.']);
        }

        DB::transaction(function () use ($request, $apprentice, $newTutor, $data): void {
            $locked = Apprentice::whereKey($apprentice->id)->lockForUpdate()->firstOrFail();
            if ((int) $locked->version !== (int) $data['version']) {
                throw ValidationException::withMessages(['version' => 'This record changed while you were editing. Reopen it before making further changes.']);
            }
            $beforeLinks = $locked->only(AssignmentHistory::KEYS);
            $locked->tutor_id = $newTutor->id;
            $locked->version++;
            $locked->save();
            AssignmentHistory::record($locked, $request->user()->id, $beforeLinks);
            $this->audit($request, $locked, 'tutor_changed');
        }, 3);

        return to_route('apprentices.show', $apprentice->fresh())
            ->with('status', 'Main Tutor changed to '.$newTutor->name.'. Open marking and active reviews transferred; historical decisions retain their original author.');
    }

    private function tutors(?Apprentice $apprentice = null): Collection
    {
        return User::where(fn ($q) => $q->where('role', 'tutor')->where('active', true))
            ->when($apprentice?->tutor_id, fn ($q) => $q->orWhere('id', $apprentice->tutor_id))
            ->orderBy('name')->get();
    }

    private function linkedOptions(?Apprentice $apprentice = null): array
    {
        $options = [];
        foreach (['programme_id' => Programme::class, 'employer_id' => Employer::class, 'tutor_group_id' => TutorGroup::class] as $field => $model) {
            $options[$field] = DirectoryCatalog::options($model::query(), $apprentice?->$field);
        }
        foreach (['mentor_id' => 'mentor', 'careers_adviser_id' => 'careers_adviser', 'maths_tutor_id' => 'maths_tutor', 'english_tutor_id' => 'english_tutor'] as $field => $role) {
            $subject = $field === 'maths_tutor_id' ? 'maths' : ($field === 'english_tutor_id' ? 'english' : null);
            $query = isset(\App\Support\StaffDuties::LABELS[$role])
                ? \App\Support\StaffDuties::query(User::query(), $role)
                : User::where('role', $role)->when($subject, fn ($q) => $q->whereIn('subject_scope', [$subject, 'both']));
            $options[$field] = DirectoryCatalog::options($query, $apprentice?->$field);
        }

        return $options;
    }

    private function audit(Request $request, Apprentice $record, string $event): void
    {
        DB::table('audit_events')->insert(['user_id' => $request->user()->id, 'apprentice_id' => $record->id, 'event' => $event, 'created_at' => now()]);
    }
}
