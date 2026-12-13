<!doctype html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Record check required · GTA Portal</title>
    <script src="{{ asset('assets/friendly-theme117-boot.js') }}?v=117"></script>
    <link rel="stylesheet" href="{{ asset('assets/friendly-theme117.css') }}?v=117">
    <link rel="stylesheet" href="{{ asset('assets/gta-blueprint.css') }}?v=2">
    <link rel="stylesheet" href="{{ asset('assets/gta-blueprint-components.css') }}?v=1">
</head>
<body class="theme117 theme117-error gta-blueprint {{ auth()->guest() ? 'gta-guest' : 'portal-page' }}" data-portal-theme="117">
<main>
    <section class="panel gta-access-message">
        <h1>Record check required</h1>
        <p>{{ $exception->getMessage() ?: 'This record changed or needs checking by GTA before proceeding.' }}</p>
        <p><a class="button primary" href="{{ auth()->check() ? route('home.index') : route('login') }}">Return to workspace</a> · <a href="{{ route('privacy.public') }}">Privacy information and contact</a></p>
    </section>
</main>
</body>
</html>
