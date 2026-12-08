@extends('layout')
@section('title', $apprentice->exists ? 'Edit apprentice' : 'Add apprentice')
@section('content')
<header class="page-heading"><div><p class="eyebrow">Apprentice management</p><h1>{{ $apprentice->exists ? 'Edit apprentice' : 'Add apprentice' }}</h1><p class="muted">Required fields are marked *. Leave unavailable optional information blank.</p></div><a class="button" href="{{ $apprentice->exists ? route('apprentices.show', $apprentice) : route('apprentices.index') }}">Cancel</a></header>
<details class="panel"><summary>Missing employer, programme, group or staff choices?</summary><p>Check existing records before adding another. If you have already started this form, save the apprentice's known details first, then reopen Edit apprentice to make the remaining assignments.</p><p><a href="{{ route('setup.index') }}">Portal setup and assignment order</a> · <a href="{{ route('directories.index','employers') }}">Employers</a> · <a href="{{ route('directories.index','programmes') }}">Programmes</a> · <a href="{{ route('directories.index','groups') }}">Tutor groups</a> · <a href="{{ route('directories.index','staff') }}">Staff</a></p></details>
@include('shared.error-summary' , ['errorFields' => ['reference','first_name','last_name','email','programme_id','start_date','planned_end_date','employer_id','tutor_group_id','tutor_id','mentor_id','careers_adviser_id','maths_tutor_id','english_tutor_id','recruitment_route','employment_route','alert_channel','alerts_enabled','alert_mobile']])
<form class="panel" method="post" action="{{ $apprentice->exists ? route('apprentices.update', $apprentice) : route('apprentices.store') }}">@csrf @if($apprentice->exists)@method('put')<input type="hidden" name="version" value="{{ old('version', $apprentice->version) }}">@endif
<fieldset><legend>1. Apprentice details</legend><div class="form-grid">
@foreach(['reference' => ['Learner reference *', 'text', 40], 'first_name' => ['First name *', 'text', 100], 'last_name' => ['Last name *', 'text', 100], 'email' => ['Email address', 'email', 254]] as $key => $field)<div><label for="{{ $key }}">{{ $field[0] }}</label><input id="{{ $key }}" name="{{ $key }}" type="{{ $field[1] }}" maxlength="{{ $field[2] }}" value="{{ old($key, $apprentice->$key) }}" @required($key !== 'email') @if($errors->has($key)) aria-invalid="true" aria-describedby="{{ $key }}-error" @endif>@error($key)<small class="field-error" id="{{ $key }}-error">{{ $message }}</small>@enderror</div>@endforeach
</div><p class="muted">A contact email does not create a login account.</p></fieldset>
<fieldset><legend>2. Programme and dates</legend><div class="form-grid">@include('apprentices.linked-field',['field'=>'programme_id','label'=>'Apprenticeship programme','previous'=>$apprentice->programme,'choices'=>$linkedOptions['programme_id']])@foreach(['start_date' => 'First day in learning', 'planned_end_date' => 'Planned training end date'] as $key => $label)<div><label for="{{ $key }}">{{ $label }}</label><input id="{{ $key }}" name="{{ $key }}" type="date" value="{{ old($key, $apprentice->$key?->format('Y-m-d')) }}" @if($errors->has($key)) aria-invalid="true" aria-describedby="{{ $key }}-error" @endif>@error($key)<small class="field-error" id="{{ $key }}-error">{{ $message }}</small>@enderror</div>@endforeach</div></fieldset>
<fieldset><legend>3. Employer and tutor</legend><div class="form-grid">
@if($apprentice->exists)
    <div><p>{{ $apprentice->employerLabel() ?? 'No employer linked' }}@if($apprentice->employerRecord && !$apprentice->employerRecord->active) · Inactive employer @endif</p><a href="{{ route('employer68.show', ['apprentice' => $apprentice->id]) }}">Change employer</a></div>
