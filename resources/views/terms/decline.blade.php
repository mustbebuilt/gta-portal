@extends('layout')
@section('title', 'Confirm decline — GTA Portal Terms of Use')
@section('content')
<header class="page-heading">
    <div>
        <h1>Decline GTA Portal Terms of Use</h1>
        <p class="muted">Version {{ $terms->version }} · Effective from {{ $terms->effective_date->format('j F Y') }}</p>
    </div>
</header>
@include('learning.errors')
<section class="panel" role="alert">
    <p>If you decline, your portal access will be locked. You can still read the terms and privacy statement. Call GTA on <strong>{{ \App\Support\PortalPrivacy::SUPPORT_PHONE }}</strong> if you need another way to submit work, access records or get support.</p>
    <div class="toolbar">
        <a class="button primary" href="{{ route('terms.gate') }}">Go back to terms</a>
        <form method="post" action="{{ route('terms.decline') }}">
            @csrf
            <input type="hidden" name="terms_version_id" value="{{ $terms->id }}">
            <input type="hidden" name="body_hash" value="{{ $terms->body_hash }}">
            <button type="submit">Confirm decline and lock access</button>
        </form>
    </div>
    <p><a href="{{ \App\Support\PortalPrivacy::statementUrl() }}" target="_blank" rel="noopener noreferrer">Read the {{ \App\Support\PortalPrivacy::STATEMENT_LABEL }}</a> · <a href="{{ route('privacy.public') }}#contact">Contact GTA</a></p>
</section>
@endsection
