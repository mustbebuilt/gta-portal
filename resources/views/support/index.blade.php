@extends('layout')
@php
    $isRetention = ($registerArea ?? null) === 'retention';
    $areaLabel = \App\Support\SupportRegisterArea::label($registerArea ?? null);
    $planLabel = \App\Support\SupportRegisterArea::planLabel($registerArea ?? null);
    $headerRol = $isRetention ? ($rolHistory ?? collect())->first() : null;
@endphp
@section('title', $isRetention ? 'Apprentice retention record' : 'Apprentice support record')
@section('content')
<header class="page-heading">
    <div><p class="eyebrow">{{ $areaLabel }}</p><h1 class="rol-name-line"><span>{{ $apprentice->first_name }} {{ $apprentice->last_name }}</span>@if($headerRol && $headerRol->assessed && ($headerRol->score ?? 0) >= 30)<span class="rol-badge" data-rol-badge="{{ $headerRol->score }}" aria-label="Risk of Leaving, {{ $headerRol->score }}%">RoL {{ $headerRol->score }}%</span>@endif</h1>
    <p>{{ $apprentice->groupLabel() ?? 'Group not assigned' }} · {{ $apprentice->reference }}</p></div>
    <div class="toolbar">
        @if($team)
            @if(($canSupport ?? false) && !$isRetention)<a class="button" href="{{ route('support.private-messages.index', $apprentice) }}">Confidential contact</a>@endif
            @if($canSupport ?? true)<a class="button" href="{{ route('support.index', [$apprentice, 'register' => 'support']) }}" @if(($registerArea ?? null) === 'support') aria-current="page" @endif>Support Plan view</a>@endif
            @if($canRetention ?? true)<a class="button" href="{{ route('support.index', [$apprentice, 'register' => 'retention']) }}" @if($isRetention) aria-current="page" @endif>Retention Action Plan view</a>@endif
            <a class="button" href="{{ route('support.worklist', ($registerArea ?? null) ? ['register' => $registerArea] : []) }}">Back to {{ $areaLabel }}</a>
        @elseif(auth()->user()->can('view',$apprentice))
            <a class="button" href="{{ route('apprentices.show',$apprentice) }}">Apprentice profile</a>
        @endif
    </div>
</header>
@include('learning.errors')
@if($team)
@php
    $currentPlan = $plans->where('status', '!=', 'Closed')->sortByDesc('id')->first();
    $planConcerns = $concerns->filter(fn ($concern) => $concern->code && !in_array($concern->code, ['IM18', 'IM19', 'IM27', 'IM28', 'IM32', 'IM33'], true));
    $oldForm = (string) old('_support_form');
    $openActionArea = request()->query('area') === 'actions' || session('support_record_area') === 'actions'
        || request()->filled('target_marker')
        || $oldForm === route('support-register71.add-action')
        || preg_match('~/(?:complete-action|follow-up)$|/support-register/actions/[^/]+/complete$~', $oldForm);
    $openMarkerArea = !$openActionArea && $errors->any();
@endphp

@if(($unassignedIm40Concerns ?? collect())->isNotEmpty())
<section class="panel" id="historical-im40-review">
    <h2>Historical IM40 (Other) needing register assignment</h2>
    <p class="muted">Confirm whether this IM40 record belongs to the Support Register or Retention Register.</p>
    @foreach($unassignedIm40Concerns as $im40)
        <article class="work-row">
            <div><p>IM40 · {{ $im40->other_code ?: 'Other marker' }}</p></div>
            @if($lead)
                <form method="post" action="{{ route('support.assign-register', $im40) }}" class="toolbar">
                    @csrf
                    <select name="register_area" required>
                        <option value="">Choose register</option>
                        <option value="support">Support Register</option>
                        <option value="retention">Retention Register</option>
                    </select>
                    <button>Assign register</button>
                </form>
            @endif
        </article>
    @endforeach
</section>
@endif

@if(!$isRetention)
    @include('support.record-progress')
@endif