@else
    @include('apprentices.linked-field',['field'=>'employer_id','label'=>'Employer','previous'=>$apprentice->employer,'choices'=>$linkedOptions['employer_id']])
@endif
@include('apprentices.linked-field',['field'=>'tutor_group_id','label'=>'Teaching group','previous'=>$apprentice->group_name,'choices'=>$linkedOptions['tutor_group_id']])
<div class="full"><label for="tutor_id">Main tutor</label><select id="tutor_id" name="tutor_id" @if($errors->has('tutor_id')) aria-invalid="true" aria-describedby="tutor_id-error" @endif><option value="">Not assigned</option>@foreach($tutors as $tutor)<option value="{{ $tutor->id }}" @selected((string) old('tutor_id', $apprentice->tutor_id) === (string) $tutor->id)>{{ $tutor->name }}{{ !$tutor->active ? " (inactive, current assignment)" : "" }}</option>@endforeach</select>@error('tutor_id')<small class="field-error" id="tutor_id-error">{{ $message }}</small>@enderror</div>@include('apprentices.linked-field',['field'=>'mentor_id','label'=>'Learning & Progress Mentor','previous'=>null,'choices'=>$linkedOptions['mentor_id']])@include('apprentices.linked-field',['field'=>'careers_adviser_id','label'=>'Careers adviser','previous'=>null,'choices'=>$linkedOptions['careers_adviser_id']])@include('apprentices.linked-field',['field'=>'maths_tutor_id','label'=>'Maths tutor','previous'=>null,'choices'=>$linkedOptions['maths_tutor_id']])@include('apprentices.linked-field',['field'=>'english_tutor_id','label'=>'English tutor','previous'=>null,'choices'=>$linkedOptions['english_tutor_id']])</div><p class="muted">Assignments are recorded individually. Selecting a group does not automatically change the main tutor or programme.</p></fieldset>
@unless($apprentice->exists)
<fieldset>
    <legend>4. Recruitment</legend>
    <div class="form-grid">
        @foreach(\App\Support\EntryContext::RECRUITMENT_FIELDS as $key => $label)
            <div>
                <label for="{{ $key }}">{{ $label }}</label>
                <select id="{{ $key }}" name="{{ $key }}" @if($errors->has($key)) aria-invalid="true" aria-describedby="{{ $key }}-error" @endif>
                    <option value="">Not yet recorded</option>
                    @foreach($recruitmentChoices[$key] as $choice)
                        <option @selected(old($key) === $choice)>{{ $choice }}</option>
                    @endforeach
                </select>
                @error($key)<small class="field-error" id="{{ $key }}-error">{{ $message }}</small>@enderror
            </div>
        @endforeach
    </div>
</fieldset>
@endunless
<fieldset><legend>{{ $apprentice->exists ? '4' : '5' }}. Apprentice reminders</legend><p>Apprentice task and review alerts can use Email, Text message or Both. Keeping reminders on is recommended; the apprentice can change this later.</p>
@if($apprentice->exists)<label class="check"><input type="checkbox" name="change_alert_preferences" value="1" @checked(old('change_alert_preferences',false))>Update reminder preferences with this save</label><p>Leave unchecked to preserve the apprentice’s current choice, including any opt-out.</p>@else<input type="hidden" name="change_alert_preferences" value="1">@endif
<input type="hidden" name="alert_revision" value="{{ old('alert_revision',$apprentice->alert_revision??0) }}">@include('account.alert-fields',['apprentice'=>$apprentice,'newChoice'=>!$apprentice->exists])
<p>Saving a preference does not create a login, verify the mobile number or send a message. Vonage/email setup and delivery testing remain separate.</p></fieldset>
<div class="form-actions"><button class="primary" type="submit">{{ $apprentice->exists ? 'Save changes' : 'Save apprentice' }}</button><a class="button" href="{{ route('apprentices.index') }}">Back to apprentices</a></div></form>
@endsection
