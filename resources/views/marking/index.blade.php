@extends('layout')
@section('title','Marking worklist')
@section('content')
<header class="page-heading"><div><p class="eyebrow">{{ $manager?'Management oversight':'Your current apprentices' }}</p><h1>Work to mark</h1></div>@if($returnWorkloadUrl ?? null)<a class="button" href="{{ $returnWorkloadUrl }}">Return to staff workload</a>@endif</header>
@include('learning.errors')
@if($hasSubjectMarking)
    @include('marking.switch')
@endif
@php($overduePct = $counts['awaiting'] > 0 ? (int) round(100 * $counts['overdue'] / $counts['awaiting']) : 0)
<section class="panel" aria-labelledby="marking-counts-title">
    <h2 id="marking-counts-title">Awaiting a tutor decision</h2>
    <p class="muted">{{ $counts['awaiting'] }} awaiting including {{ $counts['overdue'] }} overdue ({{ $overduePct }}%).</p>
    <div class="priority-summary">
        <span class="status green"><strong>{{ $counts['awaiting'] - $counts['overdue'] - $counts['due_today'] - $counts['date_checks'] }}</strong>&nbsp;within 7-day window</span>
        <span class="status red"><strong>{{ $counts['overdue'] }}</strong>&nbsp;overdue</span>
        @if($counts['due_today'])<span class="status amber"><strong>{{ $counts['due_today'] }}</strong>&nbsp;due today</span>@endif
        @if($counts['date_checks'])<span class="status amber"><strong>{{ $counts['date_checks'] }}</strong>&nbsp;date checks</span>@endif
        @if($counts['owner_checks'])<span><strong>{{ $counts['owner_checks'] }}</strong> tutor assignment checks</span>@endif
    </div>
    @if($nextTask83)
        <p><a class="button primary" href="{{ route('tasks.show', ['task' => $nextTask83, 'from_marking' => 1, 'view' => $filter, 'search' => $search, 'tutor' => $tutorFilter, ...(($typeFilter ?? '') !== '' ? ['type' => $typeFilter] : [])]) }}">Start next submission</a></p>
    @endif
    <details><summary>About marking deadlines</summary><p>Overdue means more than seven calendar days after submission. Missing or future dates need checking. The green count covers work due after today. Counts use the current search. Tutor assignment checks can overlap.</p></details>