<details class="panel support-area-tile" name="support-record-area" data-reveal-on-link @if($openMarkerArea || $isRetention) open @endif>
<summary>{{ $isRetention ? 'Retention markers and reasons' : 'Markers and reasons' }}</summary>
<div class="support-area-content">
@include('support.marker-reviews', ['headingInTile' => true])
@if(!$isRetention)
<section class="panel" id="support-markers"><h2>Inclusion markers</h2><a class="button" href="{{ route('surveys.index',$apprentice) }}">Wellbeing survey follow-up</a>@if(array_diff($markers,['IM18','IM19','IM27','IM28','IM32','IM33']))<p><strong>Apprentice Support Plan required.</strong> A selected marker is not an approved plan.</p>@else<p>No marker currently requires a support plan.</p>@endif
@if($lead)<details><summary>Add or change markers (select all that apply)</summary><form method="post" action="{{ route('support.markers',$apprentice) }}">@csrf<input type="hidden" name="version" value="{{ $apprentice->version }}">@foreach(['Learning difficulty or disability'=>range(1,19),'Circumstances'=>range(20,28),'Provision and funding'=>range(29,33),'Retention'=>range(34,40)] as $group=>$numbers)<details><summary>{{ $group }}</summary>@foreach($numbers as $number)@php $code = 'IM'.$number; @endphp<label class="check"><input type="checkbox" name="codes[]" value="{{ $code }}" @checked(in_array($code,$markers,true))>{{ $code }} · {{ $codes[$code] }}</label>@endforeach</details>@endforeach<label for="markers-im40-area">IM40 (Other) register (required if IM40 is selected)</label><select id="markers-im40-area" name="register_area"><option value="">Choose register (required for IM40)</option><option value="support" @selected(old('register_area') === 'support')>Support Register</option><option value="retention" @selected(old('register_area') === 'retention')>Retention Register</option></select><label class="check"><input type="checkbox" name="confirmed" value="1" required>I checked these selections. Prefer not to say and Not provided do not, by themselves, trigger an ASP.</label><label for="marker-reason">Reason or source for marker changes (optional)</label><textarea id="marker-reason" name="marker_reason" maxlength="2000">{{ old('marker_reason') }}</textarea><button>Save markers</button></form></details>@endif</section>
<details class="panel"><summary>Marker change history</summary><p>Recorded portal changes only.</p>@forelse($markerHistory as $event)<article class="work-row"><div><h3>{{ $event->created_at }} · {{ str_replace('_',' ',$event->source) }}</h3><p>Before: {{ implode(', ',json_decode($event->before_codes,true))?:'None recorded' }}</p><p>After: {{ implode(', ',json_decode($event->after_codes,true))?:'None recorded' }}</p>@if($event->reason)<p>{{ $event->reason }}</p>@endif<p>Staff account {{ $event->actor_id }}</p></div></article>@empty<p>No marker changes recorded in this history.</p>@endforelse</details>
<details id="support-concerns" data-reveal-on-link @if(old('initial_note') !== null || $errors->has('initial_note')) open @endif>
<summary>Concerns and teaching instructions</summary>
@endif
@endif

@if(!$team || !$isRetention)
<section class="panel" id="support-new-concern"><h2>Raise a concern</h2><p>Prefilled apprentice context. Submitting assigns no marker automatically and prevents duplicate submissions on retry.</p>
<dl class="details-grid">
    <div><dt>Apprentice</dt><dd>{{ $apprentice->first_name }} {{ $apprentice->last_name }} ({{ $apprentice->reference }})</dd></div>
    <div><dt>Employer</dt><dd>{{ $apprentice->employerLabel() ?? 'Not recorded' }}</dd></div>
    <div><dt>Main tutor</dt><dd>{{ $apprentice->tutor?->name ?? 'Not assigned' }}</dd></div>
    <div><dt>Programme</dt><dd>{{ $apprentice->programmeLabel() ?? 'Programme not recorded' }}</dd></div>
    @if($fromSession ?? null)
        <div><dt>Session register</dt><dd>{{ $fromSession->name }} ({{ $fromSession->session_date?->format('d M Y') }})</dd></div>
    @endif
