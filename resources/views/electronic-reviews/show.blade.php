@extends('layout')
@section('title', 'Review sign-off')
@push('styles')
<link rel="stylesheet" href="{{ asset('assets/reviews121.css') }}?v=121-review-layout-1">
<link rel="stylesheet" href="{{ asset('assets/review-signoff.css') }}?v=2">
@endpush
@section('content')
@php
    $fullReview = $document['review_sections'] ?? null;
    $roles = \App\Support\ElectronicReviews::ROLES;
    $canRespond = $own?->state === 'Pending' && $packet->state === 'Released' && $current;
    $canRelease = $staff && $packet->state === 'Draft' && $current;
    $awaiting = $signers->where('state', 'Pending')->map(fn ($s) => $roles[$s->role].' ('.$s->expected_name.')')->join(', ', ' and ');
    $signed = $signers->where('state', 'Signed')->count();
    $completedAutomatically = ($packet->completion['basis'] ?? null) === 'third_signature';
    $isLegacyReconciled = ($packet->completion['trigger'] ?? null) === 'legacy_reconciliation';
    $finalSignatureAt = $signers->where('state', 'Signed')->whereNotNull('attested_at')->sortBy('attested_at')->last()?->attested_at;
    $signingVersion = $packet->snapshot['binding']['review_version'] ?? null;
@endphp

<div class="r121-review">
<a class="r121-back" href="{{ route('electronic-reviews.index', ['filter' => 'all']) }}">← Review signing</a>
@include('reviews.heading', [
    'apprenticeName' => $document['apprentice_name'],
    'programmeName' => $fullReview['programme'] ?? null,
    'groupName' => $fullReview['group'] ?? null,
    'reference' => $document['reference'],
    'employerName' => $document['employer'],
    'employerRepresentative' => $document['fields']['employerRep'] ?? null,
    'learningMentor' => $document['fields']['mentor'] ?? null,
    'tutorName' => $document['fields']['tutor'] ?? null,
])
@include('electronic-reviews.errors')

