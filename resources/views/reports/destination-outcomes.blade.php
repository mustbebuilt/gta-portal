@extends('layout')
@section('title', 'Destination Outcomes Report')
@section('content')
<header class="page-heading">
    <div>
        <p class="eyebrow">Post-Programme Outcomes</p>
        <h1>Destination Outcomes</h1>
        <p class="muted">Compares verified completers and early leavers separately with explicit response-rate denominators and small-group protection (&lt; 5).</p>
    </div>
    <a class="button" href="{{ route('reports.index') }}">Back to Reports</a>
</header>

<section class="panel" aria-labelledby="dest-filter-heading">
    <h2 id="dest-filter-heading">Filter outcomes</h2>
    <search>
        <form method="get" action="{{ route('destination-outcomes.report') }}">
            <div class="form-grid">
                <div>
                    <label for="f-stage">Stage</label>
                    <select id="f-stage" name="stage">
                        <option value="all" @selected(($report['filters']['stage'] ?? 'all') === 'all')>All stages (30d, 6m, 12m)</option>
                        @foreach(\App\Support\DestinationSurveyService::STAGES as $k => $label)
                            <option value="{{ $k }}" @selected(($report['filters']['stage'] ?? '') === $k)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="f-prog">Programme</label>
                    <select id="f-prog" name="programme_id">
                        <option value="">All programmes</option>
                        @foreach($report['options']['programmes'] as $p)
                            <option value="{{ $p->id }}" @selected((string) ($report['filters']['programme_id'] ?? '') === (string) $p->id)>{{ $p->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="f-group">Group / centre</label>
                    <select id="f-group" name="tutor_group_id">
                        <option value="">All groups</option>
                        @foreach($report['options']['groups'] as $g)
                            <option value="{{ $g->id }}" @selected((string) ($report['filters']['tutor_group_id'] ?? '') === (string) $g->id)>{{ $g->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="f-year">Exit year</label>
                    <select id="f-year" name="exit_year">
                        <option value="">All years</option>
                        @foreach($report['options']['years'] as $yr)
                            <option value="{{ $yr }}" @selected((string) ($report['filters']['exit_year'] ?? '') === (string) $yr)>{{ $yr }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="form-actions"><button class="primary" type="submit">Apply filters</button></div>
        </form>
    </search>
</section>

@foreach(['completer' => 'Successful Completers', 'early_leaver' => 'Early Leavers'] as $cohortKey => $cohortTitle)
    @php($c = $report['cohorts'][$cohortKey])
    <section class="panel" aria-labelledby="cohort-{{ $cohortKey }}">
        <h2 id="cohort-{{ $cohortKey }}">{{ $cohortTitle }}</h2>
        <p class="muted">Response rate (by contacted): <strong>{{ $c['response_rate_label'] }}</strong> · Eligible coverage: <strong>{{ $c['eligible_denominator_label'] }}</strong> · Non-response (<em>Unknown</em>) never counts as unemployment.</p>

        <dl class="details-grid">
            <div><dt>Eligible</dt><dd>{{ $c['eligible'] }}</dd></div>
            <div><dt>Contacted</dt><dd>{{ $c['contacted'] }}</dd></div>
            <div><dt>Delivered</dt><dd>{{ $c['delivered'] }}</dd></div>
            <div><dt>Responded</dt><dd>{{ $c['responded'] }}</dd></div>
            <div><dt>Withheld (Prefer not to say)</dt><dd>{{ $c['withheld'] }}</dd></div>
            <div><dt>Unknown (no reply)</dt><dd>{{ $c['unknown'] }}</dd></div>
            <div><dt>Declined / Opted out</dt><dd>{{ $c['declined'] }}</dd></div>
            <div><dt>Sustained outcomes (linked dated responses)</dt><dd>{{ $c['sustained']['positive_count'] }} of {{ $c['sustained']['linked_learners'] }} linked multi-stage responders ({{ $c['sustained']['motor_industry_count'] }} in motor industry)</dd></div>
        </dl>

        <table>
            <caption>{{ $cohortTitle }} — activity breakdown (small-group protection &lt; 5 applied)</caption>
            <thead>
                <tr>
                    <th scope="col">Destination category</th>
                    <th scope="col">Reported display</th>
                </tr>
            </thead>
            <tbody>
                @foreach($c['suppressed_breakdown']['rows'] as $row)
                    <tr>
                        <th scope="row">{{ $row['label'] }}</th>
                        <td>{{ $row['display'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </section>
@endforeach
@endsection
