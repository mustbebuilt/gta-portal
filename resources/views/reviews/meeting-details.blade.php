<div class="form-grid">
    <label>Actual meeting date
        <input type="date" name="fields[reviewDate]" max="{{ today()->toDateString() }}" value="{{ $fieldValue('reviewDate', $automatedDefaults['reviewDate'] ?? '') }}">
    </label>
</div>
<details @if(!$forParticipant && $errors->hasAny(['fields.trainingFrom', 'fields.tutor', 'fields.mentor', 'fields.employerRep', 'fields.method'])) open @endif>
    <summary>Meeting details</summary>
    <div class="form-grid">
        <label>Training period from
            <input type="date" name="fields[trainingFrom]" @if($apprentice->start_date ?? null) min="{{ $apprentice->start_date->toDateString() }}" @endif max="{{ today()->toDateString() }}" value="{{ $fieldValue('trainingFrom', $automatedDefaults['trainingFrom'] ?? '') }}">
        </label>
        @foreach(['tutor' => 'Tutor', 'mentor' => 'Learning & Progress Mentor', 'employerRep' => 'Employer representative'] as $key => $label)
            <label>{{ $label }}
                <input name="fields[{{ $key }}]" value="{{ $fieldValue($key, $automatedDefaults[$key] ?? '') }}" maxlength="20000">
            </label>
        @endforeach
        <label>Meeting method
            <select name="fields[method]">
                <option value="">Choose</option>
                @foreach(['Face to face', 'Video meeting', 'Telephone', 'Email'] as $method)
                    <option @selected($fieldValue('method') === $method)>{{ $method }}</option>
                @endforeach
            </select>
        </label>
    </div>
</details>
