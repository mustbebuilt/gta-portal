(() => {
    const form = document.querySelector('form[data-compact-register]');
    if (!form) return;

    // 1. One-click "Mark unmarked as Attended" preserving existing exceptions.
    const markUnmarkedBtn = form.querySelector('[data-mark-unmarked-attended]');
    if (markUnmarkedBtn) {
        markUnmarkedBtn.hidden = false;
        markUnmarkedBtn.addEventListener('click', () => {
            let updated = 0;
            form.querySelectorAll('select[name^="marks["][name$="[code]"]').forEach((select) => {
                if (select.value === '') {
                    select.value = 'O';
                    select.dispatchEvent(new Event('change', { bubbles: true }));
                    updated++;
                }
            });
            const status = form.querySelector('[data-bulk-attendance-status]');
            if (status) {
                status.textContent = updated > 0
                    ? `Marked ${updated} unmarked apprentice(s) as Attended. Existing entries were preserved.`
                    : 'All apprentices already have an attendance code selected.';
            }
        });
    }

    // 2. Scheme of Work reason visibility when deviating from suggested next week or partial/not delivered.
    const sowWeek = form.querySelector('#sow-week');
    const sowOutcome = form.querySelector('#sow-outcome');
    const sowReasonWrap = form.querySelector('[data-sow-reason-wrap]');
    if (sowWeek && sowOutcome && sowReasonWrap) {
        const suggested = sowWeek.dataset.suggested || '';
        const syncSowReason = () => {
            const val = sowWeek.value;
            const needsReason = val !== '' && (val === 'outside' || (suggested !== '' && val !== suggested) || sowOutcome.value !== 'full');
            sowReasonWrap.hidden = !needsReason;
        };
        sowWeek.addEventListener('change', syncSowReason);
        sowOutcome.addEventListener('change', syncSowReason);
        syncSowReason();
    }

    // 3. Collapsible ED&P discussion prompt bank ("Suggest two prompts").
    const edToggle = form.querySelector('[data-ed-suggest-toggle]');
    const edPanel = form.querySelector('[data-ed-suggest-panel]');
    const edDataEl = form.querySelector('#register120-ed-prompts-data');
    if (edToggle && edPanel && edDataEl) {
        let bank = null;
        try { bank = JSON.parse(edDataEl.textContent || '{}'); } catch { bank = null; }
        if (bank) {
            const index = { apprenticeship: 0, wider: 0 };
            const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
            const cardsEl = edPanel.querySelector('[data-ed-suggest-cards]');
            const themesTextarea = form.querySelector('textarea[name="training[themes]"]');

            const renderCards = () => {
                if (!cardsEl) return;
                cardsEl.innerHTML = ['apprenticeship', 'wider'].map((cat) => {
                    const group = bank[cat];
                    const item = group?.items?.[index[cat] % (group.items.length || 1)];
                    if (!item) return '';
                    return `<section class="register120-ed-card">
                        <h3>${esc(group.label)}</h3>
                        <p class="muted">${esc(item.area)}</p>
                        <p><strong>${esc(item.topic)}</strong></p>
                        <p><strong>British Values link:</strong> ${esc(item.value)}</p>
                        <p><strong>Debate question:</strong> ${esc(item.question)}</p>
                        <div class="toolbar">
                            <button type="button" data-ed-add="${esc(cat)}">Add as discussed</button>
                            <button type="button" data-ed-next="${esc(cat)}">Try another</button>
                        </div>
                    </section>`;
                }).join('');
            };

            edToggle.hidden = false;
            edToggle.addEventListener('click', () => {
                const open = edToggle.getAttribute('aria-expanded') !== 'true';
                edToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
                edPanel.hidden = !open;
                if (open && cardsEl && !cardsEl.innerHTML.trim()) {
                    renderCards();
                }
            });

            edPanel.addEventListener('click', (event) => {
                const nextBtn = event.target.closest('[data-ed-next]');
                if (nextBtn) {
                    const cat = nextBtn.dataset.edNext;
                    index[cat] = (index[cat] || 0) + 1;
                    renderCards();
                    return;
                }
                const addBtn = event.target.closest('[data-ed-add]');
                if (addBtn && themesTextarea) {
                    const cat = addBtn.dataset.edAdd;
                    const group = bank[cat];
                    const item = group?.items?.[index[cat] % (group.items.length || 1)];
                    if (!item) return;
                    const line = `${item.topic} (${item.value})`;
                    const existing = themesTextarea.value.trim();
                    if (!existing.includes(line)) {
                        themesTextarea.value = existing ? `${existing}\n${line}` : line;
                    }
                    const details = themesTextarea.closest('details');
                    if (details) details.open = true;
                    addBtn.textContent = 'Added to register';
                    addBtn.disabled = true;
                }
            });
        }
    }
})();
