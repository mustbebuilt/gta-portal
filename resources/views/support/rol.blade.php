@extends('layout')
@section('title', 'Risk of Leaving (RoL) scoring')
@section('content')
<header class="page-heading">
    <div>
        <p class="eyebrow">Retention Register · Risk of Leaving</p>
        <h1>Risk of Leaving</h1>
        <p class="muted">Single Risk of Leaving destination combining scored caseload filters, version comparison, and active scoring rules (separate from BRAG).</p>
    </div>
    <div class="toolbar">
        <a class="button" href="{{ $returnUrl ?? route('support.worklist', ['register' => 'retention']) }}" data-rol-return>Return to previous view</a>
        <a class="button" href="{{ route('support.worklist', ['register' => 'retention']) }}">Retention Register</a>
    </div>
</header>
@include('learning.errors')

<section class="panel" id="rol-caseload" aria-labelledby="rol-caseload-heading">
    <h2 id="rol-caseload-heading">Scored caseload &amp; filters ({{ count($caseloadRows ?? []) }} of {{ $bandCounts['all'] ?? 0 }} apprentices)</h2>
    <div class="priority-summary">
        @foreach(['all' => 'All ('.($bandCounts['all'] ?? 0).')', 'priority' => 'Priority ≥'.$activeRule->priority_threshold.'% ('.($bandCounts['priority'] ?? 0).')', 'review' => 'Review '.$activeRule->review_threshold.'–'.($activeRule->priority_threshold - 1).'% ('.($bandCounts['review'] ?? 0).')', 'low' => 'Below '.$activeRule->review_threshold.'% ('.($bandCounts['low'] ?? 0).')', 'unassessed' => 'Not yet assessed ('.($bandCounts['unassessed'] ?? 0).')'] as $key => $label)
            <a class="button {{ ($bandFilter ?? 'all') === $key ? 'primary' : '' }}" href="{{ route('rol.index', array_filter(['band' => $key === 'all' ? null : $key, 'search' => $searchFilter ?? null, 'return' => $returnUrl ?? null])) }}">{{ $label }}</a>
        @endforeach
    </div>
    <form method="get" action="{{ route('rol.index') }}" class="toolbar" style="margin-top: .75rem;">
        @if(!empty($returnUrl))<input type="hidden" name="return" value="{{ $returnUrl }}">@endif
        @if(($bandFilter ?? 'all') !== 'all')<input type="hidden" name="band" value="{{ $bandFilter }}">@endif
        <label for="rol-search">Find apprentice
            <input id="rol-search" type="search" name="search" value="{{ $searchFilter ?? '' }}" maxlength="100" placeholder="Name, reference or employer">
        </label>
        <button type="submit">Filter caseload</button>
        @if(($bandFilter ?? 'all') !== 'all' || !empty($searchFilter))
            <a class="button" href="{{ route('rol.index', array_filter(['return' => $returnUrl ?? null])) }}">Clear filters</a>
        @endif
    </form>

    @if(empty($caseloadRows))
        <p style="margin-top: .75rem;">No apprentices match the current Risk of Leaving filter.</p>
    @else
        <div class="table-scroll" tabindex="0" role="region" aria-labelledby="rol-caseload-heading" style="margin-top: .75rem;">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Apprentice</th>
                        <th scope="col">RoL score &amp; band</th>
                        <th scope="col">Dated movement</th>
                        <th scope="col">Open review action</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($caseloadRows as $row)
                        @php($person = $row['apprentice'])
                        @php($latest = $row['latest'])
                        <tr id="rol-row-{{ $person->id }}">
                            <th scope="row">
                                <a href="{{ route('apprentices.show', $person) }}">{{ $person->first_name }} {{ $person->last_name }}</a>
                                <div class="muted">{{ $person->reference }} · {{ $person->employerLabel() ?? 'Employer not recorded' }}</div>
                            </th>
                            <td>
                                @if($latest && $latest->assessed)
                                    @include('shared.status-pill', [
                                        'state' => $row['band_key'] === 'priority' ? 'warning' : ($row['band_key'] === 'review' ? 'awaiting' : 'completed'),
                                        'label' => $latest->score.'% · '.ucfirst($row['band_key']),
                                    ])
                                @else
                                    <span class="status neutral">Not yet assessed</span>
                                @endif
                            </td>
                            <td>{{ $row['movement']['label'] ?? ($latest ? $latest->displayLabel() : 'No score snapshot yet') }}</td>
                            <td>
                                @if($row['open_action'])
                                    @include('shared.status-pill', ['state' => $row['open_action']->priority === 'urgent' ? 'warning' : 'awaiting', 'label' => ucfirst($row['open_action']->priority).' open review'])
                                @else
                                    <span class="muted">None open</span>
                                @endif
                            </td>
                            <td>
                                <a class="button" href="{{ route('support.index', [$person, 'register' => 'retention']) }}">Retention record</a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>

