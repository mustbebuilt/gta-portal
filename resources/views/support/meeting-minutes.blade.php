@extends('layout')
@section('title', 'Weekly Support & Retention Meeting Minutes')
@section('content')
<header class="page-heading">
    <div>
        <p class="eyebrow">{{ $minutes['scope_label'] }}</p>
        <h1>Weekly meeting minutes · {{ $minutes['meeting_date'] }}</h1>
    </div>
    <div class="toolbar">
        <a class="button" href="{{ route('support.worklist') }}">Back to register</a>
    </div>
</header>

<form method="get" action="{{ route('support.meeting.minutes') }}" class="panel search">
    <div>
        <label for="minutes-date">Meeting date</label>
        <input id="minutes-date" type="date" name="meeting_date" value="{{ $minutes['meeting_date'] }}">
    </div>
    <button type="submit">Load minutes</button>
</form>

<section class="panel">
    @if(!empty($minutes['rows']))
        <div class="table-scroll" role="region" aria-label="Role-scoped weekly meeting minutes" tabindex="0">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Apprentice</th>
                        <th scope="col">Scope</th>
                        <th scope="col">Outcome</th>
                        <th scope="col">Impact</th>
                        <th scope="col">Owner</th>
                        <th scope="col">Action / Review due</th>
                        <th scope="col">Shareable summary &amp; referrals</th>
                        <th scope="col">Reminders</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($minutes['rows'] as $row)
                        <tr>
                            <th scope="row">{{ $row['apprentice_name'] }} ({{ $row['apprentice_reference'] }})</th>
                            <td>{{ $row['register_label'] }}</td>
                            <td>{{ $row['outcome_label'] }}</td>
                            <td>{{ $row['impact_label'] }}</td>
                            <td>{{ $row['owner_name'] }}</td>
                            <td>
                                Action: {{ $row['action_due_date'] ?? '—' }}<br>
                                Review: {{ $row['next_review_date'] ?? '—' }}
                            </td>
                            <td>
                                <p>{{ $row['shareable_summary'] }}</p>
                                @if(!empty($row['permitted_referrals']))
                                    <p class="muted">Referrals: {{ implode('; ', $row['permitted_referrals']) }}</p>
                                @endif
                                @if($row['private_notes'] !== null)
                                    <p><strong>Restricted notes:</strong> {{ $row['private_notes'] }}</p>
                                @endif
                            </td>
                            <td>{{ $row['reminder_count'] }} logged</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <p class="muted">No meeting minutes are recorded in your permitted scope for {{ $minutes['meeting_date'] }}.</p>
    @endif
</section>
@endsection
