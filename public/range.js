'use strict';

// The date row: choosing a ready-made range reloads the page by itself; changing a date switches the box to "Custom dates".
// Nothing is stored in the browser.
const bar = document.querySelector('[data-rangebar]');
if (bar) {
    const select = bar.elements.range;
    select.addEventListener('change', () => {
        if (select.value === 'custom') {
            bar.elements.from.focus();
        } else {
            bar.submit();
        }
    });
    for (const input of [bar.elements.from, bar.elements.to]) {
        input.addEventListener('input', () => { select.value = 'custom'; });
    }
}
