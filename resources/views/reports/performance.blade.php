@extends('layout')
@section('title', $report['title'])
@section('content')
@php($f = $report['filters'])
@php($p = $report['pagination'])
@php($areas = $report['areas'])
@php($targets = $report['targets'])
@php($exportQuery = array_filter($f, fn ($v, $k) => $k !== 'page' && $v !== null && $v !== '', ARRAY_FILTER_USE_BOTH))

<header class="page-heading">
    <div>
        <p class="eyebrow">{{ $report['branding'] }} · {{ $report['auth']['scope_label'] }}</p>
        <h1>{{ $report['title'] }}</h1>
        <p>Period: {{ $report['period'] }} · Overall matching cohort: <strong>{{ $report['overall_totals']['overall_count'] }}</strong> apprentice(s) · Generated {{ $report['generated_at'] }}</p>
        @if($report['active_filter_labels'] !== [])
            <p class="muted">Active filters: {{ implode(' · ', $report['active_filter_labels']) }}</p>
        @endif
    </div>
    <div class="toolbar no-print">
        <a class="button primary" href="{{ route('management-performance.export', ['format' => 'pdf', ...$exportQuery]) }}">Download PDF</a>
        <a class="button" href="{{ route('management-performance.export', ['format' => 'excel', ...$exportQuery]) }}">Export Excel (.xls)</a>
        <a class="button" href="{{ route('management-performance.export', ['format' => 'csv', ...$exportQuery]) }}">Export CSV</a>
        <button type="button" data-print>Print</button>
        <a class="button" href="{{ route('reports.index') }}">Reports</a>
    </div>
</header>

@include('learning.errors')
@if(session('status'))
    <p class="notice" role="status">{{ session('status') }}</p>
@endif

