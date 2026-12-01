// Form behaviour that used to live in inline onsubmit/onclick attributes (EA-1). The Content-Security-Policy runs no
// inline script, so these attributes are wired here instead:
//   data-confirm="Question?"  on a <form>: asks before submitting; Cancel stops the submit.
//   data-busy="Saving…"       on a <form>: after the submit goes out, disables its submit button and shows the label.
//   data-print                on a button: prints the page.
document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;

    const question = form.getAttribute('data-confirm');
    if (question !== null && !window.confirm(question)) {
        event.preventDefault();
        return;
    }

    const busy = form.getAttribute('data-busy');
    if (busy !== null) {
        const button = form.querySelector('button[type=submit]');
        // After the submit is dispatched, so the disabled button does not cancel it.
        if (button) setTimeout(() => { button.disabled = true; button.innerText = busy; }, 0);
    }
});

document.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target.closest('[data-print]') : null;
    if (target) window.print();
});
