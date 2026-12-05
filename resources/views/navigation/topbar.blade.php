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
            <form class="theme117-search" action="{{ route('apprentices.index') }}" method="get">
                <label class="sr-only" for="theme117-search">Find an apprentice</label>
                <input type="search" id="theme117-search" name="search" placeholder="Find an apprentice"
                    value="{{ request()->routeIs('apprentices.index') ? request('search') : '' }}">
                <button type="submit">Search</button>
            </form>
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
