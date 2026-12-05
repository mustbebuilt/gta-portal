@extends('layout')
@section('title', 'GTA Portal Terms of Use')
@section('content')
<header class="page-heading">
    <div>
        <h1>GTA Portal Terms of Use</h1>
        <p class="muted">Version {{ $terms->version }} · Effective {{ $terms->effective_date->format('j F Y') }}</p>
    </div>
</header>
@include('learning.errors')
<section class="panel" aria-labelledby="terms-heading">
    <h2 id="terms-heading">Review and choose how to continue</h2>
    <p>Read these terms and the <a href="{{ \App\Support\PortalPrivacy::STATEMENT_URL }}" target="_blank" rel="noopener noreferrer">{{ \App\Support\PortalPrivacy::STATEMENT_LABEL }}</a> before choosing whether to continue. Choosing <strong>Accept terms and continue</strong> records your agreement to these Terms of Use and is separate from any privacy notice acknowledgement or consent.</p>
    <div class="terms-body">{!! nl2br(e($terms->body)) !!}</div>
    <div class="toolbar">
        <form method="post" action="{{ route('terms.accept') }}">
            @csrf
            <input type="hidden" name="terms_version_id" value="{{ $terms->id }}">
            <input type="hidden" name="body_hash" value="{{ $terms->body_hash }}">
            <button type="submit" class="primary">Accept terms and continue</button>
        </form>
        <a class="button" href="{{ route('terms.decline.confirm') }}">Decline terms</a>
    </div>
    <p><a href="{{ route('privacy.public') }}#contact">Contact GTA</a> · <a href="{{ \App\Support\PortalPrivacy::STATEMENT_URL }}" target="_blank" rel="noopener noreferrer">{{ \App\Support\PortalPrivacy::STATEMENT_LABEL }} (PDF)</a></p>
</section>
@endsection
