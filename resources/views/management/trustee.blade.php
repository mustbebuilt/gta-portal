@extends('layout')
@section('title', 'Condensed Trustee Report · '.$trustee['title'])
@section('content')
@php($h = $trustee['headline'])
<header class="page-heading">
    <div>
        <p class="eyebrow">Doncaster, Rotherham &amp; District Motor Trades GTA · Board &amp; Trustee View</p>
        <h1>Condensed Trustee Report: {{ $trustee['title'] }}</h1>
        <p>Frozen snapshot captured {{ $trustee['captured_at'] }} · Snapshot digest {{ substr($trustee['snapshot_hash'], 0, 12) }}…</p>
    </div>
    <div class="toolbar no-print">
        <a class="button primary" href="{{ route('management.trustee.pdf', $pack) }}">Download Trustee PDF</a>
        <a class="button" href="{{ route('management.show', $pack) }}">Back to management pack</a>
        <button type="button" data-print>Print</button>
    </div>
</header>

<p class="notice" role="status">{{ $trustee['privacy_notice'] }}</p>

<section class="dashboard-grid" aria-label="Trustee headline indicators">
    <article class="panel">
        <h2>Total Apprentices in Frozen Pack</h2>
        <p><strong>{{ $h['apprentices_total'] }}</strong></p>
        <p class="muted">{{ $h['counts_only_note'] }}</p>
    </article>
    <article class="panel">
        <h2>Aggregate Attendance</h2>
        <p><strong>{{ $h['attendance_display'] }}</strong> · <span class="report-rag report-rag-{{ $h['attendance_eval']['status'] }}">{{ $h['attendance_eval']['label'] }} (Target {{ $trustee['targets']['attendance_rate']['target'] }}%)</span></p>
    </article>
    <article class="panel">
        <h2>Quality &amp; Marking Within 7 Days</h2>
        <p><strong>{{ number_format($h['marking_within_7d_percent'], 1) }}%</strong> · {{ $h['awaiting_marking'] }} awaiting (including {{ $h['overdue_marking'] }} overdue &gt; 7 days)</p>
        <p>Reviews on time: {{ $h['reviews_on_time_percent'] !== null ? number_format($h['reviews_on_time_percent'], 1).'%' : 'Unknown' }} (Target {{ $trustee['targets']['reviews_on_time']['target'] }}%)</p>
    </article>
</section>

<section class="panel">
    <h2>Outcome Breakdown (Small-Group Suppression &lt; {{ $trustee['suppression_threshold'] }})</h2>
    <div class="table-scroll" role="region" aria-label="Outcome breakdown" tabindex="0">
        <table>
            <thead>
                <tr>
                    <th scope="col">Outcome status</th>
                    <th scope="col">Apprentices</th>
                    <th scope="col">Share</th>
                </tr>
            </thead>
            <tbody>
                @foreach($trustee['outcome_breakdown']['rows'] as $row)
                    <tr>
                        <th scope="row">{{ $row['label'] }}</th>
                        <td>{{ $row['display'] }}</td>
                        <td>{{ $row['percent_display'] }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <th scope="row">Total frozen cohort</th>
                    <td><strong>{{ $trustee['outcome_breakdown']['total_display'] }}</strong></td>
                    <td>100%</td>
                </tr>
            </tfoot>
        </table>
    </div>
</section>

<section class="panel">
    <h2>Programme Breakdown (Small-Group Suppression &lt; {{ $trustee['suppression_threshold'] }})</h2>
    <div class="table-scroll" role="region" aria-label="Programme breakdown" tabindex="0">
        <table>
            <thead>
                <tr>
                    <th scope="col">Programme</th>
                    <th scope="col">Apprentices</th>
                    <th scope="col">Share</th>
                </tr>
            </thead>
            <tbody>
                @foreach($trustee['programme_breakdown']['rows'] as $row)
                    <tr>
                        <th scope="row">{{ $row['label'] }}</th>
                        <td>{{ $row['display'] }}</td>
                        <td>{{ $row['percent_display'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>

<section class="dashboard-grid">
    <article class="panel">
        <h2>Key Strengths</h2>
        <ul>
            @forelse($trustee['strengths'] as $item)
                <li>{{ $item }}</li>
            @empty
                <li>No automated strength highlights recorded.</li>
            @endforelse
        </ul>
    </article>
    <article class="panel">
        <h2>Key Concerns</h2>
        <ul>
            @forelse($trustee['concerns'] as $item)
                <li>{{ $item }}</li>
            @empty
                <li>No threshold exceptions flagged in this snapshot.</li>
            @endforelse
        </ul>
    </article>
</section>

<section class="panel">
    <h2>Agreed Management Actions</h2>
    @forelse($trustee['actions'] as $action)
        <article class="work-row">
            <div>
                <strong>{{ $action['area_key'] }}</strong>
                <p>Reason: {{ $action['reason_for_change'] }}</p>
                <p>Action: {{ $action['action_text'] }}</p>
                <p class="muted">Owner: {{ $action['owner_name'] }} · Expected improvement: {{ $action['expected_improvement_date'] }}</p>
            </div>
        </article>
    @empty
        <p class="muted">No management actions attached to this frozen pack yet.</p>
    @endforelse
</section>
@endsection
