'use strict';

// Autosaves the draft to the server a moment after typing stops. Nothing is kept in the browser.
const form = document.querySelector('#cash-form');
const status = document.querySelector('#autosave-status');

function total() {
    let sum = 0;
    for (const input of form.querySelectorAll('input[name^="denominations"]')) {
        const value = Number(input.name.match(/\[(\d+)\]/)[1]);
        sum += value * Math.max(0, Math.floor(input.valueAsNumber || 0));
    }
    document.querySelector('#cash-total').value = sum.toFixed(2);
}

if (form) {
    let timer;
    let busy = false;
    const save = async () => {
        if (busy || !navigator.onLine) return;
        busy = true;
        status.textContent = 'Saving…';
        try {
            const response = await fetch(form.action, {
                method: 'POST', body: new FormData(form), cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout(10000),
                headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
            });
            status.textContent = response.ok ? 'Draft saved on the server.' : 'Could not save the draft. Use Save draft.';
        } catch {
            status.textContent = 'Connection problem. The draft is not saved yet.';
        } finally {
            busy = false;
        }
    };
    form.addEventListener('input', () => {
        total();
        if (form.dataset.autosave) {
            clearTimeout(timer);
            timer = setTimeout(save, 1200);
        }
    });
    total();
}
