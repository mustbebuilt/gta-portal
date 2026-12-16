@extends('layout')
@section('title','Gateway preparation checks')
@section('content')
@include('quick-actions.context')<h1>Gateway preparation checks</h1><p>{{ $apprentice->first_name }} {{ $apprentice->last_name }} · {{ $apprentice->reference }}</p>@include('learning.errors')<p><a class="button" href="{{ route('gateway.pdf',$apprentice) }}">Download preparation summary PDF</a></p><section class="panel"><h2>{{ $position['status'] }}</h2><p>@if($position['current']){{ $position['met'] }} of {{ $position['total'] }} configured checks met. @else Current programme/cohort criteria need checking or independent approval. @endif This page does not approve Gateway, confirm funding compliance or replace the provider/EPAO decision. Missing criteria are not treated as completed requirements.</p></section>
@if($reviewUrl)
    <p><a href="{{ $reviewUrl }}">{{ $hasReview ? 'Open latest Progress Review' : 'Open Progress Review draft' }}</a></p>
@endif
@include('gateway.summary', ['onGatewayPage' => true, 'onGatewayStaff' => $staff])
@if($staff && $apprentice->programme_id)
    <p>
        <a class="button" href="{{ route('apprentices.close-down', $apprentice) }}">Open Close-down</a>
        @if($position['current'] && $position['all_met'])
            <a class="button primary" href="{{ route('apprentices.close-down', $apprentice) }}" data-request-independent-gateway-check>Proceed to independent Gateway confirmation</a>
        @endif
    </p>
@endif
@if($position['current'])<section class="panel"><h2>Approved criteria</h2><p>Cohort: {{ $position['plan']->cohort }}</p><p class="recorded-answer">Source: {{ $position['plan']->source_reference }}</p></section><div id="gateway-checks">@foreach($position['rows'] as $row)<section class="panel" id="gateway-criterion-{{ $row['criterion']['key'] }}" tabindex="-1"><h2>{{ $row['criterion']['label'] }}</h2><p>{{ \App\Support\GatewayReadiness::CATEGORIES[$row['criterion']['category']] }} · <strong>{{ $row['state'] }}</strong></p><p>{{ $row['detail'] }}</p>@if($row['evidence_reference'])<p class="recorded-answer">{{ $row['evidence_reference'] }}</p><p class="recorded-answer">{{ $row['note'] }}</p>@endif
@if($staff)
    @php
        $source = \App\Support\GatewaySummary::staffSource($apprentice, $row);
    @endphp
    <p class="muted">{{ $source['owner'] }}</p>
    <a class="button" href="{{ $source['source_url'] }}" data-criterion-source="{{ $row['criterion']['key'] }}">{{ $source['source_label'] }}</a>
@else
    <a class="button" href="{{ $row['url'] }}">Open relevant source / check</a>
@endif
@if($staff && $row['criterion']['kind']==='manual')<details><summary>Record a shareable staff check</summary><form method="post" action="{{ route('gateway.check',$position['plan']) }}">@csrf<input type="hidden" name="plan_version" value="{{ $position['plan']->version }}"><input type="hidden" name="version" value="{{ $row['check']?->version??0 }}"><input type="hidden" name="criterion_key" value="{{ $row['criterion']['key'] }}"><label for="state-{{ $row['criterion']['key'] }}">Position</label><select id="state-{{ $row['criterion']['key'] }}" name="state">@foreach(['Unknown','Missing','Met'] as $v)<option>{{ $v }}</option>@endforeach</select><label for="date-{{ $row['criterion']['key'] }}">Date checked</label><input id="date-{{ $row['criterion']['key'] }}" name="checked_on" type="date" max="{{ today()->toDateString() }}" required><label for="ref-{{ $row['criterion']['key'] }}">Shareable evidence / source reference</label><textarea id="ref-{{ $row['criterion']['key'] }}" name="evidence_reference" maxlength="2000" required></textarea><label for="note-{{ $row['criterion']['key'] }}">Shareable explanation / next step</label><textarea id="note-{{ $row['criterion']['key'] }}" name="note" maxlength="4000" required></textarea><label class="check"><input type="checkbox" name="confirmed" value="1" required>I checked this criterion against its source and may share this note/reference with the apprentice.</label><button>Record check</button></form></details>@endif</section>@endforeach</div>@endif
@if($staff)<details id="gateway-settings" class="panel"><summary>Programme and cohort settings</summary>
@if(!empty($derivedTemplate))
<section class="panel" data-derive-programme-criteria>
    <h2>Derive criteria from assigned programme version</h2>
    <p class="muted">{{ $derivedTemplate['cohort'] }} — evaluates OTJ, tasks, KSBs, qualifications, Functional Skills, workplace evidence, mandatory SMART actions, and employer/apprentice readiness against live sources, then submits for independent Admin/CEO approval.</p>
    <form method="post" action="{{ route('gateway.prepare', $apprentice) }}">
        @csrf
        <input type="hidden" name="derive_programme" value="1">
        <label class="check"><input type="checkbox" name="confirmed" value="1" required> Prepare programme-version criteria draft for independent Admin/CEO approval.</label>
        <button type="submit" class="primary">Derive programme-version criteria</button>
    </form>
