@extends('pdf.layout')
@section('title', 'Progress Review Reconciliation Chronology Addendum')
@section('content')
<h1>Progress Review — Reconciliation Chronology Addendum</h1>
<p><strong>Separately dated explanatory record.</strong> Issued {{ $issuedAt->timezone(config('app.timezone'))->format('d M Y H:i:s T') }} ({{ $issuedAt->toIso8601String() }}).</p>
<div class="notice">
    <p>This addendum accompanies the locked retained signed review PDF without altering its bytes, signatures, or SHA-256 hash. No re-signing was performed.</p>
    <p>Original retained signed PDF SHA-256: <code>{{ $chronology['original_file_sha256'] }}</code></p>
</div>
<h2>Review Record</h2>
<p>Apprentice: {{ $chronology['apprentice_name'] }} ({{ $chronology['apprentice_reference'] }})</p>
<p>Review {{ $chronology['review_id'] }} · Frozen version {{ $chronology['review_version'] }} · Signed record #{{ $chronology['record_id'] }} · Packet {{ $chronology['packet_id'] }}</p>
<h2>Verified Chronology</h2>
<ul>
    <li><strong>Actual meeting date:</strong> {{ $chronology['meeting_date'] ? \Carbon\Carbon::parse($chronology['meeting_date'])->format('d M Y') : 'Not recorded' }}</li>
    <li><strong>Final participant signature recorded:</strong> {{ $chronology['final_signed_at']->timezone(config('app.timezone'))->format('d M Y H:i:s T') }} ({{ $chronology['final_signed_at']->toIso8601String() }})</li>
    <li><strong>Legacy completion reconciled:</strong> {{ $chronology['reconciled_at']->timezone(config('app.timezone'))->format('d M Y H:i:s T') }} ({{ $chronology['reconciled_at']->toIso8601String() }})</li>
    <li><strong>Tracked next review reference:</strong> {{ $chronology['next_due'] ? \Carbon\Carbon::parse($chronology['next_due'])->format('d M Y') : 'Not recorded' }} (actual meeting date plus 70 days)</li>
</ul>
<h2>Recorded Participant Signatures</h2>
<ul>
    @foreach($chronology['signers'] as $signer)
        <li>{{ ucfirst($signer['role']) }} — {{ $signer['name'] }} — Signed {{ $signer['attested_at']?->timezone(config('app.timezone'))->format('d M Y H:i:s T') }} ({{ $signer['attested_at']?->toIso8601String() }})</li>
    @endforeach
</ul>
<p>Where the locked retained signed PDF generated during reconciliation displays the reconciliation timestamp as completion, the verified final participant signature date and time above governs when all three signatures were completed.</p>
@endsection
