(() => {
    const shell = document.querySelector('.shell');
    const sidebar = document.querySelector('.sidebar');
    const toggle = document.querySelector('.home120-menu-toggle');
    if (!sidebar) return;

    sidebar.classList.add('home120-collapsible');
    if (toggle) {
        const setOpen = (open) => {
            sidebar.dataset.menuOpen = open ? 'true' : 'false';
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        };
        setOpen(false);

        const banner = toggle.closest('.topbar');
        if (banner && typeof ResizeObserver !== 'undefined') {
            const alignDrawer = () => {
                sidebar.style.setProperty('--gta-drawer-top', banner.offsetHeight + 'px');
            };
            alignDrawer();
            new ResizeObserver(alignDrawer).observe(banner);
        }

        toggle.addEventListener('click', () => setOpen(toggle.getAttribute('aria-expanded') !== 'true'));
        sidebar.addEventListener('click', (event) => {
            if (event.target.closest('#portal-navigation a')) setOpen(false);
        });
        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && toggle.getAttribute('aria-expanded') === 'true') {
                setOpen(false);
                toggle.focus();
            }
        });
    }

    const collapseForm = sidebar.querySelector('[data-sidebar-collapse-form]');
    const collapseButton = sidebar.querySelector('[data-sidebar-collapse]');
    const collapseInput = sidebar.querySelector('[data-sidebar-collapsed-input]');
    const collapseLabel = sidebar.querySelector('[data-sidebar-collapse-label]');

    if (shell && collapseForm && collapseButton && collapseInput) {
        const applyCollapsed = (collapsed) => {
            shell.dataset.sidebarCollapsed = collapsed ? 'true' : 'false';
            sidebar.dataset.collapsed = collapsed ? 'true' : 'false';
            collapseButton.setAttribute('aria-pressed', collapsed ? 'true' : 'false');
            collapseInput.value = collapsed ? '0' : '1';
            if (collapseLabel) {
                collapseLabel.textContent = collapsed ? 'Expand sidebar' : 'Collapse sidebar';
            }
        };

        collapseForm.addEventListener('submit', (event) => {
            if (!window.fetch) return;
            event.preventDefault();
            const nextCollapsed = collapseButton.getAttribute('aria-pressed') !== 'true';
            applyCollapsed(nextCollapsed);
            const token = collapseForm.querySelector('input[name="_token"]')?.value || '';
            window.fetch(collapseForm.action, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': token,
                },
                body: JSON.stringify({ collapsed: nextCollapsed }),
                credentials: 'same-origin',
            }).catch(() => {});
        });
    }
})();
