@extends('layout')
@section('title', 'Confirm decline — GTA Portal Terms of Use')
@section('content')
<header class="page-heading">
    <div>
        <h1>Decline GTA Portal Terms of Use</h1>
        <p class="muted">Version {{ $terms->version }} · Effective {{ $terms->effective_date->format('j F Y') }}</p>
    </div>
</header>
@include('learning.errors')
<section class="panel" role="alert">
    <p>If you decline, your GTA Portal access will be locked. You can still read the terms and privacy statement and contact GTA for help or another way to access your training or services. Your existing GTA records will be retained in line with GTA’s retention arrangements.</p>
    <div class="toolbar">
        <a class="button primary" href="{{ route('terms.gate') }}">Go back to terms</a>
        <form method="post" action="{{ route('terms.decline') }}">
            @csrf
            <input type="hidden" name="terms_version_id" value="{{ $terms->id }}">
            <input type="hidden" name="body_hash" value="{{ $terms->body_hash }}">
            <button type="submit">Confirm decline and lock access</button>
        </form>
    </div>
    <p><a href="{{ \App\Support\PortalPrivacy::STATEMENT_URL }}" target="_blank" rel="noopener noreferrer">{{ \App\Support\PortalPrivacy::STATEMENT_LABEL }} (PDF)</a> · <a href="{{ route('privacy.public') }}#contact">Contact GTA</a></p>
</section>
@endsection
