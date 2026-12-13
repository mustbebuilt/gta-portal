@extends('layout')
@section('title','Apprenticeship journey')
@section('content')
@php($marker=\App\Support\JourneyMarker::for($apprentice,$events))
<link rel="stylesheet" href="{{ asset('assets/journey-marker55.css') }}?v=57">
<header class="page-heading"><div><p class="eyebrow">{{ $apprentice->first_name }} {{ $apprentice->last_name }}</p><h1>Your apprenticeship journey</h1><p>A simple road map of dated, recorded milestones.</p></div><div class="toolbar"><a class="button" href="{{ route('apprentices.show',$apprentice) }}">Apprentice profile</a><button type="button" data-print>Print / Save PDF</button></div></header>
@if(!empty($planStatus['reconciliation_warning']))
<section class="panel warn" role="alert" data-plan-reconciliation-warning><h2>Delivery plan status</h2><p>{{ $planStatus['reconciliation_warning'] }}</p>@if(\App\Support\LearningAccess::manager(auth()->user()))<p><a class="button" href="{{ route('delivery.show', $apprentice) }}">Open individual delivery plan</a></p>@endif</section>
@endif
@include('dashboard.journey-next')
@include('gateway.summary')
@include('experience.blocks')
<section class="panel"><h2>Personal achievement timeline</h2><p>Recorded start, agreed training plan, task approvals, verified qualifications, completed targets, dated employer changes, checked review meetings, Gateway, EPA and close-down.</p>@if(\App\Support\LearningAccess::learner(auth()->user(),$apprentice))<a class="button" href="{{ route('experience.index',['filter'=>'achievement']) }}#new-achievement">Add a workplace achievement</a>@endif</section>
<div class="journey-legend" aria-label="Journey legend"><span><i class="journey-dot journey-dot--recorded" aria-hidden="true"></i> Recorded milestones</span><span><i class="journey-dot journey-dot--upcoming" aria-hidden="true"></i> Upcoming stages</span></div>
<p class="muted">Milestones are ordered by date; spacing does not measure duration or achievement. The vehicle moves when a milestone is recorded. Appointments can appear before they are completed. Private support, safeguarding and Careers records are excluded from this road map.</p>
@if($marker['index']!==null)<section class="panel"><h2>Latest recorded point</h2><p>{{ $events[$marker['index']]['title'] }} · {{ \Carbon\Carbon::parse($marker['date'])->format('d/m/Y') }}</p><a class="button" href="#journey-current-point">Go to latest recorded point</a><p><a href="#journey-road">Read the journey from the beginning</a></p></section>@endif
<section id="journey-road" class="journey-road" aria-label="Recorded milestones and upcoming stages"><svg class="road-art" aria-hidden="true" viewBox="0 0 100 600" preserveAspectRatio="none"><path d="M50 0 C5 80 95 120 50 200 S5 320 50 400 S95 520 50 600" fill="none" stroke="#687b8d" stroke-width="34"/><path d="M50 0 C5 80 95 120 50 200 S5 320 50 400 S95 520 50 600" fill="none" stroke="#fff" stroke-width="2" stroke-dasharray="10 10"/></svg><ol>
@forelse($events as $event)
    <li class="journey-stop" @if($loop->index===$marker['index'])id="journey-current-point" tabindex="-1" aria-current="step"@endif>@if($loop->index===$marker['index'])<span class="journey-vehicle journey-vehicle--{{ $marker['vehicle'] }}" data-journey-vehicle aria-hidden="true">@if($marker['vehicle']!=='neutral')<img src="{{ asset('assets/journey-'.$marker['vehicle'].'55.svg') }}" width="46" height="76" alt="">@endif</span>@else<span class="journey-pin journey-pin--recorded" aria-hidden="true"></span>@endif<article class="panel">@if($loop->index===$marker['index'])<p class="journey-current-label">You are here · {{ \Carbon\Carbon::parse($marker['date'])->format('d/m/Y') }}</p>@endif<p class="eyebrow"><time datetime="{{ $event['date'] }}">{{ \Carbon\Carbon::parse($event['date'])->format('d/m/Y') }}</time> · {{ $event['type'] }}</p><h2>{{ $event['title'] }}</h2><p class="recorded-answer">{{ $event['detail'] }}</p>@if($event['url'])<a class="button" href="{{ $event['url'] }}">Open source record</a>@endif</article></li>
@empty
    <li class="panel"><h2>No dated milestones recorded yet</h2><p>Missing dates and achievements are not invented. Your current tasks remain available in Training blocks and tasks.</p></li>
@endforelse
@foreach($upcoming ?? [] as $stage)
    <li class="journey-stop journey-stop--upcoming"><span class="journey-pin journey-pin--upcoming" aria-hidden="true"></span><article class="panel"><p class="eyebrow">Upcoming · <time datetime="{{ $stage['date'] }}">{{ \Carbon\Carbon::parse($stage['date'])->format('d/m/Y') }}</time> · {{ $stage['type'] }}</p><h2>{{ $stage['title'] }}</h2><p class="recorded-answer">{{ $stage['detail'] }}</p>@if($stage['url'])<a class="button" href="{{ $stage['url'] }}">Open appointment</a>@endif</article></li>
@endforeach
</ol></section>
@endsection