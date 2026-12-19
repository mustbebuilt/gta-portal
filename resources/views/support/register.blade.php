@extends('layout')
@php
    $registerTitle = \App\Support\SupportRegisterArea::label($registerArea ?? null);
    $planLabel = \App\Support\SupportRegisterArea::planLabel($registerArea ?? null);
@endphp
@section('title', $registerTitle)
@section('content')
<header class="page-heading">
    <div>
        <p class="eyebrow">Support and Retention Registers</p>
        <h1>{{ $registerTitle }}</h1>
    </div>
    <div class="toolbar">
        @if($canSupport ?? true)<a class="button" href="{{ route('support.worklist', ['register' => 'support', 'view' => $view]) }}" @if(($registerArea ?? null) === 'support') aria-current="page" @endif>Support Register</a>@endif
        @if($canRetention ?? true)<a class="button" href="{{ route('support.worklist', ['register' => 'retention', 'view' => $view]) }}" @if(($registerArea ?? null) === 'retention') aria-current="page" @endif>Retention Register</a>@endif
        @if($canRetention ?? true)<a class="button" href="{{ route('rol.index', ['return' => request()->fullUrl()]) }}">Risk of Leaving</a>@endif
        @if($canRetention ?? true)<a href="{{ route('weekly-retention.index') }}">Weekly early warnings</a>@endif
        <a href="{{ route('support.meeting.minutes') }}">Weekly meeting minutes</a>
        @if($canSupport ?? true)<a href="{{ route('support.report', \Illuminate\Support\Arr::only($meetingFilters, ['group', 'tutor', 'by'])) }}">Support and Retention report</a>@endif
    </div>
</header>
@include('learning.errors')

@if(($unassignedIm40Concerns ?? collect())->isNotEmpty())
<section class="panel" id="historical-im40-review">
    <h2>Historical IM40 (Other) records needing register confirmation</h2>
    <p class="muted">These existing IM40 records do not yet have a recorded Support or Retention register assignment. They remain visible here so nothing is dropped or guessed from private notes.</p>
    @foreach($unassignedIm40Concerns as $im40)
        <article class="work-row">
            <div>
                <h3>{{ $im40->apprentice?->first_name }} {{ $im40->apprentice?->last_name }} · {{ $im40->apprentice?->reference }}</h3>
                <p>IM40 · {{ $im40->other_code ?: 'Other marker' }}</p>
            </div>
            @if($lead ?? false)
                <form method="post" action="{{ route('support.assign-register', $im40) }}" class="toolbar">
                    @csrf
                    <label>Assign register
                        <select name="register_area" required>
                            <option value="">Choose register</option>
                            <option value="support">Support Register</option>
                            <option value="retention">Retention Register</option>
                        </select>
                    </label>
                    <button>Save assignment</button>
                </form>
            @endif
        </article>
    @endforeach
</section>
@endif

