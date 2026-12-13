@extends('layout')
@section('title','Leaver follow-up record')
@section('content')<p><a href="{{ route('destinations.index') }}">Back to leaver follow-up</a></p><h1>{{ $apprentice->first_name }} {{ $apprentice->last_name }}: leaver follow-up</h1>@include('learning.errors')
<p>{{ $apprentice->reference }} · Programme status {{ $outcome?->context['status']??'Unknown' }} · End date {{ $outcome?->context['endDate']??'Not recorded' }} · Assigned Careers Adviser: <strong>{{ $apprentice->careersAdviser?->name ?? 'Not assigned' }}</strong></p>
<p>Current recorded destination: <strong>{{ $outcome?->context['destination']??'Unknown' }}</strong> · {{ $outcome?->context['destinationBasis']??'Unknown' }} · Reference date {{ $outcome?->context['destinationDate']??'Not recorded' }}.</p>
<p>Record minimal contact facts and source references, not diagnoses, safeguarding or unrelated private information. No email/text is sent by these forms.</p>
@if($manager)<p><a href="{{ route('retention.edit',$apprentice) }}">Check original outcome and reporting context</a></p>@endif

<div class="dashboard-grid">
    <section class="panel" data-careers-prior-discussions>
        <h2>Prior Careers discussions</h2>
        <p class="muted">Assigned adviser: {{ $apprentice->careersAdviser?->name ?? 'Not assigned' }} · <a href="{{ route('careers.index', $apprentice) }}">Open Careers guidance record</a></p>
        @forelse($discussions ?? [] as $d)
            <article class="work-row">
                <div>
                    <p><strong>{{ $d->discussion_date->format('d M Y') }} · {{ ucfirst($d->type) }}</strong> · Adviser: {{ $d->adviser?->name ?? 'Recorded adviser' }}</p>
                    <p>Outcome: {{ $d->outcome }} · Next step: {{ $d->next_step }}</p>
                </div>
                <a class="button" href="{{ route('careers.index', ['apprentice' => $apprentice, 'discussion' => $d->id]) }}">Open discussion</a>
            </article>
        @empty
            <p>No prior Careers discussions recorded yet.</p>
        @endforelse
    </section>

    <section class="panel" data-careers-followup-item>
        <h2>Careers follow-up item &amp; linked SMART action</h2>
        <p>Status:
            @if(($careersItem ?? null) && $careersItem->closed_at)
                @include('shared.status-pill', ['state' => 'Completed', 'label' => 'Completed · Careers item closed '.$careersItem->closed_at->format('d M Y')])
            @elseif($careersItem ?? null)
                @include('shared.status-pill', ['state' => 'Awaiting', 'label' => 'Awaiting · '.($careersItem->prompt_kind === 'completion' ? 'Programme completion prompt' : 'Active Careers item')])
            @else
                @include('shared.status-pill', ['state' => 'Awaiting', 'label' => 'Awaiting · Open follow-up'])
            @endif
        </p>
        @if(($careersItem ?? null) && $careersItem->linkedSmartAction)
            <p data-linked-smart-action><strong>Linked SMART action #{{ $careersItem->linkedSmartAction->id }}</strong> (Action {{ $careersItem->linkedSmartAction->action_number }}): {{ $careersItem->linkedSmartAction->title }} · Status: {{ $careersItem->linkedSmartAction->status }}</p>
        @endif
        <form method="post" action="{{ route('destinations.link-action', $apprentice) }}" class="stack">
            @csrf
            <label for="link-smart-action-id">Link existing SMART action by ID</label>
            <select id="link-smart-action-id" name="smart_action_id" required>
                <option value="">Choose an existing SMART action</option>
                @foreach($smartActions ?? [] as $sa)
                    <option value="{{ $sa->id }}" @selected(($careersItem?->linked_smart_action_id ?? null) === $sa->id)>
                        ID {{ $sa->id }} · Action {{ $sa->action_number }}: {{ \Illuminate\Support\Str::limit($sa->title, 70) }} ({{ $sa->status }})
                    </option>
                @endforeach
            </select>
            <button type="submit">Link SMART action</button>
        </form>
        @if(!($careersItem?->closed_at))
            <form method="post" action="{{ route('destinations.close-careers-item', $apprentice) }}" class="stack">
                @csrf
                <label for="careers-closure-note">Close Careers follow-up item (leaves unrelated SMART actions open)</label>
                <textarea id="careers-closure-note" name="closure_note" rows="2" maxlength="2000" required>{{ old('closure_note') }}</textarea>
                <button type="submit">Close Careers item</button>
            </form>
        @elseif($careersItem?->closure_note)
            <p class="recorded-answer">Closure note: {{ $careersItem->closure_note }}</p>
        @endif
    </section>
