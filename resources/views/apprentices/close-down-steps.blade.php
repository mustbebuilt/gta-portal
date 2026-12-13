@php
    $sections = ['Final Gateway', 'Book EPA', 'EPA result', 'Completion', 'Archive'];
    $current = match ($stage) {
        'gateway' => 0, 'book' => 1, 'result' => 2,
        'completion', 'achievement', 'close' => 3, default => 4,
    };
    $grade = $flow['final_result']['result'] ?? null;
    $passed = in_array($grade, $grades, true);
    $recheckGateway = $stage === 'book' && empty($flow['first_booking_at']) && !$gatewayConfirmed;
    $recheckCompletion = $admin && in_array($stage, ['achievement', 'close'], true)
        && ($flow['completion']['start_date'] !== $apprentice->start_date?->toDateString());
    $formStage = $recheckGateway ? 'gateway' : ($recheckCompletion ? 'completion' : ($stage === 'closed' ? 'archive' : $stage));
@endphp

<nav class="panel" aria-label="Close-down stages">
    <ol class="toolbar">
        @foreach($sections as $index => $section)
            <li @if($index === $current) aria-current="step" @endif>
                @if($index === $current)<strong>{{ $section }}</strong>@else{{ $section }}@endif
            </li>
        @endforeach
    </ol>
</nav>

