'use strict';

// Live totals while typing. The server recalculates everything when you save; nothing is kept in the browser.
const form = document.querySelector('#cash-form');

if (form) {
    const minor = text => {
        const value = String(text ?? '').trim();
        if (value === '') return 0;
        if (!/^\d{1,9}(\.\d{1,2})?$/.test(value)) return NaN;
        const [whole, part = ''] = value.split('.');
        return Number(whole) * 100 + Number(part.padEnd(2, '0'));
    };
    const taka = value => (value < 0 ? '-' : '') + '৳' + (Math.abs(value) / 100).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const field = name => minor(form.elements[name].value);
    const sales = Number(form.dataset.sales), advance = Number(form.dataset.advance), paid = Number(form.dataset.paid), tolerance = Number(form.dataset.tolerance);
    const bands = {matched: 'Balanced', tolerance: 'Within Tolerance', mismatch: 'Mismatch'};

    const update = () => {
        let actual = field('others');
        let any = actual > 0;
        for (const input of form.querySelectorAll('[data-d]')) {
            const count = Math.max(0, Math.floor(input.valueAsNumber || 0));
            if (count > 0) any = true;
            actual += Number(input.dataset.d) * 100 * count;
            form.querySelector('[data-sub="' + input.dataset.d + '"]').textContent = taka(Number(input.dataset.d) * 100 * count);
        }
        const parts = ['starting', 'bank', 'bkash', 'other', 'savings'].map(field);
        const bad = [...parts, actual].some(Number.isNaN);
        const diff = document.querySelector('#cash-diff');
        if (bad) {
            diff.className = 'cash-banner unknown';
            diff.textContent = 'Use zero or positive amounts with up to two decimals.';
            return;
        }
        const [starting, bank, bkash, other, savings] = parts;
        const expected = starting + sales + advance - paid - bank - bkash - other - savings;
        document.querySelector('#cash-breakdown').textContent = [starting, sales].map(taka).join(' + ') + (advance ? ' + ' + taka(advance) : '') + ' − ' + [paid, bank, bkash, other, savings].map(taka).join(' − ');
        document.querySelector('#cash-expected').textContent = taka(expected);
        document.querySelector('#cash-actual').textContent = any ? taka(actual) : 'Not counted yet';
        const difference = any ? actual - expected : null;
        const band = difference === null ? 'unknown' : difference === 0 ? 'matched' : Math.abs(difference) <= tolerance ? 'tolerance' : 'mismatch';
        diff.className = 'cash-banner ' + band;
        diff.textContent = difference === null ? 'Not counted yet' : difference === 0 ? 'Balanced' : (difference > 0 ? '+' : '−') + taka(Math.abs(difference)).replace('-', '') + ' · ' + (bands[band] === 'Mismatch' ? (difference < 0 ? 'Short' : 'Over') : bands[band]);
        document.querySelector('#why-label').hidden = band !== 'mismatch';
    };
    form.addEventListener('input', update);
    update();
}
