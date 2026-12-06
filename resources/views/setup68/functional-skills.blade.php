@php
$fs = $fsInput ?? old('data', (!empty($p['fs_applied82']) ? null : ($p['functional_skills82'] ?? null)) ?? (\App\Support\FunctionalSkillsSetup82::current($draft->apprentice_id) ?: \App\Support\FunctionalSkillsSetup82::defaults(auth()->user())));
@endphp
@if(isset($draft))<input type="hidden" name="data[record_version82]" value="{{!empty($p['functional_skills82']) && empty($p['fs_applied82']) ? ($p['fs_outcome_version82']??0) : (\App\Models\ProgrammeOutcome::where('apprentice_id',$draft->apprentice_id)->value('version')??0)}}">@endif
<p>Every apprentice completes initial and diagnostic assessments for Maths and English at interview. Reuse existing interview results or references held in the portal, or enter any missing item below. Both qualification statuses allow assigning topics and planned hours.</p>
@foreach(($fsSubjects ?? ['maths'=>'Maths','english'=>'English']) as $subject=>$label)
@php
    $row = $fs[$subject] ?? [];
    $qualStatus = $row['qualification_status'] ?? 'required';
    $computedNext = \App\Support\FunctionalSkillsSetup82::nextActionFor($row);
    $displayNext = $row['next_action'] ?? $computedNext;
    if (str_starts_with($displayNext, 'Arrange initial assessment')) {
        $displayNext = $computedNext;
    }
@endphp
<fieldset><legend>{{$label}}</legend>
<label for="{{$subject}}-qual-status">Qualification status</label>
<select id="{{$subject}}-qual-status" name="data[{{$subject}}][qualification_status]">
    @foreach(\App\Support\FunctionalSkillsSetup82::QUALIFICATION_STATUSES as $value => $text)
        <option value="{{ $value }}" @selected($qualStatus === $value)>{{ $text }}</option>
    @endforeach
</select>
<label for="{{$subject}}-target-level">Target level (when Functional Skills required)</label>
<select id="{{$subject}}-target-level" name="data[{{$subject}}][target_level]">
    <option value="">Select target level</option>
    @foreach(\App\Support\FunctionalSkillsSetup82::TARGET_LEVELS as $value => $text)
        <option value="{{ $value }}" @selected(($row['target_level'] ?? '') === $value)>{{ $text }}</option>
    @endforeach
</select>
<label for="{{$subject}}-exemption-reason">Existing qualification or exemption reason (when Exempt – maintaining skills)</label>
<input id="{{$subject}}-exemption-reason" name="data[{{$subject}}][exemption_reason]" maxlength="500" value="{{ $row['exemption_reason'] ?? '' }}">
<label for="{{$subject}}-state">Interview assessment information</label><select id="{{$subject}}-state" name="data[{{$subject}}][state]">@foreach(['pending'=>'Pending — missing interview result or reference','recorded'=>'Interview assessments recorded'] as $value=>$text)<option value="{{$value}}" @selected(($row['state']??'pending')===$value)>{{$text}}</option>@endforeach</select>
<label for="{{$subject}}-initial">Interview initial assessment result / reference</label><input id="{{$subject}}-initial" name="data[{{$subject}}][initial_assessment]" maxlength="500" value="{{$row['initial_assessment']??''}}">
@if(isset($draft))@include('setup68.evidence-upload', ['field' => $subject.'_initial'])@endif
<label for="{{$subject}}-diagnostic">Interview diagnostic result / reference</label><input id="{{$subject}}-diagnostic" name="data[{{$subject}}][diagnostic]" maxlength="500" value="{{$row['diagnostic']??''}}">
@if(isset($draft))@include('setup68.evidence-upload', ['field' => $subject.'_diagnostic'])@endif
<label for="{{$subject}}-owner">Follow-up owner</label><select id="{{$subject}}-owner" name="data[{{$subject}}][owner_id]" required>@foreach(\App\Models\User::where('active',true)->whereIn('role',['admin','ceo','tutor','functional_skills_tutor'])->orderBy('name')->get() as $staff)<option value="{{$staff->id}}" @selected(($row['owner_id']??auth()->id())==$staff->id)>{{$staff->name}}</option>@endforeach</select>
<label for="{{$subject}}-action">Next action</label><input id="{{$subject}}-action" name="data[{{$subject}}][next_action]" maxlength="500" required value="{{ $displayNext }}">
<details @if(($row['state'] ?? 'pending') === 'recorded' || (filled($row['initial_assessment'] ?? null) && filled($row['diagnostic'] ?? null))) open @endif><summary>Assign topics and planned hours</summary><p>Available for both Functional Skills required and Exempt – maintaining skills. Leave unassigned topics blank. Zero hours means Secure. Existing topics and evidence are retained.</p>
@foreach(collect(\App\Support\FunctionalSkillsSetup82::catalogue())->filter(fn ($topic) => str_starts_with($topic['subject'], $label.':'))->groupBy('subject', true)->sortKeys() as $group => $levelTopics)
<details @if(array_intersect(array_keys($fs[$subject]['topics'] ?? []), $levelTopics->keys()->all())) open @endif>
<summary>{{ $group }}</summary>
@foreach($levelTopics->groupBy('area', true) as $area => $areaTopics)
<p><strong>{{ $area }}</strong></p>
@foreach($areaTopics->sortBy('topic') as $id => $topic)
@php($existingTopic = collect(\App\Support\FunctionalSkillsSetup82::topicNames($topic))->map(fn ($name) => ($assignedTopics ?? null)?->get(implode('|', [$subject, explode(': ', $group)[1], $name])))->first(fn ($match) => $match !== null))
@if($existingTopic)
    <p>{{ $topic['topic'] }} · {{ $existingTopic->planned_hours }} planned hours already assigned</p>
@else
    <label for="fs-topic-{{$id}}">{{ $topic['topic'] }}</label>
    <input id="fs-topic-{{$id}}" type="number" step="0.01" min="0" max="9999" name="data[{{$subject}}][topics][{{$id}}]" value="{{$fs[$subject]['topics'][$id]??''}}">
@endif
@endforeach
@endforeach
</details>
@endforeach
</details></fieldset>
@endforeach
