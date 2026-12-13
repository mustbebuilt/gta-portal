@extends('layout')
@section('title','Confirm employer link')
@section('content')
<header class="page-heading"><h1>{{ $apprentice->employer_id === $employer->id ? 'Employer linked' : ($apprentice->employerLabel() ? 'Change employer' : 'Link employer') }}</h1></header>
@include('learning.errors')
<form class="panel" method="post" action="{{ route('employer68.change', $apprentice) }}">
    @csrf
    <input type="hidden" name="version" value="{{ $apprentice->version }}">
    <input type="hidden" name="employer_id" value="{{ $employer->id }}">
    <input type="hidden" name="employer_version" value="{{ $employer->record_version }}">
    <dl class="details-grid">
        <div><dt>Apprentice</dt><dd>{{ $apprentice->first_name }} {{ $apprentice->last_name }} · {{ $apprentice->reference }}</dd></div>
        <div><dt>Current employer</dt><dd>{{ $apprentice->employerLabel() ?? 'No employer linked' }}</dd></div>
        <div><dt>Selected employer</dt><dd>{{ $employer->name }} · {{ $employer->reference }}</dd></div>
        <div><dt>Directory contact</dt><dd>{{ collect([$employer->contact_name, $employer->contact_email, $employer->contact_phone])->filter()->implode(' · ') ?: 'No contact recorded' }}</dd></div>
        <div><dt>GTA Learning &amp; Progress Mentor</dt><dd>{{ $apprentice->mentor?->name ?? 'Not assigned' }}</dd></div>
    </dl>
    @if($apprentice->employer_id !== $employer->id)
        @if(!empty($transferPreview))
            <section class="notice" data-transfer-impact-preview>
                <strong>Transfer impact preview:</strong>
                Changing from <strong>{{ $transferPreview['current_employer'] }}</strong> to <strong>{{ $transferPreview['target_employer'] }}</strong> will revoke
                {{ $transferPreview['active_grants_count'] }} active employer portal {{ $transferPreview['active_grants_count'] === 1 ? 'grant' : 'grants' }}
                and {{ $transferPreview['active_signing_authorities_count'] }} review signing {{ $transferPreview['active_signing_authorities_count'] === 1 ? 'authority' : 'authorities' }} on the effective date.
                @if($transferPreview['has_approved_plan'])
                    The current delivery plan will be flagged for employer reconciliation without losing historical records.
                @endif
            </section>
        @endif
        <label for="employer-effective">Effective date</label>
        <input id="employer-effective" name="effective_on" type="date" required value="{{ old('effective_on', today()->toDateString()) }}">
        <details><summary>Add a reason</summary>
            <label for="employer-reason">Reason (optional)</label>
            <input id="employer-reason" name="reason" maxlength="500" value="{{ old('reason') }}">
        </details>
        <p>Saving for today revokes previous workplace access immediately; a future effective date schedules the cutoff for that date.</p>
    @endif
    <div class="form-actions">
        @if($apprentice->employer_id !== $employer->id)<button class="primary">Save employer link</button>@endif
        <a class="button" href="{{ route('employer68.show',['apprentice'=>$apprentice->id]) }}">Choose a different employer</a>
        <a href="{{ route('apprentices.show', $apprentice) }}">Back to apprentice</a>
    </div>
</form>
@if($apprentice->employer_id === $employer->id)
    <section class="panel" aria-labelledby="workplace-access">
        <h2 id="workplace-access">Workplace access</h2>
        @if(!empty($directoryState))
            <p class="muted" data-directory-account-state="{{ $directoryState['state'] }}">Directory account status: <strong>{{ $directoryState['label'] }}</strong></p>
        @endif
        @if($access && $access['verified'])
            <p>Access verified for {{ $access['user']->name }} · {{ $access['user']->email }}</p>
            <p><a class="button" href="{{ route('review-authority.index', $apprentice) }}">Manage review signing authority</a></p>
        @elseif($access)
            <p>Suggested account · {{ $access['user']->name }} · {{ $access['user']->email }}</p>
            <details open>
                <summary>Verify workplace access</summary>
                <form method="post" action="{{ route('employer-grants.save', $apprentice) }}">
                    @csrf
                    <input type="hidden" name="user_id" value="{{ $access['user']->id }}">
                    <input type="hidden" name="version" value="{{ $access['version'] }}">
                    <input type="hidden" name="linked_employer_id" value="{{ $employer->id }}">
                    <input type="hidden" name="linked_employer_version" value="{{ $employer->record_version }}">
                    <label for="workplace-authority">How did you verify workplace authority?</label>
                    <input id="workplace-authority" name="identity_reference" maxlength="2000" required value="{{ old('identity_reference') }}">
                    <label><input type="checkbox" name="confirmed" value="1" required @checked(old('confirmed'))> I checked this person's identity and authority for this apprentice.</label>
                    <button class="primary">Confirm workplace access</button>
                </form>
            </details>
        @else
            <p>No verified employer login matches the directory contact.</p>
        @endif
        <p><a href="{{ route('employer-grants.index', $apprentice) }}">{{ $access ? 'Choose another workplace contact or mentor' : 'Choose a workplace contact or mentor' }}</a>
        @unless($access) · <a href="{{ route('employer-accounts.index') }}">Set up an employer login</a>@endunless</p>
    </section>
@endif
@endsection
