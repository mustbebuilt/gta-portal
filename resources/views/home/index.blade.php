@extends('layout')
@section('title', $home['title'])
@section('content')
<header class="page-heading">
    <div>
        <h1>{{ $home['title'] }}</h1>
        <p>{{ $home['scope'] }}</p>
    </div>
    <div class="toolbar">
        @if(\App\Support\SupportAccess::hasRetention(auth()->user()))
            <a class="button" href="{{ route('rol.index', ['return' => request()->fullUrl()]) }}" data-home-rol-link>Risk of Leaving</a>
        @endif
        @if(auth()->user()->role !== 'apprentice' && \App\Support\PortalVisualReport::allowed(auth()->user()))
            <a class="button" href="{{ route('visual-reports.index') }}" data-home-attendance-link>Attendance</a>
        @endif
        @if(\App\Support\MonthlyRetentionInsights::allowed(auth()->user()))
            <a class="button" href="{{ route('retention.monthly-insights') }}">Open Monthly Retention Insights</a>
        @endif
        @if(\App\Support\MarkingReminders::allowed(auth()->user()))
            <a class="button" href="{{ route('dashboard.index') }}">Staff Overview &amp; Caseload</a>
        @endif
    </div>
</header>

@php($nextSignature = \App\Support\ElectronicReviews::nextSignature(auth()->user()))
@if($nextSignature)
<section class="panel" aria-labelledby="home-review-signature">
    <h2 id="home-review-signature">Progress review ready to sign</h2>
    <p>Respond by {{ $nextSignature->expires_on->format('j M Y') }}.</p>
    <a class="button primary" href="{{ route('electronic-reviews.show', $nextSignature) }}">Read and sign the review</a>
    @if(!empty($home['no_other_requests']))
        <p class="muted" style="margin-top: .5rem;">No other requests.</p>
    @endif
</section>
@endif

@if(!empty($home['quick_actions']))
<nav class="panel toolbar" aria-label="One-click daily actions" data-home-quick-actions>
    @foreach($home['quick_actions'] as $qa)
        <a class="button primary" href="{{ $qa['href'] }}" data-quick-action="{{ $qa['key'] }}">{{ $qa['label'] }}</a>
    @endforeach
</nav>
@endif

@if($home['areas'])
<section class="home120-areas" aria-labelledby="home120-areas-heading">
    <h2 id="home120-areas-heading">Open an area</h2>
    <ul>
        @foreach($home['areas'] as $area)
            <li>
                <a href="{{ $area['href'] }}">
                    <span>{{ $area['label'] }}</span>
                    <span class="home120-chevron" aria-hidden="true">›</span>
                </a>
            </li>
        @endforeach
    </ul>
</section>
@endif

@if($home['empty'])
    <section class="panel home120-empty">
        <h2>You’re all caught up</h2>
        <p>There are no immediate actions waiting for you.</p>
        <p><a class="button primary" href="{{ $home['fallback_area']['href'] }}">Open {{ $home['fallback_area']['label'] }}</a></p>
    </section>
@else
    <div class="home120-grid">
        <div class="home120-stack">
            @if($home['do_now'])
                <article class="panel home120-card home120-card--feature">
                    <h2>Do now</h2>
                    <h3>{{ $home['do_now']['title'] }}</h3>
                    <p>{{ $home['do_now']['detail'] }}</p>
                    <p><a class="button primary" href="{{ $home['do_now']['href'] }}">{{ $home['do_now']['cta'] }}</a></p>
                </article>
            @endif
            @if($home['due_soon'])
                <article class="panel home120-card">
                    <h2>Due soon</h2>
                    <h3>{{ $home['due_soon']['title'] }}</h3>
                    <p>{{ $home['due_soon']['detail'] }}</p>
                    <p><a class="button" href="{{ $home['due_soon']['href'] }}">{{ $home['due_soon']['cta'] }}</a></p>
                </article>
            @endif
        </div>
        <div class="home120-stack">
            @if($home['continue_draft'])
                <article class="panel home120-card">
                    <h2>Continue a draft</h2>
                    <h3>{{ $home['continue_draft']['title'] }}</h3>
                    <p>{{ $home['continue_draft']['detail'] }}</p>
                    <p><a class="button" href="{{ $home['continue_draft']['href'] }}">{{ $home['continue_draft']['cta'] }}</a></p>
                </article>
            @endif
            @if($home['chart'])
                @php($chartMax = max(1, collect($home['chart']['bars'])->max('count')))
                <article class="panel home120-card home120-chart">
                    <h2>At a glance</h2>
                    <h3>{{ $home['chart']['title'] }}</h3>
                    <p class="muted">{{ $home['chart']['scope'] }}</p>
                    <div class="home120-chart-bars" aria-label="{{ $home['chart']['title'] }}">
                        @foreach($home['chart']['bars'] as $bar)
                            @if(!empty($bar['href']))
                                <a class="home120-chart-bar" href="{{ $bar['href'] }}" aria-label="{{ $bar['label'] }}, {{ $bar['count'] }} {{ $home['chart']['unit'] }}. View matching records">
                                    <span>{{ $bar['label'] }}</span>
                                    <strong class="home120-chart-value">{{ $bar['count'] }}</strong>
                                    <span class="home120-chart-track" aria-hidden="true">
                                        <span class="home120-chart-fill home120-chart-fill--{{ $bar['tone'] }}" style="width: {{ round(100 * $bar['count'] / $chartMax, 1) }}%"></span>
                                    </span>
                                </a>
                            @else
                                <div class="home120-chart-bar home120-chart-bar--static" aria-label="{{ $bar['label'] }}, {{ $bar['count'] }} {{ $home['chart']['unit'] }}">
                                    <span>{{ $bar['label'] }}</span>
                                    <strong class="home120-chart-value">{{ $bar['count'] }}</strong>
                                    <span class="home120-chart-track" aria-hidden="true">
                                        <span class="home120-chart-fill home120-chart-fill--{{ $bar['tone'] }}" style="width: {{ round(100 * $bar['count'] / $chartMax, 1) }}%"></span>
                                    </span>
                                </div>
                            @endif
                        @endforeach
                    </div>
                </article>
            @endif
        </div>
    </div>
@endif
@if(auth()->user()->role === 'employer')
    @include('employer-portal.apprentices-contact', ['employerApprentices' => $home['employer_apprentices'] ?? []])
@endif
@endsection
