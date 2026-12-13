<section class="panel register120-delivery" aria-labelledby="register-delivery-title">
    <h2 id="register-delivery-title">1. Delivery</h2>
    <p class="muted">What did the group learn?</p>
    @if(!empty($plannedLessonPlan))
        @php
            $planCode = trim((string) ($plannedLessonPlan['code'] ?? ''));
            $planTitle = trim((string) ($plannedLessonPlan['title'] ?? ''));
            $planHeading = $planCode !== '' && $planTitle !== '' && ! preg_match('/^'.preg_quote($planCode, '/').'(?:[:\s—–-]|$)/u', $planTitle)
                ? $planCode.' — '.$planTitle
                : ($planTitle !== '' ? $planTitle : $planCode);
        @endphp
        <div class="notice" data-lesson-plan>
            <strong>Planned lesson plan: {{ $planHeading }}</strong>
            @if(!empty($plannedLessonPlan['summary']))<p>{{ $plannedLessonPlan['summary'] }}</p>@endif
            @if(!empty($plannedLessonPlan['eligible_minutes']))<p class="muted">Planned eligible OTJ: {{ $plannedLessonPlan['eligible_minutes'] }} minutes ({{ number_format($plannedLessonPlan['eligible_minutes'] / 60, 2) }} hours) · Version {{ $plannedLessonPlan['version'] ?? '1.0' }}</p>@endif
            @if(!empty($plannedLessonPlan['reconciliation_note']))<p class="muted">{{ $plannedLessonPlan['reconciliation_note'] }}</p>@endif
        </div>
    @elseif(!empty($sowResolution['missing_warning']))
        <div class="notice" data-lesson-plan-missing>{{ $sowResolution['missing_warning'] }}</div>
    @endif
    @if(!empty($sowCatalogue['weeks']))
        @php
            $savedSow = $structuredTraining['scheme_of_work'] ?? null;
            $legacySow = isset($savedSow['week_id']) && $savedSow['week_id'] !== 'outside'
                && !in_array($savedSow['week_id'], array_column($sowCatalogue['weeks'], 'id'), true);
            $selectedSowWeek = old('training.sow_week', $savedSow['week_id'] ?? ($sowDefault['id'] ?? ''));
            $selectedSowOutcome = old('training.sow_outcome', $savedSow['outcome'] ?? 'full');
            $selectedSowReason = old('training.sow_reason', $savedSow['reason'] ?? '');
        @endphp
        <div class="register120-sow">
            <label for="sow-week">Scheme of work block and week</label>
            <p class="register120-sow-meta">
                {{ $sowCatalogue['label'] }}
                @if($sowSuggested)
                    · Suggested next: <strong>{{ $sowSuggested['label'] }}</strong>
                @endif
            </p>
            <select id="sow-week" name="training[sow_week]" data-suggested="{{ $sowSuggested['id'] ?? '' }}" data-saved-week="{{ $savedSow['week_id'] ?? '' }}">
                <option value="">Not linked to a scheme of work week</option>
                @if($legacySow)
                    <option value="{{ $savedSow['week_id'] }}" @selected($selectedSowWeek === $savedSow['week_id'])>Previously recorded · Block {{ $savedSow['block'] }} · Week {{ $savedSow['week'] }} · {{ $savedSow['subject'] }}</option>
                @endif
                @foreach($sowCatalogue['weeks'] as $week)
                    <option value="{{ $week['id'] }}" data-week-subject="{{ $week['subject'] }}" data-otj-minutes="{{ $week['planned_otj_minutes'] ?? '' }}" @selected($selectedSowWeek === $week['id'])>{{ $week['label'] }}</option>
                @endforeach
                <option value="outside" @selected($selectedSowWeek === 'outside')>Outside the scheme of work (record reason below)</option>
            </select>
            @if(!empty($plannedSowWeek))
                <p class="muted" data-planned-week>
                    Planned: <strong>{{ $plannedSowWeek['label'] }}</strong>
                    @if(!empty($savedSow['week_id']) && $savedSow['week_id'] !== $plannedSowWeek['id'])
                        · Actual delivery recorded differs from the plan.
                    @endif
                </p>
            @endif
            <div class="form-grid" style="margin-top:10px">
                <div>
                    <label for="sow-outcome">Planned week delivery</label>
                    <select id="sow-outcome" name="training[sow_outcome]">
                        @foreach(\App\Support\SchemeOfWork120::OUTCOMES as $code => $label)
                            <option value="{{ $code }}" @selected($selectedSowOutcome === $code)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div data-sow-reason-wrap @if(!$errors->has('training.sow_reason') && $selectedSowReason === '' && $selectedSowOutcome === 'full' && ($selectedSowWeek === '' || in_array($selectedSowWeek, [$savedSow['week_id'] ?? '', $sowSuggested['id'] ?? ''], true))) hidden @endif>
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
        $choices = \App\Support\RegisterTopicChoices::class;
        $pickers = $choices::LABELS;
        $byPicker = collect($trainingOptions)->groupBy(fn ($topic) => $topic['picker'] ?? $choices::picker($topic));
        $customByPicker = collect($structuredTraining['items'] ?? [])
            ->filter(fn ($topic) => str_starts_with($topic['subjectId'], 'custom:'))
            ->groupBy(fn ($topic) => $choices::customPicker($topic));
        if ($customByPicker->has('functional_skills') || filled(old('training.functional_skills'))) {
            $pickers['functional_skills'] = 'Other recorded English and maths';
        }
    @endphp
    <p class="muted">Choose the block and week to see linked suggestions. Select the topics the group actually covered.</p>
    <div class="register120-topic-grid">
        @foreach($pickers as $area => $label)
            @php
                $prefix = in_array($area, ['maths', 'english'], true) ? $label.' — ' : '';
                $custom = old("training.{$area}", $customByPicker->get($area, collect())->pluck('label')
                    ->map(fn ($title) => $prefix ? str($title)->after($prefix)->toString() : $title)->implode("\n"));
            @endphp
            <fieldset data-training-area data-picker-area="{{ $area }}" class="register120-topic-area">
                <legend>{{ $label }}</legend>
                <label data-topic-picker hidden>
                    {{ $label }} topic
                    <select aria-label="{{ $label }} topic"><option value="">Choose a subject</option></select>
                </label>
                <ul data-topic-list aria-label="{{ $label }} selected subjects" hidden></ul>
                @if($byPicker->get($area, collect())->isNotEmpty())
                    <details data-topic-fallback>
                        <summary>{{ $area === 'vocational' ? 'Topics from approved plans and schemes of work' : 'Choose subjects' }}</summary>
                        @foreach($byPicker[$area] as $subject)
                            <label class="check"><input type="checkbox" name="training[subjects][]" value="{{ $subject['subjectId'] }}"
                                data-register-topic data-topic-area="{{ $subject['area'] }}" data-topic-label="{{ $subject['displayLabel'] ?? $subject['label'] }}"
                                data-topic-weeks="{{ implode(' ', $subject['weeks'] ?? []) }}"
                                @checked(in_array($subject['subjectId'], $selected, true))> {{ $subject['displayLabel'] ?? $subject['label'] }}</label>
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
                @if($area === 'themes')
                    <div class="register120-ed-tools" data-register-news="{{ route('attendance.news-suggestions', $session) }}">
                        <button type="button" data-news-toggle hidden aria-expanded="false" aria-controls="register-news-panel">Suggest two news stories</button>
                        <div id="register-news-panel" data-news-panel hidden>
                            <div class="register120-ed-cards" data-news-results aria-live="polite"></div>
                            <button type="button" data-news-next hidden>Show other stories</button>
                        </div>
                    </div>
                @endif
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
    <details @if(old('training.embedded_maths_example', $structuredTraining['embedded_maths_example'] ?? '') || old('training.embedded_english_example', $structuredTraining['embedded_english_example'] ?? '')) open @endif>
        <summary>Embedded vocational Maths &amp; English examples (optional)</summary>
        <p class="muted">Record practical Maths or English examples embedded inside vocational teaching. These apply only to participating attendees and never alter planned hours, Functional Skills topic status, or eligible occupational OTJ minutes.</p>
        <div class="form-grid">
            <div>
                <label for="embedded-maths-example">Embedded vocational Maths example</label>
                <textarea id="embedded-maths-example" name="training[embedded_maths_example]" rows="2" maxlength="1000">{{ old('training.embedded_maths_example', $structuredTraining['embedded_maths_example'] ?? '') }}</textarea>
            </div>
            <div>
                <label for="embedded-english-example">Embedded vocational English example</label>
                <textarea id="embedded-english-example" name="training[embedded_english_example]" rows="2" maxlength="1000">{{ old('training.embedded_english_example', $structuredTraining['embedded_english_example'] ?? '') }}</textarea>
            </div>
        </div>
    </details>
    <details @if($errors->has('delivered_learning') || ($session->delivered_learning && !$deliveryDraft)) open @endif>
        <summary>OTJ delivery note</summary>
        <label for="delivered-learning">Eligible occupational learning actually delivered</label>
        <textarea id="delivered-learning" name="delivered_learning" rows="3"
            @if($session->delivered_learning === null && !session()->hasOldInput()) data-delivery-draft @endif>{{ old('delivered_learning', $session->delivered_learning ?? collect($deliveryDraft)->where('area', 'vocational')->pluck('label')->implode("\n")) }}</textarea>
        <p class="muted">Check that the note reflects eligible learning delivered in paid time. Exclude English and maths, breaks and other ineligible activity.</p>
    </details>
</section>
<script src="{{ asset('assets/register-training.js') }}?v=120-topic-options-1" defer></script>
