@extends('layout')
@section('title','Inspection evidence overview')
@section('content')
<header class="page-heading"><div><h1>Inspection evidence overview</h1><p>Find the source. Understand the impact. See the gaps.</p></div><div class="toolbar"><a class="button" href="{{ route('inspection.field-audit') }}">Handover, development &amp; case field trace</a><a class="button" href="{{ route('evidence-restore.index') }}">Recovery rehearsals</a><button type="button" data-print>Print / Save PDF</button></div></header>
@include('reports.headline', [
    'title' => 'Evidence coverage',
    'basis' => 'Coverage counts help locate inspection evidence. Inspection judgements come from the published report.',
    'items' => [
        ["Apprentices", $apprentices],
        ["Recorded programme outcomes", $outcomeRecords],
        ["Approved anonymised cases", $cases->count()]
    ],
])
<p class="test-notice">Source-record overview only. This is not a complete Ofsted report, grade or readiness score.</p>
@if(!empty($missingSources))
<section class="panel" data-inspection-missing-sources>
    <h2>Inspection source gaps &amp; missing sources ({{ $missingSources['total_gaps'] }} area(s) with gaps)</h2>
    <p class="muted">Missing or unconnected sources remain visible here so incomplete records are never counted as verified inspection evidence. A recovery log alone cannot count as a successful restore without isolated database and private evidence byte verification.</p>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th scope="col">Source check</th>
                    <th scope="col">Status</th>
                    <th scope="col">Detail</th>
                    <th scope="col">Action</th>
                </tr>
            </thead>
            <tbody>
                @foreach($missingSources['items'] as $gap)
                    <tr data-missing-source-row="{{ $gap['code'] }}">
                        <td><strong>{{ $gap['label'] }}</strong></td>
                        <td>
                            @if($gap['missing_count'] > 0)
                                @include('shared.status-pill', ['state' => 'Warning', 'label' => 'Warning · Missing source ('.$gap['missing_count'].')'])
                            @else
                                @include('shared.status-pill', ['state' => 'Completed', 'label' => 'Completed · Connected'])
                            @endif
                        </td>
                        <td>{{ $gap['detail'] }}</td>
                        <td>@if($gap['url'])<a class="button" href="{{ $gap['url'] }}">Inspect source</a>@else<span class="muted">External source pending</span>@endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>
@endif
<div class="dashboard-grid"><section class="panel"><h2>Curriculum and teaching</h2><p>{{ $tasks }} assigned source tasks; {{ $topics }} assigned Maths/English topic records. Individual training-plan applicability, curriculum/KSB sign-off and whole-plan progress reviews are not yet connected.</p><a class="button" href="{{ route('dashboard.index') }}">Open connected learning records</a></section><section class="panel"><h2>Inclusion</h2><p>{{ $plans }} active support plans; {{ $concerns }} open concerns. Inspect the source evidence and outcomes within its restricted team access.</p><a class="button" href="{{ route('support.worklist') }}">Open restricted support worklist</a></section><section class="panel"><h2>Achievement</h2><a class="button" href="{{ route('retention.report') }}">Open outcome and retention sources</a><p>{{ $qualifications }} qualification records. Record counts are not achievement rates. Recorded programme-outcome context is available for {{ $outcomeRecords }} apprentices. Completion and confirmed achievement remain separate; verified destinations and historical coverage may be incomplete.</p></section><section class="panel"><h2>Participation and development</h2><p>Attendance, shared SMART actions and private Careers records are available in their original scopes. Do not infer sustained impact from a completed task alone.</p></section><section class="panel"><h2>Leadership and governance</h2><p>Staff-development records are available within employee/assigned-manager/CEO permissions. Ordinary administrator access does not grant other HR records. Governance assurance sources remain pending. No positive rating is inferred.</p></section><section class="panel"><h2>Safeguarding</h2><p>No safeguarding case details are stored in this application. Controlled assurance references are not yet connected.</p></section><section class="panel"><h2>Anonymised case studies</h2><p>Only current, separately approved anonymised case versions appear here. Internal approval does not independently verify impact.</p>@forelse($cases as $case)@php($copy=$case->currentApprovedCopy())<article class="staff-entry"><h3>{{ $copy['fields']['title'] }}</h3><p>{{ $copy['fields']['category'] }} · {{ $copy['fields']['area'] }}</p><p><strong>GTA response:</strong> {{ $copy['fields']['response'] }}</p><p><strong>Difference recorded:</strong> {{ $copy['fields']['measure'] }} · {{ $copy['fields']['outcome'] }}</p><p><strong>Limits:</strong> {{ $copy['fields']['limitations'] }}</p><a class="button" href="{{ route('cases.show',$case) }}">Open approved source case</a></article>@empty<p>No current approved cases recorded. Drafts are excluded.</p>@endforelse</section></div>
@endsection