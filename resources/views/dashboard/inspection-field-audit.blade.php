@extends('layout')
@section('title', 'Field & evidence trace audit')
@section('content')
<header class="page-heading">
    <div>
        <p class="eyebrow">Inspection &amp; data governance</p>
        <h1>Handover, Staff Development &amp; Case Study field trace</h1>
        <p>Populated record audit documenting source, calculation, purpose, authority and record need before any field removal. Unproven duplicates remain retained pending evidence.</p>
    </div>
    <div class="toolbar">
        <a class="button" href="{{ route('inspection.index') }}">Back to Inspection overview</a>
        <button type="button" data-print>Print / Save PDF</button>
    </div>
</header>

<section class="panel" data-field-audit-summary>
    <h2>Populated record summary</h2>
    <p>
        Staff handover batches: <strong>{{ $audit['summary']['handover_batches'] }}</strong> ({{ $audit['summary']['handover_applied'] }} applied)
        · Staff development profiles: <strong>{{ $audit['summary']['development_profiles'] }}</strong> (HR content restricted to employee, line manager or CEO)
        · Case studies: <strong>{{ $audit['summary']['case_studies_total'] }}</strong> ({{ $audit['summary']['case_studies_approved'] }} approved anonymised copies)
        · Database columns / fields removed: <strong>{{ $audit['summary']['columns_removed'] }}</strong>
    </p>
</section>

<section class="panel">
    <h2>Field provenance, authority and duplicate-retention audit</h2>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th scope="col">Domain &amp; fields</th>
                    <th scope="col">Populated / verified</th>
                    <th scope="col">Source</th>
                    <th scope="col">Calculation</th>
                    <th scope="col">Purpose</th>
                    <th scope="col">Authority</th>
                    <th scope="col">Record need &amp; duplicate decision</th>
                </tr>
            </thead>
            <tbody>
                @foreach($audit['rows'] as $row)
                    <tr data-field-trace-domain="{{ \Illuminate\Support\Str::slug($row['domain']) }}">
                        <td><strong>{{ $row['domain'] }}</strong><br><small class="muted">{{ $row['field_group'] }}</small></td>
                        <td>{{ $row['populated_count'] }} populated · {{ $row['verified_count'] }} verified</td>
                        <td>{{ $row['source'] }}</td>
                        <td>{{ $row['calculation'] }}</td>
                        <td>{{ $row['purpose'] }}</td>
                        <td>{{ $row['authority'] }}</td>
                        <td><strong>{{ $row['record_need'] }}</strong><br>{{ $row['duplicate_status'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>
@endsection
