<!doctype html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>In-person tablet review sign-off · GTA Portal</title>
    <link rel="stylesheet" href="{{ asset('assets/portal.css') }}?v=109">
    <link rel="stylesheet" href="{{ asset('assets/review-signoff.css') }}?v=2">
    <style>
        .tablet-shell { max-width: 900px; margin: 1.5rem auto; padding: 0 1rem 3rem; box-sizing: border-box; overflow-x: clip; }
        .tablet-pad-wrap { border: 2px solid #9db4c8; border-radius: 8px; background: #fff; padding: .75rem; margin: .75rem 0; box-sizing: border-box; max-width: 100%; }
        .tablet-pad { width: 100%; max-width: 100%; height: 180px; border: 1px dashed #6b8196; border-radius: 4px; touch-action: none; display: block; background: #fafcff; }
        .tablet-shell button, .tablet-shell select, .tablet-shell input[type="text"], .tablet-shell input[type="password"], .tablet-shell input[name="typed_name"] { min-height: 44px; box-sizing: border-box; max-width: 100%; }
        .tablet-shell .check { min-height: 44px; display: flex; align-items: center; gap: .6rem; }
        .tablet-save-state { padding: .65rem .85rem; border-radius: 6px; border: 1px solid #b6c8d8; background: #f4f8fb; margin: .75rem 0; font-weight: 600; }
        .tablet-save-state[data-save-state="offline"], .tablet-save-state[data-save-state="conflict"] { border-color: #c97a16; background: #fff8eb; color: #5f3700; }
        .tablet-save-state[data-save-state="saved"] { border-color: #2f7d58; background: #eefaf3; color: #154c32; }
        .tablet-exit { margin-top: 2rem; border-top: 2px solid #d6e0ea; padding-top: 1.25rem; }
        @media (orientation: landscape) and (max-height: 640px) {
            .tablet-shell { max-width: 100%; margin: .75rem auto; }
            .tablet-pad { height: 150px; }
        }
    </style>
</head>
<body class="portal-page">
<main class="tablet-shell" id="main-content">
    <header class="panel">
        <p class="eyebrow">GTA Apprenticeship Portal · In-person tablet handover</p>
        <h1>{{ $document['reference'] }} · {{ $document['apprentice_name'] }}</h1>
        <p>{{ $document['employer'] }} · Review version {{ $document['review_version'] }}</p>
        <p class="muted">Staff navigation and private records are locked while the tablet is handed over.</p>
    </header>

    @if(session('status'))
        <p class="panel status" role="status">{{ session('status') }}</p>
    @endif
    @include('electronic-reviews.errors')

    <section class="panel" aria-label="Participant review record">
        <h2>Shared participant review</h2>
        @include('electronic-reviews.document')
    </section>

    <section class="panel" aria-label="Sign on this tablet">
        <h2>Sign in person</h2>
        @if($packet->state === 'Checked')
            <p>All three signatures are recorded and this review is complete. Re-enter your staff password below to return to the staff view.</p>
        @elseif($pendingSigners->isEmpty() || !$current || $packet->state !== 'Released')
            <p>No pending tablet signatures remain, or the review record needs checking by staff.</p>
        @else
            <form method="post" action="{{ route('electronic-reviews.tablet.sign', $packet) }}" id="tablet-sign-form">
                @csrf
                <input type="hidden" name="document_hash" value="{{ $packet->snapshot_hash }}">
                <input type="hidden" name="signature_svg" id="tablet-signature-svg" value="">

                <label>Who is signing now?
                    <select name="role" id="tablet-role-select" required>
                        @foreach($pendingSigners as $slot)
                            <option value="{{ $slot->role }}" @selected(old('role') === $slot->role)>
                                {{ \App\Support\ElectronicReviews::ROLES[$slot->role] }} — {{ $slot->expected_name }}
                            </option>
                        @endforeach
                    </select>
                </label>

                <label class="check">
                    <input type="checkbox" name="identity_confirmed" value="1" required>
                    I confirm my identity as the named signer shown above.
                </label>

                <label>Type your full name as shown above
                    <input name="typed_name" id="tablet-typed-name" required maxlength="255" autocomplete="off">
                </label>

                <div class="tablet-pad-wrap">
                    <p><strong>Draw signature with finger or stylus</strong></p>
                    <canvas class="tablet-pad" id="tablet-pad" width="760" height="180" aria-label="Signature drawing pad"></canvas>
                    <p class="toolbar">
                        <button type="button" id="tablet-clear-btn">Clear and redraw</button>
                    </p>
                </div>

                <label class="check">
                    <input type="checkbox" name="confirmed" value="1" required>
                    {{ \App\Support\ElectronicReviews::INTENT }}
                </label>

                <p id="tablet-save-state" class="tablet-save-state" data-save-state="ready" role="status" aria-live="polite">
                    Ready to sign — your typed name and drawn signature stay on screen until saving is confirmed (no offline personal data copy is stored on this device).
                </p>

                <button type="submit" class="primary" id="tablet-submit-btn">Confirm signature</button>
            </form>
        @endif
    </section>

    <section class="panel tablet-exit" aria-label="Staff unlock">
        <h2>Staff handover control</h2>
        <p class="muted">Re-enter the supervising staff member’s password to unlock portal menus and leave tablet mode.</p>
        <form method="post" action="{{ route('electronic-reviews.tablet.exit', $packet) }}">
            @csrf
            <label>Staff password
                <input type="password" name="current_password" required autocomplete="current-password">
            </label>
            <button type="submit">Return to staff view</button>
        </form>
    </section>
</main>
<script>
(function () {
    const canvas = document.getElementById('tablet-pad');
    const clearBtn = document.getElementById('tablet-clear-btn');
    const hidden = document.getElementById('tablet-signature-svg');
    const form = document.getElementById('tablet-sign-form');
    const stateEl = document.getElementById('tablet-save-state');
    const submitBtn = document.getElementById('tablet-submit-btn');
    if (!canvas || !hidden || !form) return;

    const ctx = canvas.getContext('2d');
    let drawing = false;
    let saving = false;
    let strokes = [];
    let current = [];

    const setSaveState = (state, message) => {
        if (!stateEl) return;
        stateEl.dataset.saveState = state;
        stateEl.textContent = message;
    };

    const redrawStrokes = () => {
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        ctx.lineWidth = 2.5;
        ctx.lineCap = 'round';
        ctx.strokeStyle = '#111';
        strokes.forEach((stroke) => {
            if (!stroke.length) return;
            ctx.beginPath();
            ctx.moveTo(stroke[0][0], stroke[0][1]);
            for (let i = 1; i < stroke.length; i++) {
                ctx.lineTo(stroke[i][0], stroke[i][1]);
            }
            ctx.stroke();
        });
        syncSvg();
    };

    const syncSvg = () => {
        const paths = strokes.filter(s => s.length > 0).map(s =>
            '<path d="M ' + s.map(p => p[0] + ' ' + p[1]).join(' L ') + '" fill="none" stroke="#111" stroke-width="2.5" stroke-linecap="round"/>'
        );
        hidden.value = paths.length
            ? '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' + canvas.width + ' ' + canvas.height + '">' + paths.join('') + '</svg>'
            : '';
    };

    const point = (e) => {
        const rect = canvas.getBoundingClientRect();
        return [
            Math.round((e.clientX - rect.left) * (canvas.width / Math.max(rect.width, 1))),
            Math.round((e.clientY - rect.top) * (canvas.height / Math.max(rect.height, 1))),
        ];
    };

    canvas.addEventListener('pointerdown', (e) => {
        drawing = true;
        current = [point(e)];
        strokes.push(current);
        ctx.beginPath();
        ctx.moveTo(current[0][0], current[0][1]);
    });
    canvas.addEventListener('pointermove', (e) => {
        if (!drawing) return;
        const p = point(e);
        current.push(p);
        ctx.lineWidth = 2.5;
        ctx.lineCap = 'round';
        ctx.strokeStyle = '#111';
        ctx.lineTo(p[0], p[1]);
        ctx.stroke();
    });
    const finish = () => {
        if (!drawing) return;
        drawing = false;
        syncSvg();
    };
    canvas.addEventListener('pointerup', finish);
    canvas.addEventListener('pointerleave', finish);

    window.addEventListener('resize', redrawStrokes);
    if (screen.orientation && screen.orientation.addEventListener) {
        screen.orientation.addEventListener('change', redrawStrokes);
    }

    window.addEventListener('offline', () => {
        setSaveState('offline', 'Connection interrupted — your entries and drawn signature remain on screen. Reconnect before confirming.');
    });
    window.addEventListener('online', () => {
        if (stateEl && stateEl.dataset.saveState === 'offline') {
            setSaveState('ready', 'Connection restored — press Confirm signature to save.');
        }
    });

    clearBtn?.addEventListener('click', () => {
        strokes = [];
        current = [];
        hidden.value = '';
        ctx.clearRect(0, 0, canvas.width, canvas.height);
    });

    form.addEventListener('submit', async (e) => {
        syncSvg();
        if (!window.fetch || !window.FormData) return;
        e.preventDefault();
        if (saving) return;
        if (navigator.onLine === false) {
            setSaveState('offline', 'Connection interrupted — your entries and drawn signature are retained on screen. Reconnect and press Confirm signature again.');
            return;
        }
        saving = true;
        if (submitBtn) submitBtn.disabled = true;
        setSaveState('saving', 'Saving signature…');
        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: new FormData(form),
                credentials: 'same-origin',
            });
            const payload = await response.json().catch(() => null);
            if (response.ok && payload && payload.ok) {
                setSaveState('saved', payload.message || 'Signature saved.');
                window.location.assign(payload.redirect || window.location.href);
                return;
            }
            const firstError = payload && payload.errors ? Object.values(payload.errors).flat()[0] : (payload && payload.message ? payload.message : 'Could not save signature. Check the highlighted fields.');
            setSaveState('conflict', firstError);
        } catch (_err) {
            setSaveState('offline', 'Connection interrupted during save — your entries and signature are retained on screen. Reconnect and press Confirm signature again.');
        } finally {
            saving = false;
            if (submitBtn) submitBtn.disabled = false;
        }
    });
})();
</script>
</body>
</html>