@if(($registerArea ?? null) !== 'retention' && ($pendingReferrals ?? collect())->isNotEmpty())
<section class="panel" id="referrals-to-review">
    <h2>Referrals to review · {{ $pendingReferrals->count() }}</h2>
    <p class="muted">Requests from Retention staff for Support team review.</p>
    @foreach($pendingReferrals as $ref)
        @php
            $ctx = $referralContext[$ref->apprentice_id] ?? ['existing_plan' => null, 'active_support_marker' => null];
            $existingPlan = $ctx['existing_plan'];
            $activeSupportMarker = $ctx['active_support_marker'];
        @endphp
        <article class="support-item" id="referral-{{ $ref->id }}">
            <h3>{{ $ref->apprentice?->first_name }} {{ $ref->apprentice?->last_name }} · {{ $ref->apprentice?->reference }}</h3>
            <p class="muted">Referred by {{ $ref->referrer?->name ?? 'Staff member' }} on {{ $ref->created_at?->format('j M Y') }}</p>
            <p><strong>Reason:</strong> {{ $ref->reason }}</p>
            @if($existingPlan)
                <p><strong>Existing Support Plan:</strong> Plan #{{ $existingPlan->id }} ({{ $existingPlan->status }}) · <a href="{{ route('support.plan', [$ref->apprentice, $existingPlan]) }}">Open existing Support Plan</a></p>
            @else
                <p class="muted">No open Support Plan recorded for this apprentice.</p>
            @endif
            @if($activeSupportMarker)
                <p><strong>Active Support marker:</strong> {{ $activeSupportMarker->code }} · {{ $codes[$activeSupportMarker->code] ?? 'Marker' }}</p>
            @else
                <p class="muted">No active Support marker yet. Select a Support marker below if opening a new Support Plan.</p>
            @endif
            <details @if(old('_referral_id') == $ref->id) open @endif>
                <summary>Review referral and record outcome</summary>
                <form method="post" action="{{ route('support.referrals.review', $ref) }}">
                    @csrf
                    <input type="hidden" name="_referral_id" value="{{ $ref->id }}">
                    <input type="hidden" name="version" value="{{ $ref->version }}">
                    @if($existingPlan)
                        <input type="hidden" name="support_plan_id" value="{{ $existingPlan->id }}">
                    @endif
                    <div class="form-grid">
                        <label>Outcome decision
                            <select name="decision" required>
                                <option value="">Choose outcome</option>
                                @if($existingPlan)
                                    <option value="link_existing" @selected(old('_referral_id') == $ref->id && old('decision') === 'link_existing')>Link to existing Support Plan (#{{ $existingPlan->id }})</option>
                                @endif
                                <option value="open_plan" @selected(old('_referral_id') == $ref->id && old('decision') === 'open_plan')>Accept and open Support Plan</option>
                                <option value="decline" @selected(old('_referral_id') == $ref->id && old('decision') === 'decline')>No Support Plan required</option>
                            </select>
                        </label>
                        <label>Add active Support marker (if needed for a new Support Plan)
                            <select name="marker_code">
                                <option value="">{{ $activeSupportMarker ? 'Keep existing Support marker ('.$activeSupportMarker->code.')' : 'Choose Support marker' }}</option>
                                @foreach(($supportMarkerOptions ?? []) as $mCode => $mLabel)
                                    <option value="{{ $mCode }}" @selected(old('_referral_id') == $ref->id && old('marker_code') === $mCode)>{{ $mCode }} · {{ $mLabel }}</option>
                                @endforeach
                            </select>
                        </label>
                        <label>Marker review frequency
                            <select name="marker_interval">
                                @foreach(\App\Support\SupportRegister71::INTERVALS as $iKey => $iLabel)
                                    <option value="{{ $iKey }}" @selected($iKey === 'monthly')>{{ $iLabel }}</option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                    <label>Marker note (optional; required if selecting IM40)
                        <input type="text" name="marker_note" maxlength="250" value="{{ old('_referral_id') == $ref->id ? old('marker_note') : '' }}">
                    </label>
                    <label>Outcome summary (shared with Retention staff at permitted summary level; do not include confidential Support Plan or safeguarding details)
                        <textarea name="outcome_note" required maxlength="2000">{{ old('_referral_id') == $ref->id ? old('outcome_note') : '' }}</textarea>
                    </label>
                    <button class="primary">Save referral outcome</button>
                </form>
            </details>
        </article>
    @endforeach
</section>
@endif

<details class="panel" id="add-apprentice-to-register" @if(old('_add_to_register')) open @endif>
    <summary>Add apprentice to {{ $registerTitle }}</summary>
    <p class="muted">Select an existing apprentice and add a marker valid for {{ $registerTitle }}. This never creates a second apprentice record.</p>
    <form method="post" action="{{ route('support-register71.add-marker') }}">
        @csrf
        <input type="hidden" name="_add_to_register" value="1">
        @if($registerArea ?? null)
            <input type="hidden" name="expected_area" value="{{ $registerArea }}">
            <input type="hidden" name="register_area" value="{{ $registerArea }}">
        @endif
        <div class="form-grid">
            <label>Existing apprentice
                <select name="apprentice_id" required>
                    <option value="">Choose apprentice</option>
                    @foreach(($registerApprentices ?? collect()) as $a)
                        <option value="{{ $a->id }}" @selected((int) old('apprentice_id') === $a->id)>{{ $a->last_name }}, {{ $a->first_name }} ({{ $a->reference }})</option>
                    @endforeach
                </select>
            </label>
            <label>Marker
                <select name="code" required>
                    <option value="">Choose marker</option>
                    @foreach(($registerCodes ?? $codes) as $code => $label)
                        <option value="{{ $code }}" @selected(old('code') === $code)>{{ $code }} · {{ $label }}</option>
                    @endforeach
                </select>
            </label>
            @if(!($registerArea ?? null))
                <label>Register for IM40 (Other)
                    <select name="register_area">
                        <option value="">Automatic (required for IM40)</option>
                        <option value="support" @selected(old('register_area') === 'support')>Support Register</option>
                        <option value="retention" @selected(old('register_area') === 'retention')>Retention Register</option>
                    </select>
                </label>
            @endif
            <label>Owner
                <select name="owner_id" required>
                    <option value="">Choose owner</option>
                    @foreach(($staffOwners ?? collect()) as $staff)
                        <option value="{{ $staff->id }}" @selected((int) old('owner_id', auth()->id()) === $staff->id)>{{ $staff->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>Review frequency
                <select name="interval_key" required>
                    @foreach(\App\Support\SupportRegister71::INTERVALS as $iKey => $iLabel)
                        <option value="{{ $iKey }}" @selected(old('interval_key', 'monthly') === $iKey)>{{ $iLabel }}</option>
                    @endforeach
                </select>
            </label>
        </div>
        <label>Reason (required for IM40 Other)
            <textarea name="note" rows="2" maxlength="2000">{{ old('note') }}</textarea>
        </label>
        <button class="primary">Add to {{ $registerTitle }}</button>
    </form>
</details>

@if($meetingRows->isNotEmpty())
    <p><a class="button primary" href="{{ route('support.worklist', [...$meetingFilters, 'meeting'=>$meetingRows->first()['person']->id]) }}">Start meeting · {{ $meetingRows->count() }} {{ \Illuminate\Support\Str::plural('apprentice', $meetingRows->count()) }}</a></p>
@endif
@if(isset($c2Counts))
<section class="panel" aria-label="C2 caseload dashboard summary">
    <div class="dashboard-grid">
        <p><a class="button" href="{{ route('support.worklist', [...$meetingFilters, 'view' => 'urgent']) }}">Urgent cases · {{ $c2Counts['urgent'] }}</a></p>
        <p><a class="button" href="{{ route('support.worklist', [...$meetingFilters, 'view' => 'overdue']) }}">Overdue reviews · {{ $c2Counts['overdue'] }}</a></p>
        <p><a class="button" href="{{ route('support.worklist', [...$meetingFilters, 'view' => 'due-this-week']) }}">Reviews this week · {{ $c2Counts['due-this-week'] }}</a></p>
        <p><a class="button" href="{{ route('support.worklist', [...$meetingFilters, 'view' => 'overdue-actions']) }}">Overdue actions · {{ $c2Counts['overdue-actions'] }}</a></p>
        <p><a class="button" href="{{ route('support.worklist', [...$meetingFilters, 'view' => 'high-risk']) }}">Risk of Leaving &ge; 30% · {{ $c2Counts['high-risk'] }}</a></p>
        <p><a class="button" href="{{ route('support.worklist', [...$meetingFilters, 'view' => 'referrals']) }}">Referrals · {{ $c2Counts['referrals'] }}</a></p>
        <p><a class="button" href="{{ route('support.worklist', [...$meetingFilters, 'view' => 'closed']) }}">Resolved / Closed · {{ $c2Counts['closed'] }}</a></p>
    </div>
</section>
@endif
<nav class="toolbar register-views" aria-label="Register views">
    @foreach(\App\Support\SupportRegister71::MEETING_VIEWS as $key => $label)
        <a class="button" href="{{ route('support.worklist', [...$meetingFilters, 'view'=>$key]) }}" @if($view === $key) aria-current="page" @endif>
            {{ $label }} · {{ $c2Counts[$key] ?? ($key === 'closed' ? ($statusCounts['closed'] ?? $closedCount ?? 0) : ($statusCounts[$key] ?? 0)) }}
        </a>
    @endforeach
</nav>
<form method="get" action="{{ route('support.worklist') }}" class="panel register-filter">
    @if($registerArea ?? null)<input type="hidden" name="register" value="{{ $registerArea }}">@endif
    <input type="hidden" name="view" value="{{ $view }}">
    <div class="search">
        <div><label for="support-search">Apprentice name or reference</label><input type="search" id="support-search" name="search" value="{{ $search }}" maxlength="100"></div>
        @if(count(\Illuminate\Support\Arr::except($meetingFilters, ['register', 'view'])) > 0)<a class="button" href="{{ route('support.worklist', array_filter(['register' => $registerArea ?? null, 'view' => $view])) }}">Clear</a>@endif
    </div>
    <details @if(count(\Illuminate\Support\Arr::except($meetingFilters, ['register','view','search'])) > 0) open @endif>
        <summary>More filters</summary>
        <div class="form-grid">
            @foreach(['group'=>['Tutor group',$groupOptions], 'tutor'=>['Main tutor',$tutorOptions]] as $key => [$label,$options])
                <div>
                    <label for="support-{{ $key }}">{{ $label }}</label>
                    <select id="support-{{ $key }}" name="{{ $key }}">
                        <option value="">All</option>
                        @if(isset($meetingFilters[$key]) && !$options->has((int) $meetingFilters[$key]))
                            <option value="{{ $meetingFilters[$key] }}" selected>Selection unavailable</option>
                        @endif
                        @foreach($options as $id => $name)<option value="{{ $id }}" @selected((int) ($meetingFilters[$key] ?? 0) === $id)>{{ $name }}</option>@endforeach
                    </select>
                </div>
            @endforeach
            <div><label for="review-by">Review by</label><input id="review-by" type="date" name="by" value="{{ request('by') }}"></div>
            <div><label for="register-marker">Marker</label><select id="register-marker" name="marker">
                <option value="">All markers</option>
                @foreach(($registerCodes ?? $codes) as $code => $label)<option value="{{ $code }}" @selected(request('marker') === $code)>{{ $code }} · {{ $label }}</option>@endforeach
            </select></div>
        </div>
    </details>
    <div class="form-actions"><button>Find apprentices</button></div>
</form>
@if($employerMeeting)
    <details class="panel" id="employer-patterns"><summary>Employer attendance patterns</summary>@include('support.employer-meeting', ['meeting' => $employerMeeting])</details>
@endif
<section class="panel register-list" aria-label="Apprentices">
    @forelse($rows as $row)
        @php($person = $row['person'])
        @php($action = $row['next_action'])
        @php($displayCodes = $view === 'closed' ? ($row['closed_codes'] ?? collect()) : $row['codes'])
        @php($recordParams = $registerArea ? [$person, 'register' => $registerArea] : [$person])
        @php($rol = ($registerArea ?? null) === 'retention' ? ($row['rol_score'] ?? null) : null)
        @php($rolAct = ($registerArea ?? null) === 'retention' ? ($row['rol_action'] ?? null) : null)
        <article class="register-row">
            <div>
                <h2 class="rol-name-line">
                    <span>{{ $person->first_name }} {{ $person->last_name }}</span>
                    @if($rol && $rol->assessed && ($rol->score ?? 0) >= 30)
                        <span class="rol-badge" data-rol-badge="{{ $rol->score }}" aria-label="Risk of Leaving, {{ $rol->score }}%">RoL {{ $rol->score }}%</span>
                    @endif
                </h2>
                <p class="muted">{{ $person->reference }} · {{ $person->groupLabel() ?? 'Group not assigned' }}</p>
            </div>
            <div>
                <div class="register-badges">
                    @foreach($displayCodes as $code)<span class="register-marker" title="{{ $codes[$code] ?? $code }}" aria-label="{{ $code }} {{ $codes[$code] ?? '' }}">{{ $code }} · {{ $codes[$code] ?? 'Marker' }}</span>@endforeach
                </div>
                @if($row['attendance_warning'])
                    <p class="muted">Two consecutive missed training sessions</p>
                @endif
                @if(($registerArea ?? null) === 'retention')
                    <p class="rol-summary">
                        <strong>RoL score: {{ $rol ? $rol->displayLabel() : 'Not yet assessed' }}</strong>
                        @if($rol && $rol->rule_version_code)<small class="muted">({{ $rol->rule_version_code }})</small>@endif
                        @if($rolAct)
                            <span class="status {{ $rolAct->priority === 'urgent' || $rolAct->priority === 'high' ? 'red' : 'neutral' }}">
                                {{ $rolAct->priority === 'urgent' ? 'Urgent employer loss review' : ($rolAct->priority === 'high' ? 'Priority RoL review' : 'Automatic RoL review') }}
                            </span>
                        @endif
                    </p>
                    @if($rol && !empty($rol->reasons))
                        <p class="muted">{{ implode(' · ', array_slice($rol->reasons, 0, 3)) }}</p>
                    @elseif($rol && !$rol->assessed && !empty($rol->missing_inputs))
                        <p class="muted">Missing evidence: {{ implode('; ', array_values($rol->missing_inputs)) }}</p>
                    @endif
                @endif
                @if($view === 'closed')
                    <span class="register-status is-positive">Closed case</span>
                @else
                    <span class="register-status {{ $row['overdue'] ? 'is-overdue' : ($row['needs_review'] ? 'is-attention' : 'is-positive') }}">{{ $row['overdue'] ? 'Review overdue' : ($row['first_review'] ? 'First review' : ($row['needs_review'] ? 'Needs review' : 'No review due')) }}</span>
                @endif
                @if(!empty($row['case_guidance']['escalated']))
                    <p class="status red">Escalation check: {{ $row['case_guidance']['escalation_reason'] }}</p>
                @elseif(!empty($row['case_guidance']['improvement_prompt']))
                    <p class="status green">{{ $row['case_guidance']['improvement_prompt']['message'] }}</p>
                @endif
                <details>
                    <summary>Separate plan deadlines &amp; caseload detail</summary>
                    @if(!empty($row['support_plan_summary']))
                        <p><strong>Support Plan:</strong> {{ $row['support_plan_summary']['count'] }} active plan(s) · {{ $row['support_plan_summary']['open_actions'] }} open Support action(s) · Next due {{ $row['support_plan_summary']['next_due'] ?? 'Not set' }}</p>
                    @endif
                    @if(!empty($row['retention_plan_summary']))
                        <p><strong>Retention Action Plan:</strong> {{ $row['retention_plan_summary']['open_actions'] }} open Retention action(s) · Next due {{ $row['retention_plan_summary']['next_due'] ?? 'Not set' }} @if($row['retention_plan_summary']['rol_score'] !== null)· RoL {{ $row['retention_plan_summary']['rol_score'] }}%@endif</p>
                    @endif
                    @if(!empty($row['agenda_reasons']))
                        <p class="muted">Meeting agenda drivers: {{ implode(', ', $row['agenda_reasons']) }}</p>
                    @endif
                </details>
            </div>
            <div class="register-action">
                @if($action)
                    <p><strong>{{ $action['title'] }}</strong></p>
                    <p class="muted">{{ $action['owner'] ?? 'Owner to assign' }} · <span @class(['register-overdue' => $action['due'] && $action['due'] < today()->toDateString()])>{{ $action['due'] ? ($action['due'] < today()->toDateString() ? 'Overdue ' : 'Due ').\Carbon\Carbon::parse($action['due'])->format('j M Y') : 'Due date to set' }}</span></p>
                @elseif($row['rol_action'] ?? null)
                    @php($openRol = $row['rol_action'])
                    <p><strong>{{ $openRol->priority === 'urgent' ? 'Urgent employer loss review' : ($openRol->priority === 'high' ? 'Priority RoL review' : 'Open Risk of Leaving review') }}</strong></p>
                    <p class="muted">No open Support/Retention plan action (risk review tracked separately)</p>
                @else
                    <p class="muted">No open plan action</p>
                @endif
            </div>
            <div>
                @if($row['has_markers'] && !in_array($view, ['overdue-actions', 'closed'], true))
                    <a class="button" href="{{ route('support.worklist', [...$meetingFilters, 'meeting'=>$person->id]) }}">Review in meeting</a>
                @endif
                <a class="button" href="{{ route('support.index', $recordParams) }}{{ $view === 'overdue-actions' ? '#support-actions' : '' }}">{{ $view === 'overdue-actions' ? 'Open '.$planLabel : 'Open record' }}<span class="sr-only"> for {{ $person->first_name }} {{ $person->last_name }} ({{ $person->reference }})</span></a>
            </div>
        </article>
    @empty
        <p>{{ $view === 'needs-review' ? 'No apprentices need a review for these filters.' : ($view === 'closed' ? 'No closed cases match these filters.' : 'No apprentices match these filters.') }}</p>
    @endforelse
    {{ $rows->links() }}
</section>
<details class="panel"><summary>Follow-ups and reminders</summary><ul>
    <li><a href="{{ route('support.worklist', ['state'=>'open']) }}">Concern and support plan follow-ups</a></li>
    <li><a href="{{ route('support-review-reminders.index') }}">My support review reminders</a></li>
</ul></details>
@endsection
