@extends('layout')
@section('title', 'Additional Learning Support')
@section('content')
@php
    $assessment = $record['assessment'] ?? [];
    $agreement = $record['agreement'] ?? [];
    $closed = $plan->status === 'Closed';
    $decisionLabels = ['ready' => 'Ready for authorised claim', 'hold' => 'On hold', 'no_claim' => 'No claim'];
    $reviewLabels = ['continue' => 'Continue support', 'adjust' => 'Revise and agree the plan', 'stop' => 'End funded support'];
@endphp
<header class="page-heading">
    <div>
        <p class="eyebrow">Support and Retention</p>
        <h1>Additional Learning Support</h1>
        <p>{{ $apprentice->first_name }} {{ $apprentice->last_name }} · {{ $apprentice->reference }}</p>
    </div>
    <a class="button" href="{{ route('support.plan', [$apprentice, $plan]) }}">Back to support plan</a>
</header>
@include('learning.errors')
<dl class="details-grid">
    <div><dt>Programme</dt><dd>{{ $apprentice->programmeLabel() ?? 'Not recorded' }}</dd></div>
    <div><dt>Apprenticeship start</dt><dd>{{ $apprentice->start_date?->format('j M Y') ?? 'Not recorded' }}</dd></div>
    <div><dt>Employer</dt><dd>{{ $apprentice->employerLabel() ?? 'Not recorded' }}</dd></div>
    <div><dt>Next ALS review</dt><dd>{{ $nextReview ?? 'Not scheduled' }}</dd></div>
</dl>
<nav class="section-nav" aria-label="ALS sections">
    @foreach($steps as $key => $label)
        <a class="button" href="{{ route('support.plan.als', ['plan' => $plan, 'step' => $key]) }}" @if($key === $step) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
@if($closed)<p class="notice">This support plan is closed. The ALS record is read only.</p>@endif

@if($step === 'assessment')
    <section class="panel">
        <h2>{{ $steps[$step] }}</h2>
        @if($assessment)<p>Current plan version {{ $assessment['version'] }}. Saving an updated plan requires fresh apprentice agreement.</p>@endif
        <form method="post" action="{{ route('support.plan.als.save', [$plan, 'assessment']) }}">
            @csrf
            <input type="hidden" name="version" value="{{ $version }}">
            <fieldset @disabled($closed)>
                <div class="form-grid">
                    @foreach(['assessed_on' => 'Assessment date', 'starts_on' => 'Support starts', 'ends_on' => 'Expected end (optional)'] as $key => $label)
                        <label>{{ $label }} <input name="{{ $key }}" type="date" value="{{ old($key, $assessment[$key] ?? '') }}" @required($key !== 'ends_on')></label>
                    @endforeach
                    <label>Assessed by <input name="assessor" value="{{ old('assessor', $assessment['assessor'] ?? auth()->user()->name) }}" required></label>
                    <label>Who will deliver support and how often? <input name="delivery_arrangement" value="{{ old('delivery_arrangement', $assessment['delivery_arrangement'] ?? '') }}" required></label>
                </div>
                @foreach(['need' => 'Assessed learning support need', 'impact' => 'Impact on completing the apprenticeship without support', 'adjustments' => 'Necessary reasonable adjustments', 'intended_outcome' => 'What should improve?'] as $key => $label)
                    <label>{{ $label }} <textarea name="{{ $key }}" rows="3" required>{{ old($key, $assessment[$key] ?? '') }}</textarea></label>
                @endforeach
                <label class="check"><input type="checkbox" name="assessment_results_held" value="1" @checked(old('assessment_results_held', $assessment['assessment_results_held'] ?? false)) required> GTA holds a copy of the assessment results.</label>
                @unless($closed)<button class="primary">Save assessment and plan</button>@endunless
            </fieldset>
        </form>
        @if($record['previous_plans'] ?? [])
            <details>
                <summary>Earlier plan versions</summary>
                @foreach(array_reverse($record['previous_plans']) as $previous)
                    <article class="work-row">
                        <div>
                            <h3>Plan version {{ $previous['assessment']['version'] }}</h3>
                            <p>Assessment {{ $previous['assessment']['assessed_on'] }} · {{ $previous['assessment']['assessor'] }}</p>
                            <p>Need: {{ $previous['assessment']['need'] }}</p>
                            <p>Impact: {{ $previous['assessment']['impact'] }}</p>
                            <p>Adjustments: {{ $previous['assessment']['adjustments'] }}</p>
                            <p>Outcome sought: {{ $previous['assessment']['intended_outcome'] }}</p>
                            <p>Delivery: {{ $previous['assessment']['delivery_arrangement'] }} · {{ $previous['assessment']['starts_on'] }} to {{ $previous['assessment']['ends_on'] ?? 'ongoing' }}</p>
                            @if($previous['agreement'])
                                <p>Agreed {{ $previous['agreement']['agreed_on'] }} · {{ $previous['agreement']['signed_plan_reference'] }}</p>
                            @endif
                        </div>
                    </article>
                @endforeach
            </details>
        @endif
    </section>
