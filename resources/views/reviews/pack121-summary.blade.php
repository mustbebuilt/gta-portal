@php
    $meters = $snapshot['progress_meters'] ?? [];
    $journey = $snapshot['journey_summary'] ?? null;
    $delivered121 = $snapshot['sow_delivered'] ?? null;
    $upcoming121 = $snapshot['sow_upcoming'] ?? null;
@endphp

@if(!empty($meters))
<div class="r121-meters" aria-label="Progress at a glance">
    @foreach($meters as $meter)
        @php($pct = $meter['percent'] !== null ? max(0, min(100, (float) $meter['percent'])) : 0)
        <article class="r121-meter-card">
            <div class="r121-ring r121-ring--{{ $meter['tone'] }}" style="--r121-pct: {{ $pct }};" role="img" aria-label="{{ $meter['label'] }}: {{ $meter['value_label'] }} ({{ $meter['status'] }})">
                <span class="r121-ring__val">{{ $meter['value_label'] }}</span>
            </div>
            <div class="r121-meter-meta">
                <p class="r121-meter-label">{{ $meter['label'] }}</p>
                <span class="r121-meter-status r121-meter-status--{{ $meter['tone'] }}">{{ $meter['status'] }}</span>
                <p class="r121-meter-detail">{{ $meter['detail'] }}</p>
            </div>
        </article>
    @endforeach
</div>
@endif

@if(is_array($journey))
<div class="r121-section" aria-label="Apprenticeship journey">
    <h3>Apprenticeship journey</h3>
    <p>{{ $journey['position'] }} · {{ $journey['completed_blocks'] }} / 10 blocks approved · {{ $journey['approved_tasks'] }} tasks approved, {{ $journey['remaining_tasks'] }} remaining.</p>
    <p class="muted">Gateway: {{ $journey['gateway_status'] }} · EPA / achievement: {{ $journey['epa_status'] }}. Safeguarding and private support records are excluded.</p>
    @if(!empty($journey['stops']))
        <ol class="r121-journey-stops">
            @foreach($journey['stops'] as $stop)
                <li class="r121-stop {{ $stop['complete'] ? 'r121-stop--complete' : ($stop['current'] ? 'r121-stop--current' : '') }}">
                    @if($stop['number'] <= 10)
                        B{{ $stop['number'] }} ({{ $stop['approved'] }}/{{ $stop['assigned'] }})
                    @else
                        {{ $stop['title'] }}
                    @endif
                </li>
            @endforeach
        </ol>
    @endif
</div>
@endif

@if(is_array($delivered121))
<div class="r121-section" aria-label="Training since the last review">
    <h3>Training since the last review</h3>
    @if(($delivered121['catch_up_count'] ?? 0) > 0)
        <p class="warn">{{ $delivered121['catch_up_count'] }} missed {{ $delivered121['catch_up_count'] === 1 ? 'session requires' : 'sessions require' }} catch-up planning.</p>
    @endif
    @if(!empty($delivered121['sessions']))
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Date</th>
                        <th scope="col">Session</th>
                        <th scope="col">Scheme of Work / topic</th>
                        <th scope="col">Delivery</th>
                        <th scope="col">Attendance</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($delivered121['sessions'] as $row)
                        <tr>
                            <td>{{ $row['date'] }}</td>
                            <td>{{ $row['name'] }}</td>
                            <td>
                                {{ $row['topic_label'] }}
                                @if(filled($row['reason'] ?? null))
                                    <br><span class="muted">Note: {{ $row['reason'] }}</span>
                                @endif
                            </td>
                            <td>{{ $row['outcome_label'] ?? 'Recorded' }}</td>
                            <td>
                                <span class="r121-pill r121-pill--{{ $row['attendance_state'] }}">{{ $row['attendance_label'] }}</span>
                                @if($row['catch_up_needed'])
                                    <span class="r121-pill r121-pill--catchup">Catch-up needed</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <p class="muted">No register sessions recorded in the selected review period.</p>
    @endif
    @php($themes = $delivered121['period_summary'] ?? ['maths' => [], 'english' => [], 'edp' => []])
    <div class="r121-period-themes" aria-label="Period summary of Maths, English and ED&P">
        <div>
            <h4>Maths in this period</h4>
            <p>{{ !empty($themes['maths']) ? implode('; ', $themes['maths']) : 'None recorded on attended registers' }}</p>
        </div>
        <div>
            <h4>English in this period</h4>
            <p>{{ !empty($themes['english']) ? implode('; ', $themes['english']) : 'None recorded on attended registers' }}</p>
        </div>
        <div>
            <h4>ED&amp;P, British Values &amp; Prevent</h4>
            <p>{{ !empty($themes['edp']) ? implode('; ', $themes['edp']) : 'None recorded on attended registers' }}</p>
        </div>
    </div>
</div>
@endif

@if(is_array($upcoming121))
<div class="r121-section" aria-label="Upcoming teaching — next 10 weeks">
    <h3>Upcoming teaching (next 10 Scheme of Work weeks)</h3>
    <p class="muted">
        {{ $upcoming121['programme_label'] }} · {{ $upcoming121['scheduled_count'] }} with confirmed timetable date, {{ $upcoming121['tbc_count'] }} Date TBC.
    </p>
    @if(!empty($upcoming121['has_gap']) && !empty($upcoming121['weeks']))
        <p class="warn">Timetable gap: fewer than 10 future teaching dates are currently published for this group. Unmapped weeks show as Date TBC.</p>
    @endif
    @if(!empty($upcoming121['weeks']))
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Block / Week</th>
                        <th scope="col">Planned topic</th>
                        <th scope="col">Scheduled date</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($upcoming121['weeks'] as $week)
                        <tr>
                            <td>Block {{ $week['block'] }} · Week {{ $week['week'] }}</td>
                            <td>{{ $week['subject'] }}</td>
                            <td>
                                @if(filled($week['confirmed_date'] ?? null))
                                    {{ $week['confirmed_date'] }}
                                @else
                                    <span class="r121-pill r121-pill--tbc">Date TBC</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <p class="muted">No Scheme of Work catalogue weeks linked for this programme yet.</p>
    @endif
</div>
@endif
