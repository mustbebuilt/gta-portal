@extends('layout')
@section('title','My next step')
@section('content')
@include('support.weekly-retention-banner')
<header class="page-heading"><div><p class="eyebrow">Apprentice home</p><h1>My next step</h1>@if($apprentice)<p>{{ $apprentice->first_name }}, here is what you can work on next.</p>@endif</div></header>
@if(!$apprentice)<section class="panel"><h2>Your profile needs linking</h2><p>Ask GTA to link one apprentice profile to your account. Your work will appear here once that is checked.</p></section>@else
@if($alsAgreement ?? null)
    <section class="panel experience-next">
        <h2>Your support plan is ready to sign</h2>
        <a class="button primary" href="{{ route('experience.als-agreement', $alsAgreement->support_plan_id) }}">Read and sign your support plan</a>
    </section>
@endif
@if($nextSignature)
<section class="panel experience-next">
    <h2>Your progress review is ready to sign</h2>
    <p>Respond by {{ $nextSignature->expires_on->format('j M Y') }}.</p>
    <a class="button primary" href="{{ route('electronic-reviews.show', $nextSignature) }}">Read and sign your review</a>
</section>
@endif
@php($lockedTasksCount = (int) ($position['locked_count'] ?? 0))
<section class="panel experience-next"><h2>{{ $position['next']['title']??'Check your next step with your tutor' }}</h2>@if($position['next'])<p>Due: {{ $position['next']['due']?\Carbon\Carbon::parse($position['next']['due'])->format('d/m/Y'):'No agreed deadline recorded' }}</p><a @class(['button', 'primary'=>!$nextSignature]) href="{{ $position['next']['url'] }}">{{ $position['next']['label'] }}</a>@else<p>{{ $position['awaiting'] }} task(s) awaiting marking. Paper assessments, unreleased blocks and tasks without loaded source content need your tutor.</p><a @class(['button', 'primary'=>!$nextSignature]) href="{{ route('learning.index',$apprentice) }}">Check my training tasks</a>@endif
<p class="muted" data-apprentice-outstanding>{{ $position['outstanding_count'] ?? 0 }} released task(s) available to work on @if($lockedTasksCount > 0) · {{ $lockedTasksCount }} locked/unreleased task(s) excluded from outstanding totals @endif .</p></section>
@if(!empty($position['recent_feedback']))
<section class="panel"><h2>Recent tutor feedback</h2>@foreach($position['recent_feedback'] as $fb)<p><a href="{{ $fb['url'] }}">{{ $fb['reference'] }} · {{ $fb['title'] }}</a> ({{ $fb['status'] }}@if($fb['date']) · {{ $fb['date'] }}@endif): {{ $fb['feedback'] }}</p>@endforeach</section>
@endif
<nav class="page-actions64" aria-label="My frequent actions"><div class="toolbar"><a class="button" href="{{ route('learning.index',$apprentice) }}">My tasks</a><a class="button" href="{{ route('calendar.index') }}">My calendar</a><a class="button" href="{{ route('experience.index') }}#new-help">I need help</a><a class="button" href="{{ route('electronic-reviews.index',['filter'=>'mine']) }}">Reviews waiting for my sign-off</a></div>
<details class="action-disclosure64"><summary>My progress and account options</summary><ul>
<li><a href="{{ route('visual-reports.index') }}">My report: charts and exact figures</a></li>
<li><a href="{{ route('communications.own') }}">My reminder status</a></li>
<li><a href="{{ route('getting-started.index') }}">Getting started</a></li>
<li><a href="{{ route('workplace-support.index') }}">Review workplace support sharing choices</a></li>
<li><a href="{{ route('apprentice-reminders.index') }}">My reminders</a></li>
<li><a href="{{ route('gateway.show',$apprentice) }}">My Gateway preparation</a></li>
<li><a href="{{ route('journey.show',$apprentice) }}">My achievement timeline</a></li>
<li><a href="{{ route('experience.index',['filter'=>'achievement']) }}#new-achievement">Record a workplace achievement</a></li>
</ul></details></nav>
<div class="dashboard-grid"><section class="panel"><h2>Next training day</h2>@if($position['session'])<p><strong>{{ $position['session']->name }}</strong></p><p>{{ $position['session']->session_date->format('d/m/Y') }} · {{ $position['session']->start_time }}–{{ $position['session']->end_time }}</p><p>You are listed on the saved register for this session. Check with GTA if plans change.</p>@else<p>No upcoming training session is recorded for you. Check your timetable with GTA.</p>@endif</section>
<section class="panel"><h2>Next review</h2>
@include('reviews.next-step')
</section></div>
@include('gateway.summary')
@php($homeBrag = \App\Support\BragAssessmentService::forApprentice($apprentice))
@php($homeStretch = \Illuminate\Support\Facades\Schema::hasTable('apprentice_stretch_assignments') ? \App\Models\ApprenticeStretchAssignment::with('challenge')->where('apprentice_id', $apprentice->id)->orderByDesc('id')->get() : collect())
<section class="panel" id="home-recognition-stretch">
    <h2>My recognition &amp; optional stretch</h2>
    <p>@include('shared.brag-badge', ['brag' => $homeBrag]) <a class="button" href="{{ route('recognition-stretch.show', $apprentice) }}">Recognition &amp; stretch details</a></p>
    <p class="muted">{{ $homeBrag['meta']['summary'] }} Optional stretch challenges are practice only and do not change mandatory task totals or Gateway criteria.</p>
    @forelse($homeStretch as $assignment)
        <div class="work-row">
            <div>
                <p><strong>{{ $assignment->challenge?->title ?? 'Stretch challenge #'.$assignment->id }}</strong> · {{ $assignment->status }} @if($assignment->agreed_due_date)· Agreed date {{ $assignment->agreed_due_date->format('d/m/Y') }}@endif</p>
                @if(in_array($assignment->status, ['Offered', 'Accepted', 'Declined'], true))
                    <div class="toolbar">
                        <form method="post" action="{{ route('recognition-stretch.respond', $assignment) }}">
                            @csrf
                            <input type="hidden" name="return_to" value="home">
                            <input type="hidden" name="decision" value="accept">
                            <input type="date" name="agreed_due_date" value="{{ $assignment->agreed_due_date?->toDateString() ?? today()->addDays(14)->toDateString() }}" min="{{ today()->toDateString() }}" required aria-label="Agreed target date">
                            <button type="submit">Accept</button>
                        </form>
                        <form method="post" action="{{ route('recognition-stretch.respond', $assignment) }}">
                            @csrf
                            <input type="hidden" name="return_to" value="home">
                            <input type="hidden" name="decision" value="decline">
                            <button type="submit">Decline without penalty</button>
                        </form>
                    </div>
                @endif
                @if(in_array($assignment->status, ['Offered', 'Accepted'], true))
                    <form method="post" action="{{ route('recognition-stretch.submit', $assignment) }}">
                        @csrf
                        <input type="hidden" name="return_to" value="home">
                        <label for="home-stretch-submit-{{ $assignment->id }}">Practice response</label>
                        <textarea id="home-stretch-submit-{{ $assignment->id }}" name="submission_text" required></textarea>
                        <button type="submit" class="primary">Submit practice challenge</button>
                    </form>
                @endif
            </div>
        </div>
    @empty
        <p class="muted">No optional stretch challenges are offered at the moment.</p>
    @endforelse
</section>
@php($questionnaireOpen=\App\Support\PortalQuestionnaires::queue(auth()->user())->whereIn('state',['Assigned','In progress'])->count())
<section class="panel"><h2>My questionnaires</h2><p>{{ $questionnaireOpen }} open questionnaire(s). You can save a private draft and submit when ready. Voluntary wellbeing forms have no deadline.</p><a class="button" href="{{ route('portal-questionnaires.index') }}">Open my questionnaires</a></section>
<section class="panel"><h2>My outstanding actions</h2>@forelse($position['actions'] as $action)<p><a href="{{ route('actions.index',$apprentice) }}#action-{{ $action->id }}">{{ $action->title }}</a> · {{ $action->deadline()?->format('d/m/Y')??'Date not set' }} @if($action->overdue()) · Overdue @endif</p>@empty<p>No outstanding apprentice actions are recorded.</p>@endforelse</section>
@include('experience.blocks',['blocks'=>$position['blocks']])
@endif
@endsection
