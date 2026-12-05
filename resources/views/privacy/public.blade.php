@extends('layout')
@section('title','Privacy information')
@section('content')<h1>Privacy information</h1><p><a class="button primary" href="{{ \App\Support\PortalPrivacy::STATEMENT_URL }}" target="_blank" rel="noopener noreferrer">{{ \App\Support\PortalPrivacy::STATEMENT_LABEL }} (PDF)</a></p><section id="contact">@include('privacy.body')</section><p><a href="{{ route('login') }}">Sign in</a> · <a href="{{ route('terms.public') }}">Terms of Use</a>@auth · <a href="{{ route('portal-privacy.form') }}">Your privacy notice and review</a>@endauth</p>@endsection
