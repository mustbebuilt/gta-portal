@unless($inlineSupportingLearning ?? false)
<details data-print-expand @if($forPdf ?? false) open @endif><summary>Recorded learning and supporting figures</summary>
@endunless
@unless($forParticipant ?? false)<p>Saving keeps a copy of these figures with the review.</p>@endunless
@include('reviews.formal-ksb-summary')
@forelse($snapshot['delivered']??[] as $row)<p>{{$row['date']}}@if(filled($row['name']??null)) · {{$row['name']}}@endif · {{$row['subjects']??'Subjects not recorded'}}@if(filled($row['delivery_status']??null)) · {{$row['delivery_status']}}@endif</p>@empty<p>No attended-session learning recorded in this period.</p>@endforelse
<h3>Planned next-period learning</h3><p>Partial bookings only; check the agreed plan.</p>
@foreach($snapshot['planned']??[] as $row)<p>{{$row['date']}} · {{$row['name']}} · {{$row['subjects']}}</p>@endforeach
@foreach($snapshot['delivery_plan']['next_period_blocks']??[] as $block)<p>Block {{$block['number']}} · {{$block['start']}} to {{$block['end']}} · {{$block['hours']}} planned hours</p>@endforeach
<h3>Known task deadlines</h3>@foreach($snapshot['known_next_period_tasks']??[] as $task)<p>{{$task['title']??$task['name']??'Task'}} · {{$task['due_date']??'Not set'}}</p>@endforeach
@foreach($snapshot['topics']??[] as $topic)<p>{{ucfirst($topic['subject'])}} · {{$topic['topic']}} · {{$topic['planned_hours']}} planned hours · {{$topic['status']}}</p>@endforeach
@foreach($snapshot['functional_skills_status']??[] as $fsKey=>$fs)<p>{{ucfirst($fsKey)}} status: <strong>{{$fs['status_label']}}</strong>@if(!empty($fs['conflict_message'])) — {{$fs['conflict_message']}}@endif</p>@foreach($fs['vocational_examples']??[] as $ex)<p class="muted">{{ucfirst($fsKey)}} vocational example ({{$ex['session_date']}}@if(filled($ex['block_title']??null)) · {{$ex['block_title']}}@endif): {{$ex['example_text']}}</p>@endforeach @endforeach
@foreach($snapshot['qualifications']??[] as $q)<p>{{$q['title']}} · {{$q['status']}} · Result {{$q['result']??'Not recorded'}}</p>@endforeach
@if(!($forParticipant ?? false) && ($snapshot['delivery_plan'] ?? null))<p>Plan: {{$snapshot['delivery_plan']['source_ref']}} · {{$snapshot['delivery_plan']['hash']}}</p>@endif
@unless($inlineSupportingLearning ?? false)</details>@endunless