</dl>
<form method="post" action="{{ route('support.raise',$apprentice) }}">@csrf
<input type="hidden" name="request_token" value="{{ old('request_token', (string) \Illuminate\Support\Str::uuid()) }}">
@if($fromSession ?? null)<input type="hidden" name="training_session_id" value="{{ $fromSession->id }}">@endif
<div class="form-grid">
    <div>
        <label for="referral-type">Concern type</label>
        <select id="referral-type" name="referral_type">
            <option value="">Choose type (optional)</option>
            @foreach(($referralTypes ?? \App\Http\Controllers\SupportController::REFERRAL_TYPES) as $rKey => $rLabel)
                <option value="{{ $rKey }}" @selected(old('referral_type') === $rKey)>{{ $rLabel }}</option>
            @endforeach
        </select>
    </div>
    <div>
        <label for="referral-urgency">Urgency</label>
        <select id="referral-urgency" name="urgency">
            @foreach(($urgencyLevels ?? \App\Http\Controllers\SupportController::URGENCY_LEVELS) as $uKey => $uLabel)
                <option value="{{ $uKey }}" @selected(old('urgency', 'standard') === $uKey)>{{ $uLabel }}</option>
            @endforeach
        </select>
    </div>
</div>
<label for="initial-note">Description of concern</label><textarea id="initial-note" name="initial_note" required>{{ old('initial_note') }}</textarea>
<label for="action-taken">Immediate action already taken (optional)</label><textarea id="action-taken" name="action_taken" maxlength="4000">{{ old('action_taken') }}</textarea>
<div class="form-actions"><button class="primary">Raise concern</button></div></form></section>
@forelse($concerns as $c)<section class="panel" id="concern-{{ $c->id }}"><header class="page-heading"><div><h2>Concern {{ $c->id }} · {{ $c->status }}</h2><p>Raised {{ $c->created_at->format('d M Y') }} @if($c->referral_type) · {{ $referralTypes[$c->referral_type] ?? $c->referral_type }} @endif @if($c->urgency) · {{ ucfirst($c->urgency) }} urgency @endif</p></div><span class="status {{ $c->status!=='Closed'&&$c->action_due?->lt(today())?'red':'neutral' }}">{{ $c->status!=='Closed'&&$c->action_due?->lt(today())?'Overdue action':($c->acknowledged_at?'Acknowledged':'Awaiting acknowledgement') }}</span></header><p class="recorded-answer">{{ $c->initial_note }}</p>@if(filled($c->action_taken))<p><strong>Initial action taken:</strong> {{ $c->action_taken }}</p>@endif
@if($team)<dl class="details-grid"><div><dt>Marker</dt><dd>{{ $c->code?($c->code.' · '.($codes[$c->code] ?? 'Check marker code')):'Not classified' }}</dd></div><div><dt>Owner</dt><dd>{{ $c->owner?->name??'Not assigned' }}</dd></div><div><dt>Next action</dt><dd>{{ $c->next_action??'Not recorded' }}</dd></div><div><dt>Due</dt><dd>{{ $c->action_due?->format('d M Y')??'Not set' }}</dd></div></dl>
@if($lead && $c->status!=='Closed')<details @if(!$c->code)open @endif><summary>Select marker, owner and next action</summary><form method="post" action="{{ route('support.classify',$c) }}">@csrf<input type="hidden" name="version" value="{{ $c->version }}"><div class="form-grid"><div><label for="code-{{ $c->id }}">Relevant marker</label><select id="code-{{ $c->id }}" name="code" required><option value="">Choose</option>@foreach($codes as $code=>$label)<option value="{{ $code }}" @selected($c->code===$code)>{{ $code }} · {{ $label }}</option>@endforeach</select></div><div><label for="other-{{ $c->id }}">Describe Other (IM40 only)</label><input id="other-{{ $c->id }}" name="other_code" value="{{ $c->other_code }}"></div><div><label for="area-{{ $c->id }}">Register for IM40 (Other)</label><select id="area-{{ $c->id }}" name="register_area"><option value="">Automatic (required for IM40)</option><option value="support" @selected($c->register_area === 'support')>Support Register</option><option value="retention" @selected($c->register_area === 'retention')>Retention Register</option></select></div><div><label for="owner-{{ $c->id }}">Concern owner</label><select id="owner-{{ $c->id }}" name="owner_id" required><option value="">Choose</option>@foreach($owners as $owner)<option value="{{ $owner->id }}" @selected($c->owner_id===$owner->id)>{{ $owner->name }}</option>@endforeach</select></div><div><label for="due-{{ $c->id }}">Next action due</label><input id="due-{{ $c->id }}" name="action_due" type="date" value="{{ $c->action_due?->format('Y-m-d') }}" required></div><div><label for="review-{{ $c->id }}">Next weekly team follow-up</label><input id="review-{{ $c->id }}" name="next_review" type="date" value="{{ $c->next_review?->format('Y-m-d') }}" required></div><div class="full"><label for="next-{{ $c->id }}">Next action</label><textarea id="next-{{ $c->id }}" name="next_action" required>{{ $c->next_action }}</textarea></div></div><button>Save concern details</button></form></details>@endif
@if($c->status!=='Closed' && $c->acknowledged_at)<details><summary>Record weekly follow-up and target</summary><form method="post" action="{{ route('support.followup',$c) }}">@csrf<input type="hidden" name="version" value="{{ $c->version }}"><div class="form-grid"><div><label for="follow-date-{{ $c->id }}">Actual discussion date</label><input id="follow-date-{{ $c->id }}" name="date" type="date" max="{{ today()->toDateString() }}" required></div><div><label for="follow-outcome-{{ $c->id }}">Progress since last follow-up</label><select id="follow-outcome-{{ $c->id }}" name="outcome" required><option value="">Choose</option>@foreach(['Progress made','More support needed','No progress yet','Target completed'] as $v)<option>{{ $v }}</option>@endforeach</select></div>@foreach(['note'=>'What has changed? Include a practical example and the apprentice’s view','target'=>'Next agreed action: what needs to happen','measure'=>'How will we know the support or action is working?','owner'=>'Named person responsible'] as $key=>$label)<div class="full"><label for="follow-{{ $key }}-{{ $c->id }}">{{ $label }}</label><textarea id="follow-{{ $key }}-{{ $c->id }}" name="{{ $key }}" required></textarea></div>@endforeach<div><label for="follow-due-{{ $c->id }}">Agreed action deadline</label><input id="follow-due-{{ $c->id }}" name="due_date" type="date" required></div><div><label for="follow-review-{{ $c->id }}">Next weekly follow-up date</label><input id="follow-review-{{ $c->id }}" name="next_review" type="date" required></div></div><label class="check"><input name="agreed" value="1" type="checkbox" required>The target, completion check, support and deadline are agreed and realistic.</label><button>Save follow-up</button></form></details>@endif
<details><summary>Follow-up history</summary>@forelse($c->followups??[] as $f)<article class="work-row"><div><strong>{{ $f['date'] }} · {{ $f['outcome'] }}</strong><p>{{ $f['note'] }}</p><p>Target: {{ $f['target'] }} · {{ $f['owner'] }} · Due {{ $f['due_date'] }}</p><p>Completion check: {{ $f['measure'] }}</p></div></article>@empty<p>No follow-up recorded.</p>@endforelse</details>
@if($c->status==='Closed')<p><strong>Closure outcome:</strong> {{ $c->outcome }}</p>@elseif($lead)<details><summary>Close concern</summary><form method="post" action="{{ route('support.close',$c) }}">@csrf<input type="hidden" name="version" value="{{ $c->version }}"><label for="close-{{ $c->id }}">Why support is closing and what should continue afterwards</label><p class="muted">Include the outcome and any continuing support, owner and date.</p><textarea id="close-{{ $c->id }}" name="outcome" required></textarea><button>Close concern</button></form></details>@endif
@else<p><strong>Permitted referral status &amp; next step:</strong> {{ $c->referrer_status_note ?: ($c->status === 'Closed' ? 'Closed — resolved by Support & Retention team.' : ($c->acknowledged_at ? 'In progress — assigned to Support & Retention team.' : 'Awaiting acknowledgement — queued for Support & Retention review.')) }}</p><p class="muted">Private inclusion-team markers, case notes, and Support Plans are not shown here.</p>@endif</section>
@empty<section class="panel"><h2>No concerns visible in this scope</h2></section>@endforelse
@if($team)<section class="panel"><h2>Teaching instructions</h2><p>Approved instructions go to named linked tutors; private notes stay restricted.</p>
@forelse($instructions as $i)<article class="staff-entry"><h3>Instruction {{ $i->id }} · Draft revision {{ $i->draft_revision }}</h3><p class="recorded-answer">{{ $i->draft_text }}</p><p><strong>Private note:</strong> {{ $i->private_note??'None recorded' }}</p><p>{{ $i->hasUnreleasedDraft()?'Draft awaits approval':'Draft version already approved' }}</p>
@if($i->currentRelease())<details><summary>Currently approved tutor copy</summary><p class="recorded-answer">{{ $i->release['text'] }}</p><p>Published version {{ $i->release['version'] }} · {{ $i->release['approved_at'] }}</p>@foreach($i->release['recipient_ids'] as $recipientId)<p>Recipient {{ $recipientId }} · {{ isset(($i->acknowledgements??[])[(string)$recipientId])?'Read acknowledged':'Not yet read' }}</p>@endforeach</details>@elseif($i->release)<p>No current tutor copy: withdrawn {{ $i->release['withdrawn_at'] }}.</p>@endif
@if($instructionWriter)<details><summary>Amend instruction draft</summary>@include('support.instruction-form',['instruction'=>$i])</details>@endif
@if($i->hasUnreleasedDraft() && $instructionApprover)<form method="post" action="{{ route('support.release',$i) }}">@csrf<input type="hidden" name="version" value="{{ $i->version }}"><label class="check"><input name="confirmed" value="1" type="checkbox" required>I checked the exact current draft and named recipients.</label><button>Approve this draft</button></form>@endif
@if($i->currentRelease() && $instructionApprover)<details><summary>Withdraw approved tutor copy</summary><form method="post" action="{{ route('support.instruction.withdraw',$i) }}">@csrf<input type="hidden" name="version" value="{{ $i->version }}"><input type="hidden" name="release_version" value="{{ $i->release['version'] }}"><label for="withdraw-{{ $i->id }}">Reason for withdrawal</label><textarea id="withdraw-{{ $i->id }}" name="reason" required></textarea><button>Withdraw approved copy</button></form></details>@endif
<details><summary>Restricted amendment history</summary>@forelse($i->history??[] as $h)<p>{{ $h['event'] }} · {{ $h['at'] }}</p>@empty<p>No amendments or withdrawal recorded.</p>@endforelse</details></article>@empty<p>No instruction drafted.</p>@endforelse
@if($instructionWriter)<details><summary>Draft a new instruction for tutors</summary>@include('support.instruction-form',['instruction'=>null])</details>@endif</section>
</details>
@endif
@endif

