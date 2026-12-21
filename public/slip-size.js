'use strict';

// Text size on slips: the sliders change the slip preview beside them at once; nothing is saved until Save is pressed.
// The slips are sized by CSS classes (tx-N text, tk-N token number, ki-N food items) so no inline styles are needed.
(() => {
const form = document.querySelector('#slip-size');
if (form) {
    const setClass = (element, prefix, value) => {
        [...element.classList].filter((name) => name.startsWith(prefix)).forEach((name) => element.classList.remove(name));
        element.classList.add(prefix + value);
    };
    const kot = document.querySelector('#ss-kot');
    const rec = document.querySelector('#ss-rec');
    const value = (field) => Number(form.elements[field].value);
    const draw = () => {
        setClass(kot, 'ki-', value('kot_item_pct'));
        setClass(kot, 'tk-', value('kot_token_pct'));
        setClass(kot, 'tx-', value('kot_text_pct'));
        setClass(rec, 'tx-', value('receipt_text_pct'));
        setClass(rec, 'tk-', value('receipt_token_pct'));
        form.querySelectorAll('.ss-pct').forEach((out) => { out.textContent = value(out.dataset.for) + '%'; });
        form.querySelectorAll('.ss-presets').forEach((box) => {
            const keys = box.closest('.ss-group').dataset.kind === 'kitchen' ? ['kot_item_pct', 'kot_token_pct', 'kot_text_pct'] : ['receipt_text_pct', 'receipt_token_pct'];
            box.querySelectorAll('button').forEach((button) => button.classList.toggle('on', button.dataset.preset.split(',').every((n, i) => Number(n) === value(keys[i]))));
        });
    };
    const showTab = (kind) => {
        form.querySelectorAll('[data-tab]').forEach((tab) => tab.classList.toggle('on', tab.dataset.tab === kind));
        form.querySelectorAll('[data-slip]').forEach((slip) => { slip.hidden = slip.dataset.slip !== kind; });
    };
    const fieldKind = (field) => form.elements[field].closest('.ss-group').dataset.kind;

    form.addEventListener('input', (event) => {
        if (event.target.type === 'range') {
            showTab(fieldKind(event.target.name));
            draw();
        }
    });
    form.addEventListener('click', (event) => {
        const step = event.target.closest('.ss-step');
        const preset = event.target.closest('[data-preset]');
        const tab = event.target.closest('[data-tab]');
        if (step) {
            const input = form.elements[step.dataset.field];
            input.value = Math.max(Number(input.min), Math.min(Number(input.max), Number(input.value) + Number(step.dataset.delta)));
            showTab(fieldKind(step.dataset.field));
            draw();
        } else if (preset) {
            const group = preset.closest('.ss-group');
            const keys = group.dataset.kind === 'kitchen' ? ['kot_item_pct', 'kot_token_pct', 'kot_text_pct'] : ['receipt_text_pct', 'receipt_token_pct'];
            preset.dataset.preset.split(',').forEach((n, i) => { form.elements[keys[i]].value = n; });
            showTab(group.dataset.kind);
            draw();
        } else if (tab) {
            showTab(tab.dataset.tab);
        } else if (event.target.id === 'ss-reset') {
            form.querySelectorAll('input[type=range]').forEach((input) => { input.value = 100; });
            draw();
        }
    });
    document.querySelector('#ss-long').addEventListener('change', (event) => {
        const long = event.target.checked;
        form.querySelectorAll('[data-long]').forEach((node) => {
            node.textContent = long ? node.dataset.long : node.dataset.short;
            node.classList.toggle('tok-long', long && node.classList.contains('kot-token') || long && node.classList.contains('rc-token'));
        });
    });
    draw();
}
})();
