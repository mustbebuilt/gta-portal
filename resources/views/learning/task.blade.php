@extends('layout')
@section('title', $task->title)
@section('content')
@php($practicalBrief = \App\Support\TaskPresentation::practicalBrief($task))
<link rel="stylesheet" href="{{ asset('assets/task-sheet.css') }}?v=3">
<div class="task-sheet">
@php($isKnowledge = $task->template['kind'] === 'knowledge')
@php($isJobcard = $task->template['kind'] === 'jobcard')
@php($isEditing = !$isKnowledge && $task->editable() && ($reflection ? ($reflectionLearner && $reflection['end_open']) : $learner))
@php($showLearnerFeedback = $reflectionLearner && in_array($task->status, ['Approved', 'Referred'], true))
@php($markingFocus = $queue !== null && $tutor && $task->status === 'Awaiting marking')
<header class="page-heading task-sheet-heading"><div><p class="eyebrow">{{ $apprentice->first_name }} {{ $apprentice->last_name }} · Block {{ $task->block }}</p><h1>{{ $task->title }}</h1><p>{{ $task->theme }}</p><span class="status {{ $task->status==='Approved'?'achieved':($task->markingOverdue()?'red':($task->status==='Awaiting marking'?'green':'neutral')) }}">{{ $task->markingOverdue()?'Overdue marking':$task->status }}</span></div><div class="toolbar">
    @unless(\App\Support\Workday83::returnParameters(request()))
        @if($queue !== null)
            <a class="button" href="{{ route('marking.index', $queue) }}">Back to Work to mark</a>
        @else
            <a class="button" href="{{ route('learning.index', $apprentice) }}">Back to training tasks</a>
        @endif
    @endunless
    <details class="action-disclosure64">
        <summary>Print or download</summary>
        <ul>
            @if($task->template['kind'] !== 'source-pending')
                <li><a href="{{ route('tasks.recorded.pdf', $task) }}">Download recorded work PDF</a></li>
            @endif
            @if(str_ends_with($task->template['sourcePdfFilename'] ?? $task->template['filename'], '.pdf'))
                <li><a href="{{ route('tasks.pdf', $task) }}">Download original PDF</a></li>
            @endif
            <li><button type="button" data-print>Print task / Save PDF</button></li>
        </ul>
    </details>
</div></header>
@include('learning.errors')
@if($showLearnerFeedback)
    @include('learning.apprentice-feedback')
@elseif($markingFocus)
    <nav class="toolbar" aria-label="Review this submission">
        <a href="#task-work">Submitted work</a>
        <a href="#task-decision">Record decision</a>
    </nav>
@elseif(!$reflection && (!$practicalBrief || !$learner || $task->status !== 'Draft'))
    @include('learning.next-step')
@endif
@if($tutor && $task->status === 'Referred' && $task->due_date)
    <p><a class="button" href="{{ route('actions.create', ['apprentice'=>$apprentice, 'source_task_id'=>$task->id]) }}">Open follow-up target</a></p>
@endif
@if(!$reflection && !$release['open'])<p class="notice">{{ $release['label'] }}. Saved work remains available to read. An administrator can record an exception from the training-task list.</p>@endif
@if($planning->isNotEmpty())<details class="panel" @unless($markingFocus) open @endunless><summary>Approved Block 9 planning guidance</summary><p class="muted">Use the existing answer fields for this guidance.</p>@foreach($planning as $activity)<p><strong>{{ $activity['code'] }}:</strong> {{ $activity['instruction'] }}</p>@endforeach</details>@endif
@if($practicalBrief && !$markingFocus)
    @include('learning.practical-brief', ['brief' => $practicalBrief])
@elseif(!$isJobcard)
<details class="panel" @if(!$reflection && !$markingFocus && ($presentation || (isset($task->template['catalogueId']) && $task->template['catalogueId']!=='autocare')))open @endif><summary>Task instructions and source</summary><p class="recorded-answer">{{ $task->template['instructions'] ?? '' }}</p><p class="muted">Source: {{ $task->template['filename'] }} · Version {{ $task->template['version'] ?? '' }}. </p></details>
@endif
@if($presentation && (!$practicalBrief || $markingFocus))
<details class="panel">
    <summary>Linked knowledge, skills and behaviours (KSBs)</summary>
    @if(filled($presentation['ksbSource']))
        <p class="recorded-answer">{{ $presentation['ksbSource'] }}</p>
    @else
        <p>No specific KSB links are listed in the task source.</p>
    @endif
    <p class="muted">Task links from the source. Formal KSB sign-off is recorded separately.</p>
