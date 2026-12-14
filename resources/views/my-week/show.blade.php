@extends('layout')
@section('title', 'My week at GTA')
@section('content')
<header class="page-heading">
    <div>
        <p class="eyebrow">Weekly apprentice summary</p>
        <h1>{{ $summary ? $summary->subject : 'Your week at GTA' }}</h1>
        @if($summary)
            <p class="muted">Week commencing {{ $summary->week_commencing->format('j F Y') }} · Need help? Call GTA on <strong>{{ config('communications.help_phone', '01302 832831') }}</strong>.</p>
        @endif
    </div>
    <a class="button" href="{{ route('home.index') }}">Back to Home</a>
</header>
@if(! $summary)
    <section class="panel"><p>No weekly summary is prepared yet. Your Monday 09:30 summary appears here whenever you have training sessions, actions, or feedback scheduled.</p></section>
@else
    @php($p = $summary->payload ?? [])
    <div class="dashboard-grid">
        <section class="panel">
            <h2>Current stage &amp; progress</h2>
            <p><strong>Current block:</strong> {{ $p['block_title'] ?? 'Being updated' }}</p>
            <p><strong>Progress indicator:</strong> {{ $p['brag_summary']['rating'] ?? 'Being updated' }} — {{ $p['brag_summary']['note'] ?? 'Being updated' }}</p>
            <p><strong>Recent attendance:</strong> {{ $p['attendance_display'] ?? 'Being updated' }}</p>
            <p><strong>Off-the-job training:</strong> {{ $p['otj']['display'] ?? 'Being updated' }}</p>
            @if(! empty($p['otj']['shortfall_alert']))
                <p class="notice" role="status">Your confirmed off-the-job hours are currently 10% or more behind expected pace. Contact {{ $p['tutor_name'] ?? 'your Tutor' }} to plan catch-up steps.</p>
            @endif
        </section>
        <section class="panel">
            <h2>Upcoming training sessions</h2>
            @forelse($p['sessions'] ?? [] as $s)
                <p><strong>{{ $s['date'] }}</strong> ({{ $s['time'] }}) · {{ $s['title'] }} · {{ $s['centre'] }} ({{ $s['tutor'] }})</p>
            @empty
                <p class="muted">No scheduled training sessions in the next 7 days.</p>
            @endforelse
            @if(! empty($p['appointments']))
                <h3>Upcoming review appointments</h3>
                @foreach($p['appointments'] as $ap)
                    <p><strong>{{ $ap['date'] }}</strong> · {{ $ap['location'] }}</p>
                @endforeach
            @endif
        </section>
    </div>
    <div class="dashboard-grid">
        <section class="panel">
            <h2>Released tasks &amp; marking feedback</h2>
            @forelse($p['released_tasks'] ?? [] as $t)
                <p><strong>{{ $t['reference'] }}</strong> · {{ $t['title'] }} ({{ $t['block'] }}) · Due {{ $t['due_date'] }}</p>
            @empty
                <p class="muted">No open released tasks due.</p>
            @endforelse
            @if(! empty($p['recent_feedback']))
                <h3>Recent feedback</h3>
                @foreach($p['recent_feedback'] as $fb)
                    <p>{{ $fb['title'] }} — <strong>{{ $fb['status'] }}</strong></p>
                @endforeach
            @endif
        </section>
        <section class="panel">
            <h2>SMART priorities, Skills &amp; Recognition</h2>
            @forelse($p['smart_actions'] ?? [] as $a)
                <p><strong>Action {{ $a['number'] }}</strong> · {{ $a['title'] }} (Due {{ $a['due_date'] }})</p>
            @empty
                <p class="muted">No open SMART priority actions.</p>
            @endforelse
            @foreach($p['recognitions'] ?? [] as $rec)
                <p><strong>{{ $rec['title'] }}:</strong> {{ $rec['detail'] }}</p>
            @endforeach
            @foreach($p['functional_skills'] ?? [] as $fs)
                <p><strong>{{ ucfirst((string) $fs['subject']) }}:</strong> {{ $fs['title'] }} ({{ $fs['status'] }})</p>
            @endforeach
        </section>
    </div>
    @if($history->isNotEmpty())
        <section class="panel">
            <h2>Accessible summary history</h2>
            <ul>
                @foreach($history as $item)
                    <li><a href="{{ route('my-week.version', $item) }}">{{ $item->week_commencing->format('j M Y') }} — {{ $item->subject }}</a></li>
                @endforeach
            </ul>
        </section>
    @endif
@endif
@endsection
