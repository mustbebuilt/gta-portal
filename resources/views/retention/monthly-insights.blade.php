@extends('layout')
@section('title', 'Monthly Retention Insights')
@section('content')
<link rel="stylesheet" href="{{ asset('assets/reporting-patch07.css') }}?v=2">

<header class="page-heading">
    <div>
        <p class="eyebrow">Reports · Retention and Early Leaver Report</p>
        <h1>Monthly Retention Insights</h1>
        <p>{{ $report['selected_label'] }} compared with {{ $report['compare_label'] }} · {{ $report['scope_label'] }} · Captured {{ \Carbon\Carbon::parse($report['captured_at'])->timezone('Europe/London')->format('d M Y H:i') }} UK time</p>
    </div>
    <div class="toolbar no-print">
        <a class="button" href="{{ route('retention.report') }}">Cohort Retention Report</a>
        <a class="button" href="{{ route('retention.monthly-insights', array_merge($report['filters'], ['export' => 'csv'])) }}">Export aggregate CSV</a>
        <button type="button" data-print>Print / Save PDF</button>
    </div>
</header>

@if($report['scope_mode'] === 'fictional')
    <div class="p07-fictional-banner" role="status">Fictional test scope active — displaying designated fictional records only.</div>
@else
    <p class="muted">Operational scope excludes {{ $report['excluded_fictional'] }} designated fictional/test record(s) by default. Private support notes, safeguarding detail and individual Risk of Leaving scores are excluded from this report and CSV.</p>
@endif

@include('learning.errors')
@if(session('status'))
    <p class="notice" role="status">{{ session('status') }}</p>
@endif

<form class="panel p07-filter-form no-print" method="get" action="{{ route('retention.monthly-insights') }}">
    <input type="hidden" name="tab" value="{{ $tab }}">
    <div>
        <label for="mri-month">Closed month</label>
        <input id="mri-month" type="month" name="month" value="{{ $report['selected_month'] }}">
    </div>
    <div>
        <label for="mri-compare">Compare with</label>
        <input id="mri-compare" type="month" name="compare" value="{{ $report['compare_month'] }}">
    </div>
    <div>
        <label for="mri-programme">Programme</label>
        <select id="mri-programme" name="programme_id">
            <option value="">All programmes</option>
            @foreach($report['programmes'] as $p)
                <option value="{{ $p->id }}" @selected((string) $report['filters']['programme_id'] === (string) $p->id)>{{ $p->name }}</option>
            @endforeach
        </select>
    </div>
    <div>
        <label for="mri-group">Teaching group</label>
        <select id="mri-group" name="group_id">
            @if($report['is_provider_wide'] || count($report['groups']) > 1)
                <option value="">All authorised groups</option>
            @endif
            @foreach($report['groups'] as $g)
                <option value="{{ $g->id }}" @selected((string) $report['filters']['group_id'] === (string) $g->id)>{{ $g->name }}</option>
            @endforeach
        </select>
    </div>
    <div>
        <label for="mri-scope">Record scope</label>
        <select id="mri-scope" name="scope">
            <option value="live" @selected($report['scope_mode'] === 'live')>Operational (excludes fictional)</option>
            <option value="fictional" @selected($report['scope_mode'] === 'fictional')>Fictional test scope only</option>
        </select>
    </div>
    <button type="submit" class="primary">Apply filters</button>
</form>

