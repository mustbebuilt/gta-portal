<?php

namespace App\Http\Controllers;

use App\Models\MarkingReminder;
use App\Support\BlockTitleResolver;
use App\Support\LearningAccess;
use App\Support\MarkingReminders;
use App\Support\MarkingQueueViews;
use App\Support\SubjectMarkingQueue;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class MarkingQueueController extends Controller
{
    public function index(Request $request): View
    {
        $kind = $request->validate(['kind' => ['nullable', Rule::in(['vocational', 'skills'])]])['kind'] ?? null;
        $canMarkTasks = MarkingReminders::allowed($request->user());
        $subjects = SubjectMarkingQueue::allowedSubjects($request->user());
        abort_unless($canMarkTasks || $subjects, 403);

        if ($kind === 'skills' || (!$canMarkTasks && $kind === null)) {
            abort_unless($subjects, 403);
            $filters = SubjectMarkingQueue::filters($request->query());
            $topics = SubjectMarkingQueue::query($request->user(), $subjects, $filters)
                ->paginate(25, ['id', 'apprentice_id', 'subject', 'topic', 'level'])->withQueryString();

            $nextTopic = SubjectMarkingQueue::next($request->user(), $subjects, $filters);

            return view('marking.subjects', compact('canMarkTasks', 'subjects', 'filters', 'topics', 'nextTopic'));
        }

        abort_unless($canMarkTasks, 403);
        $base = MarkingReminders::query($request->user());
        $queueTotal = (clone $base)->count();
        $input=$request->validate(['view'=>['nullable','string','max:30'],'type'=>['nullable',Rule::in(MarkingQueueViews::TYPES)],'search'=>['nullable','string','max:250'],'tutor'=>['nullable','string','max:30']]);
        $manager=LearningAccess::manager($request->user());
        $tutorFilter=$input['tutor']??'';$tutorOptions=collect();
        if($manager){
            $ids=(clone $base)->join('apprentices','apprentices.id','=','learning_tasks.apprentice_id')->whereNotNull('apprentices.tutor_id')->distinct()->pluck('apprentices.tutor_id');
            $tutorOptions=User::where(fn($q)=>$q->where('role','tutor')->orWhereIn('id',$ids))->orderBy('name')->orderBy('id')->get(['id','name','active','role']);
            if ($tutorFilter !== '' && $tutorFilter !== 'unassigned') {
                abort_unless(ctype_digit($tutorFilter) && $tutorOptions->contains(fn ($u) => (string)$u->id === $tutorFilter), 422, 'Choose a main tutor listed in this worklist.');
            }
        } elseif ($tutorFilter !== '' && $tutorFilter !== (string)$request->user()->id) {
            abort(403, 'Your worklist follows your current apprentice assignments.');
        }
        $search = trim($input['search'] ?? '');
        $typeFilter = $input['type'] ?? '';
        $base = MarkingQueueViews::filter($base, $search, $tutorFilter, $typeFilter);
        $counts=MarkingQueueViews::counts($base);
        $filter=$input['view']??'all';if(!in_array($filter,MarkingQueueViews::VIEWS,true)){$filter='overdue';}
        $q=MarkingQueueViews::apply(clone $base,$filter);
        $q->with('apprentice.tutor')->orderBy('submitted_at')->orderBy('id');
        $tasks=(clone $q)->paginate(25)->withQueryString();
        if($tasks->currentPage()>$tasks->lastPage()){$tasks=(clone $q)->paginate(25,['*'],'page',$tasks->lastPage())->withQueryString();}
        $sources = [];
        $blockLabels = [];
        foreach ($tasks as $task) {
            $sources[$task->id] = MarkingReminders::source($task);
            $blockLabels[$task->id] = BlockTitleResolver::format($task->apprentice, (int) $task->block);
        }
        $reminders = MarkingReminder::whereIn('source_key', array_filter(array_column($sources, 'source_key')))->get()->keyBy('source_key');

        return view('marking.index', ['hasSubjectMarking' => (bool) $subjects, 'nextTask83'=>MarkingQueueViews::next($request->user(),MarkingQueueViews::parameters(['view'=>$filter,'search'=>$search,'tutor'=>$tutorFilter,'type'=>$typeFilter]),0),'reminderScheduleEnabled'=>(bool)config('portal_reminders.scheduled',false),'lastReminderRun'=>LearningAccess::manager($request->user()) ? \Illuminate\Support\Facades\DB::table('portal_reminder_runs')->latest('id')->first() : null,'tasks' => $tasks, 'queueTotal' => $queueTotal, 'counts' => $counts, 'sources' => $sources, 'blockLabels' => $blockLabels, 'reminders' => $reminders, 'manager' => LearningAccess::manager($request->user()), 'filter' => $filter, 'typeFilter' => $typeFilter, 'search' => $search,'tutorFilter'=>$tutorFilter,'tutorOptions'=>$tutorOptions, 'returnWorkloadUrl' => str_starts_with((string) $request->query('return_workload'), url('/staff-handovers/workload')) ? (string) $request->query('return_workload') : null]);
    }

    public function record(Request $request): RedirectResponse
    {
        abort_unless(LearningAccess::manager($request->user()), 403);
        $result = MarkingReminders::generate(true, $request->user());

        return back()->with('status', $result['created'].' new in-portal reminders recorded. '.$result['already_recorded'].' already existed. No email was sent.');
    }

    public function seen(Request $request, MarkingReminder $reminder): RedirectResponse
    {
        MarkingReminders::seen($reminder, $request->user());

        return back()->with('status', 'Reminder marked seen. The task still needs a tutor decision.');
    }
}
