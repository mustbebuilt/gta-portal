@extends('layout')
@section('title', 'Confidential support contact')
@section('content')
<header class="page-heading">
    <div>
        <p class="eyebrow">Restricted Support Register</p>
        <h1>Confidential contact: {{ $apprentice->first_name }} {{ $apprentice->last_name }}</h1>
        <p class="muted">{{ $apprentice->reference }} · Encrypted and restricted to authorised Support officers and the apprentice. External notifications never include message text.</p>
    </div>
    <a class="button" href="{{ route('support.index', [$apprentice, 'register' => 'support']) }}">Back to Support record</a>
</header>

@include('learning.errors')

<section class="panel" aria-labelledby="confidential-thread-heading">
    <h2 id="confidential-thread-heading">Restricted message history</h2>
    @forelse($messages as $msg)
        <article class="work-row">
            <div>
                <h3>{{ $msg->sender?->name ?? 'Authorised contact' }} · {{ $msg->created_at?->timezone('Europe/London')->format('d M Y H:i') }}</h3>
                <p>{{ $msg->body }}</p>
                @if($msg->is_urgent_safeguarding)
                    <p class="status red" role="status">Urgent safeguarding routed directly to DSL / Deputy DSL{{ $msg->escalatedTo ? ' ('.$msg->escalatedTo->name.')' : '' }}</p>
                @endif
            </div>
        </article>
    @empty
        <p class="muted">No confidential messages recorded yet.</p>
    @endforelse
</section>

<section class="panel" aria-labelledby="send-confidential-heading">
    <h2 id="send-confidential-heading">Send confidential message</h2>
    <p class="muted">External alerts only send: <em>“{{ \App\Support\ConfidentialSupportMessaging::GENERIC_NOTICE }}”</em></p>
    <form method="post" action="{{ route('support.private-messages.store', $apprentice) }}">
        @csrf
        @if($concerns->isNotEmpty())
            <label for="csm-concern">Linked concern (optional)</label>
            <select id="csm-concern" name="support_concern_id">
                <option value="">General restricted Support contact</option>
                @foreach($concerns as $c)
                    <option value="{{ $c->id }}">#{{ $c->id }} · {{ $c->code ?: 'Unclassified' }} ({{ $c->status }})</option>
                @endforeach
            </select>
        @endif

        <label for="csm-body">Confidential message</label>
        <textarea id="csm-body" name="body" rows="4" maxlength="3000" required>{{ old('body') }}</textarea>

        <label class="check">
            <input type="checkbox" name="is_urgent_safeguarding" value="1" @checked(old('is_urgent_safeguarding'))>
            Urgent safeguarding — notify Designated Safeguarding Lead / Deputy DSL immediately outside routine queues
        </label>

        <div class="form-actions">
            <button class="primary" type="submit">Send confidential message</button>
        </div>
    </form>
</section>
@endsection
