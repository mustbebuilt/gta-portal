@extends('layout')
@section('title','Apprenticeship journey')
@section('content')
@php
    $marker = \App\Support\JourneyMarker::for($apprentice, $events);
    $road = $stageRoad ?? \App\Support\JourneyOverview::stageRoad($apprentice, $blocks ?? [], $events);
    $latestMilestone = $road['latest_milestone'] ?? ($marker['index'] !== null ? ($events[$marker['index']] ?? null) : null);
@endphp
<link rel="stylesheet" href="{{ asset('assets/journey-marker55.css') }}?v=58">

@include('apprentices.profile-header', ['apprentice' => $apprentice, 'activeTab' => 'journey'])

<header class="page-heading">
    <div>
        <p class="eyebrow">{{ $apprentice->programmeLabel() ?? 'Apprenticeship programme' }}</p>
        <h1>Your apprenticeship journey</h1>
        <p>Schematic stage road and unified timeline of dated, recorded milestones. Position reflects training stage — never an hours percentage or performance rating.</p>
    </div>
    <div class="toolbar">
        @if(\Illuminate\Support\Facades\Gate::forUser(auth()->user())->allows('view', $apprentice))
            <a class="button" href="{{ route('apprentices.show', $apprentice) }}">Apprentice profile</a>
        @endif
        <button type="button" data-print>Print / Save PDF</button>
    </div>
</header>

@if(!empty($planStatus['reconciliation_warning']))
<section class="panel warn" role="alert" data-plan-reconciliation-warning>
    <h2>Delivery plan status</h2>
    <p>{{ $planStatus['reconciliation_warning'] }}</p>
    @if(\App\Support\LearningAccess::manager(auth()->user()))
        <p><a class="button" href="{{ route('delivery.show', $apprentice) }}">Open individual delivery plan</a></p>
    @endif
</section>
@endif

