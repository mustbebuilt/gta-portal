<?php

namespace App\Http\Controllers;

use App\Models\Apprentice;
use App\Models\LearningTask;
use App\Models\ProgressReviewDraft;
use App\Models\SmartAction;
use App\Models\SmartActionDismissal;
use App\Support\BlockTitleResolver;
use App\Support\LearningAccess as Access;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SmartActionController extends Controller
{
    public static function worklistAllowed(\App\Models\User $user): bool
    {
        return $user->active && (
            in_array($user->role, ['admin', 'ceo', 'tutor', 'apprentice', 'mentor'], true)
            || \App\Support\StaffDuties::has($user, 'mentor')
            || ($user->role === 'manager' && \App\Support\CentreManagerAccess::workspace($user))
        );
    }

    public function worklist(Request $r): View|RedirectResponse
    {
        $user = $r->user();
        abort_unless($user && self::worklistAllowed($user), 403);

        if ($user->role === 'apprentice') {
            $profile = \App\Support\ApprenticeExperience::profile($user);
            abort_unless($profile && Access::training($user, $profile), 403);

            return to_route('actions.index', $profile);
        }

        $search = trim((string) $r->query('search', ''));
        $filter = (string) $r->query('filter', 'open');
        $scope = Apprentice::visibleTo($user)
            ->whereNotIn('id', \App\Models\ProgrammeOutcome::closed()->select('apprentice_id'));

        if ($search !== '') {
            foreach (preg_split('/\s+/u', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $term) {
                $scope->where(fn ($q) => $q->where('reference', 'like', '%'.$term.'%')
                    ->orWhere('first_name', 'like', '%'.$term.'%')
                    ->orWhere('last_name', 'like', '%'.$term.'%'));
            }
        }

        $apprentices = $scope->with(['tutor', 'programmeRecord', 'groupRecord'])
            ->orderBy('last_name')->orderBy('first_name')->orderBy('id')
            ->get()
            ->filter(fn (Apprentice $a): bool => Access::training($user, $a))
            ->values();

        $actionsByApprentice = $apprentices->isEmpty()
            ? collect()
            : SmartAction::with('task')
                ->whereIn('apprentice_id', $apprentices->pluck('id'))
                ->orderBy('action_number')
                ->orderBy('id')
                ->get()
                ->groupBy('apprentice_id');

        $rows = [];
        $totals = ['people_open' => 0, 'overdue' => 0, 'due_upcoming' => 0, 'with_tutor' => 0, 'completed' => 0];

        foreach ($apprentices as $apprentice) {
            $items = $actionsByApprentice->get($apprentice->id, collect());
            $openItems = $items->reject(fn (SmartAction $a): bool => in_array($a->currentStatus(), ['Completed', 'Closed'], true))->values();
            $overdueItems = $openItems->filter(fn (SmartAction $a): bool => $a->overdue())->values();
            $upcomingItems = $openItems->reject(fn (SmartAction $a): bool => $a->overdue())->values();
            $withTutorCount = $openItems->filter(fn (SmartAction $a): bool => $a->currentStatus() === 'With tutor')->count();
            $completedCount = $items->filter(fn (SmartAction $a): bool => $a->currentStatus() === 'Completed')->count();

            if ($openItems->isNotEmpty()) {
                $totals['people_open']++;
            }
            $totals['overdue'] += $overdueItems->count();
            $totals['due_upcoming'] += $upcomingItems->count();
            $totals['with_tutor'] += $withTutorCount;
            $totals['completed'] += $completedCount;

            $include = match ($filter) {
                'overdue' => $overdueItems->isNotEmpty(),
                'due' => $upcomingItems->isNotEmpty(),
                'with_tutor' => $withTutorCount > 0,
                'completed' => $completedCount > 0,
                'all' => true,
                default => $openItems->isNotEmpty(),
            };

            if (! $include) {
                continue;
            }

            $earliestOverdue = $overdueItems
                ->map(fn (SmartAction $a) => $a->deadline()?->toDateString())
                ->filter()
                ->sort()
                ->first();
            $nextDue = $upcomingItems
                ->map(fn (SmartAction $a) => $a->deadline()?->toDateString())
                ->filter()
                ->sort()
                ->first();

            $rows[] = [
                'apprentice' => $apprentice,
                'open' => $openItems,
                'overdue' => $overdueItems,
                'upcoming' => $upcomingItems,
                'with_tutor_count' => $withTutorCount,
                'completed_count' => $completedCount,
                'earliest_overdue' => $earliestOverdue,
                'next_due' => $nextDue,
            ];
        }

        usort($rows, fn (array $x, array $y): int => [
            $x['overdue']->isEmpty() ? 1 : 0,
            $x['earliest_overdue'] ?? '9999-12-31',
            $x['next_due'] ?? '9999-12-31',
            $x['apprentice']->last_name,
        ] <=> [
            $y['overdue']->isEmpty() ? 1 : 0,
            $y['earliest_overdue'] ?? '9999-12-31',
            $y['next_due'] ?? '9999-12-31',
            $y['apprentice']->last_name,
        ]);

        return view('actions.worklist', compact('rows', 'totals', 'filter', 'search'));
    }

    private function manage(Request $r, Apprentice $a): bool
    {
        return Access::manager($r->user()) || Access::tutor($r->user(), $a);
    }

    public function index(Request $r, Apprentice $apprentice): View
    {
        abort_unless(Access::training($r->user(), $apprentice), 403);
        $actions = SmartAction::with('task')->where('apprentice_id', $apprentice->id)->orderBy('action_number')->orderBy('created_at')->get();
        $filtered = $actions->filter(fn ($a) => (! $r->query('owner') || $a->owner === $r->query('owner')) && (! $r->query('state') || $a->currentStatus() === $r->query('state')) && match ($r->query('due')) {
            'overdue' => $a->overdue(),'today' => $a->deadline()?->isToday() && ! in_array($a->currentStatus(), ['Completed', 'Closed'], true),'checks' => ! $a->deadline(),default => true
        });

        $manage = $this->manage($r, $apprentice);
        $counts = $actions->countBy(fn (SmartAction $action) => $action->currentStatus());
        $closed = $filtered->filter(fn (SmartAction $action) => $action->currentStatus() === 'Closed');
        [$completed, $open] = $filtered->reject(fn (SmartAction $action) => $action->currentStatus() === 'Closed')->partition(fn (SmartAction $action) => $action->currentStatus() === 'Completed');
        $open = $open->sortBy(fn (SmartAction $action) => [
            $manage ? ($action->currentStatus() !== 'With tutor') : ($action->owner !== 'Apprentice' || $action->currentStatus() !== 'To do'),
            $action->deadline()?->toDateString() ?? '9999-12-31',
            $action->action_number ?? $action->id,
        ]);

        $review = $this->reviewContext($r, $apprentice);

        return view('actions.index', compact('apprentice', 'open', 'completed', 'closed', 'counts', 'manage', 'review'));
    }

    public function proposals(Request $r, Apprentice $apprentice): View
    {
        abort_unless($this->manage($r,$apprentice),403);

        return view('actions.proposals',['apprentice'=>$apprentice,...\App\Support\ActionProposals::forApprentice($apprentice)]);
    }

    public function form(Request $r, Apprentice $apprentice, ?SmartAction $action = null): View|RedirectResponse
    {
        abort_unless($this->manage($r, $apprentice), 403);
        if ($action) {
            abort_unless($action->apprentice_id === $apprentice->id, 404);
        }

        $proposalTask = null; $sourceBinding = null;
        $sourceTaskId = $r->filled('source_task_id')
            ? $r->integer('source_task_id')
            : (! $action && is_numeric(old('source_task_id')) ? (int) old('source_task_id') : null);
        if ($sourceTaskId) {
            abort_if($action, 404);
            $proposalTask = LearningTask::where('apprentice_id', $apprentice->id)->where('status', '!=', 'Approved')->findOrFail($sourceTaskId);
            $existing = SmartAction::where('apprentice_id', $apprentice->id)
                ->get()
                ->first(fn (SmartAction $item) => in_array($proposalTask->id, $item->allLinkedTaskIds(), true));
            if ($existing) {
                return redirect()->to(route('actions.index', [$apprentice, ...\App\Support\Workday83::returnParameters($r)]).'#action-'.$existing->id);
            }
            if (! $proposalTask->due_date) {
                throw ValidationException::withMessages(['learning_task_id' => 'Set a deadline on the task before adding its target.']);
            }
            $sourceBinding = \App\Support\ActionProposals::binding($proposalTask);
            $blockLabel = BlockTitleResolver::format($apprentice, (int) ($proposalTask->block ?? 0));
            if ($proposalTask->status === 'Referred') {
                $action = new SmartAction([
                    'title' => 'Correct and resubmit '.$proposalTask->reference.': '.$proposalTask->title,
                    'owner' => 'Apprentice',
                    'method' => 'linked-task',
                    'learning_task_id' => $proposalTask->id,
                    'evidence_method' => 'portal',
                    'relevance' => 'correction',
                    'learning_reference' => $blockLabel,
                ]);
            } else {
                $action = new SmartAction([
                    'title' => 'Complete '.$proposalTask->reference.': '.$proposalTask->title,
                    'owner' => 'Apprentice',
                    'due_date' => $proposalTask->due_date,
                    'method' => 'outcomes',
                    'learning_task_id' => $proposalTask->id,
                    'evidence_method' => 'portal',
                    'relevance' => 'block',
                    'learning_reference' => $blockLabel,
                    'smart_data' => [
                        'criteria' => 'Submit '.$proposalTask->reference.': '.$proposalTask->title.' on the portal for tutor check.',
                        'observable' => true,
                    ],
                ]);
            }
        }

        if (!$action && $r->boolean('otj')) {
            $open = SmartAction::where('apprentice_id', $apprentice->id)
                ->where('relevance', SmartAction::OTJ_CATCHUP)->where('status', '!=', 'Completed')->first();
            if ($open) {
                return redirect()->to(route('actions.index', $apprentice).'#action-'.$open->id);
            }
            $action = new SmartAction([
                'method' => 'outcomes',
                'relevance' => SmartAction::OTJ_CATCHUP,
                'learning_reference' => 'Off-the-job training catch-up',
            ]);
        }

        $review = $this->reviewContext($r, $apprentice);

        return view('actions.form', ['review'=>$review, 'proposalTask'=>$proposalTask,'sourceBinding'=>$sourceBinding,'apprentice' => $apprentice, 'action' => $action ?? new SmartAction, 'tasks' => LearningTask::where('apprentice_id', $apprentice->id)->where('status', 'Referred')->get()]);
    }

    public function save(Request $r, Apprentice $apprentice, ?SmartAction $action = null): RedirectResponse
    {
        abort_unless($this->manage($r, $apprentice), 403);
        if ($action) {
            abort_unless($action->apprentice_id === $apprentice->id, 404);
        }
        $isSimple = ! $action && $r->input('entry_mode') === 'simple';
        if ($isSimple) {
            $raw = $r->validate([
                'entry_mode' => ['required', 'in:simple'],
                'creation_token' => ['nullable', 'string', 'max:64'],
                'source_task_id' => ['nullable', 'required_with:source_binding', 'integer'],
                'source_binding' => ['nullable', 'required_with:source_task_id', 'string', 'size:64'],
                'linked_task_ids' => ['nullable', 'array', 'min:1'],
                'linked_task_ids.*' => ['integer'],
                'title' => ['required', 'string', 'max:2000'],
                'owner' => ['required', Rule::in(SmartAction::OWNERS)],
                'due_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
                'evidence_method' => ['nullable', Rule::in(['portal', 'worksheet', 'observation', 'discussion', 'other'])],
                'relevance' => ['nullable', Rule::in(['block', 'englishmaths', 'correction', 'review', 'workplace', 'other', SmartAction::OTJ_CATCHUP])],
                'learning_reference' => ['nullable', 'string', 'max:250'],
                'support' => ['nullable', 'string', 'max:2000'],
                'version' => ['prohibited'],
            ]);
            $hasGrouped = ! empty($raw['linked_task_ids']);
            $data = [
                'creation_token' => $raw['creation_token'] ?? null,
                'source_task_id' => $raw['source_task_id'] ?? null,
                'source_binding' => $raw['source_binding'] ?? null,
                'linked_task_ids' => $raw['linked_task_ids'] ?? null,
                'title' => $raw['title'],
                'owner' => $raw['owner'],
                'due_date' => $raw['due_date'],
                'method' => $hasGrouped ? 'linked-task' : 'outcomes',
                'criteria' => $raw['title'],
                'observable' => true,
                'evidence_method' => $raw['evidence_method'] ?? 'portal',
                'relevance' => $raw['relevance'] ?? ($hasGrouped ? 'correction' : 'review'),
                'learning_reference' => filled($raw['learning_reference'] ?? null) ? $raw['learning_reference'] : 'Agreed target',
                'support' => filled($raw['support'] ?? null) ? $raw['support'] : 'None',
                'achievable' => true,
                'agreed' => true,
                'learning_task_id' => $hasGrouped ? (int) $raw['linked_task_ids'][0] : null,
            ];
        } else {
            $data = $r->validate(['creation_token' => ['nullable', 'string', 'max:64'], 'source_task_id' => ['nullable','required_with:source_binding','integer'], 'source_binding' => ['nullable','required_with:source_task_id','string','size:64'], 'title' => ['required', 'string', 'max:2000'], 'owner' => ['required', Rule::in(SmartAction::OWNERS)], 'due_date' => ['nullable', 'date_format:Y-m-d'], 'method' => ['required', Rule::in(['quantity', 'outcomes', 'linked-task'])], 'quantity' => ['nullable', 'required_if:method,quantity', 'integer', 'min:1'], 'unit' => ['nullable', 'required_if:method,quantity', Rule::in(['questions', 'exercises', 'worksheets', 'tasks', 'jobcards', 'evidence', 'other'])], 'custom_unit' => ['nullable', 'required_if:unit,other', 'string', 'max:100'], 'criteria' => ['nullable', 'required_if:method,outcomes', 'string', 'max:5000'], 'observable' => ['exclude_unless:method,outcomes', 'accepted'], 'evidence_method' => ['required', Rule::in(['portal', 'worksheet', 'observation', 'discussion', 'other'])], 'relevance' => ['required', Rule::in(['block', 'englishmaths', 'correction', 'review', 'workplace', 'other', SmartAction::OTJ_CATCHUP])], 'learning_reference' => ['required', 'string', 'max:250'], 'support' => ['required', 'string', 'max:2000'], 'achievable' => ['accepted'], 'agreed' => ['accepted'], 'learning_task_id' => ['nullable', 'required_if:method,linked-task', 'integer'], 'version' => $action ? ['required', 'integer'] : ['prohibited']]);
        }

        DB::transaction(function () use ($r, $apprentice, $action, $data, $isSimple): void {
            $fresh = Apprentice::whereKey($apprentice->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->manage($r,$fresh),403);
            $creationToken = ! $action && filled($data['creation_token'] ?? null) ? (string) $data['creation_token'] : null;
            if ($creationToken !== null) {
                $existingTokenAction = SmartAction::where('apprentice_id', $fresh->id)
                    ->where('creation_token', $creationToken)
                    ->lockForUpdate()
                    ->first();
                if ($existingTokenAction) {
                    return;
                }
            }
            $a = $action ? SmartAction::whereKey($action->id)->lockForUpdate()->firstOrFail() : new SmartAction(['apprentice_id' => $apprentice->id, 'created_by' => $r->user()->id]);
            if ($a->exists) {
                $this->version($r, $a);
                if ($a->currentStatus() !== 'To do') {
                    throw ValidationException::withMessages(['title' => 'Reopen an action in To do before changing its target.']);
                }
            }
            if ($data['relevance'] === SmartAction::OTJ_CATCHUP) {
                if ($data['method'] === 'linked-task') {
                    throw ValidationException::withMessages(['method' => 'Record an OTJ catch-up as its own measurable action.']);
                }
                $duplicate = SmartAction::where('apprentice_id', $fresh->id)
                    ->where('relevance', SmartAction::OTJ_CATCHUP)->where('status', '!=', 'Completed')
                    ->when($a->exists, fn ($query) => $query->whereKeyNot($a->id))->exists();
                if ($duplicate) {
                    throw ValidationException::withMessages(['relevance' => 'This apprentice already has an open OTJ catch-up action. Open it in the Action Plan.']);
                }
            }

            $existingActions = SmartAction::where('apprentice_id', $apprentice->id)
                ->when($a->exists, fn ($q) => $q->where('id', '!=', $a->id))
                ->get();
            $usedTaskIds = $existingActions->flatMap(fn (SmartAction $item) => $item->allLinkedTaskIds())->all();

            $linked = null;
            $linkedTaskIds = null;
            if (! empty($data['linked_task_ids'])) {
                $requestedIds = collect($data['linked_task_ids'])->map(fn ($id) => (int) $id)->unique()->values()->all();
                $groupedTasks = LearningTask::where('apprentice_id', $apprentice->id)
                    ->whereIn('id', $requestedIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                if ($groupedTasks->count() !== count($requestedIds) || $groupedTasks->contains(fn (LearningTask $t) => $t->status !== 'Referred')) {
                    throw ValidationException::withMessages(['linked_task_ids' => 'Choose referred tasks belonging to this apprentice.']);
                }
                if (count(array_intersect($requestedIds, $usedTaskIds)) > 0) {
                    throw ValidationException::withMessages(['linked_task_ids' => 'One or more selected tasks already belong to an existing SMART action.']);
                }
                $blocks = $groupedTasks->pluck('block')->unique();
                $dueDates = $groupedTasks->map(fn (LearningTask $t) => $t->due_date?->toDateString() ?? '')->unique();
                if ($blocks->count() > 1 || $dueDates->count() > 1 || $dueDates->first() === '') {
                    throw ValidationException::withMessages(['linked_task_ids' => 'Grouped tasks must share the same block and due date.']);
                }
                $linkedTaskIds = $groupedTasks->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
                $linked = $groupedTasks->first();
            } elseif ($data['method'] === 'linked-task') {
                $linked = LearningTask::where('apprentice_id', $apprentice->id)->lockForUpdate()->find($data['learning_task_id']);
                if (! $linked || (! $a->exists && $linked->status !== 'Referred')) {
                    throw ValidationException::withMessages(['learning_task_id' => 'Choose a referred task belonging to this apprentice.']);
                }
                if (in_array($linked->id, $usedTaskIds, true)) {
                    throw ValidationException::withMessages(['learning_task_id' => 'This task already has an action. Open the existing action.']);
                }
            }

            $sourceTask = null;
            if (filled($data['source_task_id'] ?? null)) {
                $sourceTask = LearningTask::where('apprentice_id', $apprentice->id)->lockForUpdate()->find((int) $data['source_task_id']);
                if ($a->exists || ! $sourceTask || ! $sourceTask->due_date || \App\Support\ActionProposals::binding($sourceTask) !== $data['source_binding']) {
                    throw ValidationException::withMessages(['source_binding' => 'The proposed source task or decision changed. Reopen the proposal and agree the current target.']);
                }
                if (in_array($sourceTask->id, $usedTaskIds, true)) {
                    throw ValidationException::withMessages(['learning_task_id' => 'This task already has an action. Open the existing action.']);
                }
                if ($data['method'] === 'linked-task' && (! $linked || $linked->id !== $sourceTask->id)) {
                    throw ValidationException::withMessages(['source_binding' => 'The proposed source task or decision changed. Reopen the proposal and agree the current target.']);
                }
            }

            if ($a->exists && $a->learning_task_id && $a->method === 'linked-task' && (! $linked || $linked->id !== $a->learning_task_id)) {
                throw ValidationException::withMessages(['learning_task_id' => 'An existing linked action keeps its original task.']);
            }
            if (! $linked && ! $isSimple) {
                $r->validate(['due_date' => ['required', 'date_format:Y-m-d', Rule::when(! $a->exists || $a->due_date?->toDateString() !== ($data['due_date'] ?? null), 'after_or_equal:today')]]);
            } elseif ($a->exists && $linked && filled($data['due_date'] ?? null) && $data['due_date'] !== $linked->due_date?->toDateString()) {
                $r->validate(['due_date' => ['date_format:Y-m-d', Rule::when($a->due_date?->toDateString() !== $data['due_date'], 'after_or_equal:today')]]);
            }

            $measure = match (true) {
                $linkedTaskIds !== null => 'Approval of '.count($linkedTaskIds).' linked tasks',
                $data['method'] === 'quantity' => $data['quantity'].' '.($data['unit'] === 'other' ? $data['custom_unit'] : $data['unit']),
                $data['method'] === 'outcomes' => $data['criteria'],
                default => 'Approval of linked task '.$linked->reference,
            };
            $dueOverride = $linkedTaskIds !== null
                ? null
                : ($linked && $data['method'] === 'linked-task'
                    ? ($a->exists && filled($data['due_date'] ?? null) && $data['due_date'] !== $linked->due_date?->toDateString() ? $data['due_date'] : $a->due_date?->toDateString())
                    : ($data['due_date'] ?? null));
            $history = $a->history ?? [];
            $history[] = ['event' => 'target_saved', 'proposal_source' => filled($data['source_task_id']??null) ? ['task_id'=>(int)$data['source_task_id'],'binding'=>$data['source_binding']] : null, 'title' => $data['title'], 'measure' => $measure, 'due_date' => $dueOverride ?? $linked?->due_date?->toDateString(), 'by' => $r->user()->id, 'at' => now()->toIso8601String()];
            $a->fill(collect($data)->only('title', 'owner', 'method', 'evidence_method', 'relevance', 'learning_reference', 'support')->all());
            $a->learning_task_id = $linked?->id ?? $sourceTask?->id ?? $a->learning_task_id;
            if ($linkedTaskIds !== null) {
                $a->linked_task_ids = $linkedTaskIds;
            }
            $a->due_date = $dueOverride;
            $a->measure = $measure;
            $a->smart_data = collect($data)->only('quantity', 'unit', 'custom_unit', 'criteria', 'observable', 'achievable', 'agreed')->all();
            $a->history = $history;
            if ($a->exists) {
                $a->version++;
            } else {
                $a->action_number = \App\Support\ActionNumbering::allocate($fresh);
                $a->creation_token = $creationToken;
            }
            $a->save();
            $this->audit($r, $a, 'target_saved');
        });

        $review = $this->reviewContext($r, $apprentice);
        $workContext = \App\Support\Workday83::returnParameters($r);
        if ($review) {
            return redirect()->to(route('reviews.edit', [$apprentice, $review, ...$workContext]).'#review-3')->with('status', 'Target saved.');
        }

        return to_route('actions.index', [$apprentice, ...$workContext])->with('status', 'SMART action saved. Linked tasks retain their own deadlines and tutor decisions.');
    }

    public function progress(Request $r, SmartAction $action): RedirectResponse
    {
        abort_unless(Access::training($r->user(), $action->apprentice), 403);
        $manage = $this->manage($r, $action->apprentice);
        $data = $r->validate([
            'version' => ['required', 'integer'],
            'intent' => ['required', Rule::in(['submit', 'complete', 'return', 'close_without_achievement'])],
            'evidence_note' => ['nullable', 'string', 'max:20000'],
            'feedback' => ['nullable', 'string', 'max:20000'],
            'closure_reason' => ['nullable', 'string', 'max:2000'],
            'completion_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);
        DB::transaction(function () use ($r, $action, $data, $manage): void {
            $a = SmartAction::whereKey($action->id)->lockForUpdate()->firstOrFail();
            $this->version($r, $a);
            if ($data['intent'] === 'close_without_achievement') {
                abort_unless($manage, 403);
                if (in_array($a->currentStatus(), ['Completed', 'Closed'], true)) {
                    throw ValidationException::withMessages(['intent' => 'Only open actions can be closed without achievement.']);
                }
                $r->validate(['closure_reason' => ['required', 'string', 'max:2000']]);
                $a->status = 'Closed';
                $a->closure_reason = $data['closure_reason'];
                $a->closed_without_achievement_at = now();
                $a->closed_by = $r->user()->id;
                $a->completion_source = 'closed_without_achievement';
                $a->feedback = $data['closure_reason'];
            } else {
                if (($a->learning_task_id && $a->method === 'linked-task') || ! empty($a->linked_task_ids)) {
                    throw ValidationException::withMessages(['intent' => 'Open the linked task to submit work or record a tutor decision.']);
                }
                if ($data['intent'] === 'submit') {
                    abort_unless(Access::learner($r->user(), $a->apprentice) && $a->owner === 'Apprentice', 403);
                    if ($a->status !== 'To do') {
                        throw ValidationException::withMessages(['intent' => 'Only actions in To do can be submitted.']);
                    }
                    $r->validate(['evidence_note' => ['required', 'string']]);
                    $a->evidence_note = $data['evidence_note'];
                    $a->status = 'With tutor';
                } else {
                    abort_unless($manage, 403);
                    if (in_array($a->currentStatus(), ['Completed', 'Closed'], true)) {
                        throw ValidationException::withMessages(['intent' => 'This action is already completed.']);
                    }
                    if ($data['intent'] === 'return') {
                        $r->validate(['feedback' => ['required', 'string']]);
                        $a->status = 'To do';
                        $a->completion_date = null;
                    } else {
                        $r->validate(['completion_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'], 'feedback' => ['required', 'string']]);
                        if ($a->owner === 'Apprentice' && $a->status !== 'With tutor') {
                            throw ValidationException::withMessages(['intent' => 'The apprentice must submit completion evidence first.']);
                        }
                        $a->status = 'Completed';
                        $a->completion_date = $data['completion_date'];
                        $a->completion_source = 'manual';
                    }
                    $a->feedback = $data['feedback'];
                }
            }
            $history = $a->history ?? [];
            $history[] = ['event' => $data['intent'], 'status' => $a->status, 'evidence_note' => $a->evidence_note, 'feedback' => $a->feedback, 'closure_reason' => $a->closure_reason, 'by' => $r->user()->id, 'at' => now()->toIso8601String()];
            $a->history = $history;
            $a->version++;
            $a->save();
            $this->audit($r, $a, $data['intent']);
        });

        return back()->with('status', 'Action progress saved.');
    }

    public function dismissSuggestion(Request $r, Apprentice $apprentice): RedirectResponse
    {
        abort_unless($this->manage($r, $apprentice), 403);
        $data = $r->validate([
            'suggestion_key' => ['required', 'string', 'max:180'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        SmartActionDismissal::updateOrCreate(
            ['apprentice_id' => $apprentice->id, 'suggestion_key' => $data['suggestion_key']],
            ['dismissed_by' => $r->user()->id, 'reason' => $data['reason'] ?? null, 'dismissed_at' => now()],
        );

        return back()->with('status', 'Suggestion dismissed.');
    }

    private function reviewContext(Request $r, Apprentice $apprentice): ?ProgressReviewDraft
    {
        if (! $r->filled('review') || ! $this->manage($r, $apprentice)) {
            return null;
        }

        return ProgressReviewDraft::where('apprentice_id', $apprentice->id)->where('state', 'Draft')->find($r->integer('review'));
    }

    private function version(Request $r, SmartAction $a): void
    {
        if ($a->version !== $r->integer('version')) {
            throw ValidationException::withMessages(['version' => 'This action changed. Reopen before saving.']);
        }
    }

    private function audit(Request $r, SmartAction $a, string $event): void
    {
        DB::table('learning_events')->insert(['user_id' => $r->user()->id, 'apprentice_id' => $a->apprentice_id, 'kind' => 'action', 'record_id' => $a->id, 'event' => $event, 'created_at' => now()]);
    }
}