<nav class="p07-tabs no-print" aria-label="Monthly Retention Insights views">
    <a href="{{ route('retention.monthly-insights', array_merge($report['filters'], ['tab' => 'overview'])) }}" @if($tab === 'overview') aria-current="page" @endif>Overview</a>
    <a href="{{ route('retention.monthly-insights', array_merge($report['filters'], ['tab' => 'reasons'])) }}" @if($tab === 'reasons') aria-current="page" @endif>Reasons and actions</a>
    <a href="{{ route('retention.monthly-insights', array_merge($report['filters'], ['tab' => 'rol'])) }}" @if($tab === 'rol') aria-current="page" @endif>Risk of Leaving</a>
    <a href="{{ route('retention.monthly-insights', array_merge($report['filters'], ['tab' => 'context'])) }}" @if($tab === 'context') aria-current="page" @endif>Learner context</a>
    <a href="{{ route('retention.monthly-insights', array_merge($report['filters'], ['tab' => 'signals'])) }}" @if($tab === 'signals') aria-current="page" @endif>Progress signals</a>
    <a href="{{ route('retention.monthly-insights', array_merge($report['filters'], ['tab' => 'progress'])) }}" @if($tab === 'progress') aria-current="page" @endif>Apprentice progress</a>
    @if($canImport)
        <a href="{{ route('retention.monthly-insights', array_merge($report['filters'], ['tab' => 'import'])) }}" @if($tab === 'import') aria-current="page" @endif>Historical import</a>
    @endif
</nav>

@php($s = $report['selected'])
@php($c = $report['compare'])
@php($d = $report['deltas'])

<div class="p07-kpis" aria-label="Monthly headline measures">
    <article class="p07-metric">
        <div class="p07-metric-head">
            <span class="p07-icon-tile p07-icon-tile--red" aria-hidden="true">!</span>
            <span>Early leavers</span>
        </div>
        <div class="p07-metric-val">{{ $s['early_leavers'] }}</div>
        <div class="p07-metric-meta">{{ $report['compare_label'] }}: {{ $c['early_leavers'] }} ({{ $d['early_leavers'] >= 0 ? '+'.$d['early_leavers'] : $d['early_leavers'] }}) · Rate: {{ $s['opening_cohort_rate'] !== null ? number_format($s['opening_cohort_rate'], 2).'%' : 'Unavailable' }}@if($d['rate_pp'] !== null) ({{ $d['rate_pp'] >= 0 ? '+'.$d['rate_pp'] : $d['rate_pp'] }} pp)@endif</div>
    </article>
    <article class="p07-metric">
        <div class="p07-metric-head">
            <span class="p07-icon-tile p07-icon-tile--amber" aria-hidden="true">+</span>
            <span>New / returning to Retention</span>
        </div>
        <div class="p07-metric-val">{{ $s['new_retention'] }}</div>
        <div class="p07-metric-meta">{{ $report['compare_label'] }}: {{ $c['new_retention'] }} ({{ $d['new_retention'] >= 0 ? '+'.$d['new_retention'] : $d['new_retention'] }}) · Distinct apprentices</div>
    </article>
    <article class="p07-metric">
        <div class="p07-metric-head">
            <span class="p07-icon-tile" aria-hidden="true">#</span>
            <span>Open Retention caseload</span>
        </div>
        <div class="p07-metric-val">{{ $s['open_caseload'] }}</div>
        <div class="p07-metric-meta">{{ $report['compare_label'] }}: {{ $c['open_caseload'] }} ({{ $d['open_caseload'] >= 0 ? '+'.$d['open_caseload'] : $d['open_caseload'] }}) · Month-end cut-off</div>
    </article>
    <article class="p07-metric">
        <div class="p07-metric-head">
            <span class="p07-icon-tile p07-icon-tile--plum" aria-hidden="true">&#9200;</span>
            <span>Overdue Retention actions</span>
        </div>
        <div class="p07-metric-val">{{ $s['overdue_actions'] }}</div>
        <div class="p07-metric-meta">{{ $s['overdue_apprentices'] }} distinct apprentice(s) · {{ $report['compare_label'] }}: {{ $c['overdue_actions'] }} / {{ $c['overdue_apprentices'] }}</div>
    </article>
</div>

