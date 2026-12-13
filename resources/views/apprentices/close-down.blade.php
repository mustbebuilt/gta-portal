@extends('layout')
@section('title', 'Programme outcome')
@section('content')
@php
    $attentionReturn = request()->query('return');
    $safeAttentionReturn = is_string($attentionReturn)
        && str_starts_with($attentionReturn, url('/needs-attention'))
        ? $attentionReturn
        : null;
@endphp
<header class="page-heading">
    <div>
        <p class="eyebrow">{{ $apprentice->first_name }} {{ $apprentice->last_name }} · {{ $apprentice->reference }}</p>
        <h1>{{ $guided ? 'Apprentice Close-down' : 'Programme outcome' }}</h1>
        <p>{{ $apprentice->programmeLabel() ?? 'Programme not recorded' }}</p>
    </div>
    <div class="toolbar">
        @if($safeAttentionReturn)
            <a class="button" href="{{ $safeAttentionReturn }}">Back to Needs attention</a>
        @endif
        <a class="button" href="{{ route('apprentices.show', $apprentice) }}">Apprentice record</a>
        @if($admin)<a class="button" href="{{ route('apprentices.archive') }}">Apprentice archive</a>@endif
    </div>
</header>
@include('learning.errors')

@php
    $canRecordLeaving = $admin && !$closure && !$endedWithoutAchievement && ($outcome?->context['status'] ?? null) !== 'Completed';
    $canRecordEpa = $admin && !$guided && !$closure && !$endedWithoutAchievement && $number;
@endphp

@if(\App\Support\LeaverDestinations::can(auth()->user(), $apprentice) && \App\Support\LeaverDestinations::anchor($apprentice, $outcome))
    <p><a class="button" href="{{ route('destinations.show', $apprentice) }}">Open leaver follow-up</a></p>
@endif

@if($canRecordLeaving || $canRecordEpa)
    <nav class="toolbar" aria-label="Choose a programme outcome">
        @if($canRecordEpa)
            <a @class(['button', 'primary' => $entry === 'epa']) @if($entry === 'epa') aria-current="page" @endif href="{{ route('apprentices.close-down', ['apprentice' => $apprentice, 'entry' => 'epa']) }}">Record EPA result</a>
        @endif
        @if($canRecordLeaving)
            <a @class(['button', 'primary' => $entry === 'leaving']) @if($entry === 'leaving') aria-current="page" @endif href="{{ route('apprentices.close-down', ['apprentice' => $apprentice, 'entry' => 'leaving']) }}">Record a withdrawal or transfer</a>
        @endif
    </nav>
@endif

@if($canRecordLeaving && $entry === 'leaving' && !$errors->has('version'))
    @include('apprentices.record-leaving')
@endif

@if($closure && !$guided)
<section class="panel">
    <h2>Completed and archived</h2>
    <p><strong>{{ $closure['grade'] }}</strong> on EPA attempt {{ $closure['attempt'] }}.</p>
    <p>Achievement date {{ $outcome->context['achievementDate'] }} · Actual programme end date {{ $outcome->context['endDate'] }}</p>
    <p>Employment at exit · {{ $exitEmployment }} · <a href="{{ route('retention.edit', $apprentice) }}">Update exit details</a></p>
    @if($admin && isset($closure['completion_pack']))
        <p><a href="{{ route('apprentices.close-down.completion-pack', $apprentice) }}">Download completion pack (PDF)</a></p>
    @elseif($admin)
        <p>Completion pack unavailable for this previous closure.</p>
    @endif
</section>
@endif

@if(!$closure && ($outcome?->context['status'] ?? null) === 'Completed')
<section class="panel">
    <h2>Completed</h2>
    <p>Actual programme end date {{ $outcome->context['endDate'] ?? 'Not recorded' }} · Achievement {{ $outcome->context['achievement'] ?? 'Unknown' }}</p>
    <p><a href="{{ route('retention.edit', $apprentice) }}">View reporting details</a></p>
</section>
@endif

@if($endedWithoutAchievement)
<section class="panel">
    <h2>{{ $outcome->context['status'] }}</h2>
    <p>Actual programme end date {{ $outcome->context['endDate'] ?? 'Not recorded' }} · Employment at exit {{ $exitEmployment }}</p>
    @if($outcome->context['status'] === 'Withdrawn')<p>Reason {{ $outcome->context['reason'] ?? 'Not established' }}</p>@endif
    <p><a href="{{ route('retention.edit', $apprentice) }}">View reporting details or correct the record</a></p>
