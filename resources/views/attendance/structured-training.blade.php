<section class="panel">
    <h2>What did the group learn?</h2>
    @if(!empty($sowCatalogue['weeks']))
        @php
            $savedSow = $structuredTraining['scheme_of_work'] ?? null;
            $selectedSowWeek = old('training.sow_week', $savedSow['week_id'] ?? ($sowSuggested['id'] ?? ''));
            $selectedSowOutcome = old('training.sow_outcome', $savedSow['outcome'] ?? 'full');
            $selectedSowReason = old('training.sow_reason', $savedSow['reason'] ?? '');
        @endphp
        <div class="register120-sow">
            <label for="sow-week">Scheme of work block and week</label>
            <p class="register120-sow-meta">
                {{ $sowCatalogue['label'] }}
                @if($sowSuggested)
                    · Suggested next: <strong>Block {{ $sowSuggested['block'] }} · Week {{ $sowSuggested['week'] }} · {{ $sowSuggested['subject'] }}</strong>
                @endif
            </p>
            <select id="sow-week" name="training[sow_week]" data-suggested="{{ $sowSuggested['id'] ?? '' }}">
                <option value="">Not linked to a scheme of work week</option>
                @foreach($sowCatalogue['weeks'] as $week)
                    <option value="{{ $week['id'] }}" @selected($selectedSowWeek === $week['id'])>{{ $week['label'] }}</option>
                @endforeach
                <option value="outside" @selected($selectedSowWeek === 'outside')>Outside the scheme of work (record reason below)</option>
            </select>
            <div class="form-grid" style="margin-top:10px">
                <div>
                    <label for="sow-outcome">Planned week delivery</label>
                    <select id="sow-outcome" name="training[sow_outcome]">
                        @foreach(\App\Support\SchemeOfWork120::OUTCOMES as $code => $label)
                            <option value="{{ $code }}" @selected($selectedSowOutcome === $code)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div data-sow-reason-wrap @if(!$errors->has('training.sow_reason') && $selectedSowReason === '' && $selectedSowOutcome === 'full' && ($selectedSowWeek === '' || $selectedSowWeek === ($sowSuggested['id'] ?? ''))) hidden @endif>
                    <label for="sow-reason">Reason for partial delivery or sequence change</label>
                    <input id="sow-reason" name="training[sow_reason]" maxlength="500" value="{{ $selectedSowReason }}">
                </div>
            </div>
        </div>
    @endif
    @if(filled($plannedOtherSubject) && !session()->hasOldInput())
        <p>Other planned subject: <strong>{{ $plannedOtherSubject }}</strong>. Add it as a custom note in the right area if it was delivered.</p>
    @endif
    @if($deliveryDraft)
        <p>The planned subjects are already selected. Keep the topics taught in full and add a custom note for anything else.</p>
    @endif
    @php
        $selected = old('training') !== null ? (array) old('training.subjects', []) : array_column($structuredTraining['items'] ?? $deliveryDraft, 'subjectId');
        $byArea = collect($trainingOptions)->groupBy('area');
    @endphp
    <div class="form-grid">
        @foreach(\App\Support\RegisterTraining::AREAS as $area => $label)
            @php($custom = old("training.{$area}", collect($structuredTraining['items'] ?? [])->where('area', $area)->filter(fn ($item) => str_starts_with($item['subjectId'], 'custom:'))->pluck('label')->implode("\n")))
            <fieldset data-training-area>
                <legend>{{ $label }}</legend>
                <label data-topic-picker hidden>
                    {{ $label }} subject
                    <select aria-label="{{ $label }} subject"><option value="">Choose a subject</option></select>
                </label>
                <ul data-topic-list aria-label="{{ $label }} selected subjects" hidden></ul>
                @if($byArea->get($area, collect())->isNotEmpty())
                    <details data-topic-fallback>
                        <summary>{{ $area === 'vocational' ? 'Topics from approved plans and schemes of work' : 'Choose subjects' }}</summary>
                        @foreach($byArea[$area] as $subject)
                            <label class="check"><input type="checkbox" name="training[subjects][]" value="{{ $subject['subjectId'] }}"
                                data-register-topic data-topic-area="{{ $area }}" data-topic-label="{{ $subject['label'] }}"
                                @checked(in_array($subject['subjectId'], $selected, true))> {{ $subject['label'] }}</label>
                        @endforeach
                    </details>
                @endif
                <details data-training-custom @if(filled($custom)) open @endif>
                    <summary>Custom or partial delivery</summary>
                    @if($area === 'vocational' && !$session->planned_subjects)
                        <button type="button" data-use-planned-training hidden>Use planned vocational training</button>
                        <template id="planned-training-copy">{{ $session->planned_learning }}</template>
                    @endif
                    <label>{{ $label }} custom note
                        <textarea name="training[{{ $area }}]" rows="2">{{ $custom }}</textarea>
                    </label>
                </details>
                @if($area === 'themes' && !empty($edPrompts))
                    <div class="register120-ed-tools">
                        <button type="button" data-ed-suggest-toggle aria-expanded="false" aria-controls="register120-ed-panel" hidden>Suggest two discussion prompts</button>
                        <div id="register120-ed-panel" data-ed-suggest-panel hidden>
                            <div class="register120-ed-cards" data-ed-suggest-cards aria-live="polite"></div>
                        </div>
                        <script type="application/json" id="register120-ed-prompts-data">{!! json_encode($edPrompts, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
                    </div>
                @endif
            </fieldset>
        @endforeach
    </div>
    <details @if($errors->has('delivered_learning') || ($session->delivered_learning && !$deliveryDraft)) open @endif>
        <summary>OTJ delivery note</summary>
        <label for="delivered-learning">Eligible occupational learning actually delivered</label>
        <textarea id="delivered-learning" name="delivered_learning" rows="3"
            @if($session->delivered_learning === null && !session()->hasOldInput()) data-delivery-draft @endif>{{ old('delivered_learning', $session->delivered_learning ?? collect($deliveryDraft)->where('area', 'vocational')->pluck('label')->implode("\n")) }}</textarea>
        <p class="muted">Check that the note reflects eligible learning delivered in paid time. Exclude English and maths, breaks and other ineligible activity.</p>
    </details>
</section>
<script src="{{ asset('assets/register-training.js') }}?v=110" defer></script>
