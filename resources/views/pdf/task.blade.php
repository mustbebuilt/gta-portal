@extends('pdf.layout')
@section('title','Recorded task work')
@section('content')
<h1>{{ $task->title }}</h1><p>{{ $task->apprentice->reference }} · {{ $task->apprentice->first_name }} {{ $task->apprentice->last_name }}</p><p>Block {{ $task->block }} · {{ $task->theme }}</p><div class="notice"><strong>{{ $task->status }}</strong> · Record version {{ $task->version }} · Exported {{ now()->format('d M Y H:i') }} UK time.<br>This copy records current saved portal work. A draft is not a submission, approval, signed assessment or apprenticeship achievement.</div>
<h2>Task source</h2><p>Full task instructions remain in the original source PDF. This export records the saved portal responses and decisions.</p><p class="muted">Source: {{ $task->template['sourcePdfFilename']??$task->template['filename'] }}. The original source PDF remains separate and unchanged.</p>
@php($shownPdfHelps = [])
<h2>Saved apprentice responses</h2>@foreach($task->template['fields'] as $field)@if($field['role']==='apprentice')@php($pdfHelp = trim((string) ($field['help'] ?? '')))@php($pdfSectionKey = ($field['section'] ?? '').'|'.$pdfHelp)<div class="field"><p class="label">{{ $field['label']??$field['key'] }}</p>@if($pdfHelp !== '' && !in_array($pdfSectionKey, $shownPdfHelps, true))<p class="muted">{{ $field['help'] }}</p>@php($shownPdfHelps[] = $pdfSectionKey)@endif<p class="answer">{{ ($task->answers[$field['name']]??null)===null||($task->answers[$field['name']]??'')===''?'Not recorded':$task->answers[$field['name']] }}</p></div>@endif @endforeach
@if($activities = \App\Support\TaskPresentation::recordedActivities($task->answers ?? []))
<h2>Saved activity checks</h2>
<ul>@foreach($activities as $activity)<li>{{ $activity['label'] }}</li>@endforeach</ul>
@endif
<h2>Recorded submissions and decisions</h2>@forelse($task->submissions??[] as $submission)<div class="record"><h3>Submission {{ $submission['version'] }}</h3><p>Submitted: {{ $submission['submitted_at']??'Paper assessment record' }}</p><p>Decision: {{ $submission['decision']['status']??'Awaiting marking' }} · Date {{ $submission['decision']['date']??'Not recorded' }}</p><p class="answer">{{ $submission['decision']['feedback']??'No feedback recorded' }}</p>
@if($activities = \App\Support\TaskPresentation::recordedActivities($submission['answers'] ?? []))
<p class="label">Activities recorded on this submission</p>
<ul>@foreach($activities as $activity)<li>{{ $activity['label'] }}</li>@endforeach</ul>
@endif
@if($submission['evidence'] ?? [])
<p class="label">Evidence on this submission</p>
<p>{{ implode(', ', array_column($submission['evidence'], 'name')) }}</p>
@endif
@if($task->template['kind'] === 'knowledge' && ($submission['decision']['source_fields']['marks_available'] ?? 0) > 0)
<p>Paper test score: {{ round(100 * $submission['decision']['source_fields']['marks_achieved'] / $submission['decision']['source_fields']['marks_available'], 1) }}%</p>
@endif
@foreach($submission['decision']['source_fields']??[] as $key=>$value)<p class="label">{{ collect($task->template['fields'])->firstWhere('name',$key)['label']??str_replace('_',' ',$key) }}</p><p class="answer">{{ (collect($task->template['fields'])->firstWhere('name',$key)['type']??null)==='checkbox' && in_array($value,['on','1',1,true],true)?'Confirmed':($value??'Not recorded') }}</p>@endforeach</div>@empty<p>No submission or assessment decision recorded.</p>@endforelse
<h2>Supporting evidence</h2><p>Evidence files remain in the access-controlled portal and are not attached to this download.</p>@foreach($task->evidence as $file)<p>{{ $file->name }} · {{ $file->kind }}</p>@if($file->description)<p class="recorded-answer">{{ $file->description }}</p>@endif
@endforeach
@endsection