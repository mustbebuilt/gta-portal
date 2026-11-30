for (const section of document.querySelectorAll('[data-review-safety]')) {
    const followup = section.querySelector('[data-safety-followup]');
    const privateNote = section.querySelector('[data-safety-private-note]');
    const answers = section.querySelectorAll('input[type=radio]');
    const update = () => {
        const selected = section.querySelector('input:checked')?.value ?? '';
        if (followup) followup.hidden = selected !== 'yes';
        if (privateNote) privateNote.hidden = selected !== 'private';
    };
    answers.forEach(answer => answer.addEventListener('change', update));
    update();
}
