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
        const saved = sowWeek.dataset.savedWeek || '';
        const syncSowReason = () => {
            const val = sowWeek.value;
            const needsReason = val !== '' && (val === 'outside' || (suggested !== '' && val !== suggested && val !== saved) || sowOutcome.value !== 'full');
            sowReasonWrap.hidden = !needsReason && !form.querySelector('#sow-reason').value.trim();
        };
        sowWeek.addEventListener('change', syncSowReason);
        sowOutcome.addEventListener('change', syncSowReason);
        syncSowReason();
    }

    const otjBasis = form.querySelector('#register-otj-basis');
    const groupInput = form.querySelector('[data-group-otj-minutes]');
    const plannedPreview = form.querySelector('[data-planned-otj-preview]');
    const syncOtj = () => {
        form.dataset.otjBasis = otjBasis.value;
        groupInput.hidden = otjBasis.value !== 'mixed';
        groupInput.querySelector('input').disabled = groupInput.hidden;
        form.querySelectorAll('[data-individual-otj]').forEach(label => {
            label.hidden = otjBasis.value !== 'individual';
        });
        const plannedMinutes = sowWeek?.selectedOptions[0]?.dataset.otjMinutes;
        plannedPreview.textContent = otjBasis.value === 'planned' && plannedMinutes
            ? `Planned eligible OTJ: ${plannedMinutes} minutes. Use actual group minutes if delivery differed.` : '';
    };
    if (otjBasis) {
        otjBasis.addEventListener('change', syncOtj);
        sowWeek?.addEventListener('change', syncOtj);
        syncOtj();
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

(() => {
    const bank = document.querySelector('[data-register-news]');
    if (!bank) return;
    const button = bank.querySelector('[data-news-toggle]');
    const panel = bank.querySelector('[data-news-panel]');
    const results = bank.querySelector('[data-news-results]');
    const next = bank.querySelector('[data-news-next]');
    const notes = bank.closest('fieldset').querySelector('textarea[name="training[themes]"]');
    const requests = {
        apprenticeship: ['Apprenticeship and workplace', 'How could this affect apprentices or employers? What would a fair response look like?'],
        wider: ['Wider news', 'Whose views or experiences are included? How could people discuss them respectfully?'],
    };
    let stories;
    let loading = false;
    let position = 0;
    const element = (tag, text) => Object.assign(document.createElement(tag), {textContent: text});
    function display() {
        results.replaceChildren();
        for (const [category, [heading, question]] of Object.entries(requests)) {
            const options = stories[category] || [];
            const article = options[position % options.length];
            const card = document.createElement('section');
            card.className = 'register120-ed-card';
            card.append(element('h3', heading));
            if (!article) {
                card.append(element('p', 'No recent matching article found. Try the discussion prompts below.'));
            } else {
                const link = element('a', article.title);
                link.href = article.url;
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                const add = element('button', 'Add as discussed');
                add.type = 'button';
                const line = article.title + ' · ' + article.source + ' · ' + article.date + ' · ' + article.url;
                add.disabled = notes.value.split('\n').includes(line);
                if (add.disabled) add.textContent = 'Added to register';
                add.addEventListener('click', () => {
                    if (!notes.value.split('\n').includes(line)) notes.value = [notes.value.trim(), line].filter(Boolean).join('\n');
                    notes.closest('details').open = true;
                    add.disabled = true;
                    add.textContent = 'Added to register';
                });
                card.append(link, element('p', article.source + ' · ' + article.region + ' · ' + article.date),
                    element('p', question), add);
            }
            results.append(card);
        }
        next.hidden = !Object.keys(requests).some(category => (stories[category] || []).length > 1);
    }

    button.hidden = false;
    button.addEventListener('click', async () => {
        const opening = panel.hidden;
        panel.hidden = !opening;
        button.setAttribute('aria-expanded', String(opening));
        button.textContent = opening ? 'Hide suggested news stories' : 'Suggest two news stories';
        if (!opening || stories || loading) return;

        loading = true;
        results.textContent = 'Looking for recent news stories…';
        try {
            const response = await fetch(bank.dataset.registerNews, {headers: {Accept: 'application/json'}});
            if (!response.ok) throw new Error('News suggestions unavailable');
            stories = await response.json();
            display();
        } catch {
            results.textContent = 'News stories are unavailable right now. You can still choose a topic or use the discussion prompts.';
        } finally {
            loading = false;
        }
    });
    next.addEventListener('click', () => { position++; display(); });
})();
