@extends('layout')
@section('title',$session->name)
@section('content')
<link rel="stylesheet" href="{{ asset('assets/register120.css') }}?v=128-register-1">
<header class="page-heading"><div><p class="eyebrow">Apprentice Register</p><h1>{{ $session->group->name }}</h1><p>{{ $session->session_date->format('d M Y') }} · {{ $session->start_time }}–{{ $session->end_time }}</p><span class="status">{{ $session->registerStatusLabel() }}</span></div><div class="toolbar">@if(\App\Support\LearningAccess::manager(auth()->user()) || (int) ($session->group?->tutor_id ?? 0) === (int) auth()->id())<a class="button" href="{{ route('session-notify.form', $session) }}">Save &amp; notify changes</a>@endif<a class="button" href="{{ route('attendance.index', $nextScope83) }}">Back to sessions</a></div></header>
@include('learning.errors')
@include('attendance.register-readiness')
@if($session->state === 'Cancelled')
    <section class="panel">
        <h2>Cancelled session</h2>
        <p>{{ $session->cancellation_reason }}</p>
        <p>Attendance and OTJ totals exclude this session.</p>
    </section>
@endif
<details class="panel"><summary>Session plan and breaks</summary><p class="recorded-answer">{{ $session->planned_learning }}</p><p>Excluded periods: @forelse($session->breaks as $break){{ $break['start'] }}–{{ $break['end'] }} @empty None recorded @endforelse</p>@if($session->coverTutor)<p><strong>Authorised cover tutor (this session only):</strong> {{ $session->coverTutor->name }} — {{ $session->cover_reason }}</p>@endif<p class="muted">This register keeps the apprentice list saved for this session. Changes to the group do not rewrite past attendance.</p></details>
@if(\App\Support\LearningAccess::manager(auth()->user()) && $session->state !== 'Cancelled')
<details class="panel"><summary>Authorise cover tutor for this session</summary>
<form method="post" action="{{ route('attendance.cover-tutor', $session) }}">
    @csrf
    <input type="hidden" name="version" value="{{ $session->version }}">
    <div class="form-grid">
        <div>
            <label for="cover-tutor-select">Cover tutor (session-only access)</label>
            <select id="cover-tutor-select" name="cover_tutor_id">
                <option value="">No cover tutor assigned</option>
                @foreach(($tutors ?? collect()) as $coverOption)
                    <option value="{{ $coverOption->id }}" @selected((int) $session->cover_tutor_id === (int) $coverOption->id)>{{ $coverOption->name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="cover-reason">Authorisation reason</label>
            <input id="cover-reason" name="cover_reason" maxlength="500" value="{{ old('cover_reason', $session->cover_reason) }}">
        </div>
    </div>
    <p class="muted">Authorising cover grants access only to this specific session register. Permanent tutor and group access stay unchanged.</p>
    <div class="form-actions"><button>Save cover authorisation</button></div>
</form>
</details>
@endif
@if($session->state !== 'Cancelled' && $registerReadiness['ended'])
<form method="post" data-compact-register data-start="{{ substr($session->start_time,0,5) }}" data-end="{{ substr($session->end_time,0,5) }}" action="{{ route('attendance.save', ['session'=>$session, ...\App\Support\Workday83::returnParameters(request())]) }}">@csrf @foreach($nextScope83 as $key=>$value)<input type="hidden" name="next_scope[{{$key}}]" value="{{$value}}">@endforeach<input type="hidden" name="version" value="{{ $session->version }}">
@if($session->marks->isNotEmpty())
    <details class="panel" @if($errors->has('correction_reason') || old('correction_reason')) open @endif>
        <summary>Correct saved entries</summary>
        <p>Change only the entries that need correcting. Confirmed OTJ is recalculated from the corrected record. The original entries stay in the history.</p>
        @include('shared.staff-template-picker', ['pickerLabel'=>'Correction reason template','family'=>'register_corrections','fieldNames'=>['correction_reason']])
        <label for="correction-reason">Reason for correction (when changing saved information)</label>
        <textarea id="correction-reason" name="correction_reason" maxlength="2000" @if($errors->has('correction_reason')) aria-invalid="true" @endif>{{ old('correction_reason') }}</textarea>
    </details>
@endif
@php
    $effectiveSavedBasis = ($savedOtjBasis ?? null) === 'planned' && ! isset($sowCatalogue['weeks'][0]['planned_otj_minutes'])
        ? 'mixed'
        : ($savedOtjBasis ?? null);
    $otjBasis = old('otj_basis', $effectiveSavedBasis ?? ($session->marks->isNotEmpty() ? 'individual' : ($usePlannedOtjByDefault ? 'planned' : 'mixed')));
@endphp
@include('attendance.structured-training')
<section class="panel register120-attendance" aria-labelledby="register-attendance-title">
<h2 id="register-attendance-title">2. Attendance</h2>
<div data-register-bulk hidden>
    <div class="form-actions">
        <button type="button" data-mark-unmarked-attended hidden>Mark unmarked as Attended</button>
        <button type="button" data-select-unmarked>Select unmarked</button>
        <button type="button" data-apply-full-session disabled>Mark selected as attended</button>
    </div>
    <p data-bulk-attendance-status role="status"></p>
</div>
@foreach($members as $a)
@php($m=$session->marks->firstWhere('apprentice_id',$a->id))
@php($progress = $memberProgress[$a->id] ?? ['tone' => 'grey', 'label' => 'Not assessed'])
@php($markerCount = $markerCounts[$a->id] ?? 0)
<section class="register120-person" data-register-person><h3><a href="{{ route('training-journey72.show', $a) }}">{{ $a->first_name }} {{ $a->last_name }}</a>@if($markerCount > 0) <span class="status register120-marker-badge" data-marker-badge>{{ $markerCount }} {{ $markerCount === 1 ? 'marker' : 'markers' }}</span>@endif @if(\App\Support\SupportAccess::team(auth()->user(), $a) || \App\Support\LearningAccess::tutor(auth()->user(), $a)) <a href="{{ route('support.index', [$a, 'from_session' => $session->id]) }}#support-new-concern">Raise a concern</a>@endif</h3><p class="muted">{{ $a->reference }}</p><p class="register120-progress"><span class="register120-dot register120-dot--{{ $progress['tone'] }}" aria-hidden="true"></span><span>Planned progress: {{ $progress['label'] }}</span></p>
@if(isset($reflectionStarts[$a->id]))
    <p class="muted"><a href="{{ route('tasks.show', $reflectionStarts[$a->id]['task']) }}#reflection-start">Task 5A</a> · {{ $reflectionStarts[$a->id]['label'] }}</p>
@endif
<div class="form-grid"><div><label for="code-{{ $a->id }}">Attendance code</label><select id="code-{{ $a->id }}" name="marks[{{ $a->id }}][code]" @required($session->regular_week !== null)><option value="">Not marked</option>@foreach(\App\Support\AttendanceMath::CODES as $code=>$label)<option value="{{ $code }}" @selected(old('marks.'.$a->id.'.code',$m?->code)===$code)>{{ $label }}</option>@endforeach</select></div></div>@if(!$m)
<label class="check" data-bulk-row hidden><input type="checkbox" data-bulk-select> Include {{ $a->first_name }} {{ $a->last_name }} in full-session attendance</label>
@endif
<button type="button" data-full-session hidden>Attended for the full session</button><p class="muted" data-full-session-status role="status"></p>@if($m)<p class="muted">Recorded: {{$m->arrival??'Time not set'}}–{{$m->departure??'Time not set'}} · OTJ {{$m->otj_decision==='explicit_none' ? 'No eligible OTJ (confirmed)' : ($m->otj_confirmed ? number_format($m->otj_minutes/60,2).' hours' : 'Not confirmed')}}</p>@endif
@php($personErrors83=old('marks.'.$a->id)!==null || $errors->has('marks') || collect($errors->keys())->contains(fn($key)=>str_starts_with($key,'marks.'.$a->id.'.')))
<details @if($personErrors83)open @endif><summary>Change times, OTJ minutes or notes</summary><div class="form-grid"><div><label for="arrival-{{ $a->id }}">Actual arrival (attended codes)</label><input id="arrival-{{ $a->id }}" name="marks[{{ $a->id }}][arrival]" type="time" value="{{ old('marks.'.$a->id.'.arrival',$m?->arrival) }}"></div><div><label for="departure-{{ $a->id }}">Actual departure (attended codes)</label><input id="departure-{{ $a->id }}" name="marks[{{ $a->id }}][departure]" type="time" value="{{ old('marks.'.$a->id.'.departure',$m?->departure) }}"></div><div><label for="minutes-{{ $a->id }}">Eligible OTJ minutes, if reducing the proposal</label><input id="minutes-{{ $a->id }}" name="marks[{{ $a->id }}][minutes]" type="number" step="1" min="0" value="{{ old('marks.'.$a->id.'.minutes',$m?->otj_confirmed?$m->otj_minutes:null) }}"><p class="muted">For group OTJ, leave blank for full attendance. Enter actual minutes for an exception.</p></div><div><label for="adjustment-{{ $a->id }}">Reason for reducing eligible minutes</label><textarea id="adjustment-{{ $a->id }}" name="marks[{{ $a->id }}][adjustment]">{{ old('marks.'.$a->id.'.adjustment',$m?->adjustment) }}</textarea></div><div><label for="comment-{{ $a->id }}">Attendance comment</label><textarea id="comment-{{ $a->id }}" name="marks[{{ $a->id }}][comment]">{{ old('marks.'.$a->id.'.comment',$m?->comment) }}</textarea></div></div></details>
<label class="check" data-individual-otj><input type="checkbox" name="marks[{{ $a->id }}][otj_confirmed]" value="1" @checked(old('marks.'.$a->id) !== null ? old('marks.'.$a->id.'.otj_confirmed') : $m?->otj_confirmed)>Confirm eligible OTJ delivered for this apprentice</label>
<details><summary>Individual training exceptions</summary>
@if($trainingOptions)
<div data-topic-exceptions="{{ $a->id }}" data-saved-exceptions="{{ json_encode(old('training.topic_exceptions.'.$a->id, $structuredTraining['topicExceptions'][$a->id] ?? []), JSON_THROW_ON_ERROR) }}"></div>
@endif
<a href="{{ route('apprentices.show', $a) }}#training-coverage">Open required training coverage</a>
@foreach(\App\Support\RegisterTraining::AREAS as $area=>$label)
<label>{{ $label }} <select name="training[exceptions][{{ $a->id }}][{{ $area }}]">
@foreach([''=>'As recorded for the group','missed'=>'Missed','partial'=>'Partly received'] as $value=>$text)
<option value="{{ $value }}" @selected(old("training.exceptions.{$a->id}.{$area}", $structuredTraining['exceptions'][$a->id][$area] ?? '') === $value)>{{ $text }}</option>
@endforeach
</select></label>
@endforeach
</details>
<details @if(!empty($structuredTraining['individual_activities'][$a->id])) open @endif><summary>Flexible training day activity</summary>
    <div class="form-grid">
        <div><label for="flex-subject-{{ $a->id }}">Individual activity / subject</label><input id="flex-subject-{{ $a->id }}" name="training[individual_activities][{{ $a->id }}][subject]" maxlength="250" value="{{ old('training.individual_activities.'.$a->id.'.subject', $structuredTraining['individual_activities'][$a->id]['subject'] ?? '') }}"></div>
        <div><label for="flex-block-{{ $a->id }}">Block (1–12)</label><input id="flex-block-{{ $a->id }}" type="number" min="1" max="12" name="training[individual_activities][{{ $a->id }}][block]" value="{{ old('training.individual_activities.'.$a->id.'.block', $structuredTraining['individual_activities'][$a->id]['block'] ?? '') }}"></div>
        <div><label for="flex-ksbs-{{ $a->id }}">KSBs covered</label><input id="flex-ksbs-{{ $a->id }}" name="training[individual_activities][{{ $a->id }}][ksbs]" maxlength="250" value="{{ old('training.individual_activities.'.$a->id.'.ksbs', $structuredTraining['individual_activities'][$a->id]['ksbs'] ?? '') }}"></div>
        <div><label for="flex-notes-{{ $a->id }}">Activity notes</label><input id="flex-notes-{{ $a->id }}" name="training[individual_activities][{{ $a->id }}][notes]" maxlength="1000" value="{{ old('training.individual_activities.'.$a->id.'.notes', $structuredTraining['individual_activities'][$a->id]['notes'] ?? '') }}"></div>
    </div>
</details>
@include('attendance.monthly-development', ['record' => $monthlyDevelopment->get($a->id)])
</section>
@endforeach
</section>
<section class="panel" aria-labelledby="register-submit-title">
<h2 id="register-submit-title">3. Review and submit</h2>
<div class="form-grid">
    <div>
        <label for="register-otj-basis">Eligible off-the-job training (OTJ)</label>
        <select id="register-otj-basis" name="otj_basis">
            @if(isset($sowCatalogue['weeks'][0]['planned_otj_minutes']))
                <option value="planned" @selected($otjBasis === 'planned')>Full scheme of work session</option>
            @endif
            <option value="mixed" @selected($otjBasis === 'mixed')>Enter actual group minutes</option>
            <option value="none" @selected($otjBasis === 'none')>No eligible OTJ this session</option>
            <option value="individual" @selected($otjBasis === 'individual')>Record individually</option>
        </select>
        <p class="muted" data-planned-otj-preview></p>
    </div>
    <div data-group-otj-minutes>
        <label for="group-otj-minutes">Actual eligible minutes for the group</label>
        <input id="group-otj-minutes" name="group_otj_minutes" type="number" min="1" step="1" value="{{ old('group_otj_minutes', $otjBasis === 'mixed' ? ($savedGroupOtjMinutes ?? null) : null) }}">
    </div>
</div>
<p class="muted">Group minutes apply to full attendance. Open an apprentice’s attendance details for late arrival, early departure, technical courses or missed vocational training.</p>
<label class="check"><input type="checkbox" name="weekly_confirmed" value="1" @checked(old('weekly_confirmed'))> Confirm this register and the eligible training actually attended in paid work time, excluding breaks and ineligible activities.</label>
<div class="form-actions">@if($nextRegister83)<button class="primary" name="after_save" value="next">Save and open next register</button>@endif<button @class(['primary'=>!$nextRegister83]) name="after_save" value="stay">{{ $session->regular_week ? 'Submit register' : 'Save actual register' }}</button><button type="submit" name="save_mode" value="draft" formnovalidate>Save draft</button></div></section>
</form>
@elseif($session->state !== 'Cancelled')
    <section class="panel">
        <h2>Register opens after the session</h2>
        <p>Come back after {{ $session->end_time }} on {{ $session->session_date->format('d M Y') }} to record attendance and actual training.</p>
        <details @if($reflectionStarts) open @endif>
            <summary>Apprentices on this register · {{ $members->count() }} apprentices</summary>
            <ul>
                @foreach($members as $member)
                    <li>
                        {{ $member->first_name }} {{ $member->last_name }} · {{ $member->reference }}
                        @if(\App\Support\SupportAccess::team(auth()->user(), $member) || \App\Support\LearningAccess::tutor(auth()->user(), $member))
                            · <a href="{{ route('support.index', [$member, 'from_session' => $session->id]) }}#support-new-concern">Raise a concern</a>
                        @endif
                        @if(isset($reflectionStarts[$member->id]))
                            · <a href="{{ route('tasks.show', $reflectionStarts[$member->id]['task']) }}#reflection-start">Task 5A</a>
                            · {{ $reflectionStarts[$member->id]['label'] }}
                        @endif
                    </li>
                @endforeach
            </ul>
        </details>
    </section>
@endif
@if($session->state !== 'Cancelled')
    <details class="panel" @if($errors->hasAny(['reason', 'cancellation_reason_code'])) open @endif>
        <summary>Cancel session</summary>
        <p>Attendance and OTJ totals will exclude this session. The register history retains existing entries and the cancellation reason.</p>
        <form method="post" action="{{ route('attendance.cancel', $session) }}">
            @csrf
            <input type="hidden" name="version" value="{{ $session->version }}">
            @include('shared.reported-choice', ['choiceLabel'=>'Cancellation reason','choiceName'=>'cancellation_reason_code','choices'=>\App\Support\ReportedChoices::REGISTER_CANCELLATION,'choiceValue'=>old('cancellation_reason_code'),'choiceRequired'=>true])
            <label for="cancel-reason">Details (required for Other)</label>
            <textarea id="cancel-reason" name="reason" maxlength="2000">{{ old('reason') }}</textarea>
            <div class="form-actions"><button>Cancel this session</button></div>
        </form>
    </details>
@endif
<details class="panel"><summary>Register history</summary>@forelse(array_reverse($session->history??[]) as $h)<p>{{ ($h['event'] ?? '') === 'session_planned_subjects' ? 'Subjects planned' : ($h['event'] ?? 'Register update') }} · {{ $h['applied_at_uk'] ?? $h['at'] ?? 'Time not recorded' }} · {{ $h['operator'] ?? (isset($h['by']) ? 'User '.$h['by'] : 'System') }}</p>@if($h['correction_reason']??$h['reason']??null)<p>{{ $h['correction_reason']??$h['reason'] }}</p>@endif
@empty<p>No register changes recorded.</p>@endforelse</details>
<script src="{{ asset('assets/routine-workflows.js') }}?v=128-register-1" defer></script>
<script src="{{ asset('assets/register120.js') }}?v=128-register-1" defer></script>
@endsection