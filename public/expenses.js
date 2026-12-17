// Live balance and status while typing, and a jump to the Add expense form. The server checks everything again.
const money = text => /^\d{1,9}(\.\d{1,2})?$/.test(text.trim()) ? Math.round(parseFloat(text) * 100) : null;
const show = minor => '৳' + (minor / 100).toFixed(2);

for (const form of document.querySelectorAll('[data-expense-form]')) {
    const note = form.querySelector('[data-live]');
    const update = () => {
        const value = money(form.elements.amount.value);
        const paidText = form.elements.paid.value.trim();
        const paid = paidText === '' ? value : money(paidText);
        if (value === null || value <= 0 || paid === null) { note.textContent = 'Enter the value and the paid amount.'; return; }
        if (paid > value) { note.textContent = 'The paid amount cannot be more than the expense value.'; return; }
        note.textContent = 'Unpaid ' + show(value - paid) + ' · ' + (paid === value ? 'Paid' : paid > 0 ? 'Partially paid' : 'Unpaid');
    };
    form.addEventListener('input', update);
    update();
}

document.querySelector('#add-expense-button')?.addEventListener('click', () => {
    setTimeout(() => document.querySelector('#add-expense input[name=description]')?.focus(), 50);
});