</div>
@if($anchor)<div class="dashboard-grid"><section class="panel"><h2>Record an actual contact</h2><form method="post" action="{{ route('destinations.contact',$apprentice) }}">@csrf<input type="hidden" name="request_token" value="{{ $contactToken }}"><input type="hidden" name="outcome_version" value="{{ $outcome->version }}"><label for="contact-date">Actual contact / attempt date</label><input id="contact-date" name="contacted_on" type="date" min="{{ $anchor['end_date'] }}" max="{{ today()->toDateString() }}" required><label for="method">Method</label><select id="method" name="method">@foreach(\App\Support\LeaverDestinations::METHODS as $value)<option>{{ $value }}</option>@endforeach</select><label for="result">Contact result</label><select id="result" name="result">@foreach(\App\Support\LeaverDestinations::RESULTS as $value)<option>{{ $value }}</option>@endforeach</select><label for="next">Next follow-up date (required for No reply)</label><input id="next" name="next_followup_on" type="date" min="{{ today()->toDateString() }}"><label for="contact-ref">Contact source reference</label><input id="contact-ref" name="reference" maxlength="1000" required><label for="note">Minimal contact note (optional)</label><textarea id="note" name="note" maxlength="4000"></textarea><label><input type="checkbox" name="confirmed" value="1" required> I checked the actual contact date/result and next agreed follow-up.</label><button>Record contact only</button></form></section>
<section class="panel"><h2>Propose a sourced destination</h2><p>A contact attempt is not evidence of a destination. Keep Reported separate from Verified. A different administrator/CEO checks and applies this exact proposal.</p><form method="post" action="{{ route('destinations.propose',$apprentice) }}">@csrf<input type="hidden" name="request_token" value="{{ $proposalToken }}"><input type="hidden" name="outcome_version" value="{{ $outcome->version }}"><label for="destination">Destination category</label><select id="destination" name="destination">@foreach($choices['destination'] as $value)@if($value!=='Unknown')<option>{{ $value }}</option>@endif @endforeach</select><label for="basis">Evidence basis</label><select id="basis" name="basis"><option>Reported</option><option>Verified</option></select><label for="observed">Actual destination reference date</label><input id="observed" name="observed_on" type="date" min="{{ $anchor['end_date'] }}" max="{{ today()->toDateString() }}" required><label for="destination-ref">Evidence reference (check original source separately)</label><textarea id="destination-ref" name="reference" maxlength="1000" required></textarea><label><input type="checkbox" name="confirmed" value="1" required> I checked the category, actual reference date and reported/verified basis against the cited source.</label><button>Prepare destination proposal</button></form></section></div>
@else<p>A current sourced programme end on or after the known start date is required before recording contact or destination proposals. Ask an administrator to check the original outcome record.</p>@endif
@include('retention.milestones')
<section class="panel"><h2>Contact history</h2><p>Follow-up uses the latest actual dated, unvoided contact. A historical entry does not replace a later contact. Voiding retains the original history.</p>@forelse($contacts as $c)<article><h3>{{ $c->contacted_on->format('d M Y') }} · {{ $c->method }} · {{ $c->result }}</h3>@if($c->voided_at)<p>Voided {{ $c->voided_at }} · {{ $contactDetails[$c->id]['void_reason'] }}</p>@else<p>Next follow-up {{ $c->next_followup_on?->format('d M Y')??'Not set' }} · {{ \App\Support\LeaverDestinations::contactCurrent($c)?'Current programme source':'Programme source needs checking' }}</p>@endif
@php($detail=$contactDetails[$c->id])<p style="white-space:pre-wrap">{{ $detail['note']??'' }}</p><p>Source reference: {{ $detail['reference']??'Not recorded' }}</p>@if(!$c->voided_at)<details><summary>Correct this contact</summary><form method="post" action="{{ route('destinations.contact.void',$c) }}">@csrf<input type="hidden" name="version" value="{{ $c->version }}"><label for="void-{{ $c->id }}">Correction reason</label><textarea id="void-{{ $c->id }}" name="reason" maxlength="1000" required></textarea><label><input type="checkbox" name="confirmed" value="1" required> Void this incorrect contact; keep its history.</label><button>Void contact</button></form></details>@endif</article>@empty<p>No contacts recorded in this workflow.</p>@endforelse{{ $contacts->withQueryString()->links() }}</section>
<section class="panel"><h2>Destination proposals</h2>@forelse($proposals as $x)<p><a href="{{ route('destinations.proposal',$x) }}">{{ $x->state }} destination proposal</a> · {{ $x->created_at->format('d M Y H:i') }}</p>@empty<p>No proposals recorded.</p>@endforelse{{ $proposals->withQueryString()->links() }}</section>
<section class="panel" data-careers-resources>
    <h2>Local and national careers resources</h2>
    <div class="dashboard-grid">
        <div>
            <h3>Local resources (Doncaster &amp; South Yorkshire)</h3>
            <ul>
                @foreach($localResources ?? [] as $res)
                    <li><a href="{{ $res['url'] }}" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">{{ $res['title'] }}</a> — {{ $res['description'] }} @if(!empty($res['phone'])) ({{ $res['phone'] }}) @endif</li>
                @endforeach
            </ul>
        </div>
        <div>
            <h3>National resources</h3>
            <ul>
                @foreach($nationalResources ?? [] as $res)
                    <li><a href="{{ $res['url'] }}" target="_blank" rel="noopener noreferrer" referrerpolicy="no-referrer">{{ $res['title'] }}</a> — {{ $res['description'] }}</li>
                @endforeach
            </ul>
        </div>
    </div>
</section>
@endsection
