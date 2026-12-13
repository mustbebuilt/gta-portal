@extends('layout')
@section('title','Apprentice Progress Review')
@section('content')
<link rel="stylesheet" href="{{ asset('assets/reviews121.css') }}?v=121-review-layout-1">
@php
$f=$review->fields??[];
$editable=$review->state!=='Ready for signatures';
$targets=$editable ? $actions->map(fn($a)=>['action_number'=>$a->action_number,'title'=>$a->title,'owner'=>$a->owner,'status'=>$a->currentStatus(),'due_date'=>$a->deadline()?->toDateString(),'completion_date'=>$a->completedOn()?->toDateString(),'relevance'=>$a->relevance])->all() : ($snapshot['action_plan']??[]);
$ctx = $snapshot['employer_context'] ?? \App\Support\ReviewProgress121::employerContext($apprentice);
@endphp
<div class="r121-review">
<a class="r121-back" href="{{ route('reviews.index') }}">← Progress Reviews</a>
@include('reviews.heading', [
    'apprenticeName' => $apprentice->first_name.' '.$apprentice->last_name,
    'programmeName' => $apprentice->programmeLabel(),
    'groupName' => $apprentice->groupLabel(),
    'reference' => $apprentice->reference,
    'employerName' => $ctx['employer_name'],
    'employerRepresentative' => $f['employerRep'] ?? $ctx['workplace_mentor'],
    'learningMentor' => $f['mentor'] ?? $ctx['learning_mentor'],
    'tutorName' => $f['tutor'] ?? $ctx['tutor'],
])
@include('learning.errors')
@include('reviews.conflict-panel')
<section class="panel r121-next" aria-label="Next review action">
    <div class="r121-next-head">
        <h2>{{ $signing ? 'Participant signatures' : ($editable ? 'Record the review and agree any next actions' : 'Review ready for signatures') }}</h2>
        <span class="badge">{{ $signing['badge'] ?? ($review->state ?? 'Draft') }}</span>
    </div>
    @if(!empty($signing['reason']))
        <p class="muted">{{ $signing['reason'] }}</p>
    @endif
    @if($signing)
        <a class="button primary" href="{{ $signing['url'] }}">{{ $signing['label'] }}</a>
    @elseif($editable)
        <p>Save a draft or continue to sign-off when the meeting has taken place.</p>
        <p><a href="#review-2">Go to review meeting</a></p>
    @endif
    @if(\App\Support\ReviewAppointments::staff(auth()->user(), $apprentice))
        <p>
            @if($appointment)
                <a href="{{ route('review-appointments.show', $appointment) }}">{{ $appointment->state === 'Published' ? 'Booked review' : 'Continue booking draft' }} · {{ $appointment->starts_at->timezone(config('app.timezone'))->format('d M Y H:i') }}</a>
            @else
                <a href="{{ route('review-appointments.form', $apprentice) }}">Arrange review meeting</a>
            @endif
        </p>
    @endif
    @if($review->exists)<p class="muted">Version {{ $review->version }} · {{ $signedConfirmed ? 'Checked signed evidence retained' : 'Not a completed review' }}</p>@endif
</section>
@if($gatewaySummary)
    @include('reviews.gateway-preparation')
@endif
@include('reviews.simple83-content', ['forParticipant' => false])

@if(collect($f)->only(['previousNotes','sharedSupport'])->filter(fn($value)=>filled($value))->isNotEmpty())<details class="panel no-print"><summary>Additional recorded notes</summary>@foreach(['previousNotes'=>'Previous action notes','sharedSupport'=>'Restricted proposed support summary'] as $key=>$label)@if(filled($f[$key]??null))<h3>{{$label}}</h3><p class="recorded-answer">{{$f[$key]}}</p>@endif @endforeach</details>@endif
@if($editable && !($snapshot['delivery_plan']??null) && \App\Support\LearningAccess::manager(auth()->user()))<details class="panel"><summary>Complete missing apprentice setup</summary><form method="post" action="{{route('setup68.resume-existing',$apprentice)}}">@csrf<button>Continue setup for this apprentice</button></form><p>Uses this existing record. Check the programme, prior learning, employer and agreed plan before returning to the review.</p></details>@endif
@if($review->exists)<details class="panel"><summary>Saved copies and other tools</summary><a class="button" href="{{route('reviews.pdf',[$apprentice,$review])}}">Download review PDF</a><button type="button" data-print>Print review</button>@if($editable)<a class="button" href="{{route('review-briefs.index',[$apprentice,$review])}}">Prepare factual review notes</a>@endif<a class="button" href="{{route('reviews.signed.form',$review)}}">Signed-copy record</a>@foreach($existing as $item)@if($item->id!==$review->id)<p><a href="{{route('reviews.edit',[$apprentice,$item])}}">Review {{$item->id}} · {{$item->fields['reviewDate']??'Date not recorded'}} · {{$item->state}}</a></p>@endif @endforeach</details>@endif
@if(!$editable)<section class="panel"><h2>Review options</h2>
@if($review->exists && $review->state === 'Ready for signatures' && \App\Support\EmployerActions::staff(auth()->user(), $apprentice))
    <p><a href="{{ route('employer-actions.staff', ['apprentice' => $apprentice, 'source' => 'review:'.$review->id]) }}#publish-employer-request">Request employer feedback</a></p>
@endif
<details><summary>Correct this frozen source</summary><form method="post" action="{{route('reviews.reopen',[$apprentice,$review])}}">@csrf<input type="hidden" name="version" value="{{$review->version}}">@if($hasSignedSource)<p>Withdraw current signed-copy evidence before reopening. The retained evidence and history remain.</p>@endif<label>Reason<textarea name="reason" required></textarea></label><button @disabled($hasSignedSource)>Reopen as draft</button></form></details></section>@endif
<details><summary>How signing works</summary><p>Ready for signatures freezes the checked source. The review completes automatically when the third participant signs.</p></details>
<script src="{{asset('assets/simple-review83.js')}}" defer></script>
</div>
@endsection