</section>
@endif
<h2>Prepare new criteria</h2><p>Use the actual applicable standard, EPA plan and agreed provider requirements. There are no preapproved legal/funding rules here. Cover all six categories; if a category is inapplicable, use an explicit sourced manual criterion explaining that. A different Admin/CEO checks the draft before it is shown as current.</p><form method="post" action="{{ route('gateway.prepare',$apprentice) }}">@csrf<label for="cohort">Cohort / applicability</label><input id="cohort" name="cohort" maxlength="180" value="{{ old('cohort') }}" required><label for="criteria-source">Authoritative document/version and applicability references (shareable)</label><textarea id="criteria-source" name="source_reference" maxlength="4000" required>{{ old('source_reference') }}</textarea>
@for($i=0;$i<12;$i++)<details @if($i<6)open @endif><summary>Criterion {{ $i+1 }}{{ $i>=6?' (optional)':'' }}</summary><label for="category-{{ $i }}">Category</label><select id="category-{{ $i }}" name="criteria[{{ $i }}][category]">@foreach(\App\Support\GatewayReadiness::CATEGORIES as $key=>$label)<option value="{{ $key }}" @selected($key===old('criteria.'.$i.'.category',array_keys(\App\Support\GatewayReadiness::CATEGORIES)[$i%6]))>{{ $label }}</option>@endforeach</select><label for="label-{{ $i }}">Specific requirement from the source</label><input id="label-{{ $i }}" name="criteria[{{ $i }}][label]" maxlength="180" value="{{ old('criteria.'.$i.'.label') }}" @if($i<6)required @endif><label for="kind-{{ $i }}">Check method</label><select id="kind-{{ $i }}" name="criteria[{{ $i }}][kind]"><option value="manual" @selected(old('criteria.'.$i.'.kind','manual')==='manual')>Staff checks sourced evidence / approval</option><option value="taskset" @selected(old('criteria.'.$i.'.kind','manual')==='taskset')>All 50 mapped training tasks approved (tasks category only)</option><option value="qualification" @selected(old('criteria.'.$i.'.kind','manual')==='qualification')>Named qualification result (qualifications category only)</option></select><label for="qualification-{{ $i }}">Qualification, only for named-result method</label><select id="qualification-{{ $i }}" name="criteria[{{ $i }}][qualification_id]"><option value="">Not used for this method</option>@foreach($qualifications as $q)<option value="{{ $q->id }}" @selected((string)old('criteria.'.$i.'.qualification_id')===(string)$q->id)>{{ $q->title }}</option>@endforeach</select></details>@endfor
<label class="check"><input type="checkbox" name="confirmed" value="1" required>I prepared these criteria from the actual applicable sources; the source reference and labels may be shown to the apprentice.</label><button>Save criteria for independent approval</button></form></details>
@foreach($plans as $plan)
@php
    $approvalBlocker = $plan->state === 'Draft' ? \App\Support\GatewayReadiness::approvalBlocker(auth()->user(), $apprentice, $plan) : null;
    $canApprove = $plan->state === 'Draft' && $approvalBlocker === null;
@endphp
<details class="panel"><summary>Criteria {{ $plan->id }} · {{ $plan->state }} · v{{ $plan->version }} · {{ $plan->cohort }}</summary><p class="recorded-answer">{{ $plan->source_reference }}</p>@foreach($plan->criteria as $item)<p>{{ $item['category'] }} · {{ $item['label'] }} · {{ $item['kind'] }}</p>@endforeach
@if($plan->state === 'Draft' && $approvalBlocker !== null)
    <p class="muted">{{ $approvalBlocker }}@if(\App\Support\LearningAccess::manager(auth()->user()) && str_contains($approvalBlocker, 'Outcome and reporting context')) <a href="{{ route('retention.edit', $apprentice) }}">Open Outcome and reporting context</a>.@endif</p>
@endif
@if(in_array($plan->state,['Draft','Approved'],true))<form method="post" action="{{ route('gateway.change',$plan) }}">@csrf<input type="hidden" name="version" value="{{ $plan->version }}"><label for="plan-state-{{ $plan->id }}">Change</label><select id="plan-state-{{ $plan->id }}" name="state">@if($canApprove)<option value="Approved">Approve applicability and criteria</option>@endif<option value="Withdrawn">Withdraw criteria</option></select><label for="plan-note-{{ $plan->id }}">Check / withdrawal note</label><textarea id="plan-note-{{ $plan->id }}" name="note" maxlength="4000" required></textarea><label class="check"><input type="checkbox" name="confirmed" value="1" required>I checked this change. Approving criteria does not approve the apprentice for Gateway.</label><button>Save criteria state</button></form>@endif</details>@endforeach
@endif
@endsection