@if($tab === 'overview')
    <section class="p07-trend-lead" aria-labelledby="p07-overview-heading">
        <div class="p07-trend-copy">
            <p class="eyebrow">{{ $report['selected_label'] }} vs {{ $report['compare_label'] }}</p>
            <h2 id="p07-overview-heading">{{ $report['narrative']['headline'] }}</h2>
            <ul>
                @foreach($report['narrative']['findings'] as $line)
                    <li>{{ $line }}</li>
                @endforeach
            </ul>
        </div>
        <div class="p07-trend-action">
            <h3>Linked prevention action</h3>
            @if($report['narrative']['linked_action'])
                @php($la = $report['narrative']['linked_action'])
                <p><strong>{{ $la->title }}</strong> ({{ $la->delivery_status }})</p>
                <p>{{ $la->what_will_change }}</p>
                <p class="muted">Owner: {{ $la->owner?->name ?? 'Unassigned' }} · Due {{ $la->due_date->format('d M Y') }} · Review {{ $la->review_date->format('d M Y') }}</p>
            @elseif($report['narrative']['prompt_review'])
                <p>No prevention action is linked to this period’s pattern yet. Review the case evidence under <strong>Reasons and actions</strong> and agree a prevention action for future apprentices if a repeatable theme is confirmed.</p>
                <a class="button" href="{{ route('retention.monthly-insights', array_merge($report['filters'], ['tab' => 'reasons'])) }}">Open Reasons and actions</a>
            @else
                <p class="muted">No verified early leavers in this scope and period.</p>
            @endif
        </div>
    </section>

    <section class="panel">
        <h2>How the Retention caseload changed ({{ $report['selected_label'] }})</h2>
        <div class="p07-bridge">
            <div><span>Opening caseload</span><strong>{{ $s['opening_caseload'] }}</strong></div>
            <div><span>Joined &amp; still open</span><strong>+{{ $s['joined_still_open'] }}</strong></div>
            <div><span>Opening closed</span><strong>-{{ $s['opening_closed_still_closed'] }}</strong></div>
            <div><span>Closing caseload</span><strong>{{ $s['open_caseload'] }}</strong></div>
            <div><span>Opened &amp; closed in month</span><strong>{{ $s['intra_month_opened_closed'] }}</strong></div>
        </div>
        <p class="muted">Opening active eligible cohort: {{ $s['opening_active'] }} ({{ $s['opening_cohort_exits'] }} opening-cohort early leavers; {{ $s['same_month_starter_exits'] }} same-month starter/leaver). Transfers, breaks in learning and achievements remain distinct.</p>
    </section>

    <section class="panel">
        <h2>12-month trend (ending {{ $report['selected_label'] }})</h2>
        @php($maxLeavers = max(1, collect($report['trend'])->max('early_leavers')))
        <div class="p07-series" aria-hidden="true">
            @foreach($report['trend'] as $pt)
                <div class="p07-bar-col">
                    <strong>{{ $pt['early_leavers'] }}</strong>
                    <div class="p07-bar-track">
                        <div class="p07-bar-fill" style="height: {{ round(100 * $pt['early_leavers'] / $maxLeavers) }}%"></div>
                    </div>
                    <span>{{ substr($pt['label'], 0, 3) }}</span>
                </div>
            @endforeach
        </div>
        <details>
            <summary>Table equivalent of 12-month trend</summary>
            <div class="table-scroll">
                <table>
                    <thead><tr><th>Month</th><th>Opening cohort</th><th>Early leavers</th><th>Internal rate</th><th>New to Retention</th><th>Closing caseload</th><th>Overdue actions</th></tr></thead>
                    <tbody>
                        @foreach($report['trend'] as $pt)
                            <tr>
                                <td>{{ $pt['label'] }}</td>
                                <td>{{ $pt['opening_active'] }}</td>
                                <td>{{ $pt['early_leavers'] }}</td>
                                <td>{{ $pt['rate'] !== null ? number_format($pt['rate'], 2).'%' : 'Unavailable' }}</td>
                                <td>{{ $pt['new_retention'] }}</td>
                                <td>{{ $pt['open_caseload'] }}</td>
                                <td>{{ $pt['overdue_actions'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </details>
    </section>

@elseif($tab === 'reasons')
    <section class="panel">
        <h2>Primary early-leaver reasons ({{ $report['compare_label'] }} → {{ $report['selected_label'] }})</h2>
        <p class="muted">Each verified early-leaver episode is counted once under its primary category. Awaiting confirmation and Reason unknown stay distinct.</p>
        <div class="table-scroll">
            <table>
                <thead><tr><th>Primary category</th><th>{{ $report['compare_label'] }}</th><th>{{ $report['selected_label'] }}</th><th>Change</th></tr></thead>
                <tbody>
                    @foreach($report['reasons'] as $row)
                        <tr>
                            <td>{{ $row['label'] }}</td>
                            <td>{{ $row['previous'] }}</td>
                            <td><strong>{{ $row['current'] }}</strong></td>
                            <td>{{ $row['delta'] > 0 ? '+'.$row['delta'] : $row['delta'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if($report['sub_reasons'])
            <h3>Sub-reason breakdown</h3>
            <div class="table-scroll">
                <table>
                    <thead><tr><th>Sub-reason</th><th>{{ $report['compare_label'] }}</th><th>{{ $report['selected_label'] }}</th><th>Change</th></tr></thead>
                    <tbody>
                        @foreach($report['sub_reasons'] as $sr)
                            <tr><td>{{ $sr['label'] }}</td><td>{{ $sr['previous'] }}</td><td><strong>{{ $sr['current'] }}</strong></td><td>{{ $sr['delta'] > 0 ? '+'.$sr['delta'] : $sr['delta'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <h3>Contributing factors (counted separately; not summed into exit totals)</h3>
        <div class="table-scroll">
            <table>
                <thead><tr><th>Contributing factor</th><th>{{ $report['compare_label'] }}</th><th>{{ $report['selected_label'] }}</th><th>Change</th></tr></thead>
                <tbody>
                    @foreach($report['factors'] as $f)
                        <tr><td>{{ $f['label'] }}</td><td>{{ $f['previous'] }}</td><td>{{ $f['current'] }}</td><td>{{ $f['delta'] > 0 ? '+'.$f['delta'] : $f['delta'] }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <h2>Early exits by last recorded employer ({{ $report['compare_label'] }} → {{ $report['selected_label'] }})</h2>
        <p class="muted">Uses the most recent documented employer on or before the effective leaving date (excluding later appointments). Employer name contributes zero RoL points. Opening-cohort rate is shown only where a matched opening denominator exists.</p>
        @if(!empty($lastEmployers))
            <div class="table-scroll">
                <table>
                    <thead><tr><th>Last recorded employer</th><th>{{ $report['compare_label'] }}</th><th>{{ $report['selected_label'] }}</th><th>Change</th><th>Opening-cohort rate</th><th>Recorded reasons ({{ $report['selected_label'] }})</th></tr></thead>
                    <tbody>
                        @foreach($lastEmployers as $le)
                            <tr>
                                <td>{{ $le['label'] }}</td>
                                <td>{{ $le['previous'] }}</td>
                                <td><strong>{{ $le['current'] }}</strong></td>
                                <td>{{ $le['delta'] > 0 ? '+'.$le['delta'] : $le['delta'] }}</td>
                                <td>{{ $le['opening_rate'] !== null ? $le['opening_exits'].'/'.$le['opening_denom'].' ('.$le['opening_rate'].'%)' : 'Unavailable' }}</td>
                                <td>{{ $le['reasons'] ? collect($le['reasons'])->map(fn ($cnt, $lbl) => $lbl.' ('.$cnt.')')->implode(', ') : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="muted">No verified early exits recorded by employer in these two periods.</p>
        @endif
    </section>

    <section class="panel">
        <h2>Authorised early-leaver case worklist ({{ $report['selected_label'] }})</h2>
        @if($s['exit_cases'])
            <div class="table-scroll">
                <table>
                    <thead><tr><th>Reference</th><th>Programme &amp; group</th><th>Effective leaving date</th><th>Primary reason</th><th>Factors</th><th>Source</th><th>Owner</th></tr></thead>
                    <tbody>
                        @foreach($s['exit_cases'] as $ec)
                            <tr>
                                <td><a href="{{ route('apprentices.show', $ec['apprentice_id']) }}">{{ $ec['reference'] }}</a></td>
                                <td>{{ $ec['programme'] }} · {{ $ec['group'] }}</td>
                                <td>{{ $ec['end_date'] }}</td>
                                <td>{{ $ec['primary_reason_label'] }}@if($ec['sub_reason_label']) ({{ $ec['sub_reason_label'] }})@endif</td>
                                <td>{{ $ec['factors'] ? implode(', ', $ec['factors']) : 'None recorded' }}</td>
                                <td>{{ $ec['reason_source'] }}@if($ec['reason_confirmed_on']) · {{ $ec['reason_confirmed_on'] }}@endif</td>
                                <td>{{ $ec['owner'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="muted">No verified early leavers recorded in {{ $report['selected_label'] }} for this scope.</p>
        @endif
    </section>

    <section class="panel">
        <h2>Prevention actions for future apprentices</h2>
        <p class="muted">Distinct from individual case follow-ups. Delivery completion and impact review are tracked separately.</p>
        @forelse($report['prevention_actions'] as $pa)
            <article class="work-row">
                <div>
                    <h3>{{ $pa->title }}</h3>
                    <p><strong>Baseline:</strong> {{ $pa->baseline_compare_month }} → {{ $pa->baseline_month }} · {{ $primaryReasons[$pa->primary_reason] ?? $pa->primary_reason }}@if($pa->sub_reason) ({{ \App\Support\MonthlyRetentionInsights::subReasonLabel($pa->sub_reason) }})@endif · Scope: {{ $pa->scope_label }}</p>
                    <p><strong>What changes for future apprentices:</strong> {{ $pa->what_will_change }}</p>
                    <p><strong>Success measure:</strong> {{ $pa->success_criterion }}</p>
                    <p class="muted">Owner: {{ $pa->owner?->name ?? 'Unassigned' }} · Due {{ $pa->due_date->format('d M Y') }} · Review {{ $pa->review_date->format('d M Y') }} · Delivery: <strong>{{ $pa->delivery_status }}</strong>@if($pa->review_decision) · Impact review: <strong>{{ $pa->review_decision }}</strong> ({{ $pa->review_result }})@else · Impact review: Pending @endif</p>
                    <details class="no-print">
                        <summary>Update delivery or record impact review</summary>
                        <form method="post" action="{{ route('retention.monthly-insights.actions.update', $pa) }}">
                            @csrf
                            <input type="hidden" name="version" value="{{ $pa->version }}">
                            <label for="pa-status-{{ $pa->id }}">Delivery status</label>
                            <select id="pa-status-{{ $pa->id }}" name="delivery_status">
                                @foreach(\App\Models\RetentionPreventionAction::DELIVERY_STATUSES as $st)
                                    <option value="{{ $st }}" @selected($pa->delivery_status === $st)>{{ $st }}</option>
                                @endforeach
                            </select>
                            <label for="pa-decision-{{ $pa->id }}">Impact review decision (optional)</label>
                            <select id="pa-decision-{{ $pa->id }}" name="review_decision">
                                <option value="">Not yet reviewed</option>
                                @foreach(\App\Models\RetentionPreventionAction::REVIEW_DECISIONS as $dec)
                                    <option value="{{ $dec }}" @selected($pa->review_decision === $dec)>{{ $dec }}</option>
                                @endforeach
                            </select>
                            <label for="pa-result-{{ $pa->id }}">Review result</label>
                            <textarea id="pa-result-{{ $pa->id }}" name="review_result" rows="2">{{ $pa->review_result }}</textarea>
                            <label for="pa-evidence-{{ $pa->id }}">Review evidence</label>
                            <textarea id="pa-evidence-{{ $pa->id }}" name="review_evidence" rows="2">{{ $pa->review_evidence }}</textarea>
                            <button type="submit">Save update</button>
                        </form>
                    </details>
                </div>
            </article>
        @empty
            <p class="muted">No prevention actions recorded for this scope yet.</p>
        @endforelse

        <details class="panel no-print">
            <summary>Create prevention action for future apprentices</summary>
            <form method="post" action="{{ route('retention.monthly-insights.actions.store') }}">
                @csrf
                <input type="hidden" name="baseline_month" value="{{ $report['selected_month'] }}">
                <input type="hidden" name="baseline_compare_month" value="{{ $report['compare_month'] }}">
                <input type="hidden" name="scope_programme_id" value="{{ $report['filters']['programme_id'] }}">
                <input type="hidden" name="scope_group_id" value="{{ $report['filters']['group_id'] ?? (! $report['is_provider_wide'] ? ($report['allowed_group_ids'][0] ?? '') : '') }}">
                <input type="hidden" name="scope_label" value="{{ $report['scope_label'] }}">
                <label for="pa-title">Action title</label>
                <input id="pa-title" name="title" required maxlength="200">
                <label for="pa-reason">Linked primary reason</label>
                <select id="pa-reason" name="primary_reason" required>
                    @foreach($primaryReasons as $code => $label)
                        <option value="{{ $code }}">{{ $label }}</option>
                    @endforeach
                </select>
                <label for="pa-sub">Sub-reason (optional)</label>
                <input id="pa-sub" name="sub_reason" maxlength="80" placeholder="e.g. missed_day_release">
                <label for="pa-change">What will change for future apprentices</label>
                <textarea id="pa-change" name="what_will_change" rows="2" required></textarea>
                <label for="pa-measure">Measurable success criterion</label>
                <textarea id="pa-measure" name="success_criterion" rows="2" required></textarea>
                <label for="pa-owner">Owner</label>
                <select id="pa-owner" name="owner_id" required>
                    @foreach($owners as $o)
                        <option value="{{ $o->id }}">{{ $o->name }} ({{ $o->role }})</option>
                    @endforeach
                </select>
                <label for="pa-due">Delivery due date</label>
                <input id="pa-due" type="date" name="due_date" required value="{{ today()->addDays(21)->toDateString() }}">
                <label for="pa-review">Impact review date</label>
                <input id="pa-review" type="date" name="review_date" required value="{{ today()->addDays(60)->toDateString() }}">
                <button type="submit" class="primary">Save prevention action</button>
            </form>
        </details>
    </section>

@elseif($tab === 'rol')
    <section class="panel">
        <h2>Risk of Leaving · Aggregate early-warning coverage</h2>
        <p class="muted">Serving rule version: <strong>{{ $report['rol_rule_version'] }}</strong> · Review threshold: <strong>{{ $report['rol_threshold'] }}%</strong> · Pre-exit review window: <strong>{{ $report['rol_window_days'] }} days before effective leaving date</strong>. Post-exit scores are strictly excluded; individual scores remain protected by Retention permissions.</p>
        <div class="table-scroll">
            <table>
                <thead><tr><th>Pre-exit RoL category</th><th>{{ $report['compare_label'] }}</th><th>{{ $report['selected_label'] }}</th></tr></thead>
                <tbody>
                    <tr><td>Flagged at or above {{ $report['rol_threshold'] }}% in pre-exit window</td><td>{{ $c['rol_coverage']['flagged'] }}</td><td><strong>{{ $s['rol_coverage']['flagged'] }}</strong></td></tr>
                    <tr><td>Assessed below {{ $report['rol_threshold'] }}% throughout pre-exit window</td><td>{{ $c['rol_coverage']['below_threshold'] }}</td><td><strong>{{ $s['rol_coverage']['below_threshold'] }}</strong></td></tr>
                    <tr><td>No assessed pre-exit score in {{ $report['rol_window_days'] }}-day window</td><td>{{ $c['rol_coverage']['no_score'] }}</td><td><strong>{{ $s['rol_coverage']['no_score'] }}</strong></td></tr>
                    <tr><th>Total verified early leavers in month</th><th>{{ $c['early_leavers'] }}</th><th>{{ $s['early_leavers'] }}</th></tr>
                </tbody>
            </table>
        </div>
    </section>
@else
    @include('retention.partials.monthly-extended-tabs')
@endif
@endsection
