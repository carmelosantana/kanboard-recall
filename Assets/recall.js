document.addEventListener('DOMContentLoaded', () => {
    // One submit per form: a double tap must not post twice. Buttons are disabled after the submit
    // event, so the clicked grade is still part of the form data.
    const forms = document.querySelectorAll('.recall form');
    for (const form of forms) {
        form.addEventListener('submit', event => {
            if (form.dataset.sent) {
                event.preventDefault();
                return;
            }
            form.dataset.sent = '1';
            setTimeout(() => { for (const button of form.querySelectorAll('button')) button.disabled = true; });
        });
    }
    window.addEventListener('pageshow', event => {
        if (!event.persisted) return;
        for (const form of forms) {
            delete form.dataset.sent;
            for (const button of form.querySelectorAll('button')) button.disabled = false;
        }
    });

    // A rejected form comes back with what was typed; start at the first problem.
    const problem = document.querySelector('.recall [aria-invalid="true"], .recall .recall-alert');
    if (problem) {
        problem.closest('details')?.setAttribute('open', '');
        problem.scrollIntoView({block: 'center'});
        const target = problem.matches('.recall-alert') ? problem.closest('form')?.querySelector('textarea') : problem;
        target?.focus({preventScroll: true});
    }

    // Opening Add card puts the cursor in the question.
    for (const details of document.querySelectorAll('.recall-add, .recall-panel')) {
        details.addEventListener('toggle', () => {
            if (details.open && !problem) details.querySelector('textarea')?.focus();
        });
    }

    // Desktop keys on the review page: Space or Enter shows the answer, 1 to 4 grade it.
    const reveal = document.querySelector('.recall-reveal');
    if (reveal) {
        document.addEventListener('keydown', event => {
            if (event.defaultPrevented || event.ctrlKey || event.metaKey || event.altKey || event.repeat) return;
            if (event.target.closest('input, textarea, select, button, a, [contenteditable]')) return;
            // A focused summary toggles itself on Space and Enter. Show answer keeps focus after a
            // click, so 1 to 4 still grade from there; other summaries keep their keys.
            const summary = event.target.closest('summary');
            if (summary && (summary.parentElement !== reveal || event.key === ' ' || event.key === 'Enter')) return;
            if (!reveal.open && (event.key === ' ' || event.key === 'Enter')) {
                event.preventDefault();
                reveal.open = true;
                return;
            }
            const grade = reveal.open && /^[1-4]$/.test(event.key)
                && reveal.querySelector('.recall-grade[data-key="' + event.key + '"]');
            if (grade && !grade.disabled) {
                event.preventDefault();
                grade.click();
            }
        });
    }

    // Narrow the current page of cards as you type.
    const input = document.querySelector('.recall .recall-filter');
    if (!input) return;
    input.hidden = false;
    const filter = () => {
        const text = input.value.trim().toLocaleLowerCase();
        let visible = 0;
        for (const row of document.querySelectorAll('.recall-row')) {
            row.hidden = text !== '' && !row.textContent.toLocaleLowerCase().includes(text);
            if (!row.hidden) visible++;
        }
        document.querySelector('.recall-no-match').hidden = visible > 0;
    };
    input.addEventListener('input', filter);
    window.addEventListener('pageshow', filter);
});