@elseif($step === 'agreement')
    <section class="panel">
        <h2>{{ $steps[$step] }}</h2>
        @if(!$assessment)
            <p>Save the assessment and planned adjustments first.</p>
        @elseif($agreement)
            <p><strong>Signed</strong> · {{ $agreement['signature'] ?? 'Agreement recorded' }} · {{ $agreement['agreed_on'] }}</p>
            @if(isset($agreement['sharing_label']))<p>Employer sharing: {{ $agreement['sharing_label'] }}</p>@endif
        @elseif(($record['agreement_request']['apprentice_user_id'] ?? null) === $apprentice->user_id && isset($record['agreement_request']))
            <p><strong>Waiting for the apprentice to sign</strong> · Plan version {{ $assessment['version'] }}</p>
        @elseif(!$closed)
            <p>The apprentice can read and sign plan version {{ $assessment['version'] }} from My next step.</p>
            <form method="post" action="{{ route('support.plan.als.save', [$plan, 'send']) }}">
                @csrf
                <input type="hidden" name="version" value="{{ $version }}">
                <button class="primary">Send to apprentice to sign</button>
            </form>
        @endif
    </section>
@elseif($step === 'evidence')
    <section class="panel">
        <h2>{{ $steps[$step] }}</h2>
        <form class="toolbar" method="get" action="{{ route('support.plan.als', $plan) }}">
            <input type="hidden" name="step" value="evidence">
            <label>Evidence month <input type="month" name="month" value="{{ $month }}" max="{{ now()->format('Y-m') }}" required></label>
            <button>Open month</button>
        </form>
        @if($record['months'] ?? [])
            <p>Recorded months
                @foreach(array_reverse(array_keys($record['months'])) as $recordedMonth)
                    <a href="{{ route('support.plan.als', ['plan' => $plan, 'step' => 'evidence', 'month' => $recordedMonth]) }}">{{ $recordedMonth }}</a>@unless($loop->last) · @endunless
                @endforeach
            </p>
        @endif
        @if($decision)
            <p><strong>{{ $decisionLabels[$decision['outcome']] }}</strong> · {{ $decision['recorded_at'] }}@if($decision['assessment_version']) · Plan version {{ $decision['assessment_version'] }}@endif</p>
            <p>{{ $decision['reason'] }}</p>
        @endif
        @if(!$assessment)
            <p>Save the assessment and planned adjustments first.</p>
        @else
            <h3>Support delivered</h3>
            <form method="post" action="{{ route('support.plan.als.save', [$plan, 'evidence']) }}">
                @csrf
                <input type="hidden" name="version" value="{{ $version }}">
                <input type="hidden" name="month" value="{{ $month }}">
                <fieldset @disabled($closed || $decision && $decision['outcome'] === 'ready')>
                    <div class="form-grid">
                        <label>Last evidenced delivery date in this month <input name="delivered_on" type="date" value="{{ old('delivered_on', $evidence['delivered_on'] ?? '') }}" required></label>
                        <label>Delivered by <input name="delivered_by" value="{{ old('delivered_by', $evidence['delivered_by'] ?? '') }}" required></label>
                        <label>Private delivery evidence reference <input name="delivery_reference" value="{{ old('delivery_reference', $evidence['delivery_reference'] ?? '') }}" required></label>
                        <label>Provider cost incurred (£) <input name="cost" type="number" min="0" step="0.01" value="{{ old('cost', $evidence['cost'] ?? '') }}" required></label>
                        <label>Cost evidence reference <input name="cost_reference" value="{{ old('cost_reference', $evidence['cost_reference'] ?? '') }}"></label>
                    </div>
                    <label>Adjustments delivered, dates and observed impact <textarea name="delivery_note" rows="3" required>{{ old('delivery_note', $evidence['delivery_note'] ?? '') }}</textarea></label>
                    @unless($closed || $decision && $decision['outcome'] === 'ready')<button class="primary">Save monthly evidence</button>@endunless
                </fieldset>
            </form>
        @endif
    </section>
    <section class="panel">
        <h2>Monthly decision</h2>
        <p>This records GTA’s decision. Submit any claim through the existing ILR or funding process.</p>
        @if($missing)
            <ul>@foreach($missing as $item)<li>{{ $item }}</li>@endforeach</ul>
        @else
            <p>The plan, agreement and monthly evidence are on record for checking.</p>
        @endif
        @if($canDecide && !$closed)
            <form method="post" action="{{ route('support.plan.als.save', [$plan, 'decision']) }}">
                @csrf
                <input type="hidden" name="version" value="{{ $version }}">
                <input type="hidden" name="month" value="{{ $month }}">
                <label>Decision
                    <select name="outcome" required>
                        <option value="">Choose</option>
                        @foreach($decisionLabels as $key => $label)
                            <option value="{{ $key }}" @disabled($key === 'ready' && ($missing || !$apprentice->start_date)) @selected(old('outcome') === $key)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Reason and funding route <textarea name="reason" rows="3" required>{{ old('reason') }}</textarea></label>
                <label class="check"><input type="checkbox" name="rules_checked" value="1" @checked(old('rules_checked'))> For a ready decision, I checked the evidence and the funding rules for this apprentice’s start date.</label>
                <button class="primary">Record internal decision</button>
            </form>
        @endif
        @if($record['months'][$month]['previous_decisions'] ?? [])
            <details>
                <summary>Previous decisions</summary>
                @foreach($record['months'][$month]['previous_decisions'] as $historical)
                    @continue(!$historical)
                    <article class="work-row">
                        <div>
                            <strong>{{ $decisionLabels[$historical['outcome']] }}</strong> · {{ $historical['recorded_at'] }} · Staff account {{ $historical['by'] }}
                            <p>{{ $historical['reason'] }}</p>
                            @if($historical['evidence'] ?? [])
                                <p>Plan version {{ $historical['assessment_version'] }} · {{ $historical['evidence']['delivery_reference'] }} · £{{ $historical['evidence']['cost'] }}</p>
                            @endif
                        </div>
                    </article>
                @endforeach
            </details>
        @endif
    </section>