<section class="panel r121-next" aria-labelledby="signoff-status">
    @if($current === false)
        <h2 id="signoff-status">GTA needs to check this record</h2>
        @if($packet->expires_on->lt(today()))
            <p>The signing window ended on {{ $packet->expires_on->format('d M Y') }}.</p>
        @elseif($staff && !empty($mismatchReason))
            <p>{{ $mismatchReason }}</p>
            <p class="muted">Original signatures are preserved. Withdraw this packet if a fresh signing record is needed after checking the underlying change.</p>
        @else
            <p>The review, a participant’s account or the employer’s signing authority needs checking before signing can continue.</p>
        @endif
    @elseif($packet->state === 'Withdrawn')
        <h2 id="signoff-status">Withdrawn</h2>
        <p>Withdrawn. Previous decisions and any original PDF are retained for the record.</p>
    @elseif($packet->state === 'Declined')
        <h2 id="signoff-status">GTA needs to review a declined signature</h2>
        <p>GTA can check the reason and issue a corrected review if needed.</p>
    @elseif($packet->state === 'Checked')
        <h2 id="signoff-status">Review complete</h2>
        @if($completedAutomatically && $isLegacyReconciled)
            <p>Final signature recorded on {{ $finalSignatureAt?->timezone(config('app.timezone'))?->format('d M Y H:i') }}. Legacy completion reconciled on {{ $packet->checked_at?->timezone(config('app.timezone'))?->format('d M Y H:i') }}. The signed copy is locked.</p>
        @elseif($completedAutomatically)
            <p>Completed automatically when the third signature was recorded on {{ $packet->checked_at?->timezone(config('app.timezone'))?->format('d M Y H:i') }}. The signed copy is locked.</p>
        @else
            <p>Independently checked {{ $packet->checked_at?->timezone(config('app.timezone'))?->format('d M Y H:i') }}.</p>
        @endif
        <div class="toolbar">
            <a class="button primary" href="{{ route('electronic-reviews.pdf', $packet) }}">Download signed review PDF</a>
            @if(\App\Support\ElectronicReviews::reconciliationChronology($packet))
                <a class="button" href="{{ route('electronic-reviews.reconciliation-addendum', $packet) }}">Download reconciliation addendum PDF</a>
            @endif
        </div>
        @if(\App\Support\ElectronicReviews::reconciliationChronology($packet))
            <p class="muted">The original retained signed PDF is preserved unchanged. Download the separately dated reconciliation addendum above to show the verified final signature time alongside the later reconciliation timestamp.</p>
        @endif
    @elseif($packet->state === 'All signed')
        <h2 id="signoff-status">All three signatures recorded</h2>
        @if($staff && $completionProblem)
            <p>The review could not complete: {{ $completionProblem }}</p>
            <p class="muted">The tutor or an administrator can resolve this. All three signatures are kept.</p>
        @elseif($staff)
            <p>This review was fully signed before automatic completion was introduced. GTA will reconcile it; no further signatures are needed.</p>
        @else
            <p>All three signatures are recorded. GTA is finishing this review; you do not need to do anything else.</p>
        @endif
        @if($canRetry)
            <form method="post" action="{{ route('electronic-reviews.complete', $packet) }}">
                @csrf
                <input type="hidden" name="version" value="{{ $packet->version }}">
                <button class="primary">Retry completion</button>
            </form>
        @endif
    @elseif($canRelease)
        <h2 id="signoff-status">Check and release for signatures</h2>
        <p>Read the record below to check what the three named participants will see. They can then sign in any order by {{ $packet->expires_on->format('d M Y') }}.</p>
        <a class="button primary" href="#participant-record">Read the record to share</a>
    @elseif($canRespond)
        <h2 id="signoff-status">Your signature is needed</h2>
        <p>Read the review below, then sign or ask GTA to correct it by {{ $packet->expires_on->format('d M Y') }}. When all three people have signed, the review completes automatically.</p>
        <a class="button primary" href="#participant-record">Read the review</a>
    @else
        <h2 id="signoff-status">{{ $own?->state === 'Signed' ? 'Your signature is recorded' : 'Waiting for signatures' }}</h2>
        <p>Still waiting for {{ $awaiting }} · Sign by {{ $packet->expires_on->format('d M Y') }}</p>
        @if($staff && $packet->state === 'Released')
            <div class="toolbar">
                <a class="button primary" href="{{ route('electronic-reviews.tablet', $packet) }}">Sign here on this tablet</a>
                <a class="button" href="#signoff-summary">Sign remotely</a>
            </div>
        @endif
    @endif
    @if($staff && $signingVersion)
        <p class="muted">Signing copy: review version {{ $signingVersion }}. Each save or reopen of the review creates a new version, and earlier versions are kept in the review history. Signatures apply only to this exact version.</p>
    @endif

    <details id="signoff-summary" @if(!$fullReview || $packet->state === 'Declined') open @endif>
    <summary>{{ $signed }} of {{ $signers->count() }} signed</summary>
    <ul class="signoff-people">
        @foreach($roles as $role => $label)
            @php($signer = $signers->firstWhere('role', $role))
            <li>
                <strong>{{ $label }}</strong>
                <span>{{ $signer->expected_name }}@if($own?->id === $signer->id) (you)@endif</span>
                <span class="signoff-status" data-signer-state="{{ $signer->state }}">{{ $signer->state === 'Pending' ? 'Awaiting signature' : $signer->state }}</span>
                @if($signer->attested_at)
                    <small>{{ $signer->attested_at->format('d M Y H:i') }}</small>
                @endif
                @if($signer->state === 'Declined' && ($staff || $own?->id === $signer->id))
                    <p class="signoff-reason">{{ $signer->attestation['private_reason'] ?? '' }}</p>
                @endif
            </li>
        @endforeach
    </ul>
    </details>
</section>

@if($fullReview)
    @include('electronic-reviews.full-review')
@elseif($canRelease || $canRespond)
    @include('electronic-reviews.document')
@else
    <details class="panel">
        <summary>Read the participant review</summary>
        @include('electronic-reviews.document')
    </details>
@endif

@if($canRelease)
    <section class="panel" aria-labelledby="release-title">
        <h2 id="release-title">Release for signatures</h2>
        <form method="post" action="{{ route('electronic-reviews.release', $packet) }}">
            @csrf
            <input type="hidden" name="version" value="{{ $packet->version }}">
            <label class="check"><input type="checkbox" name="sharing_checked" value="1" required>I checked that the record and selected actions are appropriate to share with the three named participants.</label>
            <button class="primary">Release to participant accounts</button>
        </form>
        <p>Participants sign in to view and sign. Releasing the review sends no email or text.</p>
    </section>
@endif

@if($canRespond)
    <section class="panel" aria-labelledby="respond-title">
        <h2 id="respond-title">Sign as {{ $roles[$own->role] }}</h2>
        <p>{{ \App\Support\ElectronicReviews::INTENT }}</p>
        <form method="post" action="{{ route('electronic-reviews.respond', $packet) }}">
            @csrf
            <input type="hidden" name="version" value="{{ $own->version }}">
            <input type="hidden" name="document_hash" value="{{ $packet->snapshot_hash }}">
            <label>Type your full name exactly as recorded: <strong>{{ $own->expected_name }}</strong><input name="typed_name" required maxlength="255" autocomplete="name"></label>
            <label>Confirm your current sign-in password<input type="password" name="current_password" required autocomplete="current-password"></label>
            <label class="check"><input type="checkbox" name="confirmed" value="1" required>I read this review and confirm this is my own decision.</label>
            <button class="primary" name="decision" value="Signed">Sign the review</button>
            <details @if(old('decision') === 'Declined' || $errors->has('reason')) open @endif>
                <summary>Ask GTA to correct this review</summary>
                <label>What needs correcting? Only GTA can see this reason.<textarea name="reason" rows="3" maxlength="2000">{{ old('reason') }}</textarea></label>
                <button name="decision" value="Declined">Decline and ask GTA to review</button>
            </details>
        </form>
    </section>
