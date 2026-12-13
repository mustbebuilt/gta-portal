@extends('layout')
@section('title', 'Review signing')
@section('content')
<header class="page-heading">
    <div><h1>Review signing</h1><p>See who still needs to sign. Reviews complete automatically at the third valid signature.</p></div>
</header>
<form method="get" class="toolbar">
    <label>Show
        <select name="filter">
            @foreach(['open'=>'Open', 'mine'=>'Waiting for me', 'all'=>'All', 'Draft'=>'Private drafts', 'Released'=>'Waiting for signatures', 'All signed'=>'Completion needs checking', 'Checked'=>'Complete', 'sampled'=>'Quality sampled', 'Declined'=>'Declined', 'Withdrawn'=>'Withdrawn'] as $key => $label)
                <option value="{{ $key }}" @selected($filter === $key)>{{ $label }}</option>
            @endforeach
        </select>
    </label>
    <button>Apply filter</button>
</form>
<section class="panel" aria-label="Reviews">
    @forelse($rows as $packet)
        @php
            $expired = in_array($packet->state, ['Draft', 'Released', 'All signed'], true) && $packet->expires_on->lt(today());
            $waiting = $packet->signers->where('state', 'Pending');
            $mySignature = $waiting->contains('user_id', auth()->id());
            $waitingFor = collect(\App\Support\ElectronicReviews::ROLES)->only($waiting->pluck('role')->all())->join(', ', ' and ');
        @endphp
        <article class="work-row">
            <div>
                <h2><a href="{{ route('electronic-reviews.show', $packet) }}">{{ $packet->apprentice->first_name }} {{ $packet->apprentice->last_name }}</a></h2>
                <p>{{ $packet->apprentice->reference }} · Review {{ $packet->progress_review_draft_id }}</p>
                @if($expired)
                    <p><strong>Signing window expired</strong> · {{ $packet->expires_on->format('d M Y') }}</p>
                @elseif($packet->state === 'Released')
                    <p><strong>{{ $mySignature ? 'Your signature is needed' : 'Waiting for '.$waitingFor }}</strong> · {{ $packet->signers->where('state', 'Signed')->count() }} of 3 signed · Sign by {{ $packet->expires_on->format('d M Y') }}</p>
                @else
                    <p><strong>{{ match ($packet->state) {
                        'Draft' => 'Ready to check and release',
                        'All signed' => 'Completion needs checking (3 of 3 signed)',
                        'Checked' => 'Review complete',
                        'Declined' => 'GTA needs to review a declined signature',
                        default => $packet->state,
                    } }}</strong></p>
                @endif
            </div>
            <div class="toolbar">
                @if($packet->state === 'Checked')
                    <a class="button" href="{{ route('electronic-reviews.pdf', $packet) }}">Completed PDF</a>
                @endif
                <a class="button {{ $mySignature ? 'primary' : '' }}" href="{{ route('electronic-reviews.show', $packet) }}">{{ $mySignature ? 'Read and sign the review' : 'Open review' }}</a>
            </div>
        </article>
    @empty
        <p>No reviews match this view.</p>
    @endforelse
</section>
{{ $rows->links() }}
@endsection
