document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-fill-target]');
    if (!button) {
        return;
    }
    const field = document.getElementById(button.dataset.fillTarget);
    if (!field) {
        return;
    }
    field.value = button.dataset.fillValue || '';
    field.dispatchEvent(new Event('input', { bubbles: true }));
    field.focus();
    button.hidden = true;
});