<section class="panel">
    <h2>{{ match ($formStage) {
        'gateway' => 'Final Gateway',
        'book' => $attempts ? 'Book EPA resit or retake' : 'Book end-point assessment',
        'result' => 'Record EPA result',
        'completion', 'achievement', 'close' => 'Completion',
        'archive' => 'Closed – awaiting archive',
        'archived' => 'Archived',
    } }}</h2>
    @if($grade)<p>EPA result <strong>{{ $grade }}</strong></p>@endif

    @if($recheckGateway)
        <p class="notice">Gateway evidence or criteria changed. Recheck and confirm Gateway before recording the booking.</p>
    @endif
    @if($recheckCompletion)
        <p class="notice">The programme start date changed. Review the applicable funding rules and complete the evidence check again.</p>
    @endif

    @if(in_array($stage, ['closed', 'archived'], true))
        <p>Achievement date <strong>{{ $flow['achievement']['date'] ?? 'No achievement' }}</strong></p>
        <p>Actual programme end date {{ $outcome->context['endDate'] }}</p>
    @endif

    @if($formStage === 'gateway')
        @if($gatewayPosition && $gatewayPosition['current'])
            <p>{{ $gatewayPosition['met'] }} of {{ $gatewayPosition['total'] }} approved Gateway checks met.</p>
        @else
            <p>Check and approve the criteria for this apprentice’s standard and cohort first.</p>
        @endif
        <p><a href="{{ route('gateway.show', $apprentice) }}">Open Gateway preparation checks</a></p>
    @endif

    @if($admin && isset($flow['completion']) && !$recheckCompletion)
        <p><a href="{{ route('apprentices.close-down.completion-pack', $apprentice) }}">Download completion pack (PDF)</a></p>
        <details>
            <summary>View completion evidence references</summary>
            <p>Funding rules checked · {{ $flow['completion']['rules_reference'] }}</p>
            <dl>
                @foreach(\App\Support\ProgrammeCloseDown::completionReferences($passed) as $key => $label)
                    <dt>{{ $label }}</dt>
                    <dd>{{ $flow['completion']['evidence'][$key] }}</dd>
                @endforeach
            </dl>
        </details>
    @endif

    @if(!$admin && $current >= 3 && $stage !== 'archived')
        <p>Next action is with admin.</p>
    @elseif($stage !== 'archived' && ($formStage !== 'gateway' || $gatewayCurrent))
        <form method="post" enctype="multipart/form-data" action="{{ route('apprentices.close-down.save', $apprentice) }}">
            @csrf
            <input type="hidden" name="version" value="{{ $outcome?->version ?? 0 }}">
            <input type="hidden" name="step" value="{{ $formStage }}">

            @switch($formStage)
                @case('gateway')
                    <p>Record the formal decision after the relevant parties and assessment organisation have confirmed readiness where required.</p>
                    <label for="cd-ref">Gateway decision reference</label>
                    <input id="cd-ref" name="reference" required maxlength="500" value="{{ old('reference') }}">
                    @foreach($gatewayReferences as $key => $label)
                        <label for="cd-{{ $key }}">{{ $label }} reference</label>
                        <input id="cd-{{ $key }}" name="evidence[{{ $key }}]" value="{{ old('evidence.'.$key) }}" required maxlength="500">
                    @endforeach
                    @break
                @case('book')
                    @php
                        $lastAttemptBooking = !empty($attempts) ? (($attempts[array_key_last($attempts)]['booking'] ?? [])) : [];
                        $carryCentre = old('centre', $lastAttemptBooking['centre'] ?? '');
                        $carryOrganisation = old('organisation', $lastAttemptBooking['organisation'] ?? '');
                    @endphp
                    <p>Record the booking agreed with the assessment organisation. Assessment takes place at GTA.</p>
                    @if(!empty($lastAttemptBooking))
                        <p class="muted" data-retake-carry-forward>Previous centre and assessment organisation carried forward once for retake; enter the new assessment date and booking reference. Independent Gateway approval ({{ $flow['gateway']['reference'] ?? 'recorded' }}) remains preserved.</p>
                    @endif
                    <div class="form-grid">
                        <div><label for="cd-centre">GTA centre</label><select id="cd-centre" name="centre" required>
                            <option value="">Select centre</option>
                            @foreach(['Doncaster', 'Sheffield'] as $centre)
                                <option @selected($carryCentre === $centre)>{{ $centre }}</option>
                            @endforeach
                        </select></div>
                        <div><label for="cd-date">Booked assessment date</label><input id="cd-date" type="date" name="assessment_date" min="{{ today()->toDateString() }}" value="{{ old('assessment_date') }}" required></div>
                        <div><label for="cd-org">Assessment organisation</label><input id="cd-org" name="organisation" value="{{ $carryOrganisation }}" required maxlength="180"></div>
                        <div><label for="cd-ref">Booking reference</label><input id="cd-ref" name="reference" value="{{ old('reference') }}" required maxlength="500"></div>
                    </div>
                    @break
                @case('result')
                    <p>Awaiting result · GTA {{ $flow['booking']['centre'] }} · {{ $flow['booking']['assessment_date'] }}</p>
                    <p>{{ $flow['booking']['organisation'] }} · {{ $flow['booking']['reference'] }}</p>
                    <div class="form-grid">
                        <div><label for="cd-assessed">Actual assessment date</label><input id="cd-assessed" type="date" name="assessment_date" value="{{ old('assessment_date', $flow['booking']['assessment_date']) }}" max="{{ today()->toDateString() }}" required></div>
                        <div><label for="cd-received">Result received date</label><input id="cd-received" type="date" name="received_date" value="{{ old('received_date') }}" max="{{ today()->toDateString() }}" required></div>
                        <div><label for="cd-result">EPA result</label><select id="cd-result" name="result" required>
                            <option value="">Select result</option>
                            @foreach([...$grades, 'Further assessment needed', 'Not achieved'] as $result)
                                <option @selected(old('result') === $result)>{{ $result }}</option>
                            @endforeach
                        </select></div>
                        <div><label for="cd-ref">EPA result evidence reference</label><input id="cd-ref" name="reference" value="{{ old('reference') }}" required maxlength="500"></div>
                    </div>
                    @break
                @case('completion')
                    <p>Funding rules · <a href="{{ $funding[1] }}">{{ $funding[0] }}</a></p>
                    <p>Gateway decision reference · {{ $flow['gateway']['reference'] }}<br>EPA result evidence · {{ $flow['final_result']['reference'] }}</p>
                    <p><a href="{{ route('plans.show', $apprentice) }}">Open training plan records</a>
                        · <a href="{{ route('otj.show', $apprentice) }}">Open off-the-job training evidence</a></p>
                    <p>Enter the source or PDF page for each item. Where an item does not apply, record the applicable rule and reason.</p>
                    <label for="cd-rules">Funding rules version and reference checked</label>
                    <input id="cd-rules" name="rules_reference" value="{{ old('rules_reference') }}" required maxlength="500">
                    @foreach(\App\Support\ProgrammeCloseDown::completionReferences($passed) as $key => $label)
                        <label for="cd-{{ $key }}">{{ $label }}</label>
                        <input id="cd-{{ $key }}" name="evidence[{{ $key }}]" required maxlength="500" value="{{ old('evidence.'.$key, $flow['completion']['evidence'][$key] ?? null) }}">
                    @endforeach
                    <label for="cd-pack">Completion pack (PDF)</label>
                    <input id="cd-pack" name="completion_pack" type="file" accept=".pdf,application/pdf" required>
                    @break
                @case('achievement')
                    <label for="cd-achievement">Verified achievement date</label>
                    <input id="cd-achievement" type="date" name="achievement_date" value="{{ old('achievement_date') }}" required>
                    @break
                @case('close')
                    <p>Achievement date <strong>{{ $flow['achievement']['date'] ?? 'No achievement' }}</strong></p>
                    <div class="form-grid">
                        <div><label for="cd-end">Actual programme end date</label><input id="cd-end" name="end_date" type="date" value="{{ old('end_date') }}" required></div>
                        <div><label for="cd-employment">Employment at exit</label><select id="cd-employment" name="exit_employment" required>
                            <option value="">Choose status</option>
                            @foreach($employmentChoices as $choice)
                                <option @selected(old('exit_employment') === $choice)>{{ $choice }}</option>
                            @endforeach
                        </select></div>
                    </div>
                    @break
            @endswitch

            @if(in_array($formStage, ['gateway', 'book', 'completion', 'close', 'archive'], true))
                <label class="check">
                    <input type="checkbox" name="confirmed" value="1" required>
                    {{ match ($formStage) {
                        'gateway' => 'The applicable evidence and formal Gateway confirmations are in place.',
                        'book' => 'The assessment organisation has confirmed this booking.',
                        'completion' => 'I checked the complete evidence pack against the applicable funding rules.',
                        'close' => 'I have checked the Completion evidence and programme outcome.',
                        'archive' => 'This closed record is ready for archive.',
                    } }}
                </label>
            @endif
            <div class="form-actions"><button class="primary">{{ match ($formStage) {
                'gateway' => 'Confirm Gateway',
                'book' => 'Save EPA booking',
                'result' => 'Save EPA result',
                'completion' => 'Save Completion evidence',
                'achievement' => 'Record achievement date',
                'close' => 'Close record',
                'archive' => 'Archive record',
            } }}</button></div>
        </form>
    @endif
</section>
