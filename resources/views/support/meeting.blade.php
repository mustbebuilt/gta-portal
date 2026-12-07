@extends('layout')
@section('title','Support and Retention meeting')
@section('content')
@php
    $areaLabel = \App\Support\SupportRegisterArea::label($registerArea ?? null);
    $planLabel = \App\Support\SupportRegisterArea::planLabel($registerArea ?? null);
@endphp
<header class="page-heading">
    <div>
        <p class="eyebrow">{{ $areaLabel }}</p>
        <h1>Support and Retention meeting</h1>
    </div>
    <div class="toolbar">
        @if($selected)
            @if($canSupport ?? true)<a class="button" href="{{ route('support.worklist', [...$meetingFilters, 'register' => 'support', 'meeting' => $apprentice->id]) }}" @if(($registerArea ?? null) === 'support') aria-current="page" @endif>Support view</a>@endif
            @if($canRetention ?? true)<a class="button" href="{{ route('support.worklist', [...$meetingFilters, 'register' => 'retention', 'meeting' => $apprentice->id]) }}" @if(($registerArea ?? null) === 'retention') aria-current="page" @endif>Retention view</a>@endif
        @endif
        <a class="button" href="{{ route('support.worklist', $meetingFilters) }}">Back to {{ $areaLabel }}</a>
    </div>
</header>
@include('learning.errors')
@if($selected)
<section class="panel">
    <h2>{{ $apprentice->first_name }} {{ $apprentice->last_name }} · {{ $apprentice->reference }}</h2>
    <p>{{ $selected['due']->count() }} {{ \Illuminate\Support\Str::plural('review', $selected['due']->count()) }} due · {{ $selected['unlinked']->count() }} to check · {{ $remaining }} {{ \Illuminate\Support\Str::plural('apprentice', $remaining) }} after this one</p>
</section>
@if($warning = $selected['attendance_warning'])
<section class="panel">
    <h2>Attendance follow-up</h2>
    <p>Two consecutive missed training sessions.</p>
    <ul>
        @foreach($warning->evidence['attendance'] as $row)
            <li>{{ \Carbon\Carbon::parse($row['date'])->format('j M Y') }}</li>
        @endforeach
    </ul>
    @if(\App\Support\LearningAccess::training(auth()->user(), $apprentice))
        <p><a href="{{ route('attendance.apprentice', $apprentice) }}">Open source attendance</a></p>
    @endif
    <form method="post" action="{{ route('weekly-retention.attendance-action', $warning) }}">
        @csrf
        <label>What needs to happen? <input name="summary" value="{{ old('summary') }}" maxlength="2000" required></label>
        <label>How will we know it’s done? <input name="measure" value="{{ old('measure') }}" maxlength="1000" required></label>
        <div class="form-grid">
            <label>Owner <select name="owner_id" required>
                <option value="">Choose owner</option>
                @foreach($owners as $owner)
                    <option value="{{ $owner->id }}" @selected((int) old('owner_id', auth()->id()) === $owner->id)>{{ $owner->name }}</option>
                @endforeach
            </select></label>
            <label>Due date <input type="date" name="due_date" value="{{ old('due_date') }}" required></label>
        </div>
        <label class="check"><input type="checkbox" name="share_status" value="1" @checked(old('share_status'))> Include the due date and status in staff progress reviews</label>
        <button class="primary">Save attendance action</button>
    </form>
</section>
@endif
@include('support.marker-reviews', ['inMeeting' => true])
@include('support.workspace-actions', ['planTitle' => $planLabel])
<p><a href="{{ route('support.index', ($registerArea ?? null) ? [$apprentice, 'register' => $registerArea] : [$apprentice]) }}">Full {{ strtolower($areaLabel) }} record and history</a></p>
@else<p>This apprentice is no longer in the selected list or is outside your permitted scope. Open the next apprentice or return to the register.</p>@endif
@if($nextMeeting)<p><a class="button primary" href="{{route('support.worklist',[...$meetingFilters,'meeting'=>$nextMeeting['person']->id])}}">Next apprentice · {{$nextMeeting['person']->first_name}} {{$nextMeeting['person']->last_name}}</a></p>@else<p>No further apprentices in this order. Return to the register to check remaining work.</p>@endif
<script src="{{asset('assets/support-workspace.js')}}?v=2" defer></script>
@endsection
