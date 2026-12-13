@extends('layout')
@section('title','Support and Retention meeting')
@section('content')
@php
    $areaLabel = \App\Support\SupportRegisterArea::label($registerArea ?? null);
    $planLabel = \App\Support\SupportRegisterArea::planLabel($registerArea ?? null);
@endphp
<header class="page-heading">
    <div>
        <p class="eyebrow">{{ $areaLabel }}</p>
        <h1>Support and Retention meeting</h1>
    </div>
    <div class="toolbar">
        @if($selected)
            @if($canSupport ?? true)<a class="button" href="{{ route('support.worklist', [...$meetingFilters, 'register' => 'support', 'meeting' => $apprentice->id]) }}" @if(($registerArea ?? null) === 'support') aria-current="page" @endif>Support view</a>@endif
            @if($canRetention ?? true)<a class="button" href="{{ route('support.worklist', [...$meetingFilters, 'register' => 'retention', 'meeting' => $apprentice->id]) }}" @if(($registerArea ?? null) === 'retention') aria-current="page" @endif>Retention view</a>@endif
        @endif
        <a class="button" href="{{ route('support.worklist', $meetingFilters) }}">Back to {{ $areaLabel }}</a>
    </div>
</header>
@include('learning.errors')
@if($selected)
<section class="panel">
    <h2>{{ $apprentice->first_name }} {{ $apprentice->last_name }} · {{ $apprentice->reference }}</h2>
    <p>{{ $selected['due']->count() }} {{ \Illuminate\Support\Str::plural('review', $selected['due']->count()) }} due · {{ $selected['unlinked']->count() }} to check · {{ $remaining }} {{ \Illuminate\Support\Str::plural('apprentice', $remaining) }} after this one</p>
    @if(!empty($selected['agenda_reasons']))
        <p><strong>Agenda triggers:</strong> {{ implode(' · ', $selected['agenda_reasons']) }}</p>
    @endif
    @if(!empty($selected['support_plan_summary']))
        <p><strong>Support Plan:</strong> {{ $selected['support_plan_summary']['count'] }} active · {{ $selected['support_plan_summary']['open_actions'] }} open action(s) · Next due {{ $selected['support_plan_summary']['next_due'] ?? 'Not set' }}</p>
    @endif
    @if(!empty($selected['retention_plan_summary']))
        <p><strong>Retention Action Plan:</strong> {{ $selected['retention_plan_summary']['open_actions'] }} open action(s) · Next due {{ $selected['retention_plan_summary']['next_due'] ?? 'Not set' }} @if(!empty($retentionSignals['movement']['label'])) · <strong>RoL: {{ $retentionSignals['movement']['label'] }}</strong>@endif</p>
    @endif
    @if(!empty($selected['case_guidance']['escalated']))
        <p class="status red">Escalation flag: {{ $selected['case_guidance']['escalation_reason'] }}</p>
    @elseif(!empty($selected['case_guidance']['improvement_prompt']))
        <p class="status green">{{ $selected['case_guidance']['improvement_prompt']['message'] }}</p>
    @endif
    <p><a class="button" href="{{ route('support.meeting.minutes', ['meeting_date' => $meetingDate ?? today()->toDateString()]) }}">View role-scoped meeting minutes</a></p>
</section>