<section class="panel journey-schematic-card" aria-labelledby="journey-schematic-heading" data-journey-schematic>
    <div class="journey-schematic-header">
        <div>
            <p class="eyebrow">{{ $apprentice->programmeLabel() ?? 'Assigned scheme' }}</p>
            <h2 id="journey-schematic-heading">Current block &amp; stage position</h2>
            <p class="recorded-answer" data-journey-current-block>{{ $road['current_stage_title'] }}</p>
        </div>
        <div class="journey-training-position">
            <span class="eyebrow">Training position</span>
            <strong data-journey-training-position>{{ $road['position_heading'] }}</strong>
        </div>
    </div>

    <div class="journey-schematic-svg-wrap">
        <svg class="journey-schematic-svg" viewBox="0 0 1120 260" role="img" aria-labelledby="journey-road-svg-title journey-road-svg-desc">
            <title id="journey-road-svg-title">Apprenticeship stage road for {{ $apprentice->first_name }} {{ $apprentice->last_name }}</title>
            <desc id="journey-road-svg-desc">Training position: {{ $road['position_heading'] }} ({{ $road['current_stage_title'] }}). Completed road shown in light green and future stages in muted grey.</desc>
            <g fill="none" stroke-linecap="round">
                <path class="journey-road-future-path" d="M105 160 H290 C370 160 364 110 444 110 H624 C704 110 698 160 778 160 H1008" stroke="#d7e1e8" stroke-width="30"/>
                @if($road['stage_key'] === 'completion')
                    <path class="journey-road-completed-path" d="M105 160 H290 C370 160 364 110 444 110 H624 C704 110 698 160 778 160 H1008" stroke="#88d6b9" stroke-width="30"/>
                @elseif($road['stage_key'] === 'gateway')
                    <path class="journey-road-completed-path" d="M105 160 H290 C370 160 364 110 444 110 H624 C704 110 698 160 778 160 H789" stroke="#88d6b9" stroke-width="30"/>
                @elseif($road['stage_key'] === 'block')
                    <path class="journey-road-completed-path" d="M105 160 H290 C370 160 364 110 444 110 H520" stroke="#88d6b9" stroke-width="30"/>
                @elseif($road['induction_done'])
                    <path class="journey-road-completed-path" d="M105 160 H185" stroke="#88d6b9" stroke-width="30"/>
                @endif
                <path d="M105 160 H290 C370 160 364 110 444 110 H624 C704 110 698 160 778 160 H1008" stroke="#ffffff" stroke-width="3" stroke-dasharray="12 12"/>

                {{-- Induction stop --}}
                <circle cx="105" cy="160" r="22" fill="{{ $road['induction_done'] ? '#006e68' : '#ffffff' }}" stroke="#006e68" stroke-width="3"/>
                @if($road['induction_done'])
                    <path d="m95 160 7 7 13-15" stroke="#ffffff" stroke-width="3.5" stroke-linejoin="round"/>
                @endif

                {{-- Current block stop --}}
                @php($cy = $road['stage_key'] === 'block' ? 110 : 110)
                <circle class="{{ $road['stage_key'] === 'block' ? 'journey-stage-pulse' : '' }}" cx="520" cy="110" r="40" fill="#d9f4ec"/>
                <circle cx="520" cy="110" r="32" fill="{{ in_array($road['stage_key'], ['block', 'gateway', 'completion'], true) ? '#006e68' : '#ffffff' }}" stroke="#006e68" stroke-width="3"/>
                @if($road['is_motor_vehicle'])
                    <g transform="translate(502, 92) scale(1.5)" stroke="{{ in_array($road['stage_key'], ['block', 'gateway', 'completion'], true) ? '#ffffff' : '#006e68' }}" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" fill="none" data-journey-road-vehicle="{{ $road['vehicle_type'] }}">
                        <path d="M2 17v-5l4-7h12l4 7v5ZM3 11h18M5 17v2m14-2v2M6 14h2m8 0h2"/>
                    </g>
                @else
                    <circle cx="520" cy="110" r="10" fill="{{ in_array($road['stage_key'], ['block', 'gateway', 'completion'], true) ? '#ffffff' : '#006e68' }}" data-journey-road-vehicle="neutral"/>
                @endif

                {{-- Gateway stop --}}
                @if($road['stage_key'] === 'gateway')
                    <circle class="journey-stage-pulse" cx="789" cy="160" r="28" fill="#d9f4ec"/>
                @endif
                <circle cx="789" cy="160" r="18" fill="{{ $road['gateway_done'] || $road['completion_done'] ? '#006e68' : '#ffffff' }}" stroke="{{ $road['stage_key'] === 'gateway' ? '#006e68' : '#678093' }}" stroke-width="3"/>

                {{-- Completion flag stop --}}
                <circle cx="1008" cy="160" r="24" fill="{{ $road['completion_done'] ? '#006e68' : '#ffffff' }}" stroke="{{ $road['completion_done'] ? '#006e68' : '#678093' }}" stroke-width="3"/>
                <g transform="translate(996, 146)" data-journey-completion-flag>
                    <path d="M4 22V3h16v12H4" stroke="{{ $road['completion_done'] ? '#ffffff' : '#304c63' }}" fill="none" stroke-width="1.8"/>
                    <path d="M4 3h8v6H4zm8 6h8v6h-8z" fill="{{ $road['completion_done'] ? '#ffffff' : '#304c63' }}"/>
                </g>
            </g>

            <text x="105" y="212" text-anchor="middle" font-size="16" font-weight="700" fill="currentColor">Induction</text>
            <text x="105" y="234" text-anchor="middle" font-size="14" fill="#006e68">{{ $road['induction_done'] ? 'Complete' : 'Awaiting' }}</text>

            <text x="520" y="176" text-anchor="middle" font-size="13" font-weight="700" fill="#006e68">CURRENT BLOCK</text>
            <text x="520" y="200" text-anchor="middle" font-size="16" font-weight="700" fill="currentColor">{{ \Illuminate\Support\Str::limit($road['current_stage_title'], 42) }}</text>

            <text x="789" y="212" text-anchor="middle" font-size="16" font-weight="700" fill="currentColor">Gateway</text>
            <text x="789" y="234" text-anchor="middle" font-size="14" fill="#4a6174">{{ $road['gateway_done'] || $road['completion_done'] ? 'Complete' : 'Ahead' }}</text>

            <text x="1008" y="212" text-anchor="middle" font-size="16" font-weight="700" fill="currentColor">Completion</text>
            <text x="1008" y="234" text-anchor="middle" font-size="14" fill="#4a6174">{{ $road['completion_done'] ? 'Complete' : 'Ahead' }}</text>
        </svg>
    </div>
</section>

<div class="journey-summary-cards">
    <section class="panel" aria-labelledby="journey-latest-milestone-heading" data-journey-latest-milestone>
        <p class="eyebrow">Latest milestone · Latest recorded point</p>
        @if($latestMilestone)
            <h2 id="journey-latest-milestone-heading">{{ $latestMilestone['title'] }}</h2>
            <p class="muted"><time datetime="{{ $latestMilestone['date'] }}">{{ \Carbon\Carbon::parse($latestMilestone['date'])->format('j M Y') }}</time> · {{ $latestMilestone['type'] }}</p>
            <p class="recorded-answer">{{ $latestMilestone['detail'] }}</p>
            <p><a class="button" href="#journey-current-point">Go to latest recorded point</a></p>
        @else
            <h2 id="journey-latest-milestone-heading">No dated milestones recorded yet</h2>
            <p class="muted">Recorded milestones appear here once verified, separate from the current training block.</p>
        @endif
    </section>

    <section class="panel" aria-labelledby="journey-stage-card-heading" data-journey-stage-summary>
        <p class="eyebrow">Current block</p>
        <h2 id="journey-stage-card-heading">{{ $road['current_stage_title'] }}</h2>
        <p class="muted">{{ $road['position_heading'] }} · Separate from latest milestone and performance rating</p>
        @if(($hasTrainingAccess ?? true))
            <p><a class="button" href="{{ route('learning.index', $apprentice) }}">Open training blocks and tasks</a></p>
        @endif
    </section>
