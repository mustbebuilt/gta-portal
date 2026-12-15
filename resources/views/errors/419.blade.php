<!doctype html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Session expired · GTA Portal</title>
    <script src="{{ asset('assets/friendly-theme117-boot.js') }}?v=117"></script>
    <link rel="stylesheet" href="{{ asset('assets/friendly-theme117.css') }}?v=117">
    <link rel="stylesheet" href="{{ asset('assets/gta-blueprint.css') }}?v=5">
    <link rel="stylesheet" href="{{ asset('assets/gta-blueprint-components.css') }}?v=3">
</head>
<body class="theme117 theme117-error gta-blueprint gta-guest" data-portal-theme="117">
<main>
    <section class="panel gta-access-message" data-session-expired-page>
        <h1>Your session expired</h1>
        <p>For your account’s security, this page timed out before your change could be submitted. No partial or duplicate update was saved.</p>
        <p>Sign back in below to return directly to your page and recover any saved work or unfinished draft entries on this account.</p>
        @php
            $returnTarget = request()->isMethod('GET') ? request()->getRequestUri() : (url()->previous() ?: '/home');
            $previousPath = parse_url($returnTarget, PHP_URL_PATH) ?: '/home';
            $previousQuery = parse_url($returnTarget, PHP_URL_QUERY);
            $safeLocalTarget = str_starts_with($previousPath, '/') && !str_starts_with($previousPath, '//')
                ? $previousPath.($previousQuery ? '?'.$previousQuery : '')
                : '/home';
        @endphp
        <p>
            <a class="button primary" href="{{ route('login', ['intended' => $safeLocalTarget]) }}">Sign in and return to your page</a>
            · <a href="{{ route('saved-work.index') }}">Open Saved work after sign-in</a>
            · <a href="{{ route('privacy.public') }}">Privacy information and contact</a>
        </p>
    </section>
</main>
</body>
</html>