<section class="panel" id="weekly-meeting-entry">
    <h2>Record weekly meeting update ({{ $meetingDate ?? today()->toDateString() }})</h2>
    @php($activeScope = ($registerArea ?? null) ?: ($canRetention && !$canSupport ? 'retention' : 'support'))
    @php($savedEntry = ($meetingEntries ?? collect())->get($activeScope))
    <form method="post" action="{{ route('support.meeting.save', $apprentice) }}">
        @csrf
        <input type="hidden" name="meeting_date" value="{{ $meetingDate ?? today()->toDateString() }}">
        <input type="hidden" name="request_token" value="{{ old('request_token', (string) \Illuminate\Support\Str::uuid()) }}">
        @foreach(($selected['agenda_reasons'] ?? []) as $agReason)
            <input type="hidden" name="agenda_reasons[]" value="{{ $agReason }}">
        @endforeach
        @foreach($meetingFilters as $key => $value)
            <input type="hidden" name="meeting_filters[{{ $key }}]" value="{{ $value }}">
        @endforeach
        @if($nextMeeting)
            <input type="hidden" name="next_meeting" value="{{ $nextMeeting['person']->id }}">
        @endif
        <div class="form-grid">
            <div>
                <label for="wm-scope">Register scope</label>
                <select id="wm-scope" name="register_scope" required>
                    @if($canSupport)<option value="support" @selected(old('register_scope', $activeScope) === 'support')>Support Register</option>@endif
                    @if($canRetention)<option value="retention" @selected(old('register_scope', $activeScope) === 'retention')>Retention Register</option>@endif
                </select>
            </div>
            <div>
                <label for="wm-outcome">Meeting outcome</label>
                <select id="wm-outcome" name="outcome_code" required>
                    @foreach(\App\Support\SupportWeeklyMeetingService::OUTCOMES as $oCode => $oLabel)
                        <option value="{{ $oCode }}" @selected(old('outcome_code', $savedEntry?->outcome_code) === $oCode)>{{ $oLabel }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="wm-impact">Observed impact rating (does not auto-close)</label>
                <select id="wm-impact" name="impact_rating">
                    <option value="">Leave unchanged / assess later</option>
                    @foreach(\App\Support\SupportReviewLimits::IMPACT_RATINGS as $iKey => $iLabel)
                        <option value="{{ $iKey }}" @selected(old('impact_rating', $savedEntry?->impact_rating) === $iKey)>{{ $iLabel }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="wm-next-review">Next review date (maximum 6 months: {{ \App\Support\SupportReviewLimits::maxReviewDate($meetingDate ?? today()->toDateString()) }})</label>
                <input id="wm-next-review" type="date" name="next_review_date" value="{{ old('next_review_date', $savedEntry?->next_review_date?->toDateString()) }}" min="{{ $meetingDate ?? today()->toDateString() }}" max="{{ \App\Support\SupportReviewLimits::maxReviewDate($meetingDate ?? today()->toDateString()) }}">
            </div>
            <div>
                <label for="wm-owner">Owner</label>
                <select id="wm-owner" name="owner_id">
                    <option value="">Choose owner</option>
                    @foreach($owners as $owner)
                        <option value="{{ $owner->id }}" @selected((int) old('owner_id', $savedEntry?->owner_id ?? auth()->id()) === $owner->id)>{{ $owner->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label for="wm-action-due">Action due date</label>
                <input id="wm-action-due" type="date" name="action_due_date" value="{{ old('action_due_date', $savedEntry?->action_due_date?->toDateString()) }}">
            </div>
        </div>
        <label for="wm-action-summary">Follow-up action (optional — reuses linked action on repeat saves)</label>
        <input id="wm-action-summary" name="action_summary" maxlength="2000" value="{{ old('action_summary', $savedEntry?->sharedAction?->details['summary'] ?? '') }}">
        <label for="wm-shareable">Role-safe tutor/shared minutes summary (no private support/safeguarding details)</label>
        <textarea id="wm-shareable" name="shareable_summary" maxlength="1000">{{ old('shareable_summary', $savedEntry?->shareable_summary ?? '') }}</textarea>
        <label for="wm-private">Restricted team meeting notes (never shared outside register authority)</label>
        <textarea id="wm-private" name="private_notes" maxlength="5000">{{ old('private_notes', $savedEntry?->private_notes ?? '') }}</textarea>
        <label for="wm-closure">Closure reason (required only when choosing Authorised closure)</label>
        <textarea id="wm-closure" name="closure_reason" maxlength="2000">{{ old('closure_reason') }}</textarea>
        <div class="toolbar">
            <button type="submit" name="after_save" value="stay" class="primary">Save meeting entry</button>
            @if($nextMeeting)
                <button type="submit" name="after_save" value="next">Save and open next apprentice</button>
            @endif
        </div>
    </form>

    @if(($meetingEntries ?? collect())->isNotEmpty())
        <h3>Reminder history (check before retrying)</h3>
        @foreach($meetingEntries as $mScope => $mEntry)
            <p><strong>{{ \App\Support\SupportRegisterArea::label($mScope) }}:</strong> {{ count($mEntry->reminder_history ?? []) }} reminder(s) logged.
                @if($mEntry->owner_id)
                    <form method="post" action="{{ route('support.meeting.remind', $mEntry) }}" style="display:inline">
                        @csrf
                        <button type="submit">Retry owner reminder</button>
                    </form>
                @endif
            </p>
            @foreach(($mEntry->reminder_history ?? []) as $rh)
                <p class="muted">{{ $rh['sent_at'] ?? '' }} · {{ $rh['owner_name'] ?? 'Owner' }} · Due {{ $rh['due_date'] ?? 'Not set' }} · {{ $rh['status'] ?? 'logged' }}</p>
            @endforeach
        @endforeach
    @endif
</section>
@if($warning = $selected['attendance_warning'])
<section class="panel">
    <h2>Attendance follow-up</h2>
    <p>Two consecutive missed training sessions.</p>
    <ul>
        @foreach($warning->evidence['attendance'] as $row)
            <li>{{ \Carbon\Carbon::parse($row['date'])->format('j M Y') }}</li>
        @endforeach
    </ul>
    @if(\App\Support\LearningAccess::training(auth()->user(), $apprentice))
        <p><a href="{{ route('attendance.apprentice', $apprentice) }}">Open source attendance</a></p>
    @endif
    <form method="post" action="{{ route('weekly-retention.attendance-action', $warning) }}">
        @csrf
        <label>What needs to happen? <input name="summary" value="{{ old('summary') }}" maxlength="2000" required></label>
        <label>How will we know it’s done? <input name="measure" value="{{ old('measure') }}" maxlength="1000" required></label>
        <div class="form-grid">
            <label>Owner <select name="owner_id" required>
                <option value="">Choose owner</option>
                @foreach($owners as $owner)
                    <option value="{{ $owner->id }}" @selected((int) old('owner_id', auth()->id()) === $owner->id)>{{ $owner->name }}</option>
                @endforeach
            </select></label>
            <label>Due date <input type="date" name="due_date" value="{{ old('due_date') }}" required></label>
        </div>
        <label class="check"><input type="checkbox" name="share_status" value="1" @checked(old('share_status'))> Include the due date and status in staff progress reviews</label>
        <button class="primary">Save attendance action</button>
    </form>
</section>
@endif
@include('support.marker-reviews', ['inMeeting' => true])
@include('support.workspace-actions', ['planTitle' => $planLabel])
<p><a href="{{ route('support.index', ($registerArea ?? null) ? [$apprentice, 'register' => $registerArea] : [$apprentice]) }}">Full {{ strtolower($areaLabel) }} record and history</a></p>
@else<p>This apprentice is no longer in the selected list or is outside your permitted scope. Open the next apprentice or return to the register.</p>@endif
@if($nextMeeting)<p><a class="button primary" href="{{route('support.worklist',[...$meetingFilters,'meeting'=>$nextMeeting['person']->id])}}">Next apprentice · {{$nextMeeting['person']->first_name}} {{$nextMeeting['person']->last_name}}</a></p>@else<p>No further apprentices in this order. Return to the register to check remaining work.</p>@endif
<script src="{{asset('assets/support-workspace.js')}}?v=2" defer></script>
@endsection