<section class="panel" id="rol-active-rule">
    <h2>Active scoring rule version: {{ $activeRule->version_code }} — {{ $activeRule->name }}</h2>
    <p class="muted">
        Status: <strong>{{ ucfirst($activeRule->status) }}</strong> ·
        Review threshold: <strong>{{ $activeRule->review_threshold }}%</strong> ·
        Priority band: <strong>{{ $activeRule->priority_threshold }}–99%</strong> ·
        Maximum possible score: <strong>{{ \App\Support\RiskOfLeaving::maxPossibleScore($activeRule->weights ?? [], $activeRule->marker_configs ?? []) }}%</strong> ·
        Lookback: <strong>{{ $activeRule->lookback_months }} months</strong> ·
        Weekly schedule: <strong>Mondays 09:00 Europe/London</strong> ·
        Falling score policy: <strong>Keep open review for staff assessment</strong>
    </p>
    <ul>
        @foreach($weightLabels as $key => $label)
            <li>{{ $label }}: <strong>+{{ $activeRule->weights[$key] ?? 0 }}</strong></li>
        @endforeach
    </ul>
</section>

@if($canManage)
<section class="panel" id="rol-controlled-run">
    <h2>Run controlled RoL calculation</h2>
    <p class="muted">Run against a single fictional apprentice or all eligible active apprentices using the active rule version ({{ $activeRule->version_code }}). Draft versions never affect live runs.</p>
    <form method="post" action="{{ route('rol.run') }}" class="form-grid">
        @csrf
        @if(!empty($returnUrl))<input type="hidden" name="return" value="{{ $returnUrl }}">@endif
        @if(($bandFilter ?? 'all') !== 'all')<input type="hidden" name="band" value="{{ $bandFilter }}">@endif
        @if(!empty($searchFilter))<input type="hidden" name="search" value="{{ $searchFilter }}">@endif
        <label>Apprentice (optional — leave blank for all active apprentices)
            <select name="apprentice_id">
                <option value="">All eligible active apprentices</option>
                @foreach($apprentices as $a)
                    <option value="{{ $a->id }}">{{ $a->last_name }}, {{ $a->first_name }} ({{ $a->reference }})</option>
                @endforeach
            </select>
        </label>
        <label>Run key (optional)
            <input type="text" name="run_key" maxlength="64" placeholder="e.g. 2026-W49-check">
        </label>
        <div><button class="primary">Run RoL calculation</button></div>
    </form>
</section>
@endif

