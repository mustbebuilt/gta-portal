@extends('layout')
@section('title', 'My private GTA messages')
@section('content')
<header class="page-heading">
    <div>
        <p class="eyebrow">Confidential Support</p>
        <h1>My private messages</h1>
        <p class="muted">Protected thread with your assigned GTA Support representative. Employers and unauthorised staff cannot see these messages.</p>
    </div>
    <a class="button" href="{{ route('home.index') }}">Back to Home</a>
</header>

@include('learning.errors')

<section class="panel" aria-labelledby="learner-private-thread">
    <h2 id="learner-private-thread">Messages</h2>
    @forelse($messages as $msg)
        <article class="work-row">
            <div>
                <h3>{{ (int) $msg->sender_user_id === (int) auth()->id() ? 'You' : ($msg->sender?->name ?? 'GTA Support') }} · {{ $msg->created_at?->timezone('Europe/London')->format('d M Y H:i') }}</h3>
                <p>{{ $msg->body }}</p>
            </div>
        </article>
    @empty
        <p class="muted">You have no private support messages at the moment.</p>
    @endforelse
</section>

<section class="panel" aria-labelledby="learner-private-reply">
    <h2 id="learner-private-reply">Reply privately to GTA Support</h2>
    <form method="post" action="{{ route('my-private-messages.reply') }}">
        @csrf
        <label for="apprentice-private-body">Your message</label>
        <textarea id="apprentice-private-body" name="body" rows="3" maxlength="3000" required>{{ old('body') }}</textarea>
        <div class="form-actions">
            <button class="primary" type="submit">Send private reply</button>
        </div>
    </form>
</section>
@endsection