@if($team)
</div>
</details>

<details class="panel support-area-tile" name="support-record-area" data-reveal-on-link @if($openActionArea || $isRetention) open @endif>
<summary>{{ $isRetention ? 'Retention Action Plan' : 'Actions' }}</summary>
<div class="support-area-content">
@include('support.workspace-actions', ['planTitle' => $isRetention ? 'Retention Action Plan' : 'Action plan'])
@if(!$isRetention && ($progress['otherActions'] ?? null) !== null)
    @include('support.other-actions', ['otherActions' => $progress['otherActions']])
@endif
</div>
</details>

@if($isRetention)
@php
    $latestRol = ($rolHistory ?? collect())->first();
    $openRolAction = ($rolActions ?? collect())->firstWhere('status', 'open');
@endphp
<section class="panel" id="rol-score-panel">
    <header class="page-heading">
        <div>
            <h2>Risk of Leaving (RoL) score</h2>
            <p class="muted">Weekly score calculated from Retention Insights signals. Safeguarding and private Support notes are excluded.</p>
        </div>
        <a class="button" href="{{ route('rol.index') }}">RoL rules &amp; comparison</a>
    </header>
    <p><strong>RoL score: {{ ($retentionSignals['movement']['label'] ?? null) ?: ($latestRol ? $latestRol->displayLabel() : 'Not yet assessed') }}</strong>
        @if($latestRol)
            · Rule version {{ $latestRol->rule_version_code }} · Calculated {{ $latestRol->calculated_at?->timezone('Europe/London')->format('j M Y H:i') }} UK
        @endif
    </p>
    @if(!empty($retentionSignals['otj_gap_alert']))
        <p class="status amber">Separate OTJ gap alert: {{ number_format($retentionSignals['otj_shortfall_pct'], 2) }}% behind planned hours (&ge; 10% threshold, separate from RoL weighting and BRAG).</p>
    @elseif(isset($retentionSignals['otj_shortfall_pct']))
        <p class="muted">OTJ gap check: {{ number_format($retentionSignals['otj_shortfall_pct'], 2) }}% shortfall (below 10% trigger).</p>
    @endif
    @if(!empty($retentionSignals['flags']))
        <p><strong>Active follow-up signals (next step: {{ $retentionSignals['next_step'] }}):</strong></p>
        <ul>
            @foreach($retentionSignals['flags'] as $sigFlag)
                <li>{{ $sigFlag['label'] }}</li>
            @endforeach
        </ul>
        <details>
            <summary>Link or reuse Retention follow-up action</summary>
            <form method="post" action="{{ route('support.retention-interventions.sync', $apprentice) }}">
                @csrf
                <label>Issue signal
                    <select name="issue_key" required>
                        @foreach($retentionSignals['flags'] as $sigFlag)
                            <option value="{{ $sigFlag['issue_key'] }}">{{ $sigFlag['label'] }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Action summary (reuses existing open action for same issue) <input name="summary" required maxlength="2000" value="{{ $retentionSignals['next_step'] }}"></label>
                <div class="form-grid">
                    <label>Owner <select name="owner_id" required>@foreach($owners as $owner)<option value="{{ $owner->id }}">{{ $owner->name }}</option>@endforeach</select></label>
                    <label>Due date <input type="date" name="due_date" value="{{ today()->addDays(7)->toDateString() }}" required></label>
                </div>
                <button class="primary">Save / link Retention action</button>
            </form>
        </details>
    @endif
    @if($latestRol && !empty($latestRol->reasons))
        <ul>
            @foreach($latestRol->reasons as $reason)
                <li>{{ $reason }}</li>
            @endforeach
        </ul>
    @elseif($latestRol && $latestRol->assessed)
        <p class="muted">Sufficient evidence recorded; none of the scored risk factors currently apply.</p>
    @elseif($latestRol && !empty($latestRol->missing_inputs))
        <p class="muted">Not yet assessed — missing inputs: {{ implode('; ', $latestRol->missing_inputs) }}</p>
    @endif

    @if($openRolAction)
        <div class="support-item" id="rol-open-action">
            <p><strong>Open automatic Retention review</strong> · Priority: {{ ucfirst($openRolAction->priority) }}</p>
            <p>{{ $openRolAction->trigger_reason }}</p>
            <p class="muted">Opened {{ $openRolAction->opened_at?->timezone('Europe/London')->format('j M Y H:i') }} UK</p>
            <details>
                <summary>Close automatic Retention review</summary>
                <form method="post" action="{{ route('rol.actions.close', $openRolAction) }}">
                    @csrf
                    <input type="hidden" name="version" value="{{ $openRolAction->version }}">
                    <label>Review outcome and closure note
                        <textarea name="closure_note" required maxlength="2000"></textarea>
                    </label>
                    <button class="primary">Close review action</button>
                </form>
            </details>
        </div>
    @endif

    @if(($rolHistory ?? collect())->isNotEmpty())
        <details>
            <summary>RoL score history ({{ $rolHistory->count() }})</summary>
            @foreach($rolHistory as $snap)
                <article class="work-row">
                    <div>
                        <strong>{{ $snap->calculated_at?->timezone('Europe/London')->format('j M Y H:i') }} UK · {{ $snap->displayLabel() }}</strong>
                        <p class="muted">Version {{ $snap->rule_version_code }} · Period {{ $snap->source_period_start?->format('Y-m-d') }} to {{ $snap->source_period_end?->format('Y-m-d') }}</p>
                        @if(!empty($snap->reasons))
                            <p>{{ implode(' · ', $snap->reasons) }}</p>
                        @endif
                    </div>
                </article>
            @endforeach
        </details>
    @endif
</section>

<section class="panel" id="request-support">
    <h2>Request support</h2>
    <p class="muted">Refer this apprentice to the Support Register team for review. Support Plan details, case notes, and safeguarding information remain restricted to authorised Support staff.</p>
    <form method="post" action="{{ route('support.referrals.store', $apprentice) }}">
        @csrf
        <input type="hidden" name="request_token" value="{{ old('request_token', (string) \Illuminate\Support\Str::uuid()) }}">
        <dl class="details-grid">
            <div><dt>Apprentice</dt><dd>{{ $apprentice->first_name }} {{ $apprentice->last_name }} ({{ $apprentice->reference }})</dd></div>
            <div><dt>Referring staff</dt><dd>{{ auth()->user()->name }}</dd></div>
        </dl>
        <label for="referral-reason">Short reason for support referral
            <textarea id="referral-reason" name="reason" rows="3" maxlength="2000" required>{{ old('reason') }}</textarea>
        </label>
        <div class="form-actions"><button class="primary">Submit support referral</button></div>
    </form>
</section>

<section class="panel" id="retention-referral-status">
    <h2>Support referral status</h2>
    @forelse(($retentionReferrals ?? collect()) as $ref)
        <article class="work-row">
            <div>
                <h3>{{ $ref['status_label'] }}</h3>
                <p class="muted">Referred by {{ $ref['referred_by_name'] }} on {{ $ref['referred_at'] }}@if($ref['reviewed_at']) · Reviewed {{ $ref['reviewed_at'] }}@endif</p>
                <p><strong>Reason:</strong> {{ $ref['reason'] }}</p>
                <p><strong>Outcome:</strong> {{ $ref['outcome_summary'] }}</p>
            </div>
        </article>
    @empty
        <p class="muted">No support referrals submitted for this apprentice.</p>
    @endforelse
</section>
@else
<details class="panel support-area-tile" name="support-record-area" data-reveal-on-link>
<summary>Support plan</summary>
<div class="support-area-content">
<section class="panel" id="support-plan-list"><header class="page-heading"><h2>Apprentice Support Plans</h2>@if($currentPlan)<a class="button primary" href="{{ route('support.plan',[$apprentice,$currentPlan]) }}">Continue current support plan</a>@elseif($planConcerns->isNotEmpty())<a class="button primary" href="{{ route('support.plan.new',$apprentice) }}">Create support-plan draft</a>@else<a class="button" href="#support-new-concern">Record the support need first</a>@endif</header>@if(!$currentPlan && $planConcerns->isEmpty())<p>Before creating a plan, record a concern and ask the lead or administrator to classify it. If a concern is already shown below, classify that concern instead of raising another.</p>@endif
@forelse($plans as $plan)<article class="work-row"><div><h3>Support Plan {{ $plan->id }} · {{ $plan->status }}</h3><p>Next review: {{ $plan->nextReview()??'Not set' }}</p></div><a class="button" href="{{ route('support.plan',[$apprentice,$plan]) }}">Open plan</a></article>@empty<p>No plan recorded. Classify a concern before linking it to a plan.</p>@endforelse</section>
@include('support.quick-log')
</div>
</details>
@endif
@endif
@if(!empty($chronology))
<section class="panel" id="support-case-chronology">
    <h2>Ordered case chronology</h2>
    @if($team && !empty($caseGuidance['escalated']))
        <p class="status red">Escalation alert: {{ $caseGuidance['escalation_reason'] }}</p>
    @elseif($team && !empty($caseGuidance['improvement_prompt']))
        <p class="status green">{{ $caseGuidance['improvement_prompt']['message'] }}</p>
    @endif
    <ol>
        @foreach($chronology as $ev)
            <li><strong>{{ substr((string) $ev['at'], 0, 10) }}</strong> · {{ $ev['summary'] }}</li>
        @endforeach
    </ol>
</section>
@endif
<script src="{{ asset('assets/support-workspace.js') }}?v=3" defer></script>
@endsection
