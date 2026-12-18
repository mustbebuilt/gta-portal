@extends('layout')
@section('title', 'Progress review history')
@section('content')
@include('apprentices.profile-header', ['apprentice' => $apprentice, 'activeTab' => 'reviews'])
<header class="page-heading">
    <div>
        <p class="eyebrow">{{ $apprentice->first_name }} {{ $apprentice->last_name }} · {{ $apprentice->reference }}</p>
        <h1>Progress review history</h1>
        <p>
            @if($cycle['next_due'])
                Next tracked review due: {{ \Carbon\Carbon::parse($cycle['next_due'])->format('d M Y') }} (from last checked meeting {{ $cycle['last_meeting'] }})
            @else
                First-review reference: {{ $cycle['first_review_reference'] ?? 'Start date not recorded' }} (no completed review yet)
            @endif
        </p>
    </div>
    <div class="toolbar">
        <a class="button" href="{{ route('reviews.index') }}">Back to review list</a>
        <a class="button" href="{{ route('apprentices.show', $apprentice) }}">Apprentice profile</a>
    </div>
</header>

@if($activeDraft)
    <section class="panel" aria-labelledby="history-continue-draft">
        <h2 id="history-continue-draft">Continue existing draft</h2>
        <p>Review {{ $activeDraft->id }} · Version {{ $activeDraft->version }} · Meeting date {{ $activeDraft->fields['reviewDate'] ?? 'Not yet recorded' }} · Last saved {{ $activeDraft->updated_at->format('d M Y H:i') }}.</p>
        <a class="button primary" href="{{ route('reviews.edit', [$apprentice, $activeDraft]) }}">Continue draft (Review {{ $activeDraft->id }})</a>
    </section>
@elseif($activeSigning)
    <section class="panel" aria-labelledby="history-active-signing">
        <h2 id="history-active-signing">Review ready for signatures</h2>
        <p>Review {{ $activeSigning->id }} · Version {{ $activeSigning->version }} · Meeting date {{ $activeSigning->fields['reviewDate'] ?? 'Not yet recorded' }}.</p>
        <a class="button primary" href="{{ route('reviews.edit', [$apprentice, $activeSigning]) }}">Open review sign-off (Review {{ $activeSigning->id }})</a>
    </section>
@endif

<section class="panel" aria-labelledby="history-records-title">
    <h2 id="history-records-title">Recorded progress reviews</h2>
    @if($reviews->isEmpty())
        <p>No saved progress reviews exist for this apprentice yet.</p>
    @else
        <div class="table-scroll">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Review</th>
                        <th scope="col">Meeting date</th>
                        <th scope="col">Status</th>
                        <th scope="col">Version</th>
                        <th scope="col">Last updated</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($reviews as $item)
                        @php($record = $signedRecords->get($item->id))
                        @php($packet = $packets->get($item->id))
                        <tr>
                            <th scope="row">Review {{ $item->id }}</th>
                            <td>{{ filled($item->fields['reviewDate'] ?? null) ? \Carbon\Carbon::parse($item->fields['reviewDate'])->format('d M Y') : 'Date not recorded' }}</td>
                            <td>
                                @if($record && $record->checked_at)
                                    Complete
                                    @if(($record->snapshot['completion_trigger'] ?? null) === 'legacy_reconciliation' && $packet)
                                        @php($finalSigAt = $packet->signers->where('state', 'Signed')->whereNotNull('attested_at')->sortBy('attested_at')->last()?->attested_at)
                                        <br><small class="muted">Final signature {{ $finalSigAt?->timezone(config('app.timezone'))?->format('d M Y H:i') }} · Reconciled {{ $record->checked_at->timezone(config('app.timezone'))->format('d M Y H:i') }}</small>
                                    @endif
                                @elseif($packet)
                                    Signing ({{ $packet->state }})
                                @else
                                    {{ $item->state }}
                                @endif
                            </td>
                            <td>v{{ $item->version }}</td>
                            <td>{{ $item->updated_at->format('d M Y H:i') }}</td>
                            <td class="toolbar">
                                <a class="button" href="{{ route('reviews.edit', [$apprentice, $item]) }}">{{ $item->state === 'Draft' ? 'Continue draft' : 'Open review' }}</a>
                                @if($packet)
                                    <a class="button" href="{{ route('electronic-reviews.show', $packet) }}">Signing record</a>
                                @endif
                                @if($record && $record->checked_at && !$record->withdrawn_at)
                                    <a class="button" href="{{ $packet ? route('electronic-reviews.pdf', $packet) : route('reviews.signed.download', $record) }}">Completed PDF</a>
                                    @if(\App\Support\ElectronicReviews::reconciliationChronology($packet, $record))
                                        <a class="button" href="{{ $packet ? route('electronic-reviews.reconciliation-addendum', $packet) : route('reviews.signed.reconciliation-addendum', $record) }}">Reconciliation addendum PDF</a>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>

<section class="panel" aria-labelledby="history-new-review">
    <h2 id="history-new-review">Start a separate new review</h2>
    @if($activeDraft)
        <p class="muted">An open draft already exists above. Start a new review only for a separate meeting date.</p>
    @endif
    <a class="button" href="{{ route('reviews.create', $apprentice) }}">Start a new review</a>
</section>
@endsection
