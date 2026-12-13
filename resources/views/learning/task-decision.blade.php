@php($draft = is_array($task->marking_draft) ? $task->marking_draft : [])
<section class="panel" id="task-decision">
    <h2>{{ $isKnowledge ? 'Record paper test result' : 'GTA tutor decision' }}</h2>
    @php($mentorStatus = \App\Support\TaskPresentation::mentorVerificationStatus($task))
    @if($mentorStatus)
        <p class="notice" data-mentor-verification-status><strong>Workplace mentor verification:</strong> <span class="status {{ $mentorStatus['recorded'] ? 'achieved' : 'neutral' }}">{{ $mentorStatus['label'] }}</span> — {{ $mentorStatus['detail'] }}</p>
    @endif
    @unless($isKnowledge)
        <p>Approve the whole task, or return it with the specific changes the apprentice needs to make.</p>
    @endunless
    <form method="post" enctype="multipart/form-data" data-marking-decision data-in-memory-save action="{{ route('tasks.decide', ['task'=>$task, ...\App\Support\Workday83::returnParameters(request())]) }}">
        @csrf
        <input type="hidden" name="version" value="{{ $task->version }}">
        @foreach($queue ?? [] as $key => $value)
            <input type="hidden" name="queue[{{ $key }}]" value="{{ $value }}">
        @endforeach
        @if($isKnowledge)
            <div class="form-grid">
                <div class="full"><label for="test-title">Paper test title</label><textarea id="test-title" name="test_title" rows="2" required>{{ old('test_title', $draft['test_title'] ?? ($task->template['testTitleDefault'] ?? '')) }}</textarea></div>
                <div><label for="marks-achieved">Marks achieved</label><input id="marks-achieved" name="marks_achieved" type="number" min="0" step="any" value="{{ old('marks_achieved', $draft['marks_achieved'] ?? '') }}" required></div>
                <div><label for="marks-available">Marks available</label><input id="marks-available" name="marks_available" type="number" min="0.01" step="any" value="{{ old('marks_available', $draft['marks_available'] ?? '') }}" required></div>
                <div class="full"><label for="test-evidence-reference">Paper evidence reference (optional)</label><input id="test-evidence-reference" name="test_evidence_reference" value="{{ old('test_evidence_reference', $draft['test_evidence_reference'] ?? '') }}" maxlength="2000"></div>
            </div>
        @else
            @include('learning.fields', ['fields'=>\App\Support\TaskPresentation::decisionFields($task),'values'=>[],'readonly'=>false])
        @endif
        <div class="form-grid">
            <div><label for="decision">{{ $isKnowledge ? 'Outcome' : 'Whole-task decision' }}</label>
                <select id="decision" name="decision" required>
                    <option value="">Choose</option>
                    <option value="Approved" @selected(old('decision', $draft['decision'] ?? '') === 'Approved')>{{ $isKnowledge ? 'Pass' : 'Approve task' }}</option>
                    <option value="Referred" @selected(old('decision', $draft['decision'] ?? '') === 'Referred')>{{ $isKnowledge ? 'Refer' : 'Return for changes' }}</option>
                </select>
            </div>
            <div><label for="decision-date">Assessment date</label><input id="decision-date" name="decision_date" type="date" value="{{ old('decision_date', $draft['decision_date'] ?? ($isKnowledge ? null : today()->toDateString())) }}" required max="{{ today()->toDateString() }}"></div>
            @include('shared.reported-choice', ['choiceLabel'=>'Reason for returning work (if referred)','choiceName'=>'referral_reason_code','choices'=>\App\Support\ReportedChoices::MARKING_REFERRAL,'choiceValue'=>old('referral_reason_code', $draft['referral_reason_code'] ?? null),'choiceWhenReferred'=>true])
            <div class="full">
                <label for="feedback">Feedback for the apprentice (required when returning work)</label>
                <textarea id="feedback" name="feedback" rows="4">{{ old('feedback', $draft['feedback'] ?? '') }}</textarea>
                <details>
                    <summary>Use a feedback template</summary>
                    @include('shared.staff-template-picker', ['pickerLabel'=>'Feedback template','family'=>'marking_feedback','fieldNames'=>['feedback'],'focusToken'=>\App\Support\MarkingFeedback::DETAIL])
                </details>
            </div>
            <div class="full">
                <details class="panel">
                    <summary>Attach permitted tutor observation evidence (optional — camera optional)</summary>
                    <label for="tutor-evidence-file">Choose photo or document (optional, PDF, JPEG, PNG or DOCX up to 15 MB — camera optional)</label>
                    <input id="tutor-evidence-file" name="tutor_evidence" type="file" accept=".pdf,.jpg,.jpeg,.png,.docx">
                    <label for="tutor-evidence-note">Observation evidence note (optional)</label>
                    <textarea id="tutor-evidence-note" name="tutor_evidence_note" rows="2" maxlength="5000">{{ old('tutor_evidence_note', $draft['tutor_evidence_note'] ?? '') }}</textarea>
                    <p class="muted">Avoid faces, registration numbers and confidential customer information. Stored in private portal evidence only.</p>
                </details>
            </div>
        </div>
        <p class="muted" data-save-state="ready" role="status" aria-live="polite">Ready — entries stay on screen until save is confirmed (no offline personal data store).</p>
        <label class="check"><input name="confirmed" value="1" type="checkbox" @checked(old('confirmed')) required> I confirm this decision as {{ auth()->user()->name }}.</label>
        <div class="form-actions">
            <button name="after_save" value="draft" formnovalidate>Save draft</button>
            <button name="after_save" value="stay" @class(['primary'=>$isKnowledge])>Save and stay</button>
            @unless($isKnowledge)<button name="after_save" value="next" class="primary">{{ \App\Support\Workday83::returnParameters(request()) ? 'Save and return to Work today' : 'Save and open next' }}</button>@endunless
            @if($task->due_date)<button name="after_save" value="target" data-referral-target>Save and set follow-up target</button>@endif
        </div>
    </form>
</section>