<section class="panel no-print" aria-labelledby="c1-filter-heading">
    <h2 id="c1-filter-heading">Filters &amp; saved favourites</h2>
    <form method="get" action="{{ route('management-performance.index') }}" class="form-grid">
        <div>
            <label for="c1-from">From</label>
            <input id="c1-from" type="date" name="from" value="{{ $f['from'] }}">
        </div>
        <div>
            <label for="c1-to">To</label>
            <input id="c1-to" type="date" name="to" value="{{ $f['to'] }}">
        </div>
        <div>
            <label for="c1-year">Cohort start year</label>
            <input id="c1-year" type="number" name="year" min="2000" max="2100" value="{{ $f['year'] }}" placeholder="All years">
        </div>
        <div>
            <label for="c1-group">Centre / teaching group</label>
            <select id="c1-group" name="group">
                <option value="">All permitted groups</option>
                @foreach($report['options']['groups'] as $g)
                    <option value="{{ $g->id }}" @selected((int) $f['group'] === (int) $g->id)>{{ $g->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="c1-programme">Programme</label>
            <select id="c1-programme" name="programme">
                <option value="">All programmes</option>
                @foreach($report['options']['programmes'] as $prog)
                    <option value="{{ $prog }}" @selected($f['programme'] === $prog)>{{ $prog }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="c1-tutor">Tutor</label>
            <select id="c1-tutor" name="tutor">
                <option value="">All tutors</option>
                @foreach($report['options']['tutors'] as $t)
                    <option value="{{ $t->id }}" @selected((int) $f['tutor'] === (int) $t->id)>{{ $t->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="c1-employer">Employer</label>
            <select id="c1-employer" name="employer">
                <option value="">All employers</option>
                @foreach($report['options']['employers'] as $emp)
                    <option value="{{ $emp->id }}" @selected((int) $f['employer'] === (int) $emp->id)>{{ $emp->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="c1-status">Status</label>
            <select id="c1-status" name="status">
                <option value="">All statuses</option>
                @foreach(['Active', 'Break in learning', 'Completed', 'Withdrawn', 'Transferred', 'Unknown'] as $st)
                    <option value="{{ $st }}" @selected($f['status'] === $st)>{{ $st }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="c1-brag">BRAG</label>
            <select id="c1-brag" name="brag">
                <option value="">All BRAG</option>
                @foreach(['Blue', 'Green', 'Amber', 'Red', 'Grey', 'Unknown'] as $brag)
                    <option value="{{ $brag }}" @selected($f['brag'] === $brag)>{{ $brag }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="c1-risk">Risk of Leaving</label>
            <select id="c1-risk" name="risk">
                <option value="">All risk bands</option>
                @foreach(['High', 'Medium', 'Low', 'Not scored'] as $rk)
                    <option value="{{ $rk }}" @selected($f['risk'] === $rk)>{{ $rk }}</option>
                @endforeach
            </select>
        </div>
        <div class="toolbar">
            <button type="submit" class="primary">Apply filters</button>
            <a class="button" href="{{ route('management-performance.index') }}">Clear filters</a>
        </div>
    </form>

    <details>
        <summary>Saved favourite filters ({{ $report['favourites']->count() }})</summary>
        <form method="post" action="{{ route('management-performance.favourites.store') }}" class="search">
            @csrf
            @foreach($exportQuery as $key => $val)
                <input type="hidden" name="{{ $key }}" value="{{ $val }}">
            @endforeach
            <label for="fav-name">Save current filters as favourite</label>
            <input id="fav-name" type="text" name="name" required maxlength="120" placeholder="e.g. Autocare Red / Amber">
            <button type="submit">Save favourite</button>
        </form>
        @if($report['favourites']->isNotEmpty())
            <ul class="work-list">
                @foreach($report['favourites'] as $fav)
                    <li class="work-row">
                        <a href="{{ route('management-performance.favourites.apply', $fav) }}">{{ $fav->name }}</a>
                        <form method="post" action="{{ route('management-performance.favourites.destroy', $fav) }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit">Remove</button>
                        </form>
                    </li>
                @endforeach
            </ul>
        @endif
    </details>
</section>

<section class="dashboard-grid" aria-label="Six grouped headline indicator areas">
    <article class="panel" id="area-apprentices">
        <h2>{{ $areas['apprentices']['title'] }}</h2>
        <p><strong>{{ $areas['apprentices']['total'] }}</strong> apprentices in authorised filtered scope</p>
        <p>{{ $areas['apprentices']['summary'] }}</p>
    </article>

    <article class="panel" id="area-attendance">
        <h2>{{ $areas['attendance']['title'] }}</h2>
        <p><strong>{{ $areas['attendance']['display'] }}</strong> · <span class="report-rag report-rag-{{ $areas['attendance']['eval']['status'] }}">{{ $areas['attendance']['eval']['label'] }} (Target {{ $targets['attendance_rate']['target'] }}%)</span></p>
        <p>{{ $areas['attendance']['note'] }}</p>
        <p class="muted">Attended: {{ $areas['attendance']['attended'] }} · Expected: {{ $areas['attendance']['expected'] }} · Unmarked: {{ $areas['attendance']['unmarked'] }}</p>
    </article>

    <article class="panel" id="area-progress">
        <h2>{{ $areas['progress']['title'] }}</h2>
        <p><strong>{{ $areas['progress']['on_track_percent'] !== null ? number_format($areas['progress']['on_track_percent'], 1).'%' : 'Unknown' }}</strong> on track (Blue/Green) · <span class="report-rag report-rag-{{ $areas['progress']['eval']['status'] }}">{{ $areas['progress']['eval']['label'] }} (Target {{ $targets['apprentices_on_track']['target'] }}%)</span></p>
        <p>BRAG: Blue {{ $areas['progress']['brag_counts']['Blue'] }} · Green {{ $areas['progress']['brag_counts']['Green'] }} · Amber {{ $areas['progress']['brag_counts']['Amber'] }} · Red {{ $areas['progress']['brag_counts']['Red'] }} · Grey {{ $areas['progress']['brag_counts']['Grey'] ?? 0 }} · Unknown {{ $areas['progress']['brag_counts']['Unknown'] }}</p>
        <p>OTJ &ge; {{ $targets['otj_behind_plan_flag']['target'] }}% behind approved plan: <strong>{{ $areas['progress']['otj_behind_count'] }}</strong></p>
    </article>

    <article class="panel" id="area-achievement">
        <h2>{{ $areas['achievement']['title'] }}</h2>
        <p>Recorded achievers ({{ $report['filters']['from'] }} to {{ $report['filters']['to'] }}): <strong>{{ $areas['achievement']['achievers_count'] }}</strong> · Recorded early leavers: <strong>{{ $areas['achievement']['early_leavers_count'] }}</strong>@if(($areas['achievement']['other_withdrawals_count'] ?? 0) > 0 || ($areas['achievement']['transferred_count'] ?? 0) > 0 || ($areas['achievement']['outcome_checks_count'] ?? 0) > 0) · Other withdrawals: {{ $areas['achievement']['other_withdrawals_count'] ?? 0 }} · Transferred: {{ $areas['achievement']['transferred_count'] ?? 0 }} · Outcome checks: {{ $areas['achievement']['outcome_checks_count'] ?? 0 }}@endif</p>
        <p>{{ $areas['achievement']['note'] }}</p>
    </article>

    <article class="panel" id="area-support-retention">
        <h2>{{ $areas['support_retention']['title'] }}</h2>
        <p>Active support plans: <strong>{{ $areas['support_retention']['active_support_plans'] }}</strong> · Open concerns: <strong>{{ $areas['support_retention']['open_concerns'] }}</strong></p>
        <p>Risk bands: High {{ $areas['support_retention']['risk_counts']['High'] }} · Medium {{ $areas['support_retention']['risk_counts']['Medium'] }} · Low {{ $areas['support_retention']['risk_counts']['Low'] }} · Not scored {{ $areas['support_retention']['risk_counts']['Not scored'] }}</p>
        <p class="muted">{{ $areas['support_retention']['note'] }}</p>
    </article>

    <article class="panel" id="area-quality-delivery">
        <h2>{{ $areas['quality_delivery']['title'] }}</h2>
        <p>Reviews on time: <strong>{{ $areas['quality_delivery']['reviews_on_time_percent'] !== null ? number_format($areas['quality_delivery']['reviews_on_time_percent'], 1).'%' : 'Withheld / Unknown' }}</strong> (Target {{ $targets['reviews_on_time']['target'] }}% · Overdue: {{ $areas['quality_delivery']['overdue_reviews'] }} · {{ $areas['quality_delivery']['reviews_denominator_note'] ?? ('Known: '.$areas['quality_delivery']['reviews_known']) }})</p>
        <p>Work marking within 7 days: <strong>{{ number_format($areas['quality_delivery']['marking_7d_percent'], 1) }}%</strong> (Target {{ $targets['marking_within_7_days']['target'] }}%) · {{ $areas['quality_delivery']['marking_subset_note'] }}</p>
        <p>Registers on time: <strong>{{ $areas['quality_delivery']['registers_on_time_percent'] !== null ? number_format($areas['quality_delivery']['registers_on_time_percent'], 1).'%' : 'Unknown' }}</strong> (Target {{ $targets['registers_on_time']['target'] }}% · Unmarked registers kept separate: {{ $areas['quality_delivery']['registers_unmarked'] }})</p>
        <p class="muted">Distinct workload items (no double counting overdue within awaiting): <strong>{{ $areas['quality_delivery']['distinct_workload_items'] }}</strong></p>
    </article>
</section>

<section class="panel" aria-labelledby="c1-commentary-heading">
    <h2 id="c1-commentary-heading">Management commentary by reporting area</h2>
    @foreach($areas as $areaKey => $area)
        <article class="work-row">
            <div>
                <h3>{{ $area['title'] }}</h3>
                @if($area['commentary'])
                    <p><strong>Reason:</strong> {{ $area['commentary']['reason_for_change'] }}</p>
                    <p><strong>Action:</strong> {{ $area['commentary']['action_text'] }}</p>
                    <p class="muted">Owner: {{ $area['commentary']['owner_name'] }} · Expected improvement: {{ $area['commentary']['expected_improvement_date'] }} · Recorded by {{ $area['commentary']['recorded_by'] }}</p>
                @else
                    <p class="muted">No management commentary recorded for this period yet.</p>
                @endif
            </div>
            @if($report['auth']['can_comment'])
                <details class="no-print">
                    <summary>{{ $area['commentary'] ? 'Update commentary' : 'Add commentary' }}</summary>
                    <form method="post" action="{{ route('management-performance.commentary.store') }}">
                        @csrf
                        <input type="hidden" name="period_key" value="{{ $report['period_key'] }}">
                        <input type="hidden" name="area_key" value="{{ $areaKey }}">
                        <label>Reason for change <textarea name="reason_for_change" required>{{ $area['commentary']['reason_for_change'] ?? '' }}</textarea></label>
                        <label>Agreed action <textarea name="action_text" required>{{ $area['commentary']['action_text'] ?? '' }}</textarea></label>
                        <label>Action owner
                            <select name="owner_id" required>
                                @foreach($report['options']['staff_owners'] as $staff)
                                    <option value="{{ $staff->id }}">{{ $staff->name }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Expected improvement date <input type="date" name="expected_improvement_date" value="{{ $area['commentary']['expected_improvement_date'] ?? today()->addWeeks(4)->toDateString() }}" required></label>
                        <button type="submit" class="primary">Save commentary</button>
                    </form>
                </details>
            @endif
        </article>
    @endforeach
</section>

@if(isset($report['wave7_measures']))
@php($w7 = $report['wave7_measures'])
<section class="panel" id="wave7-recognition-measures" aria-labelledby="w7-measures-heading">
    <h2 id="w7-measures-heading">BRAG movement, optional stretch participation &amp; subsequent EPA outcomes</h2>
    <p>
        Movement summary: <strong>{{ $w7['movement']['improved'] }}</strong> improved ·
        <strong>{{ $w7['movement']['unchanged'] }}</strong> unchanged ·
        <strong>{{ $w7['movement']['declined'] }}</strong> declined ·
        Preserved Blue Journey milestones: <strong>{{ $w7['movement']['preserved_blue_milestones'] }}</strong>
    </p>
    <p>
        Optional stretch &amp; challenge: Offered <strong>{{ $w7['stretch']['offered'] }}</strong> · Accepted <strong>{{ $w7['stretch']['accepted'] }}</strong> · Declined <strong>{{ $w7['stretch']['declined'] }}</strong> · Submitted <strong>{{ $w7['stretch']['submitted'] }}</strong> · Completed <strong>{{ $w7['stretch']['completed'] }}</strong> ·
        <strong>Green apprentices without stretch offer: {{ $w7['stretch']['green_without_offer'] }}</strong> (of {{ $w7['stretch']['green_total'] }} Green)
    </p>
    <p class="test-notice">{{ $w7['epa_outcomes']['disclaimer'] }}</p>

    @foreach(['by_tutor' => 'By tutor', 'by_programme' => 'By programme', 'by_group' => 'By centre / teaching group', 'by_employer' => 'By employer'] as $dimField => $dimHeading)
        <h3>{{ $dimHeading }}</h3>
        <div class="table-scroll" role="region" aria-label="{{ $dimHeading }} BRAG breakdown" tabindex="0">
            <table>
                <thead>
                    <tr>
                        <th scope="col">{{ $dimHeading }}</th>
                        <th scope="col">Total</th>
                        <th scope="col">Blue</th>
                        <th scope="col">Green</th>
                        <th scope="col">Amber</th>
                        <th scope="col">Red</th>
                        <th scope="col">Grey</th>
                        <th scope="col">Improved</th>
                        <th scope="col">Declined</th>
                        <th scope="col">Preserved Blue milestones</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($w7['movement'][$dimField] as $dimRow)
                        <tr>
                            <th scope="row">{{ $dimRow['label'] }}</th>
                            <td>{{ $dimRow['total'] }}</td>
                            <td>{{ $dimRow['brag_counts']['Blue'] ?? 0 }}</td>
                            <td>{{ $dimRow['brag_counts']['Green'] ?? 0 }}</td>
                            <td>{{ $dimRow['brag_counts']['Amber'] ?? 0 }}</td>
                            <td>{{ $dimRow['brag_counts']['Red'] ?? 0 }}</td>
                            <td>{{ $dimRow['brag_counts']['Grey'] ?? 0 }}</td>
                            <td>{{ $dimRow['improved'] }}</td>
                            <td>{{ $dimRow['declined'] }}</td>
                            <td>{{ $dimRow['preserved_blue'] }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="10">No matching rows.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    @endforeach

    <h3>Subsequent EPA outcomes by BRAG tier &amp; optional stretch participation</h3>
    <div class="table-scroll" role="region" aria-label="EPA outcomes cross-tabulation" tabindex="0">
        <table>
            <thead>
                <tr>
                    <th scope="col">Group</th>
                    <th scope="col">Apprentices</th>
                    <th scope="col">Recorded EPA / outcome</th>
                    <th scope="col">Achieved</th>
                    <th scope="col">Pass</th>
                    <th scope="col">Merit</th>
                    <th scope="col">Distinction</th>
                </tr>
            </thead>
            <tbody>
                @foreach($w7['epa_outcomes']['by_brag_tier'] as $tierRow)
                    <tr>
                        <th scope="row">BRAG: {{ $tierRow['label'] }}</th>
                        <td>{{ $tierRow['apprentices'] }}</td>
                        <td>{{ $tierRow['epa_recorded'] }}</td>
                        <td>{{ $tierRow['achieved'] }}</td>
                        <td>{{ $tierRow['pass'] }}</td>
                        <td>{{ $tierRow['merit'] }}</td>
                        <td>{{ $tierRow['distinction'] }}</td>
                    </tr>
                @endforeach
                @foreach($w7['epa_outcomes']['by_stretch'] as $stRow)
                    <tr>
                        <th scope="row">Stretch: {{ $stRow['label'] }}</th>
                        <td>{{ $stRow['apprentices'] }}</td>
                        <td>{{ $stRow['epa_recorded'] }}</td>
                        <td>{{ $stRow['achieved'] }}</td>
                        <td>{{ $stRow['pass'] }}</td>
                        <td>{{ $stRow['merit'] }}</td>
                        <td>{{ $stRow['distinction'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>
@endif

@if($report['auth']['can_edit_targets'])
<details class="panel no-print">
    <summary>Configure reporting targets</summary>
    <div class="table-scroll" role="region" aria-label="Configurable targets" tabindex="0">
        <table>
            <thead>
                <tr>
                    <th scope="col">Measure</th>
                    <th scope="col">Current target</th>
                    <th scope="col">Amber floor</th>
                    <th scope="col">Update</th>
                </tr>
            </thead>
            <tbody>
                @foreach($targets as $metricKey => $cfg)
                    <tr>
                        <th scope="row">{{ $cfg['label'] }}</th>
                        <td>{{ $cfg['target'] }}{{ $cfg['unit'] }}</td>
                        <td>{{ $cfg['amber_floor'] }}{{ $cfg['unit'] }}</td>
                        <td>
                            <form method="post" action="{{ route('management-performance.targets.update') }}" class="search">
                                @csrf
                                <input type="hidden" name="metric_key" value="{{ $metricKey }}">
                                <input type="number" step="0.1" min="0" max="100" name="target_value" value="{{ $cfg['target'] }}" required aria-label="Target value for {{ $cfg['label'] }}">
                                <input type="number" step="0.1" min="0" max="100" name="amber_floor" value="{{ $cfg['amber_floor'] }}" aria-label="Amber floor for {{ $cfg['label'] }}">
                                <input type="text" name="reason" required maxlength="500" placeholder="Reason for target update" aria-label="Reason for {{ $cfg['label'] }}">
                                <button type="submit">Save</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</details>
@endif

<section class="panel" aria-labelledby="c1-records-heading">
    <header class="page-heading">
        <div>
            <h2 id="c1-records-heading">Authorised apprentice records</h2>
            <p>Overall filtered total: <strong>{{ $p['overall_count'] }}</strong> apprentice(s) · Showing <strong>{{ $p['showing_from'] }}–{{ $p['showing_to'] }}</strong> on page {{ $p['current_page'] }} of {{ $p['last_page'] }} (<strong>{{ $p['page_count'] }}</strong> row(s) on this page).</p>
            <p class="muted">Page subtotal — Attended {{ $report['page_totals']['attended'] }} / Expected {{ $report['page_totals']['expected'] }} · Unmarked {{ $report['page_totals']['unmarked'] }} · Awaiting marking {{ $report['page_totals']['awaiting_marking'] }} (including {{ $report['page_totals']['overdue_marking'] }} overdue).</p>
        </div>
    </header>

    <div class="table-scroll" role="region" aria-label="Apprentice performance table" tabindex="0">
        <table>
            <thead>
                <tr>
                    <th scope="col">Reference</th>
                    <th scope="col">Apprentice</th>
                    <th scope="col">Centre / Group</th>
                    <th scope="col">Programme</th>
                    <th scope="col">Status</th>
                    <th scope="col">BRAG</th>
                    <th scope="col">Risk</th>
                    <th scope="col">Attendance</th>
                    <th scope="col">OTJ (Rec / Due)</th>
                    <th scope="col">Marking (Await / Overdue)</th>
                    <th scope="col">Review due</th>
                </tr>
            </thead>
            <tbody>
                @forelse($report['rows'] as $row)
                    <tr>
                        <th scope="row"><a href="{{ $row['url'] }}">{{ $row['reference'] }}</a></th>
                        <td><a href="{{ $row['url'] }}">{{ $row['name'] }}</a></td>
                        <td>{{ $row['group'] }}</td>
                        <td>{{ $row['programme'] }}</td>
                        <td>{{ $row['status'] }}</td>
                        <td>{{ $row['brag'] }}</td>
                        <td>{{ $row['risk'] }}</td>
                        <td>
                            @if($row['attendance_expected'] + $row['attendance_unmarked'] === 0)
                                No scheduled sessions
                            @elseif($row['attendance_unmarked'] > 0)
                                Withheld ({{ $row['attendance_unmarked'] }} unmarked)
                            @else
                                {{ number_format($row['attendance_percent'], 1) }}%
                            @endif
                        </td>
                        <td>{{ $row['otj_recorded_hours'] }}h / {{ $row['otj_due_hours'] !== null ? $row['otj_due_hours'].'h' : '—' }}</td>
                        <td>{{ $row['tasks_awaiting'] }} awaiting ({{ $row['tasks_overdue'] }} overdue)</td>
                        <td>{{ $row['review_due'] ?? 'Not recorded' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="11">No authorised apprentice records match the selected filters.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if($p['last_page'] > 1)
        <nav class="toolbar no-print" aria-label="Pagination">
            @if($p['current_page'] > 1)
                <a class="button" href="{{ route('management-performance.index', [...$exportQuery, 'page' => $p['current_page'] - 1]) }}">Previous page</a>
            @endif
            <span>Page {{ $p['current_page'] }} of {{ $p['last_page'] }}</span>
            @if($p['current_page'] < $p['last_page'])
                <a class="button" href="{{ route('management-performance.index', [...$exportQuery, 'page' => $p['current_page'] + 1]) }}">Next page</a>
            @endif
        </nav>
    @endif
</section>
@endsection
