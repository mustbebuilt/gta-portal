@extends('pdf.layout')
@section('title', 'Condensed Trustee Report · '.$trustee['title'])
@section('content')
@php($h = $trustee['headline'])
<h1>Condensed Trustee Report: {{ $trustee['title'] }}</h1>
<p>Doncaster, Rotherham &amp; District Motor Trades GTA · Frozen snapshot: {{ $trustee['captured_at'] }} · Digest: {{ $trustee['snapshot_hash'] }}</p>
<p class="notice">{{ $trustee['privacy_notice'] }}</p>

<h2>Headline Position ({{ $h['apprentices_total'] }} apprentices)</h2>
<table>
    <thead>
        <tr>
            <th>Indicator</th>
            <th>Frozen Result</th>
            <th>Configured Target</th>
        </tr>
    </thead>
    <tbody>
        <tr>
            <th>Aggregate attendance</th>
            <td>{{ $h['attendance_display'] }}</td>
            <td>{{ $trustee['targets']['attendance_rate']['target'] }}%</td>
        </tr>
        <tr>
            <th>Submitted work marked within 7 days</th>
            <td>{{ number_format($h['marking_within_7d_percent'], 1) }}% ({{ $h['awaiting_marking'] }} awaiting, {{ $h['overdue_marking'] }} overdue)</td>
            <td>{{ $trustee['targets']['marking_within_7_days']['target'] }}%</td>
        </tr>
        <tr>
            <th>Progress reviews completed on time</th>
            <td>{{ $h['reviews_on_time_percent'] !== null ? number_format($h['reviews_on_time_percent'], 1).'%' : 'Unknown' }}</td>
            <td>{{ $trustee['targets']['reviews_on_time']['target'] }}%</td>
        </tr>
        <tr>
            <th>OTJ hours flagged behind approved plan</th>
            <td>{{ $h['otj_behind_count'] }} apprentice(s)</td>
            <td>&lt; {{ $trustee['targets']['otj_behind_plan_flag']['target'] }}% shortfall</td>
        </tr>
    </tbody>
</table>

<h2>Outcome Breakdown (Suppressed &lt; {{ $trustee['suppression_threshold'] }})</h2>
<table>
    <thead><tr><th>Outcome</th><th>Apprentices</th><th>Share</th></tr></thead>
    <tbody>
        @foreach($trustee['outcome_breakdown']['rows'] as $row)
            <tr><th>{{ $row['label'] }}</th><td>{{ $row['display'] }}</td><td>{{ $row['percent_display'] }}</td></tr>
        @endforeach
    </tbody>
</table>

<h2>Programme Breakdown (Suppressed &lt; {{ $trustee['suppression_threshold'] }})</h2>
<table>
    <thead><tr><th>Programme</th><th>Apprentices</th><th>Share</th></tr></thead>
    <tbody>
        @foreach($trustee['programme_breakdown']['rows'] as $row)
            <tr><th>{{ $row['label'] }}</th><td>{{ $row['display'] }}</td><td>{{ $row['percent_display'] }}</td></tr>
        @endforeach
    </tbody>
</table>

<h2>Strengths, Concerns &amp; Agreed Actions</h2>
<ul>@foreach($trustee['strengths'] as $s)<li>Strength: {{ $s }}</li>@endforeach</ul>
<ul>@foreach($trustee['concerns'] as $c)<li>Concern: {{ $c }}</li>@endforeach</ul>
@if($trustee['actions'] !== [])
    <table>
        <thead><tr><th>Area</th><th>Action</th><th>Owner</th><th>Target date</th></tr></thead>
        <tbody>
            @foreach($trustee['actions'] as $a)
                <tr><td>{{ $a['area_key'] }}</td><td>{{ $a['action_text'] }} ({{ $a['reason_for_change'] }})</td><td>{{ $a['owner_name'] }}</td><td>{{ $a['expected_improvement_date'] }}</td></tr>
            @endforeach
        </tbody>
    </table>
@endif
@endsection
