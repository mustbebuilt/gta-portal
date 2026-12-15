@extends('layout')
@section('title', 'Update session & notify')
@section('content')
<header class="page-heading">
    <div>
        <p class="eyebrow">Timetable &amp; Attendance Notifications</p>
        <h1>Update session: {{ $session->name }}</h1>
        <p class="muted">{{ $session->group?->name }} · Current date {{ $session->session_date?->format('d M Y') }} ({{ substr((string) $session->start_time, 0, 5) }}–{{ substr((string) $session->end_time, 0, 5) }}) · State: {{ $session->state }}</p>
    </div>
    <a class="button" href="{{ route('attendance.show', $session) }}">Back to session</a>
</header>

@include('learning.errors')

<form method="post" action="{{ route('session-notify.commit', $session) }}">
    @csrf
    <input type="hidden" name="request_token" value="{{ $requestToken }}">
    <input type="hidden" name="action" value="{{ $action }}">
    <input type="hidden" name="preview_recipient_count" value="{{ $preview['recipient_count'] }}">

    <section class="panel" aria-labelledby="session-edit-fields">
        <h2 id="session-edit-fields">Session details</h2>
        <div class="form-grid">
            <div>
                <label for="sc-action">Change type</label>
                <select id="sc-action" name="action">
                    <option value="edit" @selected($action === 'edit')>Reschedule / update details</option>
                    <option value="cancel" @selected($action === 'cancel')>Cancel session</option>
                    <option value="weather_disruption" @selected($action === 'weather_disruption')>Weather / emergency disruption (immediate)</option>
                    <option value="additional" @selected($action === 'additional')>Additional / catch-up notice</option>
                </select>
            </div>
            <div>
                <label for="sc-date">Session date</label>
                <input id="sc-date" type="date" name="session_date" value="{{ $proposed['session_date'] ?? '' }}">
            </div>
            <div>
                <label for="sc-start">Start time</label>
                <input id="sc-start" type="time" name="start_time" value="{{ $proposed['start_time'] ?? '' }}">
            </div>
            <div>
                <label for="sc-end">End time</label>
                <input id="sc-end" type="time" name="end_time" value="{{ $proposed['end_time'] ?? '' }}">
            </div>
            <div>
                <label for="sc-centre">Centre</label>
                <input id="sc-centre" type="text" name="centre_name" maxlength="120" value="{{ $proposed['centre_name'] ?? '' }}">
            </div>
            <div>
                <label for="sc-room">Room</label>
                <input id="sc-room" type="text" name="room_name" maxlength="120" value="{{ $proposed['room_name'] ?? '' }}">
            </div>
            <div>
                <label for="sc-mode">Delivery mode</label>
                <select id="sc-mode" name="delivery_mode">
                    <option value="">Keep current</option>
                    <option value="in_person" @selected(($proposed['delivery_mode'] ?? '') === 'in_person')>In person</option>
                    <option value="online" @selected(($proposed['delivery_mode'] ?? '') === 'online')>Online move</option>
                    <option value="hybrid" @selected(($proposed['delivery_mode'] ?? '') === 'hybrid')>Hybrid</option>
                </select>
            </div>
            <div>
                <label for="sc-cover">Tutor / cover tutor</label>
                <select id="sc-cover" name="cover_tutor_id">
                    <option value="">No cover tutor assigned</option>
                    @foreach($tutors as $t)
                        <option value="{{ $t->id }}" @selected((int) ($proposed['cover_tutor_id'] ?? 0) === (int) $t->id)>{{ $t->name }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <label for="sc-internal-note">Internal staff note (no external notice sent if only notes change)</label>
        <textarea id="sc-internal-note" name="internal_note" rows="2" maxlength="2000">{{ $proposed['internal_note'] ?? '' }}</textarea>

        <label class="check">
            <input type="checkbox" name="is_emergency" value="1" @checked(old('is_emergency'))>
            Urgent closure or emergency notice (bypass 30-second undo delay)
        </label>
        <label class="check">
            <input type="checkbox" name="affects_attendance_arrangements" value="1" @checked(old('affects_attendance_arrangements'))>
            Room or cover change affects attendance arrangements
        </label>
    </section>

    @include('communications.save-notify-preview', ['preview' => $preview])

    <div class="form-actions">
        <button class="primary" type="submit" name="save_mode" value="submit">{{ $preview['button_label'] }}</button>
        <button type="submit" formaction="{{ route('session-notify.preview', $session) }}" formnovalidate>Refresh recipient preview</button>
        <button type="submit" name="save_mode" value="draft" formnovalidate>Save draft (send nothing)</button>
    </div>
</form>

@if($session->state === 'Cancelled')
<section class="panel" aria-labelledby="replacement-link-heading">
    <h2 id="replacement-link-heading">Link replacement session</h2>
    <p class="muted">Linking a catch-up or alternative delivery session synchronises the schedule without creating false absence, Risk of Leaving penalties, or automatic OTJ credit.</p>
    <form method="post" action="{{ route('session-notify.link-replacement', $session) }}">
        @csrf
        <label for="replacement-session-id">Replacement session</label>
        <select id="replacement-session-id" name="replacement_session_id" required>
            <option value="">Choose an active session</option>
            @foreach($activeReplacements as $rep)
                <option value="{{ $rep->id }}">#{{ $rep->id }} · {{ $rep->name }} ({{ $rep->session_date?->format('d M Y') }} {{ substr((string) $rep->start_time, 0, 5) }}–{{ substr((string) $rep->end_time, 0, 5) }})</option>
            @endforeach
        </select>
        <div class="form-actions"><button type="submit">Link replacement session</button></div>
    </form>
</section>
@endif

@if($revisions->isNotEmpty())
<section class="panel" aria-labelledby="revision-history-heading">
    <h2 id="revision-history-heading">Recent change revisions</h2>
    <ul>
        @foreach($revisions as $rev)
            <li>
                <a href="{{ route('session-notify.show', $rev->id) }}">Revision #{{ $rev->revision_number }} ({{ $rev->change_type }})</a>
                · Tier: {{ $rev->urgency_tier }} · {{ $rev->recipient_count }} recipients
                @if($rev->undone_at) · <strong>Undone</strong>@endif
            </li>
        @endforeach
    </ul>
</section>
@endif
@endsection