</section>
<details class="panel" @if($search!=='' || $tutorFilter!=='' || ($typeFilter??'')!=='' || $filter!=='all') open @endif><summary>Filter submitted work</summary><form class="search" method="get">
@if($manager)<div><label for="marking-tutor">Main tutor</label><select id="marking-tutor" name="tutor"><option value="">All current assignments</option><option value="unassigned" @selected($tutorFilter==='unassigned')>No main tutor assigned</option>@foreach($tutorOptions as $tutor)<option value="{{ $tutor->id }}" @selected($tutorFilter===(string)$tutor->id)>{{ $tutor->name }}{{ !$tutor->active?' (inactive)':($tutor->role!=='tutor'?' (assignment needs checking)':'') }}</option>@endforeach</select></div>@endif
<div><label for="marking-type">Work type</label><select id="marking-type" name="type">@foreach([''=>'All work types','practical'=>'Practical work','jobcard'=>'Workplace job cards','knowledge'=>'Knowledge assessments','resubmission'=>'Resubmissions','overdue'=>'Overdue items'] as $value=>$label)<option value="{{ $value }}" @selected(($typeFilter??'')===$value)>{{ $label }}</option>@endforeach</select></div>
<div><label for="marking-view">Show</label><select id="marking-view" name="view">@foreach(['overdue'=>'Overdue marking','today'=>'Marking due today','all'=>'All awaiting marking','date-check'=>'Submission date checks','needs-owner'=>'Tutor assignment checks'] as $value=>$label)<option value="{{ $value }}" @selected($filter===$value)>{{ $label }}</option>@endforeach</select></div><div><label for="marking-search">Apprentice name or reference</label><input id="marking-search" name="search" value="{{ $search }}" maxlength="250"></div><button>Apply filter</button><a class="button" href="{{ route('marking.index') }}">Clear</a></form></details>
<section class="panel"><h2>Submitted work</h2><p class="muted">Showing {{ $tasks->total() }} of {{ $queueTotal }} awaiting marking · page {{ $tasks->currentPage() }} of {{ $tasks->lastPage() }}. Oldest submission dates first; missing dates appear first when included.</p><div class="work-list">@forelse($tasks as $task)
@php($source=$sources[$task->id])
@php($reminder=$source?($reminders[$source['source_key']]??null):null)
@php($dateCheck=\App\Support\MarkingReminders::dateCheck($task))
@php($deadline=$dateCheck?null:$task->submitted_at->copy()->addDays(7))
@php($owner=$task->apprentice->tutor)
@php($taskLink=route('tasks.show', ['task'=>$task,'from_marking'=>1,'view'=>$filter,'search'=>$search,'tutor'=>$tutorFilter,...(($typeFilter??'')!==''?['type'=>$typeFilter]:[])]))
<article class="work-row" data-marking-task="{{ $task->id }}"><div><h3>{{ $task->title }}</h3><p>{{ $task->reference }} · {{ $task->apprentice->reference }} · {{ $task->apprentice->first_name }} {{ $task->apprentice->last_name }} · {{ $blockLabels[$task->id] ?? ('Block '.$task->block) }}</p><p class="muted">Submitted: {{ $task->submitted_at?->format('d M Y H:i')??'Not recorded' }} · Marking deadline: {{ $deadline?->format('d M Y H:i')??'Needs date checking' }}</p>@if($dateCheck)<p class="status amber">Submission date needs checking</p>@elseif($task->markingOverdue())<p class="status red">Overdue marking</p>@elseif($deadline->isToday())<p class="status amber">Marking due today</p>@else<p class="status green">Awaiting marking</p>@endif
@if($task->markingOverdue() && !$source)<p class="muted">Check the current active tutor assignment and saved submission source before recording a reminder.</p>@endif
<details><summary>Tutor and reminder detail</summary><p>Main tutor: {{ $owner?->name??'Not assigned' }}@if($owner && !$owner->active) · Inactive account — assignment needs checking.@elseif($owner && $owner->role!=='tutor') · Assigned account is not a tutor — needs checking.@endif</p>
@if($reminder)<p class="muted">In-portal reminder: {{ $reminder->seen_at?'Seen '.$reminder->seen_at->format('d M Y H:i'):'Not yet seen' }}.</p>@endif</details></div><a class="button" href="{{ $taskLink }}">Review submission<span class="sr-only">: {{ $task->reference }} · {{ $task->apprentice->reference }}</span></a>
@if($reminder && $reminder->recipient_id===auth()->id() && !$reminder->seen_at)<form method="post" action="{{ route('marking.seen',$reminder) }}">@csrf<button>Mark reminder seen</button></form>@endif</article>
@empty<p>No submitted tasks match this view.</p>@endforelse</div><nav class="pagination" aria-label="Marking work pages">@if($tasks->previousPageUrl())<a class="button" href="{{ $tasks->previousPageUrl() }}">Previous submissions</a>@endif @if($tasks->nextPageUrl())<a class="button" href="{{ $tasks->nextPageUrl() }}">Next submissions</a>@endif</nav></section>
@if($manager)<details class="panel"><summary>Reminder processing for all eligible overdue work</summary><p>Daily job configuration: {{ $reminderScheduleEnabled?'Enabled':'Disabled' }}. No external messages are sent.</p><p>Last recorded combined run: {{ $lastReminderRun?->created_at??'No combined run recorded' }}. An enabled setting alone does not confirm regular processing; check the latest run date.</p><form method="post" action="{{ route('marking.record') }}">@csrf<button>Create reminders for all eligible overdue submissions</button><p class="muted">This processes all current eligible overdue submissions, regardless of the filters above. Each submission is recorded once for its current active main tutor. No email is sent.</p></form></details>@endif
@endsection
