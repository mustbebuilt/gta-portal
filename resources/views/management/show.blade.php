@extends('layout')
@section('title','Saved management pack')
@section('content')
<header class="page-heading"><div><h1>{{ $pack->title }}</h1><p>Captured by {{ $pack->snapshot['captured_actor']['name']??'Account '.$pack->captured_by }} · {{ $pack->created_at }}. Later source changes are not applied to this copy.</p></div><div class="toolbar"><a class="button primary" href="{{ route('management.trustee', $pack) }}">Condensed Trustee report</a><a class="button" href="{{ route('management.trustee.pdf', $pack) }}">Trustee PDF</a><a class="button" href="{{ route('management.index') }}">Current preview and saved packs</a><a class="button" href="{{ route('management.pdf',$pack) }}">Download fixed PDF</a></div></header>
@include('learning.errors')
@php($snapshot = $pack->snapshot)
@include('reports.headline', [
    'title' => 'Management snapshot',
    'basis' => 'Figures from the selected management snapshot, captured at its stated date and time.',
    'items' => [
        ["Apprentices", $snapshot['summary']['apprentices']],
        ["Awaiting marking", $snapshot['summary']['waiting_tasks']],
        ["Overdue marking", $snapshot['summary']['overdue_marking'], 'exceptions'],
        ["Apprentice records with checks", $snapshot['summary']['records_with_checks'], 'exceptions']
    ],
])
<section class="panel">@include('management.content',['snapshot'=>$pack->snapshot])</section>
<section class="panel" aria-labelledby="pack-commentary-heading">
    <h2 id="pack-commentary-heading">Management commentary attached to this pack</h2>
    @if(!empty($areas))
        @foreach($areas as $areaKey => $areaLabel)
            @php($savedComment = ($commentaries ?? collect())->get($areaKey))
            <article class="work-row">
                <div>
                    <h3>{{ $areaLabel }}</h3>
                    @if($savedComment)
                        <p><strong>Reason:</strong> {{ $savedComment->reason_for_change }}</p>
                        <p><strong>Action:</strong> {{ $savedComment->action_text }}</p>
                        <p class="muted">Owner: {{ $savedComment->owner?->name }} · Expected improvement: {{ $savedComment->expected_improvement_date?->toDateString() }}</p>
                    @else
                        <p class="muted">No commentary saved for this area.</p>
                    @endif
                </div>
                <details>
                    <summary>{{ $savedComment ? 'Update commentary' : 'Add commentary' }}</summary>
                    <form method="post" action="{{ route('management-performance.commentary.store') }}">
                        @csrf
                        <input type="hidden" name="management_pack_id" value="{{ $pack->id }}">
                        <input type="hidden" name="period_key" value="{{ $pack->created_at?->format('Y-m') ?? today()->format('Y-m') }}">
                        <input type="hidden" name="area_key" value="{{ $areaKey }}">
                        <label>Reason for change <textarea name="reason_for_change" required>{{ $savedComment?->reason_for_change }}</textarea></label>
                        <label>Agreed action <textarea name="action_text" required>{{ $savedComment?->action_text }}</textarea></label>
                        <label>Owner <select name="owner_id" required>@foreach($staffOwners ?? [] as $staff)<option value="{{ $staff->id }}">{{ $staff->name }}</option>@endforeach</select></label>
                        <label>Expected improvement date <input type="date" name="expected_improvement_date" value="{{ $savedComment?->expected_improvement_date?->toDateString() ?? today()->addWeeks(4)->toDateString() }}" required></label>
                        <button type="submit" class="primary">Save pack commentary</button>
                    </form>
                </details>
            </article>
        @endforeach
    @endif
</section>
<details><summary>Snapshot identifier</summary><p>{{ $pack->snapshot_hash }}</p></details>
@endsection
