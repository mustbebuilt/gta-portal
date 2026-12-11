@extends('layout')
@section('title', 'Portal access locked')
@section('content')
<header class="page-heading">
    <div>
        <h1>Portal access locked</h1>
    </div>
</header>
<section class="panel" role="status">
    <p>You declined the GTA Portal Terms of Use and your portal access is locked. Call GTA on <strong>{{ \App\Support\PortalPrivacy::SUPPORT_PHONE }}</strong> if you would like to review your decision or need access to training, records or support.</p>
    <div class="toolbar">
        <a class="button" href="{{ route('terms.public') }}">Read Terms of Use</a>
        <a class="button" href="{{ \App\Support\PortalPrivacy::statementUrl() }}" target="_blank" rel="noopener noreferrer">{{ \App\Support\PortalPrivacy::STATEMENT_LABEL }}</a>
        <a class="button" href="{{ route('privacy.public') }}#contact">Contact GTA</a>
        @auth
            <form method="post" action="{{ route('logout') }}">@csrf<button type="submit">Sign out</button></form>
        @else
            <a class="button" href="{{ route('login') }}">Return to sign in</a>
        @endauth
    </div>
</section>
@endsection
