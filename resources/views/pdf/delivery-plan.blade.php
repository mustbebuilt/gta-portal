@extends('pdf.layout')
@section('title','Provider delivery plan')
@section('content')
<h1>Provider-approved individual delivery plan</h1><p>{{ $apprentice->reference }} · {{ $apprentice->first_name }} {{ $apprentice->last_name }}</p><p class="notice">Operational provider approval only. Participant signatures, funding compliance and formal KSB achievement remain separate. This export uses the last current approved snapshot, not draft amendments.</p><p>Approved {{ $approved['approved_at'] }} · Reviewer user {{ $approved['approved_by'] }} · Draft revision {{ $approved['draft_version'] ?? 1 }}</p><p class="muted">Snapshot {{ $approved['hash'] }}</p><p>Programme: {{ $approved['identity']['code']??'Legacy Autocare link' }} · Version {{ $approved['identity']['version']??'1.3' }} · First learning {{ $approved['identity']['start'] }} · Employer {{ $approved['identity']['employer'] }}</p>@php($detailLabels = [
    'source_ref' => 'Controlled individual plan reference',
    'ksb_ref' => 'Curriculum / primary KSB mapping reference',
    'qualifications_ref' => 'Qualification requirements reference',
    'release_ref' => 'Employer release and delivery reference',
    'target_hours' => 'Occupational target hours',
    'basis' => 'Planning basis',
    'practical_end_date' => 'Planned practical end date',
    'apprenticeship_end_date' => 'Planned apprenticeship end date',
    'agreed_dates_source' => 'Agreed dates reference',
    'calculated_practical_end_date' => 'Calculated practical end date',
    'calculated_apprenticeship_end_date' => 'Calculated apprenticeship end date',
    'date_calculation_basis' => 'Date calculation basis',
    'date_override' => 'Date override applied',
    'date_override_reason' => 'Date override reason',
    'date_override_by' => 'Date override recorded by user',
    'date_override_at' => 'Date override recorded at',
    'date_override_below_capacity' => 'Earlier than fallback capacity check',
])
@foreach($approved['details'] as $key => $value)
@if($value !== null && $value !== false && $value !== '')
<p class="label">{{ $detailLabels[$key] ?? str_replace('_', ' ', $key) }}</p>
<p class="answer">{{ is_bool($value) ? ($value ? 'Yes' : 'No') : $value }}</p>
@endif
@endforeach
<h2>Approved block calendar</h2>@foreach($approved['blocks'] as $b)<div class="record"><h3>Block {{ $b['number'] }} · {{ $b['title'] }}</h3><p>{{ $b['start'] }} to {{ $b['end'] }} · Planned occupational hours {{ $b['hours'] }}</p></div>@endforeach
<p>Maths/English, actual attendance, confirmed OTJ and qualification results remain separately recorded. Planned hours do not establish delivery.</p>
@endsection
