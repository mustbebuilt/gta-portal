<!doctype html>
<html lang="en-GB"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>@yield('title', 'Home') · GTA Portal</title><script src="{{ asset('assets/theme-boot53.js') }}?v=53"></script><link rel="stylesheet" href="{{ asset('assets/portal.css') }}?v=109"><link rel="stylesheet" href="{{ asset('assets/theme53.css') }}?v=53"><script src="{{ asset('assets/portal.js') }}?v=109" defer></script><script src="{{ asset('assets/signin-theme50.js') }}?v=53" defer></script><link rel="stylesheet" href="{{ asset('assets/responsive64.css') }}?v=110"><script src="{{ asset('assets/page-actions64.js') }}?v=66" defer></script><link rel="stylesheet" href="{{ asset('assets/portal-workflows.css') }}?v=2"><link rel="stylesheet" href="{{ asset('assets/portal-simplification.css') }}?v=20261123-02"><script src="{{ asset('assets/portal-simplification.js') }}?v=20261123-02" defer></script><link rel="stylesheet" href="{{ asset('assets/portal-navigation.css') }}?v=109">@if(request()->routeIs('reports.index', 'dashboard.report', 'inspection.index', 'visual-reports.*', 'retention.report', 'retention.employer-attendance', 'training-gaps72.*', 'support.report', 'achievers-leavers.*', 'cohort-insights.*', 'historical-cohorts.*', 'management.*', 'timetable-management.*'))
<link rel="stylesheet" href="{{ asset('assets/report-headlines.css') }}?v=112">
@endif
@if(request()->routeIs('support.index'))
<link rel="stylesheet" href="{{ asset('assets/support-record-progress.css') }}?v=2">
@endif
<script src="{{ asset('assets/friendly-theme117-boot.js') }}?v=117"></script><link rel="stylesheet" href="{{ asset('assets/friendly-theme117.css') }}?v=132"><link rel="stylesheet" href="{{ asset('assets/report-measures118.css') }}?v=118"><link rel="stylesheet" href="{{ asset('assets/home120.css') }}?v=120"><script src="{{ asset('assets/friendly-theme117.js') }}?v=117" defer></script><script src="{{ asset('assets/home120.js') }}?v=121" defer></script><script src="{{ asset('assets/session-draft-recovery.js') }}?v=1" defer></script>
@stack('styles')
<link rel="stylesheet" href="{{ asset('assets/gta-blueprint.css') }}?v=4">
<link rel="stylesheet" href="{{ asset('assets/gta-blueprint-components.css') }}?v=1">
</head>
<body data-portal-theme="117" @auth data-auth-user-id="{{ auth()->id() }}" @endauth @class(['theme117', 'gta-blueprint', 'gta-guest' => auth()->guest(), 'signin-page' => request()->routeIs('login'), 'portal-page' => !request()->routeIs('login')])>
<a class="skip-link" href="#main-content">Skip to main content</a>
@php($sidebarCollapsed = auth()->check() && \App\Support\RecentPortalRecords::sidebarCollapsed(request()))
<div class="shell" data-sidebar-collapsed="{{ $sidebarCollapsed ? 'true' : 'false' }}">
    @unless(request()->routeIs('login'))
        @include('navigation.topbar')
    @endunless
    @auth
        <aside class="sidebar" data-collapsed="{{ $sidebarCollapsed ? 'true' : 'false' }}">
            <form method="post" action="{{ route('navigation.preferences') }}" class="sidebar-collapse-form" data-sidebar-collapse-form>
                @csrf
                <input type="hidden" name="collapsed" value="{{ $sidebarCollapsed ? '0' : '1' }}" data-sidebar-collapsed-input>
                <button type="submit" class="sidebar-collapse-button" data-sidebar-collapse aria-pressed="{{ $sidebarCollapsed ? 'true' : 'false' }}" aria-controls="portal-navigation">
                    <span data-sidebar-collapse-label>{{ $sidebarCollapsed ? 'Expand sidebar' : 'Collapse sidebar' }}</span>
                </button>
            </form>
            @include('navigation.menu')
            @if(app()->environment('local', 'testing', 'staging'))
                <p class="release">{{ app()->environment('staging') ? 'Staging' : 'Local development' }}<br>{{ config('portal_release.build') }}</p>
            @endif
        </aside>
    @endauth
    <div class="workspace">
<main id="main-content" tabindex="-1">@if(app()->environment('local','testing'))<div class="test-notice">Local development environment — do not enter real apprentice data.</div>@endif
@auth
<div class="notice" role="alert" hidden data-session-expiry-warning data-session-lifetime-minutes="{{ (int) config('session.lifetime', 120) }}" data-keep-alive-url="{{ route('session.keep-alive') }}">
    <strong>Your session will expire in about 2 minutes due to inactivity.</strong> Save any draft work or stay signed in.
    <button type="button" class="button" data-session-keep-alive>Stay signed in</button>
    <a class="button" href="{{ route('login', ['intended' => '/'.ltrim(request()->path(), '/')]) }}">Sign in again</a>
</div>
@endauth
@if(session('status'))<div class="notice" role="status">{{ session('status') }}</div>@endif
@if(auth()->user()?->role==='ceo'&&\App\Support\ExecutiveAccess::enabled(request()))<div class="errors" role="status">CEO emergency override is on for this session. Uses are recorded. <a href="{{ route('executive.index') }}" @if(request()->routeIs('executive.*'))aria-current="page"@endif>Review or end override</a></div>@endif
@if(app()->environment('staging'))<p class="test-notice">Staging portal — verify workflows with authorised test records before live release.</p>@endif

@if(request()->routeIs('tasks.show', 'attendance.show', 'actions.index', 'actions.create', 'actions.edit', 'reviews.create', 'reviews.edit', 'electronic-reviews.prepare-form'))
    @if($workTodayUrl = \App\Support\Workday83::returnUrl(request()))
        <p><a class="button" href="{{ $workTodayUrl }}">{{ auth()->user()->role === 'apprentice' ? 'Back to your next steps' : 'Back to Work today' }}</a></p>
    @endif
@endif
@yield('content')<footer><p><a href="{{ \App\Support\PortalPrivacy::STATEMENT_URL }}" @unless(request()->routeIs('questionnaires.index')) target="_blank" @endunless rel="noopener noreferrer">{{ \App\Support\PortalPrivacy::STATEMENT_LABEL }}</a> · <a href="{{ route('terms.public') }}">Terms of Use</a> · <a href="{{ route('privacy.public') }}">Privacy information and contact</a></p></footer></main></div></div></body></html>