</section>
@elseif(!$closure && $errors->has('version'))
<p><a class="button" href="{{ route('apprentices.close-down', $apprentice) }}">Reload programme outcome</a></p>
@elseif($canRecordEpa && $entry === 'epa')
<section class="panel">
    <h2>{{ $draft ? 'Update' : 'Record' }} EPA attempt {{ $number }}</h2>
    <p>The programme stays open while a result is awaited or after an unsuccessful attempt.</p>
    <form method="post" enctype="multipart/form-data" action="{{ route('apprentices.close-down.save', $apprentice) }}" data-epa-attempt>
        @csrf
        <input type="hidden" name="version" value="{{ $outcome?->version ?? 0 }}">
        <div class="form-grid">
            <div>
                <label for="epa-assessment">Assessment date</label>
                <input id="epa-assessment" type="date" name="assessment_date" max="{{ today()->toDateString() }}" required value="{{ old('assessment_date', $draft['assessment_date'] ?? '') }}">
            </div>
            <div>
                <label for="epa-result">EPA result</label>
                <select id="epa-result" name="result" required>
                    @foreach(['Awaiting result', 'Unsuccessful', ...$grades] as $result)
                    <option @selected(old('result', $draft['result'] ?? 'Awaiting result') === $result)>{{ $result }}</option>
                    @endforeach
                </select>
            </div>
            <div data-epa-received>
                <label for="epa-received">Result received date</label>
                <input id="epa-received" type="date" name="received_date" max="{{ today()->toDateString() }}" value="{{ old('received_date') }}">
            </div>
            <div data-epa-achievement>
                <label for="epa-achievement">Confirmed achievement date</label>
                <input id="epa-achievement" type="date" name="achievement_date" max="{{ today()->toDateString() }}" value="{{ old('achievement_date', $outcome?->context['achievementDate'] ?? null) }}">
            </div>
            <div data-epa-achievement>
                <label for="epa-end">Actual programme end date</label>
                <input id="epa-end" type="date" name="end_date" max="{{ today()->toDateString() }}" value="{{ old('end_date', $outcome?->context['endDate'] ?? null) }}">
            </div>
        </div>
        <div data-epa-achievement>
            <label for="exit-employment">Employment at exit</label>
            <select id="exit-employment" name="exit_employment">
                <option value="">Choose employment status</option>
                @foreach($employmentChoices as $choice)
                    <option @selected(old('exit_employment', $outcome?->context['exitEmployment'] ?? null) === $choice)>{{ $choice }}</option>
                @endforeach
            </select>
            <small>Use the status on the actual programme end date. Employed includes self-employed.</small>
        </div>
        <div data-epa-achievement>
            <label for="completion-pack">Completion pack (PDF)</label>
            <input id="completion-pack" name="completion_pack" type="file" accept=".pdf,application/pdf" aria-describedby="completion-pack-help">
            <small id="completion-pack-help">Scan the completed pack and upload it as one PDF, up to 15 MB. Required to close the programme.</small>
        </div>
        <p data-epa-achievement>Confirming this result marks the programme complete, moves the record to the archive and adds it to the Achievers report.</p>
        <div class="form-actions">
            <button class="primary" name="action" value="record">Save attempt</button>
            <button class="primary" name="action" value="archive" data-epa-achievement>Confirm achievement and archive</button>
        </div>
    </form>
    <script src="{{ asset('assets/epa-close-down.js') }}" defer></script>
</section>
@elseif(!$guided && !$closure && !$number && $entry !== 'leaving')
<section class="panel"><p>All three EPA attempts have been recorded. The programme remains open.</p></section>
@endif
@if($guided && !$endedWithoutAchievement && ($entry !== 'leaving' || !$admin)
    && (!in_array($outcome?->context['status'] ?? null, ['Completed', 'Break in learning'], true) || $closure))
    @include('apprentices.close-down-steps')
@endif
@if($attempts)
<details class="panel">
    <summary>History · EPA attempts ({{ count($attempts) }})</summary>
    <div class="table-scroll"><table>
        <thead><tr><th scope="col">Attempt</th><th scope="col">Centre</th><th scope="col">Assessment organisation</th><th scope="col">Booking reference</th><th scope="col">Assessment date</th><th scope="col">Result</th><th scope="col">Result received date</th></tr></thead>
        <tbody>
        @foreach($attempts as $attempt)
        <tr>
            <td>{{ $attempt['number'] }}</td>
            <td>{{ $attempt['booking']['centre'] ?? '—' }}</td>
            <td>{{ $attempt['booking']['organisation'] ?? '—' }}</td>
            <td>{{ $attempt['booking']['reference'] ?? '—' }}</td>
            <td>{{ $attempt['assessment_date'] }}</td>
            <td>{{ $attempt['result'] }}</td><td>{{ $attempt['received_date'] ?? 'Awaiting result' }}</td>
        </tr>
        @endforeach
        </tbody>
    </table></div>
</details>

@endif
@endsection
