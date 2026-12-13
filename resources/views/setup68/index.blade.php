@extends('layout')
@section('title','Apprentice setup')
@section('content')
<header class="page-heading"><div><p class="eyebrow">Administration</p><h1>Add apprentice</h1><p>Save a draft and return later.</p></div></header>
<form method="post" action="{{route('setup68.create')}}">@csrf<button class="primary">Start apprentice setup</button></form>
<nav class="toolbar" aria-label="Filter setups by status">
    <a class="button" href="{{ route('setup68.index') }}" @if(empty($state)) aria-current="page" @endif>All ({{ $stateCounts['all'] ?? $drafts->total() }})</a>
    <a class="button" href="{{ route('setup68.index', ['state' => 'Draft']) }}" @if(($state ?? null) === 'Draft') aria-current="page" @endif>In progress ({{ $stateCounts['Draft'] ?? 0 }})</a>
    <a class="button" href="{{ route('setup68.index', ['state' => 'Ready']) }}" @if(($state ?? null) === 'Ready') aria-current="page" @endif>Ready to confirm ({{ $stateCounts['Ready'] ?? 0 }})</a>
    <a class="button" href="{{ route('setup68.index', ['state' => 'Complete']) }}" @if(($state ?? null) === 'Complete') aria-current="page" @endif>Complete ({{ $stateCounts['Complete'] ?? 0 }})</a>
</nav>
<div class="panel"><h2 id="saved-setups-heading">Saved setups</h2><div class="table-scroll" role="region" tabindex="0" aria-labelledby="saved-setups-heading"><table><thead><tr><th>Apprentice</th><th>Status</th><th>Last saved</th><th>Action</th></tr></thead><tbody>@forelse($drafts as $d)<tr><td>{{$d->payload['details']['first_name']??'New'}} {{$d->payload['details']['last_name']??'apprentice'}}</td><td>{{$d->state}}</td><td>{{$d->updated_at}}</td><td><a href="{{ route('setup68.show', $d->state === 'Draft' ? $d : [$d, 7]) }}">{{ in_array($d->state, ['Draft', 'Ready'], true) ? 'Continue setup' : 'Open setup' }}</a></td></tr>@empty<tr><td colspan="4">{{ match ($state ?? null) {
    'Draft' => 'No setups in progress.',
    'Ready' => 'No setups ready to confirm.',
    'Complete' => 'No completed setups yet.',
    default => 'No setups saved yet.',
} }}</td></tr>@endforelse</tbody></table></div>{{$drafts->links()}}</div>
@endsection
