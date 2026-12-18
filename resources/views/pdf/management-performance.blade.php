@extends('pdf.layout')
@section('title', $report['title'])
@section('content')
@php($areas = $report['areas'])
@php($targets = $report['targets'])
<h1>{{ $report['branding'] }}</h1>
<p><strong>{{ $report['title'] }}</strong> · Period: {{ $report['period'] }} · Scope: {{ $report['auth']['scope_label'] }} · Generated {{ $report['generated_at'] }}</p>
@if($report['active_filter_labels'] !== [])
    <p class="muted">Active filters: {{ implode(' · ', $report['active_filter_labels']) }}</p>
@endif

<h2>Headline Summary ({{ $report['overall_totals']['overall_count'] }} apprentices)</h2>
<table>
    <thead>
        <tr>
            <th>Area</th>
            <th>Summary</th>
            <th>Management Commentary</th>
        </tr>
    </thead>
    <tbody>
        @foreach($areas as $key => $area)
            <tr>
                <th>{{ $area['title'] }}</th>
                <td>
                    @if($key === 'apprentices')
                        {{ $area['summary'] }}
                    @elseif($key === 'attendance')
                        {{ $area['display'] }} (Target {{ $targets['attendance_rate']['target'] }}%) — {{ $area['note'] }}
                    @elseif($key === 'progress')
                        On track: {{ $area['on_track_percent'] !== null ? number_format($area['on_track_percent'], 1).'%' : 'Unknown' }} (Target {{ $targets['apprentices_on_track']['target'] }}%) · Blue {{ $area['brag_counts']['Blue'] }}, Green {{ $area['brag_counts']['Green'] }}, Amber {{ $area['brag_counts']['Amber'] }}, Red {{ $area['brag_counts']['Red'] }}, Grey {{ $area['brag_counts']['Grey'] ?? 0 }} · OTJ behind: {{ $area['otj_behind_count'] }}
                    @elseif($key === 'achievement')
                        Achievers: {{ $area['achievers_count'] }}, Early leavers: {{ $area['early_leavers_count'] }} — {{ $area['note'] }}
                    @elseif($key === 'support_retention')
                        Active plans: {{ $area['active_support_plans'] }}, Open concerns: {{ $area['open_concerns'] }}
                    @elseif($key === 'quality_delivery')
                        {{ $area['marking_subset_note'] }}; Reviews on time: {{ $area['reviews_on_time_percent'] !== null ? number_format($area['reviews_on_time_percent'], 1).'%' : 'Withheld / Unknown' }} ({{ $area['reviews_denominator_note'] ?? ('Known: '.$area['reviews_known']) }}); Unmarked registers: {{ $area['registers_unmarked'] }}
                    @endif
                </td>
                <td>
                    @if($area['commentary'])
                        Reason: {{ $area['commentary']['reason_for_change'] }} | Action: {{ $area['commentary']['action_text'] }} (Owner: {{ $area['commentary']['owner_name'] }}, Target date: {{ $area['commentary']['expected_improvement_date'] }})
                    @else
                        —
                    @endif
                </td>
            </tr>
        @endforeach
    </tbody>
</table>

@if(isset($report['wave7_measures']))
@php($w7 = $report['wave7_measures'])
<h2>BRAG Movement, Optional Stretch &amp; Subsequent EPA Outcomes</h2>
<p>Movement: Improved {{ $w7['movement']['improved'] }}, Unchanged {{ $w7['movement']['unchanged'] }}, Declined {{ $w7['movement']['declined'] }}, Preserved Blue milestones {{ $w7['movement']['preserved_blue_milestones'] }}.</p>
<p>Stretch participation: Offered {{ $w7['stretch']['offered'] }}, Accepted {{ $w7['stretch']['accepted'] }}, Declined {{ $w7['stretch']['declined'] }}, Submitted {{ $w7['stretch']['submitted'] }}, Completed {{ $w7['stretch']['completed'] }}. Green without stretch offer: {{ $w7['stretch']['green_without_offer'] }} of {{ $w7['stretch']['green_total'] }}.</p>
<p class="muted">{{ $w7['epa_outcomes']['disclaimer'] }}</p>
@endif

<h2>Apprentice Detail Records</h2>
<table>
    <thead>
        <tr>
            <th>Reference</th>
            <th>Apprentice</th>
            <th>Group</th>
            <th>Programme</th>
            <th>Status</th>
            <th>BRAG</th>
            <th>Attendance</th>
            <th>OTJ</th>
            <th>Marking</th>
        </tr>
    </thead>
    <tbody>
        @foreach($report['all_rows'] as $row)
            <tr>
                <td>{{ $row['reference'] }}</td>
                <td>{{ $row['name'] }}</td>
                <td>{{ $row['group'] }}</td>
                <td>{{ $row['programme'] }}</td>
                <td>{{ $row['status'] }}</td>
                <td>{{ $row['brag'] }}</td>
                <td>{{ $row['attendance_expected'] + $row['attendance_unmarked'] === 0 ? 'No scheduled sessions' : ($row['attendance_unmarked'] > 0 ? 'Withheld ('.$row['attendance_unmarked'].' unmarked)' : number_format($row['attendance_percent'], 1).'%') }}</td>
                <td>{{ $row['otj_recorded_hours'] }}h</td>
                <td>{{ $row['tasks_awaiting'] }} ({{ $row['tasks_overdue'] }} overdue)</td>
            </tr>
        @endforeach
    </tbody>
</table>
@endsection