</div>

@if($hasTrainingAccess ?? true)
    @include('dashboard.journey-next')
@endif
@if(!empty($gatewaySummary))
    @include('gateway.summary')
@endif
@if($hasTrainingAccess ?? true)
    @include('experience.blocks')
@endif

<section class="panel">
    <h2>Personal achievement timeline</h2>
    <p>Recorded start, initial assessments, prior learning (RPL), agreed training plan, task and assessment results, verified qualifications, completed SMART targets, stretch challenges, dated employer and Tutor changes, permitted support milestones, breaks and returns, checked review meetings, Gateway, EPA, close-down and destination.</p>
    @if(\App\Support\LearningAccess::learner(auth()->user(),$apprentice))
        <a class="button" href="{{ route('experience.index',['filter'=>'achievement']) }}#new-achievement">Add a workplace achievement</a>
    @endif
</section>

<div class="journey-legend" aria-label="Journey legend">
    <span><i class="journey-dot journey-dot--recorded" aria-hidden="true"></i> Recorded milestones ({{ count($events) }})</span>
    <span><i class="journey-dot journey-dot--upcoming" aria-hidden="true"></i> Upcoming stages ({{ count($upcoming ?? []) }})</span>
</div>
<p class="muted">Milestones are ordered chronologically with deterministic same-day sequence; spacing does not measure hours or performance. Future appointments remain separate from recorded milestones. Private support, safeguarding and Careers narratives are excluded.</p>

<section id="journey-road" class="journey-road" aria-label="Recorded milestones and upcoming stages">
    <svg class="road-art" aria-hidden="true" viewBox="0 0 100 600" preserveAspectRatio="none">
        <path d="M50 0 C5 80 95 120 50 200 S5 320 50 400 S95 520 50 600" fill="none" stroke="#88d6b9" stroke-width="34"/>
        <path d="M50 0 C5 80 95 120 50 200 S5 320 50 400 S95 520 50 600" fill="none" stroke="#fff" stroke-width="2" stroke-dasharray="10 10"/>
    </svg>
    <ol class="journey-timeline-list">
        @forelse($events as $event)
            <li class="journey-stop" @if($loop->index === $marker['index']) id="journey-current-point" tabindex="-1" aria-current="step" @endif>
                @if($loop->index === $marker['index'])
                    <span class="journey-vehicle journey-vehicle--{{ $marker['vehicle'] }}" data-journey-vehicle aria-hidden="true">
                        @if($marker['vehicle'] !== 'neutral')
                            <img src="{{ asset('assets/journey-'.$marker['vehicle'].'55.svg') }}" width="28" height="46" alt="">
                        @endif
                    </span>
                @else
                    <span class="journey-pin journey-pin--recorded" aria-hidden="true"></span>
                @endif
                <article class="panel">
                    @if($loop->index === $marker['index'])
                        <p class="journey-current-label">Latest milestone · You are here · {{ \Carbon\Carbon::parse($marker['date'])->format('d/m/Y') }}</p>
                    @endif
                    <p class="eyebrow">
                        @if(!empty($event['practical']))
                            @include('shared.status-icon', ['kind' => 'practical'])
                        @endif
                        <time datetime="{{ $event['date'] }}">{{ \Carbon\Carbon::parse($event['date'])->format('d/m/Y') }}</time> · {{ $event['type'] }}
                        @if(!empty($event['block_label'])) · {{ $event['block_label'] }} @endif
                    </p>
                    <h2>{{ $event['title'] }}</h2>
                    <details class="journey-event-disclosure" @if($loop->index === $marker['index'] || count($events) <= 6) open @endif>
                        <summary>Milestone details</summary>
                        <p class="recorded-answer">{{ $event['detail'] }}</p>
                        @if(!empty($event['url']))
                            <a class="button" href="{{ $event['url'] }}">Open source record</a>
                        @endif
                    </details>
                </article>
            </li>
        @empty
            <li class="panel">
                <h2>No dated milestones recorded yet</h2>
                <p>Missing dates and achievements are not invented. Your current tasks remain available in Training blocks and tasks.</p>
            </li>
        @endforelse
        @foreach($upcoming ?? [] as $stage)
            <li class="journey-stop journey-stop--upcoming">
                <span class="journey-pin journey-pin--upcoming" aria-hidden="true"></span>
                <article class="panel">
                    <p class="eyebrow">Upcoming planned · <time datetime="{{ $stage['date'] }}">{{ \Carbon\Carbon::parse($stage['date'])->format('d/m/Y') }}</time> · {{ $stage['type'] }}</p>
                    <h2>{{ $stage['title'] }}</h2>
                    <p class="recorded-answer">{{ $stage['detail'] }}</p>
                    @if(!empty($stage['url']))
                        <a class="button" href="{{ $stage['url'] }}">Open appointment</a>
                    @endif
                </article>
            </li>
        @endforeach
    </ol>
</section>
@endsection
