@extends('layout')
@section('title', 'GTA Portal Terms of Use')
@section('content')
<header class="page-heading">
    <div>
        <h1>GTA Portal Terms of Use</h1>
        @if($terms)
            <p class="muted">Version {{ $terms->version }} · Effective {{ $terms->effective_date->format('j F Y') }}</p>
        @else
            <p class="muted">Draft Terms of Use are currently under GTA review prior to publication.</p>
        @endif
    </div>
</header>
<section class="panel">
    <p><a class="button" href="{{ \App\Support\PortalPrivacy::STATEMENT_URL }}" target="_blank" rel="noopener noreferrer">{{ \App\Support\PortalPrivacy::STATEMENT_LABEL }} (PDF)</a></p>
    @if($terms)
        <div class="terms-body">{!! nl2br(e($terms->body)) !!}</div>
    @else
        <p>The published GTA Portal Terms of Use will appear here once approved by Doncaster, Rotherham and District Motor Trades GTA Ltd (GTA).</p>
    @endif
    <p><a href="{{ route('privacy.public') }}#contact">Contact GTA</a> · <a href="{{ route('login') }}">Sign in</a></p>
</section>
@endsection
