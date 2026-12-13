@extends('layout')
@section('title','Recorded OTJ ledger')
@section('content')
<header class="page-heading"><div><p class="eyebrow">{{ $apprentice->reference }} · {{ $apprentice->first_name }} {{ $apprentice->last_name }}</p><h1>Recorded OTJ ledger</h1><p>Current source records · {{ $summary['date'] }}</p></div><div class="toolbar"><a class="button" href="{{ route('attendance.apprentice',$apprentice) }}">Attendance</a><a class="button" href="{{ route('delivery.show',$apprentice) }}">Individual delivery plan</a><a class="button" href="{{ route('otj.pdf', array_filter(['apprentice' => $apprentice, 'as_of' => $asOf ?? null])) }}">Download ledger PDF</a></div></header>
<section class="panel"><h2>Recorded hours and plan comparison</h2>@include('attendance.otj-headline', ['otjHeadline' => \App\Support\OtjPosition::headline(['summary' => $summary, 'rows' => $rows])])
<details><summary>Hours by source and pace calculation</summary>@include('attendance.otj-summary')</details></section>
@if($needsAttention->isNotEmpty())
<section class="panel" id="pending-otj">
    <h2>OTJ records to check</h2>
    @foreach($needsAttention as $source)
        <article class="work-row">
            <div>
                <strong>{{ $source['title'] }}</strong>
                <p>{{ $source['date'] }} · {{ !empty($source['subjects_missing']) ? 'Confirmed credit — delivered subjects not recorded (staff follow-up needed)' : $source['state'] }}</p>
            </div>
            @if($source['kind'] === 'session' && in_array($source['id'], $registers, true))
                <a class="button" href="{{ route('attendance.show', $source['id']) }}">Open register</a>
            @elseif($source['kind'] === 'extra')
                <a class="button" href="{{ route('extra.index', $apprentice) }}">Open extra training</a>
            @elseif($source['kind'] === 'session')
                <p class="muted">Ask an authorised member of staff to check this register.</p>
            @endif
        </article>
    @endforeach
</section>
@endif
<section class="panel"><h2>Source history</h2><div class="table-wrap"><table><thead><tr><th>Date</th><th>Source</th><th>Delivered subjects</th><th>Status</th><th>Included hours</th><th>Cumulative</th></tr></thead><tbody>
@forelse($rows as $row)
    <tr>
        <td>{{ $row['date'] }}</td>
        <td>{{ $row['kind']==='session'?'Register':'Extra training' }} {{ $row['id'] }} · {{ $row['title'] }}</td>
        <td>
            @if($row['kind'] === 'session')
                @if(!empty($row['delivered_subjects']))
                    {{ $row['delivered_subjects'] }}
                @elseif(!empty($row['subjects_missing']))
                    <span class="muted">Unverified — delivered subjects not recorded (staff follow-up needed)</span>
                @else
                    <span class="muted">—</span>
                @endif
            @else
                {{ $row['title'] }}
            @endif
        </td>
        <td>{{ $row['state'] }}</td>
        <td>{{ number_format($row['minutes']/60,2) }}</td>
        <td>{{ number_format($row['cumulative_minutes']/60,2) }}</td>
    </tr>
@empty
    <tr><td colspan="6">No ended session or occurred extra-training records loaded.</td></tr>
@endforelse
</tbody></table></div><p>Cancelled, withdrawn, future and unconfirmed work does not add hours. Corrections are read from the original records; this ledger creates no duplicate hours.</p></section>
@include('learning.errors')
@if($manage)<section class="panel"><h2>Reviewed historical imports</h2><a class="button" href="{{ route('imports.index') }}">Import history and previews</a>@foreach($importedRecords as $record)<details><summary>{{ $record->training_date->format('d M Y') }} · {{ $record->topic }} · {{ $record->withdrawn_at?'Withdrawn':'Reviewed import' }}</summary><p>Import batch {{ $record->data_import_batch_id }} · {{ $record->evidence_reference }}</p>@if(!$record->withdrawn_at)<form method="post" action="{{ route('imports.withdraw',$record) }}">@csrf<input type="hidden" name="version" value="{{ $record->version }}"><label for="withdraw-import-{{ $record->id }}">Reason for withdrawing this source</label><textarea id="withdraw-import-{{ $record->id }}" name="reason" required></textarea><button>Withdraw imported record</button></form>@endif</details>@endforeach</section>@endif
@endsection