</details>
@endif
@foreach($task->template['supplementaryPages']??[] as $sourcePage)<details class="panel"><summary>Scenario / source material · page {{ $sourcePage['page'] }}</summary><p class="recorded-answer">{{ $sourcePage['text'] }}</p></details>@endforeach
@if($tutor)<details class="panel"><summary>Task deadline</summary><form method="post" action="{{ route('tasks.deadline',$task) }}">@csrf<input type="hidden" name="version" value="{{ $task->version }}"><div class="search"><div><label for="due-date">Agreed deadline</label><input id="due-date" type="date" name="due_date" value="{{ $task->due_date?->format('Y-m-d') }}"></div><button>Save deadline</button></div><label for="deadline-reason">Reason for changing the date (optional)</label><textarea id="deadline-reason" name="reason" rows="2" maxlength="2000">{{ old('reason') }}</textarea></form><p>Changes are recorded; the approved delivery plan stays unchanged.</p></details>@endif
@if(\App\Support\LearningAccess::manager(auth()->user())||\App\Support\LearningAccess::tutor(auth()->user(),$apprentice))
<details class="panel"><summary>Deadline change history</summary><p>Recorded changes are visible to the main tutor and management.</p>
@forelse(array_reverse($task->deadline_history??[]) as $change)<article class="work-row"><div><p><strong>{{ $change['before']??'Not set' }} → {{ $change['after']??'Not set' }}</strong> · {{ $change['origin']==='approved_plan'?'Applied from approved delivery plan':'Individual task change' }}</p><p>{{ $change['at'] }} · {{ $change['by_name']??('Account '.$change['by']) }}</p>@if($change['reason'])<p class="recorded-answer">{{ $change['reason'] }}</p>@endif @if($change['origin']==='approved_plan')<p>Recorded plan {{ $change['source']['plan_id'] }} · approval reference <code class="recorded-answer">{{ $change['source']['approved_hash'] }}</code></p>@endif</div></article>@empty<p>No changes recorded in this history.</p>@endforelse</details>
@endif
@if($task->template['kind']==='source-pending')<p class="notice">Source required. This task cannot receive answers, evidence, a submission or an approval until its own programme source is loaded.</p>@endif
@php($fields = \App\Support\TaskPresentation::apprenticeFields($task, $presentation))
@if($reflection)
    @php($startFields = \App\Support\BlockReflection::startFields($fields))
    @php($fields = array_values(array_diff_key(array_column($fields, null, 'name'), array_column($startFields, null, 'name'))))
    @include('learning.reflection-start')
