// Session expiry warning and same-account transient draft recovery (sessionStorage only; purged on sign-out or user switch).
(function () {
    const banner = document.querySelector('[data-session-expiry-warning]');
    const body = document.body;
    const userId = body?.dataset?.authUserId || '';
    const PREFIX = 'gta_draft_v1:';

    // Purge any stale drafts belonging to a different user immediately
    try {
        for (let i = sessionStorage.length - 1; i >= 0; i--) {
            const key = sessionStorage.key(i);
            if (key && key.startsWith(PREFIX) && (!userId || !key.startsWith(PREFIX + userId + ':'))) {
                sessionStorage.removeItem(key);
            }
        }
    } catch (_e) {}

    // Purge all transient drafts on explicit Sign out
    document.querySelectorAll('form[action$="/logout"]').forEach((logoutForm) => {
        logoutForm.addEventListener('submit', () => {
            try {
                for (let i = sessionStorage.length - 1; i >= 0; i--) {
                    const key = sessionStorage.key(i);
                    if (key && key.startsWith(PREFIX)) {
                        sessionStorage.removeItem(key);
                    }
                }
            } catch (_e) {}
        });
    });

    if (!userId) return;

    const draftKey = PREFIX + userId + ':' + window.location.pathname;
    const excludedNames = new Set(['_token', '_method', 'password', 'password_confirmation', 'current_password', 'code', 'token', 'signature_svg']);

    const captureDrafts = () => {
        try {
            const fields = {};
            let count = 0;
            document.querySelectorAll('main form').forEach((form, fIdx) => {
                if (form.hasAttribute('data-no-draft') || (form.method || '').toLowerCase() === 'get') return;
                Array.from(form.elements).forEach((el) => {
                    if (!el.name || excludedNames.has(el.name) || el.type === 'password' || el.type === 'hidden' || el.type === 'file' || el.disabled || el.readOnly) return;
                    if (el.type === 'checkbox' || el.type === 'radio') return;
                    const val = (el.value || '').trim();
                    if (val !== '') {
                        fields[fIdx + ':' + el.name] = el.value;
                        count++;
                    }
                });
            });
            if (count > 0) {
                sessionStorage.setItem(draftKey, JSON.stringify({ at: Date.now(), fields }));
            }
        } catch (_e) {}
    };

    // Offer safe draft recovery if matching user returns after session expiry
    try {
        const raw = sessionStorage.getItem(draftKey);
        if (raw) {
            const parsed = JSON.parse(raw);
            if (parsed && parsed.fields && Object.keys(parsed.fields).length > 0 && (Date.now() - (parsed.at || 0)) < 4 * 3600 * 1000) {
                const host = document.getElementById('main-content');
                if (host && document.querySelectorAll('main form[method="post"], main form[method="POST"]').length > 0) {
                    const promptEl = document.createElement('div');
                    promptEl.className = 'notice';
                    promptEl.setAttribute('role', 'status');
                    promptEl.setAttribute('data-draft-recovery-banner', 'true');
                    promptEl.innerHTML = '<strong>Unsaved draft available from earlier in this session.</strong> ';
                    const restoreBtn = document.createElement('button');
                    restoreBtn.type = 'button';
                    restoreBtn.textContent = 'Recover draft entries';
                    restoreBtn.addEventListener('click', () => {
                        document.querySelectorAll('main form').forEach((form, fIdx) => {
                            Array.from(form.elements).forEach((el) => {
                                const k = fIdx + ':' + el.name;
                                if (el.name && Object.prototype.hasOwnProperty.call(parsed.fields, k) && !el.value) {
                                    el.value = parsed.fields[k];
                                }
                            });
                        });
                        sessionStorage.removeItem(draftKey);
                        promptEl.textContent = 'Draft entries restored. Review them carefully before saving.';
                    });
                    const dismissBtn = document.createElement('button');
                    dismissBtn.type = 'button';
                    dismissBtn.textContent = 'Discard';
                    dismissBtn.style.marginLeft = '.5rem';
                    dismissBtn.addEventListener('click', () => {
                        sessionStorage.removeItem(draftKey);
                        promptEl.remove();
                    });
                    promptEl.appendChild(restoreBtn);
                    promptEl.appendChild(dismissBtn);
                    host.prepend(promptEl);
                }
            }
        }
    } catch (_e) {}

    document.querySelectorAll('main form').forEach((form) => {
        if ((form.method || '').toLowerCase() === 'get') return;
        form.addEventListener('input', captureDrafts);
        form.addEventListener('submit', () => {
            try { sessionStorage.removeItem(draftKey); } catch (_e) {}
        });
    });

    // Session expiry warning timer
    if (!banner) return;
    const lifetimeMin = Math.max(2, parseInt(banner.dataset.sessionLifetimeMinutes || '120', 10));
    const keepAliveUrl = banner.dataset.keepAliveUrl || '';
    const keepAliveBtn = banner.querySelector('[data-session-keep-alive]');
    const csrf = document.querySelector('input[name="_token"]')?.value || '';
    let warnTimer = null;

    const scheduleWarning = () => {
        if (warnTimer) clearTimeout(warnTimer);
        banner.hidden = true;
        const warnDelayMs = Math.max(30 * 1000, (lifetimeMin - 2) * 60 * 1000);
        warnTimer = setTimeout(() => {
            captureDrafts();
            banner.hidden = false;
        }, warnDelayMs);
    };

    keepAliveBtn?.addEventListener('click', async () => {
        if (!keepAliveUrl || !window.fetch) {
            window.location.reload();
            return;
        }
        try {
            const res = await fetch(keepAliveUrl, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            if (res.ok) {
                scheduleWarning();
                return;
            }
        } catch (_e) {}
        window.location.reload();
    });

    scheduleWarning();
})();
