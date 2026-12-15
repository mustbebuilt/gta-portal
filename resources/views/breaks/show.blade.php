@extends('layout')
@section('title', 'Break in Learning & Return')
@section('content')
<header class="page-heading">
    <div>
        <p class="eyebrow">Break in Learning</p>
        <h1>{{ $apprentice->first_name }} {{ $apprentice->last_name }}</h1>
        <p class="muted">{{ $apprentice->reference }} · Routine training prompts pause during an active break. Only Administration confirming actual return restarts training.</p>
    </div>
    <a class="button" href="{{ route('home.index') }}">Back to Home</a>
</header>

@include('learning.errors')

@if($activeBreak)
<section class="panel" aria-labelledby="active-break-heading">
    <h2 id="active-break-heading">Active break record #{{ $activeBreak->id }}</h2>
    <p><strong>Break start:</strong> {{ $activeBreak->start_date->format('d M Y') }} ·
        <strong>Expected return:</strong> {{ $activeBreak->expected_return_date?->format('d M Y') ?? 'Not yet known' }} ·
        <strong>Next contact check:</strong> {{ $activeBreak->next_contact_date?->format('d M Y') ?? 'Not set' }}</p>

    @if($canViewReason)
        <p class="notice"><strong>Restricted reason (staff only):</strong> {{ $activeBreak->restricted_reason }}</p>
    @endif

    @if($activeBreak->conflict_flagged_at && ! $activeBreak->conflict_resolved_at)
        <p class="errors" role="alert"><strong>Admin resolution required:</strong> Apprentice and/or employer requested a revised date, discussion, or submitted differing replies.</p>
    @endif

    <dl class="details-grid">
        <div><dt>Apprentice reply</dt><dd>{{ $activeBreak->apprentice_reply ? ($choices[$activeBreak->apprentice_reply] ?? $activeBreak->apprentice_reply) : 'Pending' }}@if($activeBreak->apprentice_proposed_date) ({{ $activeBreak->apprentice_proposed_date->format('d M Y') }})@endif</dd></div>
        <div><dt>Employer reply</dt><dd>{{ $activeBreak->employer_reply ? ($choices[$activeBreak->employer_reply] ?? $activeBreak->employer_reply) : 'Pending' }}@if($activeBreak->employer_proposed_date) ({{ $activeBreak->employer_proposed_date->format('d M Y') }})@endif</dd></div>
    </dl>

    @if($isLearner || $isEmployer)
        <form method="post" action="{{ route('breaks.reply', $activeBreak->id) }}">
            @csrf
            <fieldset>
                <legend>Respond to return confirmation check</legend>
                @foreach($choices as $key => $label)
                    <label class="check"><input type="radio" name="choice" value="{{ $key }}" required> {{ $label }}</label>
                @endforeach
            </fieldset>
            <label for="proposed-return-date">Proposed revised date (required if requesting revised date)</label>
            <input id="proposed-return-date" type="date" name="proposed_date" value="{{ old('proposed_date') }}">
            <div class="form-actions"><button class="primary" type="submit">Submit return response</button></div>
        </form>
    @endif

    @if($isAdmin)
        <hr>
        <h3>Update planned return / next contact date</h3>
        <form method="post" action="{{ route('breaks.update-plan', $activeBreak->id) }}">
            @csrf
            <div class="form-grid">
                <div>
                    <label for="upd-expected-return">Expected return date</label>
                    <input id="upd-expected-return" type="date" name="expected_return_date" value="{{ $activeBreak->expected_return_date?->toDateString() }}">
                </div>
                <div>
                    <label for="upd-next-contact">Next contact date</label>
                    <input id="upd-next-contact" type="date" name="next_contact_date" value="{{ $activeBreak->next_contact_date?->toDateString() }}">
                </div>
            </div>
            <label class="check"><input type="checkbox" name="resolve_conflict" value="1"> Mark conflict reviewed &amp; resolved</label>
            <div class="form-actions"><button type="submit">Save return schedule</button></div>
        </form>

        <h3>Confirm actual return to training (Administration only)</h3>
        <form method="post" action="{{ route('breaks.confirm-return', $activeBreak->id) }}">
            @csrf
            <label for="actual-return-date">Actual confirmed return date</label>
            <input id="actual-return-date" type="date" name="actual_return_date" required value="{{ old('actual_return_date', $activeBreak->expected_return_date?->toDateString()) }}">
            <div class="form-actions"><button class="primary" type="submit">Confirm actual return &amp; resume training</button></div>
        </form>
    @endif
</section>
@elseif($isAdmin)
<section class="panel" aria-labelledby="new-break-heading">
    <h2 id="new-break-heading">Record Break in Learning</h2>
    <form method="post" action="{{ route('breaks.store', $apprentice) }}">
        @csrf
        <div class="form-grid">
            <div>
                <label for="brk-start">Break start date</label>
                <input id="brk-start" type="date" name="start_date" required value="{{ old('start_date') }}">
            </div>
            <div>
                <label for="brk-expected">Expected return date (if known)</label>
                <input id="brk-expected" type="date" name="expected_return_date" value="{{ old('expected_return_date') }}">
            </div>
            <div>
                <label for="brk-next-contact">Next contact check date (if return unknown)</label>
                <input id="brk-next-contact" type="date" name="next_contact_date" value="{{ old('next_contact_date') }}">
            </div>
        </div>
        <label for="brk-reason">Restricted reason (encrypted — never sent to learner or employer notices)</label>
        <textarea id="brk-reason" name="restricted_reason" rows="3" maxlength="3000" required>{{ old('restricted_reason') }}</textarea>
        <div class="form-actions"><button class="primary" type="submit">Record break &amp; notify separately</button></div>
    </form>
</section>
@endif

@if($breaks->where('status', 'returned')->isNotEmpty())
<section class="panel" aria-labelledby="past-breaks-heading">
    <h2 id="past-breaks-heading">Completed breaks</h2>
    <ul>
        @foreach($breaks->where('status', 'returned') as $past)
            <li>
                {{ $past->start_date->format('d M Y') }} to {{ $past->actual_return_date?->format('d M Y') }} ·
                Missed scheduled sessions: {{ count($past->missed_learning_summary ?? []) }} ·
                Suggested revised end date: {{ $past->suggested_revised_end_date?->format('d M Y') ?? 'Preserved as recorded' }}
            </li>
        @endforeach
    </ul>
</section>
@endif
@endsection