@endif
<section class="panel task-sheet-record" id="task-work">
    <h2>{{ $reflection ? 'Task 5B · After training' : ($task->status === 'Awaiting marking' ? 'Submitted apprentice work' : match ($task->template['kind']) { 'practical' => 'Practical record', 'knowledge' => 'Knowledge assessment', 'jobcard' => 'Workplace job card', default => 'Apprentice work' }) }}</h2>
    @if($isKnowledge)
        <p>This assessment is completed on paper. The tutor records the result and feedback below.</p>
    @elseif($reflection && !$reflection['end_open'] && $task->editable() && !$task->submissions)
        @if($reflection['end'])
            <p>Opens on {{ \Carbon\Carbon::parse($reflection['end'])->format('j M Y') }} or as soon as Tasks 1–4 in this block are approved.</p>
        @else
            <p>Opens as soon as Tasks 1–4 in this block are approved. This block has no scheduled end date.</p>
        @endif
    @elseif($isEditing)
        @if($reflection)<p>Summarise what you can do now. Keep the capability summary suitable for sharing at your progress review. You can submit even if you missed Task 5A.</p>@endif
        <form method="post" enctype="multipart/form-data" action="{{ route('tasks.save', $task) }}">
            @csrf
            <input type="hidden" name="version" value="{{ $task->version }}">
            @if($task->template['kind'] === 'practical')
                @include('learning.fields', ['fields'=>$fields,'values'=>$currentAnswers,'readonly'=>false,'compact'=>true])
                @include('learning.activity-checklist', ['answers'=>$currentAnswers, 'editing'=>true])
            @else
                @include('learning.activity-checklist', ['answers'=>$currentAnswers, 'editing'=>true])
                @include('learning.fields', ['fields'=>$fields,'values'=>$currentAnswers,'readonly'=>false])
            @endif
            @php($requiresChecklist = \App\Support\TaskCatalogue::savedKey($task) === 'autocare' && $task->reference === 'b1-t3' && ! $currentEvidence->contains('kind', 'inspection-checklist'))
            @php($defaultEvidenceKind = old('kind', $requiresChecklist ? 'inspection-checklist' : 'supporting-evidence'))
            <details class="panel" @if($requiresChecklist || $errors->has('file') || $errors->has('files') || $errors->has('files.*') || $errors->has('description') || $errors->has('kind') || $errors->has('camera_photo') || $errors->has('camera_description')) open @endif>
                <summary>Add evidence files</summary>
                @if($requiresChecklist)
                    <p class="notice"><strong>Required evidence:</strong> Upload your completed Inspection checklist using the <strong>Inspection checklist</strong> evidence type below before submitting.</p>
                @endif
                <label for="task-combined-file">Choose files (PDF, JPEG, PNG or DOCX). Up to five uploads per save, including any photo taken below. 15 MB each.</label>
                <input id="task-combined-file" data-evidence-file name="files[]" type="file" multiple accept=".pdf,.jpg,.jpeg,.png,.docx">
                <div data-file-details @if($requiresChecklist || $errors->hasAny(['kind','description','files.*'])) data-keep-open @endif>
                <label for="task-combined-kind">Evidence type for these files</label>
                <select id="task-combined-kind" data-evidence-kind name="kind">
                    <option value="supporting-evidence" @selected($defaultEvidenceKind === 'supporting-evidence')>Supporting evidence</option>
                    <option value="inspection-checklist" @selected($defaultEvidenceKind === 'inspection-checklist')>Inspection checklist</option>
                    <option value="workplace-photo" @selected($defaultEvidenceKind === 'workplace-photo')>Workplace photo</option>
                </select>
                <label for="task-photo-description">Evidence note (required for workplace photos)</label>
                <textarea id="task-photo-description" data-photo-description name="description" rows="3" maxlength="5000">{{ old('description') }}</textarea>
                </div>
                <label for="task-camera-photo">Take a workplace photo (optional — camera or choose an existing file above)</label>
                <input id="task-camera-photo" name="camera_photo" type="file" accept="image/jpeg,image/png" capture="environment">
                <div data-camera-details @if($errors->hasAny(['camera_photo','camera_description'])) data-keep-open @endif>
                <label for="task-camera-description">What did you do, and how does this photo support the task?</label>
                <textarea id="task-camera-description" name="camera_description" rows="3" maxlength="5000">{{ old('camera_description') }}</textarea>
                </div>
                <button name="intent" value="upload">Save answers and add evidence</button>
            </details>
            <label class="check"><input type="checkbox" name="own_work" value="1" @checked(old('own_work'))> I confirm this is my own work.</label>
            <div class="form-actions">
                <button name="intent" value="draft">Save draft</button>
                <button name="intent" value="submit" class="primary">Submit to tutor</button>
            </div>
        </form>
    @else
        @include('learning.activity-checklist', ['answers'=>$currentAnswers, 'editing'=>false])
        @include('learning.fields', ['fields'=>$fields,'values'=>$currentAnswers,'readonly'=>true])
    @endif
    @if((!$isKnowledge && (!$reflection || $reflection['end_open'])) || $currentEvidence->isNotEmpty())
        <h3>{{ $task->status === 'Awaiting marking' ? 'Evidence in this submission' : 'Saved evidence' }}</h3>
        <div class="work-list">
            @forelse($currentEvidence as $file)
                <div class="work-row">
                    <div><strong>{{ $file->name }}</strong>
                        <p class="muted">{{ ucfirst(str_replace('-', ' ', $file->kind)) }} · {{ number_format($file->bytes/1024) }} KB</p>
                        @if($file->description)<p class="recorded-answer">{{ $file->description }}</p>@endif
                    </div>
                    <a class="button" href="{{ route('tasks.evidence.download', [$task, $file]) }}">Download evidence<span class="sr-only"> {{ $file->name }}</span></a>
                </div>
            @empty
                <p>No evidence uploaded.</p>
            @endforelse
        </div>
    @endif
    @if($markingFocus)
        <p><a class="button primary" href="#task-decision">Go to marking decision</a></p>
    @endif
</section>
@if($isJobcard)
@php($jobcardMentorStatus = \App\Support\TaskPresentation::mentorVerificationStatus($task))
<section class="panel" id="workplace-verification">
    <h2>Workplace mentor verification</h2>
    @if($jobcardMentorStatus)
        <p data-task-mentor-status><span class="status {{ $jobcardMentorStatus['recorded'] ? 'achieved' : 'neutral' }}">{{ $jobcardMentorStatus['label'] }}</span> — {{ $jobcardMentorStatus['detail'] }}</p>
    @endif
    @if($tutor && \App\Support\EmployerActions::staff(auth()->user(), $apprentice))
        @php($hasRecordedWork = $task->status !== 'Draft' || ! empty($task->submissions) || collect($task->answers ?? [])->contains(fn ($v) => filled($v)) || $task->evidence()->exists())
        @if($hasRecordedWork)
            <p><a class="button" href="{{ route('employer-actions.staff', ['apprentice' => $apprentice, 'source' => 'task_verification:'.$task->id]) }}">Request workplace mentor verification</a></p>
        @else
            <p class="muted">Apprentice work must be saved or submitted before requesting workplace mentor verification.</p>
        @endif
    @endif
</section>
<details class="panel"><summary>Task instructions and source</summary><p class="recorded-answer">{{ $task->template['instructions'] ?? '' }}</p><p class="muted">Source: {{ $task->template['filename'] }} · Version {{ $task->template['version'] ?? '' }}.</p></details>
@endif
@if($tutor && ($task->status === 'Awaiting marking' || ($isKnowledge && $task->editable())))
    @include('learning.task-decision')
@endif
@include('learning.task-history')
</div>
<script src="{{ asset('assets/routine-workflows.js') }}?v=104" defer></script>
@endsection
