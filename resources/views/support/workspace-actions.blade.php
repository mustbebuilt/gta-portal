<section class="panel" id="support-actions">
    <h2>{{ $planTitle ?? (($registerArea ?? null) === 'retention' ? 'Retention Action Plan' : 'Action plan') }}</h2>
    <p class="muted">{{ ($registerArea ?? null) === 'retention' ? 'Retention actions and targets for this apprentice.' : 'Support actions and targets for this apprentice.' }}</p>
    @php
        $actionForm = route('support-register71.add-action');
        $restoreAction = old('_support_form') === $actionForm;
        $targetMarkers = $concerns->where('status', '!=', 'Closed')->whereNotNull('code');
        $selectedMarker = $targetMarkers->firstWhere('id', $restoreAction ? old('support_concern_id') : request()->integer('target_marker'));
    @endphp
    <details @if($restoreAction || $selectedMarker) open @endif>
    <summary>Add a target</summary>
    <form method="post" action="{{ $actionForm }}">
        @csrf
        <input type="hidden" name="_support_form" value="{{ $actionForm }}">
        <input type="hidden" name="register_area" value="{{ $registerArea ?? 'support' }}">
        <input type="hidden" name="target_type" value="smart">
        <input type="hidden" name="apprentice_id" value="{{ $apprentice->id }}">
        <input type="hidden" name="request_uuid" value="{{ $restoreAction ? old('request_uuid') : \Illuminate\Support\Str::uuid() }}">
        @if($targetMarkers->isNotEmpty())
            <label>Marker <select name="support_concern_id">
                <option value="">No marker for this target</option>
                @foreach($targetMarkers as $marker)
                    <option value="{{ $marker->id }}" @selected($selectedMarker?->id === $marker->id)>{{ $marker->code }} · {{ $marker->other_code ?: ($codes[$marker->code] ?? 'Marker') }}@if($targetMarkers->where('code', $marker->code)->count() > 1) · {{ $marker->created_at->format('j M Y') }} (#{{ $marker->id }})@endif</option>
                @endforeach
            </select></label>
        @endif
        @include('shared.staff-template-picker', ['pickerLabel'=>'Choose a target or select Custom','family'=>'support_targets','fieldNames'=>['summary','measure'],'choiceName'=>'target_template','savedChoice'=>$restoreAction ? old('target_template') : null])
        <label>What needs to happen? <input name="summary" required maxlength="2000" value="{{ $restoreAction ? old('summary') : '' }}"></label>
        <label>How will we know it’s done? <input name="measure" required maxlength="1000" value="{{ $restoreAction ? old('measure') : '' }}"></label>
        <div class="form-grid">
            <label>Owner <select name="owner_id" required>
                <option value="">Choose owner</option>
                @foreach($owners as $owner)<option value="{{ $owner->id }}" @selected((int) ($restoreAction ? old('owner_id') : auth()->id()) === $owner->id)>{{ $owner->name }}</option>@endforeach
            </select></label>
            <label>Lead team <select name="lead_team">
                <option value="">Use marker responsibility, if known</option>
                @foreach(\App\Support\SupportRegister71::LEAD_TEAMS as $key => $label)
                    <option value="{{ $key }}" @selected($restoreAction && old('lead_team') === $key)>{{ $label }}</option>
                @endforeach
            </select></label>
            <label>Due date <input type="date" name="due_date" required value="{{ $restoreAction ? old('due_date') : '' }}"></label>
        </div>
        <button class="primary">Save target</button>
    </form>
    </details>
    @php($openActions = collect())
    @foreach($concerns->where('status','!=','Closed')->filter(fn ($marker) => filled($marker->next_action)) as $marker)
        @php($openActions->push(['title'=>$marker->next_action, 'marker'=>$marker->code, 'team'=>\App\Support\SupportRegister71::leadTeam($marker->code), 'owner'=>$marker->owner?->name, 'due'=>$marker->action_due?->toDateString(), 'route'=>route('support.complete-action',$marker), 'version'=>$marker->version]))
    @endforeach
    @foreach($sharedActions->where('state','Open') as $action)
        @php($code = $concerns->firstWhere('id', $action->support_concern_id)?->code)
        @php($openActions->push(['id'=>$action->id, 'title'=>$action->details['summary'] ?? 'Follow-up action', 'marker'=>$code, 'team'=>\App\Support\SupportRegister71::leadTeam($code, $action->details['lead_team'] ?? null), 'measure'=>$action->details['measure'] ?? null, 'owner'=>$action->owner?->name, 'due'=>$action->due_date->toDateString(), 'route'=>route('support-register71.complete-action',$action)]))
    @endforeach
    @foreach($plans->where('status','Active') as $plan)
        @foreach($plan->activities ?? [] as $activity)
            @if(!empty($activity['followup']) && empty($activity['followup']['completed_at']))
                @php($followup = $activity['followup'])
                @php($openActions->push(['title'=>$followup['note'], 'team'=>'Inclusion', 'owner'=>$followup['owner_name'], 'due'=>$followup['due'], 'route'=>route('support.activity.followup',[$plan,$activity['id']]), 'version'=>$plan->version]))
            @endif
        @endforeach
    @endforeach
    @forelse($openActions->sortBy(fn ($action) => $action['due'] ?? '9999-12-31') as $action)
        <div class="support-item" @isset($action['id']) id="support-action-{{ $action['id'] }}" @endisset>
            <p><strong>{{ $action['title'] }}</strong>
                @if($action['due'] && $action['due'] < today()->toDateString()) <span class="status red">Overdue</span> @endif
            </p>
            @if(!empty($action['marker'])) <p>Marker {{ $action['marker'] }}</p> @endif
            @if(filled($action['measure'] ?? null)) <p>{{ $action['measure'] }}</p> @endif
            <p class="muted">{{ $action['team'] ?? 'Lead team to confirm' }} · {{ $action['owner'] ?? 'Owner to assign' }} · {{ $action['due'] ? 'Due '.$action['due'] : 'Due date to set' }}</p>
            <details @if(old('_support_form') === $action['route']) open @endif><summary>Review action</summary>
                <form method="post" action="{{ $action['route'] }}">
                    @csrf
                    <input type="hidden" name="_support_form" value="{{ $action['route'] }}">
                    @isset($action['version'])<input type="hidden" name="version" value="{{ old('_support_form') === $action['route'] ? old('version') : $action['version'] }}">@endisset
                    <label>Outcome <textarea name="outcome" required maxlength="1000">{{ old('_support_form') === $action['route'] ? old('outcome') : '' }}</textarea></label>
                    <label>Impact rating (recorded separately; does not auto-close concern)
                        <select name="impact_rating">
                            <option value="">Assess impact later</option>
                            @foreach(\App\Support\SupportReviewLimits::IMPACT_RATINGS as $impKey => $impLabel)
                                <option value="{{ $impKey }}">{{ $impLabel }}</option>
                            @endforeach
                        </select>
                    </label>
                    <button class="primary">Save outcome</button>
                </form>
            </details>
        </div>
    @empty
        <p>No open actions.</p>
    @endforelse
    <details><summary>Support history</summary>
        @foreach($concerns as $marker)
            @foreach(collect($marker->history ?? [])->where('event','marker_action_completed') as $event)
                <p><strong>{{ $event['before']['next_action'] ?? 'Marker action' }}</strong> · {{ $event['outcome'] }}</p>
            @endforeach
        @endforeach
        @foreach($sharedActions->where('state','Completed') as $action)
            @php($impKey = $action->details['impact_rating'] ?? null)
            @php($impLabel = $impKey ? (\App\Support\SupportReviewLimits::IMPACT_RATINGS[$impKey] ?? $impKey) : 'Not yet rated')
            <article class="work-row">
                <div>
                    <p><strong>{{ $action->details['summary'] ?? 'Follow-up action' }}</strong> · {{ \App\Support\SupportRegister71::leadTeam($concerns->firstWhere('id', $action->support_concern_id)?->code, $action->details['lead_team'] ?? null) ?? 'Lead team unrecorded' }} · {{ $action->owner?->name ?? 'Former staff member' }} · {{ $action->completed_at?->format('j M Y') }} · {{ $action->details['outcome'] ?? 'Completed' }} · <strong>Impact: {{ $impLabel }}</strong></p>
                    <details>
                        <summary>Record or update impact rating</summary>
                        <form method="post" action="{{ route('support-register71.action-impact', $action) }}">
                            @csrf
                            <label>Impact rating
                                <select name="impact_rating" required>
                                    @foreach(\App\Support\SupportReviewLimits::IMPACT_RATINGS as $rKey => $rLabel)
                                        <option value="{{ $rKey }}" @selected($impKey === $rKey)>{{ $rLabel }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label>Impact observation (optional) <input type="text" name="impact_note" maxlength="1000" value="{{ $action->details['impact_note'] ?? '' }}"></label>
                            <button>Save impact rating</button>
                        </form>
                    </details>
                </div>
            </article>
        @endforeach
        @foreach($plans as $plan)
            @foreach($plan->activities ?? [] as $activity)
                @if(!empty($activity['followup']['completed_at']))
                    <p><strong>{{ $activity['followup']['note'] }}</strong> · {{ $activity['followup']['outcome'] }}</p>
                @endif
            @endforeach
        @endforeach
    </details>
</section>
