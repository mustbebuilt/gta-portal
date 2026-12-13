@extends('layout')
@section('title', 'Change Tutor · '.$apprentice->reference)
@section('content')
@include('apprentices.profile-header', ['apprentice' => $apprentice, 'activeTab' => 'profile'])

<header class="page-heading">
    <div>
        <p class="eyebrow">{{ $apprentice->first_name }} {{ $apprentice->last_name }} · {{ $apprentice->reference }}</p>
        <h1>Change main Tutor</h1>
        <p class="muted">Review open marking, progress reviews and teaching-group alignment before confirming this Tutor change.</p>
    </div>
    <div class="toolbar">
        <a class="button" href="{{ route('apprentices.show', $apprentice) }}">Back to profile</a>
    </div>
</header>

@include('learning.errors')

<section class="panel" aria-labelledby="tutor-impact-heading" data-tutor-impact-preview>
    <h2 id="tutor-impact-heading">Reassignment impact preview</h2>
    <ul>
        <li>Current main Tutor: <strong>{{ $impact['current_tutor'] }}</strong></li>
        <li>Assigned teaching group: <strong>{{ $impact['group_label'] }}</strong> (group lead: {{ $impact['group_tutor'] }})</li>
        <li>Programme: <strong>{{ $impact['programme_label'] }}</strong></li>
        <li>Submissions awaiting marking to transfer: <strong>{{ $impact['awaiting_marking_count'] }}</strong></li>
        <li>Open progress review drafts / bookings to transfer: <strong>{{ $impact['open_reviews_count'] }}</strong> draft(s), <strong>{{ $impact['upcoming_appointments_count'] }}</strong> booked appointment(s)</li>
        <li>Open Tutor SMART actions: <strong>{{ $impact['open_tutor_actions_count'] }}</strong></li>
        <li>Historical completed reviews and signed decisions retain their original author.</li>
    </ul>
</section>

<section class="panel" aria-labelledby="change-tutor-form-heading">
    <h2 id="change-tutor-form-heading">Select replacement Tutor and confirm</h2>
    <form method="post" action="{{ route('apprentices.change-tutor.save', $apprentice) }}">
        @csrf
        <input type="hidden" name="version" value="{{ $apprentice->version }}">
        <div class="form-grid">
            <div>
                <label for="new_tutor_id">New main Tutor</label>
                <select id="new_tutor_id" name="tutor_id" required>
                    <option value="">Choose a Tutor</option>
                    @foreach($tutors as $tutorOption)
                        <option value="{{ $tutorOption->id }}" @selected((int) old('tutor_id') === (int) $tutorOption->id)>
                            {{ $tutorOption->name }} ({{ \App\Support\PortalLanguage::role($tutorOption->role) }})
                        </option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="tutor_change_reason">Reason for Tutor change</label>
                <input id="tutor_change_reason" type="text" name="reason" value="{{ old('reason') }}" maxlength="500" placeholder="e.g. Caseload rebalance or staff cover">
            </div>
        </div>
        <p style="margin-top: .75rem;">
            <label>
                <input type="checkbox" name="confirm_tutor_change" value="1" @checked(old('confirm_tutor_change')) required>
                I have checked the workload impact preview and confirm transferring open marking, active review drafts and main Tutor responsibility.
            </label>
        </p>
        <div class="form-actions">
            <button class="primary" type="submit">Confirm Tutor change</button>
            <a class="button" href="{{ route('apprentices.show', $apprentice) }}">Cancel</a>
        </div>
    </form>
</section>
@endsection
