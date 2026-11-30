(() => {
    const sidebar = document.querySelector('.sidebar');
    const toggle = document.querySelector('.home120-menu-toggle');
    if (!sidebar || !toggle) return;

    sidebar.classList.add('home120-collapsible');
    const setOpen = (open) => {
        sidebar.dataset.menuOpen = open ? 'true' : 'false';
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    };
    setOpen(false);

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
})();
