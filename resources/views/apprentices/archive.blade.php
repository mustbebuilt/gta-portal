@extends('layout')
@section('title', 'Apprentice archive')
@section('content')
<header class="page-heading">
    <div><h1>{{ $waiting ? 'Closed – awaiting archive' : 'Apprentice archive' }}</h1><p>Completed programmes and their retained evidence.</p></div>
    <a class="button" href="{{ route('apprentices.index') }}">Back to apprentices</a>
</header>
<nav class="toolbar" aria-label="Archive views">
    <a class="button" @if($waiting) aria-current="page" @endif href="{{ route('apprentices.archive', ['view' => 'awaiting']) }}">Closed – awaiting archive</a>
    <a class="button" @unless($waiting) aria-current="page" @endunless href="{{ route('apprentices.archive') }}">Archived programmes</a>
</nav>
<section class="panel">
    <div class="table-scroll"><table>
        <thead><tr><th scope="col">Apprentice</th><th scope="col">Programme</th><th scope="col">Grade</th><th scope="col">EPA attempt</th><th scope="col">Achievement date</th></tr></thead>
        <tbody>
        @forelse($records as $record)
            @php($outcome = $outcomes->get($record->id)->context)
            <tr>
                <td><a href="{{ route('apprentices.close-down', $record) }}">{{ $record->first_name }} {{ $record->last_name }} · {{ $record->reference }}</a></td>
                <td>{{ $record->programmeLabel() ?? 'Not recorded' }}</td>
                <td>{{ $outcome['epa_closure']['grade'] }}</td><td>{{ $outcome['epa_closure']['attempt'] }}</td><td>{{ $outcome['achievementDate'] ?? 'No achievement' }}</td>
            </tr>
        @empty
            <tr><td colspan="5">{{ $waiting ? 'No records awaiting archive.' : 'No archived programmes.' }}</td></tr>
        @endforelse
        </tbody>
    </table></div>
    <div class="pagination">
        @if($records->previousPageUrl())<a class="button" href="{{ $records->previousPageUrl() }}">Previous page</a>@endif
        <span>Page {{ $records->currentPage() }} of {{ $records->lastPage() }}</span>
        @if($records->nextPageUrl())<a class="button" href="{{ $records->nextPageUrl() }}">Next page</a>@endif
    </div>
</section>
@endsection