@else
    <section class="panel">
        <h2>{{ $steps[$step] }}</h2>
        @if(!$assessment)
            <p>Save the assessment and planned adjustments first.</p>
        @elseif(!$closed)
            <form method="post" action="{{ route('support.plan.als.save', [$plan, 'review']) }}">
                @csrf
                <input type="hidden" name="version" value="{{ $version }}">
                <div class="form-grid">
                    <label>Actual review date <input type="date" name="reviewed_on" value="{{ old('reviewed_on') }}" required></label>
                    <label>Outcome
                        <select name="outcome" required>
                            <option value="">Choose</option>
                            @foreach($reviewLabels as $key => $label)
                                <option value="{{ $key }}" @selected(old('outcome') === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                <label>Impact, feedback and continuing need <textarea name="impact" rows="3" required>{{ old('impact') }}</textarea></label>
                <label>Private review evidence reference <input name="review_reference" value="{{ old('review_reference') }}" required></label>
                <button class="primary">Save ALS review</button>
            </form>
        @endif
        @foreach(array_reverse($record['reviews'] ?? []) as $review)
            <article class="work-row">
                <div>
                    <h3>{{ $review['reviewed_on'] }} · {{ $reviewLabels[$review['outcome']] }}</h3>
                    <p>Plan version {{ $review['assessment_version'] }} · {{ $review['review_reference'] }}</p>
                    <p>{{ $review['impact'] }}</p>
                </div>
            </article>
        @endforeach
    </section>
@endif
@endsection