<section class="panel" id="rol-version-comparison">
    <h2>Version comparison &amp; Sheffield vs Doncaster cohort check (ROL-04)</h2>
    <p class="muted">Centre (Sheffield / Doncaster) adds <strong>0 points</strong> to an individual RoL score. Select a rule version below to compare early-leaver coverage, misses, queue size, and Sheffield vs Doncaster cohort rates.</p>
    <form method="get" action="{{ route('rol.index') }}" class="toolbar">
        @if(!empty($returnUrl))<input type="hidden" name="return" value="{{ $returnUrl }}">@endif
        @if(($bandFilter ?? 'all') !== 'all')<input type="hidden" name="band" value="{{ $bandFilter }}">@endif
        @if(!empty($searchFilter))<input type="hidden" name="search" value="{{ $searchFilter }}">@endif
        <label>Compare against version
            <select name="compare_version">
                @foreach($versions as $v)
                    <option value="{{ $v->id }}" @selected(($proposed?->id ?? $activeRule->id) === $v->id)>{{ $v->version_code }} ({{ $v->status }})</option>
                @endforeach
            </select>
        </label>
        <button>Run comparison</button>
    </form>
    @if($comparison)
    <p class="muted">Cohort: {{ $comparison['cohort_size'] }} apprentices ({{ $comparison['early_leavers'] }} early leavers) as of {{ $comparison['as_of'] }} — Active ({{ $comparison['current_version'] }}) vs Compared ({{ $comparison['proposed_version'] }}).</p>
    <table>
        <thead>
            <tr>
                <th>Metric</th>
                <th>Active ({{ $comparison['current_version'] }})</th>
                <th>Compared ({{ $comparison['proposed_version'] }})</th>
            </tr>
        </thead>
        <tbody>
            <tr><td>Flagged for review (potential queue size)</td><td>{{ $comparison['current']['flagged'] }}</td><td>{{ $comparison['proposed']['flagged'] }}</td></tr>
            <tr><td>Early leavers flagged (coverage)</td><td>{{ $comparison['current']['early_leavers_flagged'] }}</td><td>{{ $comparison['proposed']['early_leavers_flagged'] }}</td></tr>
            <tr><td>Early leavers missed</td><td>{{ $comparison['current']['early_leavers_missed'] }}</td><td>{{ $comparison['proposed']['early_leavers_missed'] }}</td></tr>
            <tr><td>Not yet assessed (missing minimum evidence)</td><td>{{ $comparison['current']['not_assessed'] }}</td><td>{{ $comparison['proposed']['not_assessed'] }}</td></tr>
        </tbody>
    </table>

    <h3>Centre-level comparison (Sheffield vs Doncaster)</h3>
    <table>
        <thead>
            <tr>
                <th>Centre</th>
                <th>Starters</th>
                <th>Early leavers</th>
                <th>Early-leaver rate</th>
                <th>Flagged ({{ $comparison['current_version'] }})</th>
                <th>Flagged ({{ $comparison['proposed_version'] }})</th>
            </tr>
        </thead>
        <tbody>
            @foreach($comparison['centres'] as $centreName => $c)
                <tr>
                    <td>{{ $centreName }}</td>
                    <td>{{ $c['starters'] }}</td>
                    <td>{{ $c['early_leavers'] }}</td>
                    <td>{{ $c['early_leaver_rate'] !== null ? $c['early_leaver_rate'].'%' : '—' }}</td>
                    <td>{{ $c['flagged_current'] }}</td>
                    <td>{{ $c['flagged_proposed'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if($attendanceComparison ?? null)
    <h3>Minimum attendance evidence comparison: 1 session vs 3 sessions (fictional cohort)</h3>
    <p class="muted">Fictional cohort: {{ $attendanceComparison['cohort_size'] }} learners · Rule {{ $attendanceComparison['rule_version'] }} · Source date {{ $attendanceComparison['as_of'] }} · Differing outcomes: {{ $attendanceComparison['differences_count'] }}</p>
    <table>
        <thead>
            <tr><th>Metric</th><th>Minimum 1 session</th><th>Minimum 3 sessions</th></tr>
        </thead>
        <tbody>
            <tr><td>Numerical score (assessed)</td><td>{{ $attendanceComparison['one_session']['assessed'] }}</td><td>{{ $attendanceComparison['three_sessions']['assessed'] }}</td></tr>
            <tr><td>Unassessed (Not yet assessed)</td><td>{{ $attendanceComparison['one_session']['not_assessed'] }}</td><td>{{ $attendanceComparison['three_sessions']['not_assessed'] }}</td></tr>
            <tr><td>Review actions generated (&ge; {{ $activeRule->review_threshold }}%)</td><td>{{ $attendanceComparison['one_session']['review_actions'] }}</td><td>{{ $attendanceComparison['three_sessions']['review_actions'] }}</td></tr>
        </tbody>
    </table>
    @if(!empty($attendanceComparison['differences']))
        <ul>
            @foreach($attendanceComparison['differences'] as $diff)
                <li>{{ $diff['reference'] }} ({{ $diff['sessions'] }} sessions): 1-session = {{ $diff['one_session_result'] }} vs 3-session = {{ $diff['three_sessions_result'] }}</li>
            @endforeach
        </ul>
    @endif
    @endif
    @endif
</section>

<details class="panel" id="rol-marker-configs">
    <summary>Marker configuration table (IM1–IM40 · {{ count($activeRule->marker_configs ?? []) }} codes)</summary>
    <table>
        <thead>
            <tr><th>Code</th><th>Label</th><th>Treatment</th><th>Standalone points</th><th>Source &amp; overlap notes</th></tr>
        </thead>
        <tbody>
            @foreach(($activeRule->marker_configs ?? []) as $mc)
                <tr>
                    <td>{{ $mc['code'] }}</td>
                    <td>{{ $mc['label'] ?? '' }}</td>
                    <td>{{ str_replace('_', ' ', $mc['treatment'] ?? '') }}</td>
                    <td>{{ $mc['standalone_points'] ?? 0 }}</td>
                    <td>{{ $mc['data_source'] ?? '' }} — {{ $mc['overlaps'] ?? '' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</details>

@if($canManage)
<details class="panel" id="rol-versions">
    <summary>Rule versions &amp; create draft version</summary>
    <ul>
        @foreach($versions as $v)
            <li>
                <strong>{{ $v->version_code }}</strong> · {{ $v->name }} · <em>{{ ucfirst($v->status) }}</em>
                (threshold {{ $v->review_threshold }}%, priority {{ $v->priority_threshold }}%)
                @if($v->status !== 'active')
                    <form method="post" action="{{ route('rol.versions.activate', $v) }}" style="display:inline;">
                        @csrf
                        <button>Approve &amp; activate prospectively</button>
                    </form>
                @endif
            </li>
        @endforeach
    </ul>
    <h3>Create new draft rule version (eligible maxima must total 99)</h3>
    <form method="post" action="{{ route('rol.versions.store') }}">
        @csrf
        <div class="form-grid">
            <label>Version code <input name="version_code" required maxlength="40" placeholder="e.g. v1.1-draft"></label>
            <label>Name <input name="name" required maxlength="120" placeholder="e.g. Termly weight review draft"></label>
            <label>Review threshold (%) <input type="number" name="review_threshold" value="{{ $activeRule->review_threshold }}" min="1" max="99" required></label>
            <label>Priority threshold (%) <input type="number" name="priority_threshold" value="{{ $activeRule->priority_threshold }}" min="1" max="99" required></label>
            <label>Lookback (months) <input type="number" name="lookback_months" value="{{ $activeRule->lookback_months }}" min="1" max="36" required></label>
            <label>Min attendance sessions <input type="number" name="min_attendance_sessions" value="{{ $activeRule->min_attendance_sessions }}" min="1" max="50" required></label>
            @foreach($weightLabels as $key => $label)
                <label>{{ $label }} <input type="number" name="weights[{{ $key }}]" value="{{ $activeRule->weights[$key] ?? 0 }}" min="0" max="99" required></label>
            @endforeach
        </div>
        <label>Change notes <textarea name="change_notes" rows="2" maxlength="2000"></textarea></label>
        <button class="primary">Save draft version</button>
    </form>
</details>
@endif
@endsection
