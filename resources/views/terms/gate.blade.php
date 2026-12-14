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
    <p>Read the GTA Portal Terms of Use and the downloadable <a href="{{ \App\Support\PortalPrivacy::statementUrl() }}" target="_blank" rel="noopener noreferrer">{{ \App\Support\PortalPrivacy::STATEMENT_LABEL }}</a> before choosing whether to continue. Need help or an accessible copy? Call GTA on <strong>{{ \App\Support\PortalPrivacy::SUPPORT_PHONE }}</strong>.</p>
    <div class="terms-body">{!! nl2br(e($terms->body)) !!}</div>
    <form method="post" action="{{ route('terms.accept') }}">
        @csrf
        <input type="hidden" name="terms_version_id" value="{{ $terms->id }}">
        <input type="hidden" name="body_hash" value="{{ $terms->body_hash }}">
        <input type="hidden" name="require_statements" value="1">
        <fieldset style="border:0; padding:0; margin:1rem 0;">
            <legend style="font-weight:700; margin-bottom:0.5rem;">Confirm both separate statements to continue</legend>
            <label for="terms-agreed-checkbox" style="display:flex; align-items:center; gap:0.65rem; min-height:48px; accent-color:#006c62;">
                <input type="checkbox" id="terms-agreed-checkbox" name="terms_agreed" value="1" required style="width:20px; height:20px;">
                <span>I have read and agree to the GTA Portal Terms of Use.</span>
            </label>
            <label for="privacy-ack-checkbox" style="display:flex; align-items:center; gap:0.65rem; min-height:48px; accent-color:#006c62;">
                <input type="checkbox" id="privacy-ack-checkbox" name="privacy_acknowledged" value="1" required style="width:20px; height:20px;">
                <span>I acknowledge that I have been provided with the GTA Privacy Statement.</span>
            </label>
        </fieldset>
        <div class="toolbar">
            <button type="submit" class="primary">Accept and continue</button>
            <a class="button" href="{{ route('terms.decline.confirm') }}">Decline terms</a>
        </div>
    </form>
    <p><a href="{{ route('terms.public') }}" target="_blank" rel="noopener noreferrer">Download / print Terms of Use</a> · <a href="{{ \App\Support\PortalPrivacy::statementUrl() }}" target="_blank" rel="noopener noreferrer">Read the {{ \App\Support\PortalPrivacy::STATEMENT_LABEL }}</a> · <a href="{{ route('privacy.public') }}#contact">Contact GTA</a></p>
</section>
@endsection
