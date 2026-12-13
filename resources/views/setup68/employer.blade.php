@extends('layout')
@section('title','Add or link employer')
@section('content')
<link rel="stylesheet" href="{{ asset('assets/setup68.css') }}">
<div class="setup68">
    <header class="page-heading"><div><h1>{{ $apprentice ? ($apprentice->employerLabel() ? 'Change employer' : 'Link employer') : 'Add or link employer' }}</h1>@if($apprentice)<p>{{ $apprentice->first_name }} {{ $apprentice->last_name }} · {{ $apprentice->reference }}</p>@endif</div><a href="{{ route('directories.index','employers') }}">Employer directory</a></header>
    @include('learning.errors')
    @if($employer)
        <form class="panel" method="get" action="{{ route('employer68.show') }}">
            <h2>Link {{ $employer->name }} to an apprentice</h2>
            <input type="hidden" name="link" value="{{ $employer->id }}">
            <input type="hidden" name="link_selection" value="1">
            <label>Apprentice <select name="apprentice" required><option value="">Choose an apprentice</option>
                @foreach($people as $person)<option value="{{ $person->id }}">{{ $person->first_name }} {{ $person->last_name }} · {{ $person->reference }}</option>@endforeach
            </select></label>
            <button class="primary">Continue</button>
        </form>
    @else
        @if($apprentice && $choices->isNotEmpty())
            @if(!empty($impactSummary))
                <section class="panel" aria-labelledby="transfer-impact-heading" data-transfer-impact-preview>
                    <h2 id="transfer-impact-heading">Transfer impact preview</h2>
                    <ul>
                        <li>Current employer: <strong>{{ $impactSummary['current_employer'] }}</strong></li>
                        <li>Active workplace portal grants affected: <strong>{{ $impactSummary['active_grants_count'] }}</strong></li>
                        <li>Active review signing authorities affected: <strong>{{ $impactSummary['active_signing_authorities_count'] }}</strong></li>
                        <li>Open progress reviews in progress: <strong>{{ $impactSummary['open_reviews_count'] }}</strong></li>
                        <li>Approved delivery plan held: <strong>{{ $impactSummary['has_approved_plan'] ? 'Yes (release details flagged for review)' : 'No' }}</strong></li>
                    </ul>
                </section>
            @endif
            <form class="panel" method="post" action="{{ route('employer68.change', $apprentice) }}">
                @csrf
                <input type="hidden" name="version" value="{{ $apprentice->version }}">
                <input type="hidden" name="require_confirmation" value="1">
                <p>Current employer: {{ $apprentice->employerLabel() ?? 'None linked' }}</p>
                <div class="form-grid">
                    <label>Choose employer <select name="employer_choice" required>
                        <option value="">Choose an employer</option>
                        @foreach($choices as $choice)
                            @php($value = $choice->id.':'.$choice->record_version)
                            <option value="{{ $value }}" @selected(old('employer_choice') === $value)>{{ $choice->name }} · {{ $choice->reference }}</option>
                        @endforeach
                    </select></label>
                    <label>Change date <input name="effective_on" type="date" value="{{ old('effective_on', today()->toDateString()) }}" required></label>
                </div>
                <details @if(old('reason') || $errors->has('reason')) open @endif>
                    <summary>Add a reason</summary>
                    <label>Reason (optional) <input name="reason" value="{{ old('reason') }}" maxlength="500"></label>
                </details>
                @if($apprentice->employer_id)
                    <p class="muted">Transfer impact: saving for today (or an earlier date) revokes former workplace access and review signing authorities immediately. Entering a future date schedules the handover for that date while keeping current access active until then.</p>
                @endif
                <p>
                    <label>
                        <input type="checkbox" name="confirm_transfer" value="1" @checked(old('confirm_transfer')) required>
                        Confirm employer transfer / link and workplace access update
                    </label>
                </p>
                <button class="primary">Save employer link</button>
            </form>
            @if(!empty($scheduledTransfers) && $scheduledTransfers->isNotEmpty())
                <section class="panel" aria-label="Scheduled employer transfers">
                    <h2>Scheduled employer transfers</h2>
                    @foreach($scheduledTransfers as $scheduled)
                        <p>Transfer to <strong>{{ $scheduled->toEmployer?->name ?? 'Employer #'.$scheduled->to_employer_id }}</strong> scheduled for {{ $scheduled->effective_on->format('d/m/Y') }} ({{ $scheduled->reason }})</p>
                    @endforeach
                </section>
            @endif
        @endif
        @if(!$apprentice || request()->filled('search'))
        <section class="panel">
            <form method="get" class="search">
                @if($apprentice)<input type="hidden" name="apprentice" value="{{ $apprentice->id }}">@endif
                <div><label for="find-employer">Employer name or reference</label><input id="find-employer" name="search" value="{{ request('search') }}" maxlength="100" required></div>
                <button class="primary">Find employer</button>
            </form>
            @if(request('search') && $matches->isEmpty())<p>No matching employers. You can add a new employer below.</p>@endif
            @foreach($matches as $match)
                <div class="work-row">
                    <p><a href="{{ route('directories.show',['employers',$match]) }}">{{ $match->name }}</a> · {{ $match->reference }} @unless($match->active) · Inactive @endunless</p>
                    @if($match->active)<a class="button" href="{{ route('employer68.show',array_filter(['link' => $match->id, 'apprentice' => $apprentice?->id])) }}">{{ $apprentice ? 'Choose employer' : 'Link apprentice' }}</a>@endif
                </div>
            @endforeach
        </section>
        @endif
        <details class="panel" @if(old('data') || (request()->filled('search') && $matches->isEmpty())) open @endif>
            <summary>Add a new employer</summary>
            <form method="post" action="{{ route('employer68.store') }}">
                @csrf<input type="hidden" name="token" value="{{ $token }}">
                @if($apprentice)<input type="hidden" name="apprentice" value="{{ $apprentice->id }}">@endif
                @include('setup68.employer-fields',['employerFields'=>old('data',[])])
                <button class="primary">Create employer</button>
            </form>
        </details>
    @endif
</div>
@endsection
