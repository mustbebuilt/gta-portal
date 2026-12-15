@extends('layout')
@section('title', 'Senior communications broadcast')
@section('content')
<header class="page-heading">
    <div>
        <p class="eyebrow">Exceptional Mass Communications</p>
        <h1>Senior broadcast</h1>
        <p class="muted">Reserved for authorised senior staff. Preview the exact scope, count, and message before releasing.</p>
    </div>
    <a class="button" href="{{ route('home.index') }}">Back to Home</a>
</header>

@include('learning.errors')

<form method="post" action="{{ route('broadcasts.send') }}">
    @csrf
    <section class="panel" aria-labelledby="broadcast-compose-heading">
        <h2 id="broadcast-compose-heading">Audience &amp; message</h2>
        <div class="form-grid">
            <div>
                <label for="sb-scope">Target scope</label>
                <select id="sb-scope" name="target_scope" required>
                    @foreach($scopes as $key => $label)
                        <option value="{{ $key }}" @selected(($input['target_scope'] ?? old('target_scope')) === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="sb-group">Tutor group (when scope is Group)</label>
                <select id="sb-group" name="tutor_group_id">
                    <option value="">All within scope</option>
                    @foreach($groups as $g)
                        <option value="{{ $g->id }}" @selected((int) ($input['tutor_group_id'] ?? old('tutor_group_id')) === (int) $g->id)>{{ $g->name }} ({{ $g->reference }})</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="sb-centre">Centre name (when scope is Centre)</label>
                <input id="sb-centre" type="text" name="centre_name" maxlength="120" value="{{ $input['centre_name'] ?? old('centre_name') }}">
            </div>
            <div>
                <label for="sb-date">Attendance date (when scope is Attendance date)</label>
                <input id="sb-date" type="date" name="attendance_date" value="{{ $input['attendance_date'] ?? old('attendance_date') }}">
            </div>
            <div>
                <label for="sb-urgency">Urgency</label>
                <select id="sb-urgency" name="urgency">
                    <option value="routine" @selected(($input['urgency'] ?? old('urgency')) === 'routine')>Routine broadcast</option>
                    <option value="emergency" @selected(($input['urgency'] ?? old('urgency')) === 'emergency')>Emergency / urgent closure (immediate)</option>
                </select>
            </div>
        </div>

        <label for="sb-subject">Subject</label>
        <input id="sb-subject" type="text" name="subject" maxlength="255" value="{{ $input['subject'] ?? old('subject') }}" required>

        <label for="sb-message">Message</label>
        <textarea id="sb-message" name="message" rows="4" maxlength="5000" required>{{ $input['message'] ?? old('message') }}</textarea>
    </section>

    @if($preview)
        <section class="panel" aria-labelledby="broadcast-preview-heading">
            <h2 id="broadcast-preview-heading">Audience preview</h2>
            <p class="notice" role="status"><strong>{{ $preview['scope_label'] }}:</strong> {{ $preview['recipient_count'] }} distinct authorised recipient(s) selected.</p>
            <details>
                <summary>View {{ $preview['recipient_count'] }} recipient(s)</summary>
                <ul>
                    @foreach($preview['recipients'] as $r)
                        <li>{{ $r['name'] }} ({{ $r['role'] }})</li>
                    @endforeach
                </ul>
            </details>
        </section>
    @endif

    <section class="panel" aria-labelledby="broadcast-confirm-heading">
        <h2 id="broadcast-confirm-heading">Senior confirmation</h2>
        <label class="check">
            <input type="checkbox" name="confirmed" value="1">
            I have reviewed the target scope, recipient count, and message wording for this exceptional broadcast.
        </label>
        <div class="form-actions">
            <button type="submit" formaction="{{ route('broadcasts.preview') }}" formnovalidate>Preview recipients</button>
            <button class="primary" type="submit">Confirm and release broadcast</button>
        </div>
    </section>
</form>

@if($recent->isNotEmpty())
<section class="panel" aria-labelledby="recent-broadcasts-heading">
    <h2 id="recent-broadcasts-heading">Recent broadcasts</h2>
    <ul>
        @foreach($recent as $row)
            <li><strong>{{ $row->subject }}</strong> · {{ $row->target_scope }} · {{ $row->recipient_count }} recipients · {{ $row->actor?->name ?? 'Staff' }}</li>
        @endforeach
    </ul>
</section>
@endif
@endsection
