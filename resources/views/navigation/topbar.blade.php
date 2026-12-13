<header class="topbar">
    @auth
        <button type="button" class="home120-menu-toggle" aria-controls="portal-navigation" aria-expanded="false">Menu</button>
    @endauth
    <a class="brand" href="{{ auth()->check() ? route('home.index') : url('/') }}">
        <img src="{{ asset('assets/gta-logo.jpg') }}?v=53" width="42" height="42" alt="GTA">
        <span>GTA Course &amp; Apprentice Portal<small>Doncaster, Rotherham &amp; District Motor Trades GTA</small></span>
    </a>
    @auth
        @can('viewAny', \App\Models\Apprentice::class)
            @php($recentApprentices = \App\Support\RecentPortalRecords::apprentices(auth()->user(), request()))
            <div class="topbar-search-wrap">
                <form class="theme117-search" action="{{ route('apprentices.index') }}" method="get" data-quick-search-url="{{ route('navigation.quick-search') }}">
                    <input type="hidden" name="direct" value="1">
                    <label class="sr-only" for="theme117-search">Find an apprentice</label>
                    <input type="search" id="theme117-search" name="search" placeholder="Find an apprentice"
                        value="{{ request()->routeIs('apprentices.index') ? request('search') : '' }}" autocomplete="off">
                    <button type="submit">Search</button>
                </form>
                @if($recentApprentices->isNotEmpty() && !request()->routeIs('apprentices.index', 'apprentices.archive'))
                    <nav class="topbar-recent-records" aria-label="Recent apprentices" data-recent-records>
                        <span class="muted">Recent:</span>
                        @foreach($recentApprentices as $recentApprentice)
                            <a href="{{ route('apprentices.show', $recentApprentice) }}">{{ $recentApprentice->first_name }} {{ $recentApprentice->last_name }} ({{ $recentApprentice->reference }})</a>
                        @endforeach
                    </nav>
                @endif
            </div>
        @endcan
    @endauth
    @auth
        <span class="theme117-account">
            {{ auth()->user()->name }}
            <small>{{ \App\Support\PortalLanguage::role(auth()->user()->role) }}</small>
        </span>
    @endauth
    <div class="toolbar">
        <button type="button" id="theme-toggle">Dark mode</button>
        @auth
            <form action="{{ route('logout') }}" method="post">
                @csrf
                <button>Sign out</button>
            </form>
        @endauth
    </div>
</header>
