@extends('layout')
@section('title', 'Your support plan')
@section('content')
<header class="page-heading">
    <div><h1>Your support plan</h1><p>Version {{ $assessment['version'] }}</p></div>
    <a class="button" href="{{ route('experience.home') }}">Back to My next step</a>
</header>
@include('learning.errors')
<section class="panel">
    <h2>How GTA will support you</h2>
    <dl class="details-grid">
        @foreach(['need' => 'What you need help with', 'impact' => 'Why this support matters',
            'adjustments' => 'What GTA will do', 'delivery_arrangement' => 'Who will help and how often',
            'intended_outcome' => 'What we want to improve', 'starts_on' => 'Support starts', 'ends_on' => 'Expected end'] as $key => $label)
            @if(filled($assessment[$key] ?? null))
                <div><dt>{{ $label }}</dt><dd>{{ $assessment[$key] }}</dd></div>
            @endif
        @endforeach
    </dl>
</section>
<section class="panel">
    @if($agreement)
        <h2>You signed your support plan</h2>
        <p>{{ $agreement['signature'] ?? '' }} · {{ $agreement['agreed_on'] }}</p>
        <p>{{ $agreement['sharing_label'] ?? '' }}</p>
    @else
        <h2>Agree and sign</h2>
        <form method="post" action="{{ route('experience.als-agreement.sign', $plan) }}">
            @csrf
            <input type="hidden" name="assessment_version" value="{{ $assessment['version'] }}">
            <label>What may GTA share with your employer?
                <select name="sharing_limit" required>
                    <option value="">Choose an option</option>
                    @foreach($sharingOptions as $key => $label)
                        <option value="{{ $key }}" @selected(old('sharing_limit') === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label>Type your full name <input name="signature" value="{{ old('signature') }}" maxlength="255" required autocomplete="name"></label>
            <label class="check"><input type="checkbox" name="confirmed" value="1" required @checked(old('confirmed'))> I have read this support plan and agree to it.</label>
            <button class="primary">Sign and return to GTA</button>
        </form>
    @endif
</section>
@endsection
