@extends('layout')
@section('title', 'My staff priorities digest')
@section('content')
<header class="page-heading">
    <div>
        <p class="eyebrow">Daily 09:00 staff summary</p>
        <h1>Your staff priorities</h1>
        @if($digest)
            <p class="muted">Summary for {{ \Illuminate\Support\Carbon::parse($digest->digest_date)->format('j F Y') }} · One combined list across your assigned GTA duties.</p>
        @endif
    </div>
    <a class="button" href="{{ route('attention.index') }}">Open Needs attention queue</a>
</header>
@if(! $digest)
    <section class="panel"><p>No daily priority digest is recorded yet. Your weekday 09:00 UK summary appears here when you have open items.</p></section>
@else
    <section class="panel">
        <h2>Open items ({{ $digest->item_count }})</h2>
        <ul>
            @foreach($digest->items ?? [] as $item)
                <li>
                    <a href="{{ $item['url'] ?? route('attention.index') }}">{{ $item['label'] }}</a>
                </li>
            @endforeach
        </ul>
    </section>
    @if($history->isNotEmpty())
        <section class="panel">
            <h2>Recent daily summaries</h2>
            <ul>
                @foreach($history as $row)
                    <li>{{ \Illuminate\Support\Carbon::parse($row->digest_date)->format('j M Y') }} — {{ $row->item_count }} priority group(s)</li>
                @endforeach
            </ul>
        </section>
    @endif
@endif
@endsection
