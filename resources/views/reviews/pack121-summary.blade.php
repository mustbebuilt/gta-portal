@php
    $meters = $snapshot['progress_meters'] ?? [];
    $journey = $snapshot['journey_summary'] ?? null;
    $delivered121 = $snapshot['sow_delivered'] ?? null;
    $upcoming121 = $snapshot['sow_upcoming'] ?? null;
@endphp

@if(!empty($meters) || ($withReviewFigures ?? false))
<section class="panel" aria-labelledby="r121-progress-title">
<h2 id="r121-progress-title">Progress at a glance</h2>
<div class="r121-meters">
    @foreach($meters as $meter)
        @php($pct = $meter['percent'] !== null ? max(0, min(100, (float) $meter['percent'])) : 0)
        <article class="r121-meter-card">
            <p class="r121-meter-label">{{ $meter['label'] }}</p>
            @if($forPdf ?? false)
                <p><strong>{{ $meter['value_label'] }}</strong></p>
            @else
            <div class="r121-ring r121-ring--{{ $meter['tone'] }}" style="--r121-pct: {{ $pct }};" role="img" aria-label="{{ $meter['label'] }}: {{ $meter['value_label'] }} ({{ $meter['status'] }})">
                <span class="r121-ring__val">{{ $meter['value_label'] }}</span>
            </div>
            @endif
            <div class="r121-meter-meta">
                <span class="r121-meter-status r121-meter-status--{{ $meter['tone'] }}">{{ $meter['status'] }}</span>
                <p class="r121-meter-detail">{{ $meter['detail'] }}</p>
            </div>
        </article>
    @endforeach
</div>
@if($withReviewFigures ?? false)
    @include('reviews.progress-figures')
@endif
</section>
@endif

@if(is_array($journey))
<section class="panel r121-section" aria-labelledby="r121-journey-title">
    <h2 id="r121-journey-title">Apprenticeship journey</h2>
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
</section>
@endif

@if(is_array($delivered121) || is_array($upcoming121))
<section class="panel r121-training" aria-labelledby="r121-training-title">
    <h2 id="r121-training-title">Training since the last review and what’s next</h2>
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
                        <th scope="col">Date and attendance</th>
                        <th scope="col">Training and catch-up</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($delivered121['sessions'] as $row)
                        <tr>
                            <th scope="row">
                                {{ $row['date'] }}<br>
                                <span class="r121-pill r121-pill--{{ $row['attendance_state'] }}">{{ $row['attendance_label'] }}</span>
                            </th>
                            <td>
                                @if($row['catch_up_needed'])<strong class="r121-catch-up">Catch-up needed</strong>@endif
                                {{ $row['topic_label'] }}
                                @php($rowContext = array_key_exists('session_context', $row) ? $row['session_context'] : ($row['name'] ?? null))
                                <br><span class="muted">@if(filled($rowContext)){{ $rowContext }} · @endif{{ $row['outcome_label'] ?? 'Recorded' }}</span>
                                @if(filled($row['reason'] ?? null))
                                    <br><span class="muted">{{ $row['reason'] }}</span>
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
                        <th scope="col">Expected training and date</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($upcoming121['weeks'] as $week)
                        <tr>
                            <th scope="row">Block {{ $week['block'] }} · Week {{ $week['week'] }}@if($week['session'] ?? null) · Session {{ $week['session'] }}@endif</th>
                            <td>{{ $week['subject'] }} ·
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
</section>
@endif