@endif

@if($staff && $packet->state === 'Checked' && $deliveries->isNotEmpty())
    <section class="panel" id="pdf-deliveries" aria-labelledby="delivery-title">
        <h2 id="delivery-title">Completed PDF email distribution</h2>
        <ul>
            @foreach($deliveries as $delivery)
                <li>
                    <strong>{{ ucfirst($delivery->recipient_role) }}</strong>
                    @if($delivery->recipient_email) · {{ $delivery->recipient_email }}@endif
                    · Status: <strong>{{ ucfirst($delivery->status) }}</strong>
                    @if($delivery->sent_at) ({{ $delivery->sent_at->format('d M Y H:i') }})@endif
                    @if($delivery->hold_reason) · {{ $delivery->hold_reason }}@endif
                    @if($delivery->last_error) · {{ $delivery->last_error }}@endif
                </li>
            @endforeach
        </ul>
        @if($deliveries->contains(fn ($d) => in_array($d->status, ['held', 'failed'], true)))
            <form method="post" action="{{ route('electronic-reviews.deliveries.retry', $packet) }}">
                @csrf
                <button>Retry failed copies</button>
            </form>
        @endif
    </section>
@endif
@if($canSample)
    <section class="panel" id="quality-sample" aria-labelledby="sample-title">
        <h2 id="sample-title">Quality sample (optional)</h2>
        <p class="muted">Sampling is separate from completion. Recording a sample never changes this review, its signatures, the signed PDF or the next review date.</p>
        @forelse($samples as $sample)
            <article class="work-row">
                <div>
                    <p><strong>{{ $sample->finding }}</strong> · {{ $sample->checker?->name }} · {{ $sample->sampled_at->format('d M Y H:i') }}</p>
                    <p class="recorded-answer">{{ $sample->notes }}</p>
                    @if($sample->follow_up)
                        <p>Follow-up: {{ $sample->follow_up }} · Owner {{ $sample->followUpOwner?->name }} · Due {{ $sample->follow_up_due?->format('d M Y') }}</p>
                    @endif
                </div>
            </article>
        @empty
            <p>No quality sample recorded for this review.</p>
        @endforelse
        <details>
            <summary>Record a quality sample</summary>
            <form method="post" action="{{ route('electronic-reviews.sample', $packet) }}">
                @csrf
                <input type="hidden" name="version" value="{{ $packet->version }}">
                <label>Finding
                    <select name="finding" required>
                        @foreach(\App\Support\ReviewQualitySamples::FINDINGS as $finding)
                            <option value="{{ $finding }}">{{ $finding }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Notes<textarea name="notes" rows="3" maxlength="4000" required></textarea></label>
                <label>Follow-up action (if needed)<textarea name="follow_up" rows="2" maxlength="4000"></textarea></label>
                <label>Follow-up owner
                    <select name="follow_up_owner_id">
                        <option value="">Not needed</option>
                        @foreach($sampleOwners as $owner)
                            <option value="{{ $owner->id }}">{{ $owner->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label>Follow-up due<input type="date" name="follow_up_due"></label>
                <button>Save quality sample</button>
            </form>
        </details>
    </section>
@endif
@if($packet->state === 'Withdrawn' && $packet->checked_at)
    <p><a href="{{ route('electronic-reviews.pdf', $packet) }}">Download original signed PDF</a></p>
@endif
@if($staff && $packet->state !== 'Withdrawn' && (!$packet->checked_at || $manager))
    <details class="panel">
        <summary>Withdraw for correction or authority change</summary>
        <form method="post" action="{{ route('electronic-reviews.withdraw', $packet) }}">
            @csrf
            <input type="hidden" name="version" value="{{ $packet->version }}">
            <label>Private reason<textarea name="reason" required maxlength="2000"></textarea></label>
            <button>Withdraw this participant record</button>
        </form>
        <p>Signatures and original evidence are retained. Reopen and correct the private review separately, then prepare a new record. Withdrawing a checked review removes it from the current review cycle.</p>
    </details>
@endif
@if($staff)
    <details class="panel">
        <summary>Private record history</summary>
        @foreach($events as $event)
            <p>{{ $event->created_at }} · {{ str_replace('_', ' ', $event->event) }} · {{ $event->actor_name }} · Version {{ $event->record_version }}</p>
            @if($event->private_note)<p class="signoff-reason">{{ $event->private_note }}</p>@endif
        @endforeach
    </details>
@endif
</div>
@endsection
