@extends('layout')
@section('title', 'GTA Portal Terms of Use')
@section('content')
<header class="page-heading">
    <div>
        <h1>GTA Portal Terms of Use</h1>
        <p class="muted">Version {{ $terms->version }} · Effective from {{ $terms->effective_date->format('j F Y') }}</p>
    </div>
</header>
@include('learning.errors')
<section class="panel" aria-labelledby="terms-heading">
    <h2 id="terms-heading">Review and choose how to continue</h2>
    <p>Read the GTA Portal Terms of Use before choosing whether to continue. The <a href="{{ \App\Support\PortalPrivacy::statementUrl() }}" target="_blank" rel="noopener noreferrer">{{ \App\Support\PortalPrivacy::STATEMENT_LABEL }}</a> explains how GTA uses your personal information. You can contact GTA for help or an accessible copy on <strong>{{ \App\Support\PortalPrivacy::SUPPORT_PHONE }}</strong>.</p>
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
    <p><a href="{{ \App\Support\PortalPrivacy::statementUrl() }}" target="_blank" rel="noopener noreferrer">Read the {{ \App\Support\PortalPrivacy::STATEMENT_LABEL }}</a> · <a href="{{ route('privacy.public') }}#contact">Contact GTA</a></p>
</section>
@endsection
