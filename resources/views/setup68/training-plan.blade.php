@extends('layout')
@section('title','Training plan')
@section('content')
<h1>Training plan — {{$apprentice->first_name}} {{$apprentice->last_name}}</h1>
@if(!$plan)<p class="notice">The approved plan needs source reconciliation. Its previous records are retained; no replacement OTJ target has been assumed.</p>
@else
@if(isset($plan['details']['practical_end_date'], $plan['details']['apprenticeship_end_date']))
<dl><dt>Planned practical end</dt><dd>{{ $plan['details']['practical_end_date'] }}</dd><dt>Planned apprenticeship end including EPA</dt><dd>{{ $plan['details']['apprenticeship_end_date'] }}</dd></dl>
@endif
<p><strong>Approved planned OTJ: {{number_format($plan['details']['target_hours'],2)}} hours</strong></p><p>Programme: {{$apprentice->programmeLabel()}}. Employer: {{$apprentice->employerLabel()}}.</p><div style="overflow:auto"><table><thead><tr><th>Block</th><th>Start</th><th>End</th><th>Planned OTJ hours</th></tr></thead><tbody>@foreach($plan['blocks'] as $b)<tr><td>{{$b['number']}} — {{$b['title']}}</td><td>{{$b['start']}}</td><td>{{$b['end']}}</td><td>{{number_format($b['hours'],2)}}</td></tr>@endforeach</tbody></table></div>@endif
@if($position)<p>Recorded prior learning removes {{number_format($position['recognised_hours']??0,2)}} planned training hours. This does not mark any KSB achieved or add delivered OTJ hours.</p>@endif
@if(!empty($functionalSkills) || ($topics ?? collect())->isNotEmpty())
<section class="panel" id="plan-functional-skills">
    <h2>Maths and English</h2>
    <p class="muted">Maths and English Functional Skills training is recorded separately from apprenticeship off-the-job (OTJ) hours.</p>
    @foreach(['maths' => 'Maths', 'english' => 'English'] as $fsKey => $fsLabel)
        @if(isset($functionalSkills[$fsKey]))
            @php
                $fsRow = $functionalSkills[$fsKey];
                $statusKey = $fsRow['qualification_status'] ?? 'required';
                $statusLabel = \App\Support\FunctionalSkillsSetup82::QUALIFICATION_STATUSES[$statusKey] ?? 'Functional Skills required';
            @endphp
            <p data-fs-plan-subject="{{ $fsKey }}">
                <strong>{{ $fsLabel }}:</strong> {{ $statusLabel }}@if($statusKey === 'required' && filled($fsRow['target_level'] ?? null)) · Functional Skills qualification target: {{ $fsRow['target_level'] }}@elseif($statusKey === 'exempt' && filled($fsRow['exemption_reason'] ?? null)) · Exemption: {{ $fsRow['exemption_reason'] }}@endif · Next action: {{ $fsRow['next_action'] ?? \App\Support\FunctionalSkillsSetup82::nextActionFor($fsRow) }}
            </p>
        @endif
    @endforeach
    <h3>Assigned Maths and English topics</h3>
    @forelse(($topics ?? collect()) as $topic)
        <article class="work-row">
            <div>
                <h4>{{ ucfirst($topic->subject) }} ({{ $topic->level }}) · {{ $topic->topic }}</h4>
                <p>Planned training hours: {{ number_format((float) ($topic->planned_hours ?? 0), 2) }} · {{ $topic->status }}</p>
            </div>
            <a class="button" href="{{ route('topics.show', $topic) }}">Open topic</a>
        </article>
    @empty
        <p class="muted">No Maths or English topics assigned yet.</p>
    @endforelse
    <p><a class="button" href="{{ route('em.index', $apprentice) }}">Open Maths and English workspace</a></p>
</section>
@endif
@if($setup)<a class="button" href="{{route('setup68.show',[$setup,4])}}">Open the same RPL / setup record</a>@endif
@endsection
