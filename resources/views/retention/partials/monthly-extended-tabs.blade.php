@if($tab === 'context' && $learnerContext)
    @php($lcSel = $learnerContext['selected'])
    @php($lcCmp = $learnerContext['compare'])
    <section class="panel">
        <h2>Learner context at effective exit ({{ $report['compare_label'] }} → {{ $report['selected_label'] }})</h2>
        <p class="muted">Aggregate reporting context only. Exact dates of birth, full postcodes, support notes and safeguarding details are excluded. Age and IMD 2025 are reporting fields with zero RoL points in Patch 07.</p>

        <h3>Employment status at exit</h3>
        <div class="table-scroll">
            <table>
                <thead><tr><th>Employment status</th><th>{{ $report['compare_label'] }}</th><th>{{ $report['selected_label'] }}</th><th>Change</th></tr></thead>
                <tbody>
                    @foreach(\App\Support\Patch07ExtendedInsights::EMPLOYMENT_STATUSES as $k => $lbl)
                        <tr><td>{{ $lbl }}</td><td>{{ $lcCmp['emp'][$k] ?? 0 }}</td><td><strong>{{ $lcSel['emp'][$k] ?? 0 }}</strong></td><td>{{ ($lcSel['emp'][$k] ?? 0) - ($lcCmp['emp'][$k] ?? 0) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <h3>Active qualifying Support needs marker at exit (flag only)</h3>
        <div class="table-scroll">
            <table>
                <thead><tr><th>Support needs flag</th><th>{{ $report['compare_label'] }}</th><th>{{ $report['selected_label'] }}</th><th>Change</th></tr></thead>
                <tbody>
                    @foreach(\App\Support\Patch07ExtendedInsights::SUPPORT_FLAGS as $k => $lbl)
                        <tr><td>{{ $lbl }}</td><td>{{ $lcCmp['sup'][$k] ?? 0 }}</td><td><strong>{{ $lcSel['sup'][$k] ?? 0 }}</strong></td><td>{{ ($lcSel['sup'][$k] ?? 0) - ($lcCmp['sup'][$k] ?? 0) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <h3>Age band at apprenticeship start</h3>
        <div class="table-scroll">
            <table>
                <thead><tr><th>Age band</th><th>{{ $report['compare_label'] }}</th><th>{{ $report['selected_label'] }}</th><th>Change</th></tr></thead>
                <tbody>
                    @foreach(\App\Support\Patch07ExtendedInsights::AGE_BANDS as $k => $lbl)
                        <tr><td>{{ $lbl }}</td><td>{{ $lcCmp['age'][$k] ?? 0 }}</td><td><strong>{{ $lcSel['age'][$k] ?? 0 }}</strong></td><td>{{ ($lcSel['age'][$k] ?? 0) - ($lcCmp['age'][$k] ?? 0) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <h3>Home-area deprivation (English IMD 2025)</h3>
        <div class="table-scroll">
            <table>
                <thead><tr><th>IMD 2025 band</th><th>{{ $report['compare_label'] }}</th><th>{{ $report['selected_label'] }}</th><th>Change</th></tr></thead>
                <tbody>
                    @foreach(\App\Support\Patch07ExtendedInsights::IMD_BANDS as $k => $lbl)
                        <tr><td>{{ $lbl }}</td><td>{{ $lcCmp['imd'][$k] ?? 0 }}</td><td><strong>{{ $lcSel['imd'][$k] ?? 0 }}</strong></td><td>{{ ($lcSel['imd'][$k] ?? 0) - ($lcCmp['imd'][$k] ?? 0) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

@elseif($tab === 'signals' && $progressSignals)
    @php($ps = $progressSignals)
    <section class="panel">
        <h2>Recent attendance and day release ({{ $report['compare_label'] }} → {{ $report['selected_label'] }})</h2>
        <div class="table-scroll">
            <table>
                <thead><tr><th>Measure</th><th>{{ $report['compare_label'] }}</th><th>{{ $report['selected_label'] }}</th><th>Change</th></tr></thead>
                <tbody>
                    <tr><td>Attended / eligible marked sessions</td><td>{{ $ps['attendance_compare']['attended'] }} / {{ $ps['attendance_compare']['eligible'] }} ({{ $ps['attendance_compare']['rate'] !== null ? $ps['attendance_compare']['rate'].'%' : 'Unavailable' }})</td><td><strong>{{ $ps['attendance_selected']['attended'] }} / {{ $ps['attendance_selected']['eligible'] }} ({{ $ps['attendance_selected']['rate'] !== null ? $ps['attendance_selected']['rate'].'%' : 'Unavailable' }})</strong></td><td>{{ $ps['attendance_delta_pp'] !== null ? ($ps['attendance_delta_pp'] >= 0 ? '+'.$ps['attendance_delta_pp'] : $ps['attendance_delta_pp']).' pp' : 'Unavailable' }}</td></tr>
                    <tr><td>Kept at work (W) entries</td><td>{{ $ps['attendance_compare']['kept_at_work'] }}</td><td><strong>{{ $ps['attendance_selected']['kept_at_work'] }}</strong></td><td>{{ $ps['attendance_selected']['kept_at_work'] - $ps['attendance_compare']['kept_at_work'] }}</td></tr>
                    <tr><td>Apprentices with repeated Kept at work (2+ in month)</td><td>{{ $ps['attendance_compare']['repeated_kept_at_work'] }}</td><td><strong>{{ $ps['attendance_selected']['repeated_kept_at_work'] }}</strong></td><td>{{ $ps['attendance_selected']['repeated_kept_at_work'] - $ps['attendance_compare']['repeated_kept_at_work'] }}</td></tr>
                    <tr><td>Unmarked ended sessions (excluded from rate denominator)</td><td>{{ $ps['attendance_compare']['unmarked'] }}</td><td><strong>{{ $ps['attendance_selected']['unmarked'] }}</strong></td><td>{{ $ps['attendance_selected']['unmarked'] - $ps['attendance_compare']['unmarked'] }}</td></tr>
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <h2>Reviews and pre-exit warning-to-intervention timing</h2>
        <p>Apprentices with an eligible checked review on/before month-end: <strong>{{ $ps['reviews']['with_review'] }}</strong> · Missing checked review: <strong>{{ $ps['reviews']['missing_review'] }}</strong>.</p>
        <p>Early leavers in {{ $report['selected_label'] }}: mean days from first documented warning to first pre-exit intervention: <strong>{{ $ps['reviews']['warning_to_intervention_avg_days'] !== null ? $ps['reviews']['warning_to_intervention_avg_days'].' days (n='.$ps['reviews']['warning_to_intervention_count'].')' : 'Unavailable' }}</strong> · No warning recorded: <strong>{{ $ps['reviews']['no_warning_exits'] }}</strong> · Warning without pre-exit intervention: <strong>{{ $ps['reviews']['warning_no_intervention'] }}</strong>.</p>
    </section>

    <section class="panel">
        <h2>Employer and tutor assignment changes (28-day OTJ review windows)</h2>
        @if($ps['change_windows'])
            <div class="table-scroll">
                <table>
                    <thead><tr><th>Apprentice</th><th>Change type</th><th>Effective date</th><th>28-day before/after window</th></tr></thead>
                    <tbody>
                        @foreach($ps['change_windows'] as $cw)
                            <tr><td><a href="{{ route('apprentices.show', $cw['apprentice_id']) }}">Apprentice #{{ $cw['apprentice_id'] }}</a></td><td>{{ $cw['kind'] }}</td><td>{{ $cw['effective_on'] }}</td><td>{{ $cw['window_status'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="muted">No dated employer or tutor assignment changes recorded in this window.</p>
        @endif
    </section>

    <section class="panel">
        <h2>Gateway and EPA waits (as at {{ $report['selected_label'] }} cut-off)</h2>
        <div class="table-scroll">
            <table>
                <thead><tr><th>Stage transition</th><th>Open waits at month-end</th><th>Completed in month (mean days)</th></tr></thead>
                <tbody>
                    <tr><td>Gateway confirmed → EPA booked</td><td><strong>{{ $ps['gateway_epa']['open_gateway_to_booking'] }}</strong></td><td>{{ $ps['gateway_epa']['completed_gateway_to_booking_avg'] !== null ? $ps['gateway_epa']['completed_gateway_to_booking_avg'].' days' : 'No completed waits' }}</td></tr>
                    <tr><td>EPA booked → EPA result/archive</td><td><strong>{{ $ps['gateway_epa']['open_booking_to_result'] }}</strong></td><td>{{ $ps['gateway_epa']['completed_booking_to_result_avg'] !== null ? $ps['gateway_epa']['completed_booking_to_result_avg'].' days' : 'No completed waits' }}</td></tr>
                </tbody>
            </table>
        </div>
    </section>

@elseif($tab === 'progress' && $apprenticeProgress)
    @php($ap = $apprenticeProgress)
    <section class="panel">
        <h2>Apprentice progress against the individual plan ({{ $report['selected_label'] }} cut-off)</h2>
        <div class="toolbar no-print">
            <a class="button {{ !$progressStatusFilter ? 'primary' : '' }}" href="{{ route('retention.monthly-insights', array_merge($report['filters'], ['tab' => 'progress'])) }}">All ({{ array_sum($ap['summary']) }})</a>
            <a class="button {{ $progressStatusFilter === 'on_track' ? 'primary' : '' }}" href="{{ route('retention.monthly-insights', array_merge($report['filters'], ['tab' => 'progress', 'progress_status' => 'on_track'])) }}">On track ({{ $ap['summary']['on_track'] }})</a>
            <a class="button {{ $progressStatusFilter === 'behind_plan' ? 'primary' : '' }}" href="{{ route('retention.monthly-insights', array_merge($report['filters'], ['tab' => 'progress', 'progress_status' => 'behind_plan'])) }}">Behind plan ({{ $ap['summary']['behind_plan'] }})</a>
            <a class="button {{ $progressStatusFilter === 'on_break' ? 'primary' : '' }}" href="{{ route('retention.monthly-insights', array_merge($report['filters'], ['tab' => 'progress', 'progress_status' => 'on_break'])) }}">On a break ({{ $ap['summary']['on_break'] }})</a>
            <a class="button {{ $progressStatusFilter === 'unavailable' ? 'primary' : '' }}" href="{{ route('retention.monthly-insights', array_merge($report['filters'], ['tab' => 'progress', 'progress_status' => 'unavailable'])) }}">Data unavailable ({{ $ap['summary']['unavailable'] }})</a>
        </div>
        @if($ap['rows'])
            <div class="table-scroll">
                <table>
                    <thead><tr><th>Reference</th><th>Programme &amp; group</th><th>Status</th><th>Elapsed wks</th><th>Planned stage</th><th>OTJ confirmed / due (shortfall)</th><th>Due tasks (App / Mkg / Ref / Out)</th><th>Next owner</th></tr></thead>
                    <tbody>
                        @foreach($ap['rows'] as $row)
                            <tr>
                                <td><a href="{{ route('apprentices.show', $row['apprentice_id']) }}">{{ $row['reference'] }}</a></td>
                                <td>{{ $row['programme'] }} · {{ $row['group'] }}</td>
                                <td>{{ ucfirst(str_replace('_', ' ', $row['status'])) }}</td>
                                <td>{{ $row['elapsed_weeks'] ?? 'Unknown' }}</td>
                                <td>{{ $row['planned_stage'] }}</td>
                                <td>{{ number_format($row['confirmed_hours'], 1) }}h / {{ $row['planned_due_hours'] !== null ? number_format($row['planned_due_hours'], 1).'h' : 'Unavailable' }}@if($row['otj_shortfall'] !== null) ({{ number_format($row['otj_shortfall'], 1) }}h{{ $row['otj_shortfall_pct'] !== null ? ' · '.$row['otj_shortfall_pct'].'%' : '' }})@endif</td>
                                <td>{{ $row['tasks_approved'] }} / {{ $row['tasks_awaiting'] }} / {{ $row['tasks_referred'] }} / {{ $row['tasks_outstanding'] }} (of {{ $row['tasks_due'] }})</td>
                                <td>{{ $row['responsible'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if($ap['total_rows'] > count($ap['rows']))
                <p class="muted">Showing first {{ count($ap['rows']) }} of {{ $ap['total_rows'] }} rows. Narrow by programme, group or status filter to inspect more.</p>
            @endif
        @else
            <p class="muted">No apprentices match this status in the selected scope.</p>
        @endif
    </section>

@elseif($tab === 'import' && $canImport)
    <section class="panel">
        <h2>Historical spreadsheet import (Admin only · CSV or XLSX)</h2>
        <p class="muted">Idempotent audited batch import for historical retention observations and aggregate baselines. Exact dates of birth, street addresses and private notes are excluded. Conflicts are staged for review without overwriting existing records.</p>
        <p><a class="button" href="{{ route('retention.monthly-insights.import.example') }}">Download example CSV</a></p>
        <form method="post" enctype="multipart/form-data" action="{{ route('retention.monthly-insights.import') }}">
            @csrf
            <label for="hi-ref">Source reference</label>
            <input id="hi-ref" name="source_reference" required maxlength="200" placeholder="e.g. Historical ILR retention extract 2025-26">
            <label for="hi-file">Spreadsheet file (.csv or .xlsx, max 10 MB)</label>
            <input id="hi-file" name="file" type="file" required accept=".csv,.txt,.xlsx">
            <button type="submit" class="primary">Import historical batch</button>
        </form>
    </section>

    @if($modelTrial)
        <section class="panel">
            <h2>Opt-in historical RoL model trial (non-production · zero alerts)</h2>
            <p class="muted">Evaluates imported pre-exit observations only (strictly excluding observations where evidence date &gt; effective exit date). Candidate trial weights: confirmed unemployment &ge; 14 days (+12), age (0), IMD deciles 1–2 (+3), capped at 99 against the 30-point review threshold. Production scoring is unchanged.</p>
            <p>Evaluated pre-exit rows: <strong>{{ $modelTrial['evaluated'] }}</strong> · Post-exit evidence excluded: <strong>{{ $modelTrial['excluded_post_exit'] }}</strong> · Baseline flagged (&ge;30%): <strong>{{ $modelTrial['baseline_flagged'] }}</strong> · Trial flagged (&ge;30%): <strong>{{ $modelTrial['trial_flagged'] }}</strong> · Extra reviews: <strong>+{{ $modelTrial['extra_reviews'] }}</strong>.</p>
        </section>
    @endif

    <section class="panel">
        <h2>Imported batches (audit history)</h2>
        @if($imports->isNotEmpty())
            <div class="table-scroll">
                <table>
                    <thead><tr><th>Batch</th><th>Source reference</th><th>File</th><th>Status</th><th>Counts</th><th>Action</th></tr></thead>
                    <tbody>
                        @foreach($imports as $imp)
                            <tr>
                                <td><code>{{ substr($imp->batch_uuid, 0, 8) }}</code><br><span class="muted">{{ $imp->created_at->format('d M Y H:i') }}</span></td>
                                <td>{{ $imp->source_reference }}</td>
                                <td>{{ $imp->filename }}</td>
                                <td>{{ ucfirst($imp->status) }}</td>
                                <td>Ready {{ $imp->row_counts['ready'] ?? 0 }} · Unchanged {{ $imp->row_counts['unchanged'] ?? 0 }} · Conflict {{ $imp->row_counts['conflicting'] ?? 0 }} · Unmatched {{ $imp->row_counts['unmatched'] ?? 0 }} · Aggregate {{ $imp->row_counts['aggregate'] ?? 0 }}</td>
                                <td>
                                    @if($imp->status !== 'reversed')
                                        <form method="post" action="{{ route('retention.monthly-insights.import.reverse', $imp) }}">@csrf<button type="submit">Reverse batch</button></form>
                                    @else
                                        <span class="muted">Reversed</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="muted">No historical batches imported yet.</p>
        @endif
    </section>
@endif
