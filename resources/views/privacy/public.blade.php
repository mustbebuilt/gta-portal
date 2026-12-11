@extends('layout')
@section('title', \App\Support\PortalPrivacy::STATEMENT_LABEL)
@section('content')
<header class="page-heading">
    <div>
        <h1>{{ \App\Support\PortalPrivacy::STATEMENT_LABEL }}</h1>
        <p class="muted">Doncaster, Rotherham and District Motor Trades GTA Ltd (GTA)</p>
    </div>
</header>
<section class="panel">
    <p><a class="button primary" href="{{ \App\Support\PortalPrivacy::cp78Url() }}" target="_blank" rel="noopener noreferrer">{{ \App\Support\PortalPrivacy::STATEMENT_LABEL }} (CP7.8 PDF)</a></p>
    @include('privacy.body')
</section>
<section class="panel" id="contact">
    <h2>Contact GTA or make a complaint</h2>
    <p>For a privacy question, a request about your information or a data protection complaint, contact <strong>{{ \App\Support\PortalPrivacy::PRIVACY_CONTACT_NAME }}</strong>.</p>
    <ul>
        <li><strong>Email:</strong> <a href="mailto:{{ \App\Support\PortalPrivacy::PRIVACY_CONTACT_EMAIL }}">{{ \App\Support\PortalPrivacy::PRIVACY_CONTACT_EMAIL }}</a></li>
        <li><strong>Telephone:</strong> <a href="tel:01302832831">{{ \App\Support\PortalPrivacy::SUPPORT_PHONE }}</a></li>
        <li><strong>Post:</strong> {{ \App\Support\PortalPrivacy::PRIVACY_CONTACT_POST }}</li>
    </ul>
    <p>GTA will acknowledge a data protection complaint within 30 days and respond without undue delay. You can also complain to the Information Commissioner’s Office: <a href="{{ \App\Support\PortalPrivacy::ICO_COMPLAINTS_URL }}" target="_blank" rel="noopener noreferrer">ICO complaints</a>.</p>
</section>
<p><a href="{{ route('login') }}">Sign in</a> · <a href="{{ route('terms.public') }}">Terms of Use</a>@auth · <a href="{{ route('portal-privacy.form') }}">Your privacy notice and review</a>@endauth</p>
@endsection
