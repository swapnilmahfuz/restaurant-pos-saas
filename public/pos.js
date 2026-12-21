'use strict';

const connection = document.querySelector('#pos-connection');
const feedback = document.querySelector('#pos-feedback');
const result = document.querySelector('#pos-result');
const lookup = document.querySelector('#pos-lookup');
const retry = document.querySelector('#pos-retry');
const cart = document.querySelector('#counter-cart');
const operations = [...document.querySelectorAll('.pos-operation')];
const fields = [cart, ...operations].filter(Boolean).map(form => form.querySelector(':scope > fieldset'));
let pending = null;
let busy = false;
let billChanged = false;

const payModal = document.querySelector('#pay-modal');
const payFeedback = document.querySelector('#pay-feedback');

function notice(text) {
    feedback.textContent = text;
    if (payFeedback) payFeedback.textContent = text;
}

function openPay() {
    payModal?.classList.add('open');
    payModal?.querySelector('.tile.on, .pay-confirm')?.focus();
}

function closePay() {
    payModal?.classList.remove('open');
}

function controls() {
    fields.forEach(fieldset => { fieldset.disabled = !!pending || busy || !navigator.onLine || billChanged; });
    for (const button of [lookup, retry]) {
        button.hidden = !pending;
        button.disabled = busy || !navigator.onLine;
    }
}

function accepted(response) {
    const url = new URL(response.bill_url, window.location.href);
    if (url.origin !== window.location.origin) {
        throw new Error('Unexpected response');
    }
    pending = null;
    billChanged = !cart;
    result.href = url.href;
    result.hidden = !!cart;   // after a sale the screen stays clean; the bill page keeps its link
    closePay();
    if (response.tokens_in_use && document.querySelector('#token-used')) {
        document.querySelector('#token-used').textContent = response.tokens_in_use.join(', ') || 'none';
        document.querySelector('#token-free').textContent = response.free_token;
    }
    const change = shownChange > 0 ? ' · Give back change ' + format(shownChange) : '';
    const saved = cart && response.token ? 'Order saved · Token ' + response.token + change : (cart ? 'Order saved' + change : '');
    if (cart) {
        notice(saved);
        startPrinting(response.print, saved);
    } else {
        notice('Change confirmed by the server. Open the updated bill to continue.');
        startPrinting(response.print, '');
    }
    if (cart) {
        lines.length = 0;
        cart.reset();
        renderCart();
        controls();
        refreshMenu(1);
    }
}

// ---- printing: the money receipt, then the kitchen token, one after the other on any printer the browser can use.
// The next slip starts when the previous one is printed or cancelled (the browser fires afterprint for both).
const printSheet = document.querySelector('#print-sheet');
const slipKinds = {
    receipt: {selector: '.receipt', label: 'money receipt'},
    ticket: {selector: 'article.ticket', label: 'kitchen token'},
};

let lastFailure = '';

async function printSlip(kind, url, saved) {
    const say = text => notice(saved ? saved + ' · ' + text : text);
    say('printing the ' + slipKinds[kind].label + '…');
    try {
        const reply = await fetch(url, {credentials: 'same-origin', cache: 'no-store', headers: {'Accept': 'text/html'}, signal: AbortSignal.timeout(12000)});
        const page = new DOMParser().parseFromString(await reply.text(), 'text/html');
        const slip = reply.ok ? page.querySelector(slipKinds[kind].selector) : null;
        if (!slip) throw new Error(reply.status === 403 || reply.status === 404 ? 'off' : 'missing');
        printSheet.replaceChildren(document.importNode(slip, true));
        // the browser prints what it has laid out: let the pictures (logo) load and the slip render before the print window opens
        await Promise.all([...printSheet.querySelectorAll('img')].map(image => image.complete ? null
            : new Promise(done => { image.addEventListener('load', done, {once: true}); image.addEventListener('error', done, {once: true}); setTimeout(done, 3000); })));
        await new Promise(settle => setTimeout(settle, 100));
        await new Promise(done => {
            const finish = () => {
                window.removeEventListener('afterprint', finish);
                document.body.classList.remove('printing');
                done();
            };
            window.addEventListener('afterprint', finish);
            document.body.classList.add('printing');
            window.print();
        });
        // some browsers fire afterprint while the page is still being sent to the printer: keep the slip in place a moment longer
        // (the next slip simply replaces it; the last one is cleared in the background)
        const printed = printSheet.firstChild;
        setTimeout(() => { if (printSheet.firstChild === printed) printSheet.replaceChildren(); }, 1500);
        return true;
    } catch (error) {
        printSheet.replaceChildren();
        document.body.classList.remove('printing');
        lastFailure = ('the ' + slipKinds[kind].label + (error.message === 'off'
            ? ' is not available for this branch (check the Receipts module and the print settings). Nothing was printed.'
            : ' could not be printed. Print it again from Order History.'));
        say(lastFailure);
        return false;
    }
}

// Slips print strictly one after another, even when the next sale is saved while a print window is still open;
// otherwise the next slip replaces the one being printed and the paper comes out blank.
let printQueue = Promise.resolve();
function startPrinting(slips, saved) {
    printQueue = printQueue.then(() => printAll(slips, saved)).catch(() => {});
    return printQueue;
}

async function printAll(slips, saved) {
    document.body.classList.remove('printing');
    const urls = slips || {};
    const wanted = Object.keys(slipKinds).filter(kind => urls[kind]);
    let failed = false;
    for (const kind of wanted) {
        if (!await printSlip(kind, urls[kind], saved)) failed = true;   // a failed receipt never blocks the kitchen token
    }
    if (wanted.length && saved && !failed) notice(saved + ' · printing done.');
    else if (failed) notice((saved ? saved + ' · ' : '') + lastFailure);
}

async function requestWork(checkOnly = false) {
    if (!pending || busy || !navigator.onLine) return;
    busy = true;
    controls();
    const previouslyUnknown = pending.unknown;
    try {
        const url = checkOnly
            ? connection.dataset.status.replace('00000000-0000-4000-8000-000000000000', pending.key)
            : connection.dataset.submit;
        const response = await fetch(url, {
            method: checkOnly ? 'GET' : 'POST',
            headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': connection.dataset.csrf},
            body: checkOnly ? undefined : JSON.stringify(pending.body),
            cache: 'no-store',
            redirect: 'error',
            signal: AbortSignal.timeout(12000),
        });

        if (checkOnly && response.status === 404) {
            notice('The server has no completed record yet. Retry the same request before starting another sale.');
        } else if (response.ok) {
            const data = await response.json();
            if (typeof data.bill_url !== 'string') throw new Error('Missing bill');
            accepted(data);
        } else if (!checkOnly && response.status >= 400 && response.status < 500) {
            const data = await response.json().catch(() => ({}));
            const errors = Object.values(data.errors ?? {}).flat();
            if (!previouslyUnknown) pending = null;
            notice((errors[0] ?? data.message ?? 'The server declined the request.')
                + (previouslyUnknown ? ' The original outcome still needs confirmation. Check the server status.' : ''));
        } else {
            throw new Error('The server did not confirm the request');
        }
    } catch {
        if (!pending) return;
        pending.unknown = true;
        notice('Connection interrupted. The result is unknown. Check server status or retry this same request.');
    } finally {
        busy = false;
        controls();
    }
}

function submit(body) {
    if (pending || busy || !navigator.onLine) return;
    if (!window.crypto?.randomUUID) {
        notice('Open the counter over HTTPS to submit orders.');
        return;
    }
    const key = crypto.randomUUID();
    result.hidden = true;
    pending = {key, body: {...body, key}, unknown: false};
    notice('Waiting for the server…');
    requestWork();
}

lookup.addEventListener('click', () => requestWork(true));
retry.addEventListener('click', () => requestWork());
window.addEventListener('offline', () => {
    notice(pending ? 'Connection lost. The current result needs server confirmation.' : 'Connection lost. Transactions require a live connection.');
    controls();
});
window.addEventListener('online', () => {
    notice(pending ? 'Connection restored. Check server status before starting another sale.' : 'Connection restored.');
    controls();
    if (cart && !pending) refreshMenu();
});
window.addEventListener('beforeunload', event => {
    if (pending || (cart && lines.length)) event.preventDefault();
});

function collectPayments(root, total) {
    const rows = [...root.querySelectorAll('.pay-row')].map(row => {
        const read = field => row.querySelector('[data-field=' + field + ']').value.trim();
        return {method: read('method'), amount: read('amount'), reference: read('reference'), tendered: read('tendered')};
    }).filter(row => row.method);
    if (rows.length === 1 && !rows[0].amount) rows[0].amount = total;
    return rows.map(row => ({
        method: row.method, amount: row.amount,
        ...(row.reference ? {reference: row.reference} : {}),
        ...(row.method === 'cash' && row.tendered ? {tendered: row.tendered} : {}),
    }));
}

/** Round amounts above the bill in steps of the usual notes (50, 100, 500, 1000), as whole taka. */
function noteAmounts(totalMinor) {
    const up = step => Math.ceil(totalMinor / (step * 100)) * step * 100;
    const out = [];
    const add = value => { if (value > totalMinor && !out.includes(value)) out.push(value); };
    add(up(50)); add(up(100)); add(up(500)); add(up(1000));
    let next = up(500);
    while (out.length < 4) { next += 50000; add(next); }
    return out.sort((a, b) => a - b).slice(0, 4);
}

let shownChange = 0;   // what the cashier has to give back for the payment being entered, in minor units

function showChange(root, total) {
    const output = root.querySelector('.pay-change');
    if (!output) return;
    output.textContent = '';
    const totalMinor = minor(String(total || '').trim());
    // quick amounts follow the bill: Exact, then round amounts above it
    const quick = root.querySelector('.pay-notes');
    if (quick && Number.isFinite(totalMinor) && totalMinor > 0 && quick.dataset.total !== String(totalMinor)) {
        quick.dataset.total = String(totalMinor);
        quick.replaceChildren(...[['Exact', totalMinor], ...noteAmounts(totalMinor).map(value => [String(value / 100), value])].map(([label, value]) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.dataset.note = format(value).replace(/\.00$/, '');
            button.textContent = label;
            if (label === 'Exact') button.className = 'exact';
            return button;
        }));
    }
    let change = 0;
    let short = 0;
    for (const row of root.querySelectorAll('.pay-row')) {
        const method = row.querySelector('[data-field=method]').value;
        const tendered = minor(row.querySelector('[data-field=tendered]').value.trim());
        const amount = minor(row.querySelector('[data-field=amount]').value.trim() || total || '');
        if (method === 'cash' && tendered > amount) {
            change = tendered - amount;
            output.textContent = 'Change to give back: ' + format(change);
        } else if (method === 'cash' && Number.isFinite(tendered) && tendered > 0 && Number.isFinite(amount) && tendered < amount) {
            short = amount - tendered;
        }
    }
    shownChange = change;
    const big = root.querySelector('.pay-change-big');
    if (big) big.textContent = format(short > 0 ? short : change);
    const label = root.querySelector('.pay-change-label');
    if (label) label.textContent = short > 0 ? 'Still to pay' : 'Change to return';
    root.querySelector('.payment-change')?.classList.toggle('short', short > 0);
    const confirm = root.querySelector('.pay-confirm, [data-pay-confirm]');
    if (confirm) confirm.disabled = short > 0;
    const shown = root.querySelector('.pay-total-out');
    if (shown && total) shown.textContent = total;
}

function syncMethod(root) {
    const method = root.querySelector('.pay-row.first [data-field=method]').value;
    root.querySelector('.pay-rows').dataset.payMethod = method;
    root.querySelectorAll('.payment-methods .tile').forEach(item => {
        item.classList.toggle('on', item.dataset.method === method);
        item.setAttribute('aria-pressed', item.dataset.method === method ? 'true' : 'false');
    });
}

document.addEventListener('input', event => {
    if (event.target.matches('.pay-row.first [data-field=method]')) syncMethod(event.target.closest('form'));
});

document.addEventListener('click', event => {
    const tile = event.target.closest('.payment-methods .tile');
    const note = event.target.closest('.pay-notes [data-note]');
    if (!tile && !note) return;
    const root = (tile ?? note).closest('form');
    const first = root.querySelector('.pay-row');
    const method = first.querySelector('[data-field=method]');
    if (note) {
        method.value = 'cash';
        first.querySelector('[data-field=tendered]').value = note.dataset.note;
    } else {
        method.value = tile.dataset.method;
    }
    syncMethod(root);
    method.dispatchEvent(new Event('input', {bubbles: true}));
});

document.addEventListener('click', event => {
    if (event.target.closest('#pay-modal .modal-close, #pay-modal .payment-cancel, #pay-modal .modal-backdrop')) {
        event.preventDefault();
        closePay();
    }
});
document.addEventListener('keydown', event => {
    if (event.key === 'Escape') closePay();
});

for (const form of operations) {
    showChange(form, form.dataset.amount);
    form.addEventListener('input', () => showChange(form, form.dataset.amount));
    form.addEventListener('submit', event => {
        event.preventDefault();
        const values = new FormData(form);
        const action = form.dataset.action;
        const lines = [...form.querySelectorAll('[data-refund-line]')]
            .map(input => ({line_id: Number(input.dataset.refundLine), quantity: Number(input.value || 0)})).filter(line => line.quantity > 0);
        const everything = values.has('everything');
        if (action === 'refund' && !everything && !lines.length) {
            notice('Pick the dishes to refund, or tick "Refund everything that is left".');
            return;
        }
        submit({
            action,
            bill_id: Number(form.dataset.bill),
            ...(form.dataset.order ? {order_id: Number(form.dataset.order)} : {}),
            ...(action === 'settle' ? {payments: collectPayments(form, form.dataset.amount)} : {}),
            ...(action === 'refund' ? {method: values.get('method') || undefined, reference: values.get('reference'), ...(values.get('amount') ? {amount: values.get('amount')} : {}), ...(everything ? {} : {lines})} : {}),
            ...(values.has('kitchen_started') ? {kitchen_started: true, stock: values.get('stock') || undefined} : {}),
            reason: values.get('reason'),
            ...(values.has('void_password') ? {void_password: values.get('void_password')} : {}),
            confirmed: action === 'settle' ? true : values.has('confirmed'),
        });
    });
}

const lines = [];
let menuPage = 1;
let searchTimer;
let menuRequest;
const moneyKeys = ['vat', 'sd', 'service'];
let quote = null;
let quoteTimer;
let quoteRun = 0;

function format(minor) {
    const sign = minor < 0 ? '-' : '';
    const value = Math.abs(minor);
    return sign + Math.floor(value / 100) + '.' + String(value % 100).padStart(2, '0');
}

function minor(value) {
    if (!/^[0-9]{1,9}(?:\.[0-9]{1,2})?$/.test(value)) return NaN;
    const [whole, fraction = ''] = value.split('.');
    return Number(whole) * 100 + Number(fraction.padEnd(2, '0'));
}

/** One discount box and a type: the server receives either an amount or a percent. */
function itemWise() {
    return cart.querySelector('[name=discount_scope]:checked')?.value === 'item';
}

/** The discount typed on one cart line (item wise only). */
function lineDiscount(line) {
    if (!itemWise() || !line.disc) return {};
    return line.unit === 'percent' ? {discount_percent: line.disc} : {discount: line.disc};
}

function discountFields() {
    const box = cart.elements.discount_value;
    if (!box || itemWise()) return {};
    const value = box.value.trim() || '0';
    return cart.querySelector('[name=discount_unit]:checked').value === 'percent' ? {discount_percent: value} : {discount: value};
}

function valueOf(key) {
    return cart.elements[key]?.value.trim() || '0';
}

function calculate() {
    const subtotal = lines.reduce((total, row) => total + row.unit_price_minor * (row.quantity - (row.comp || 0)), 0);
    if (!quote) return {subtotal, discount: 0, charges: 0, total: 0, valid: false};
    return {subtotal: quote.subtotal_minor, discount: quote.discount_minor, quote,
        charges: quote.vat_minor + quote.sd_minor + quote.service_minor, total: quote.total_minor, valid: true};
}

function requirePaymentReview() {
    if (cart.elements.confirmed) cart.elements.confirmed.checked = false;
}

function renderTotals() {
    const totals = calculate();
    const text = totals.valid ? format(totals.total) : (lines.length ? '…' : '0.00');
    document.querySelector('#cart-total').value = text;
    const payOpen = document.querySelector('#pay-open-total');
    if (payOpen) payOpen.value = text;
    const breakdown = document.querySelector('#cart-breakdown');
    breakdown.replaceChildren();
    if (!totals.valid) {
        if (lines.length) breakdown.textContent = 'The server is working out taxes and the total…';
        return;
    }
    const q = totals.quote;
    const rows = [['Subtotal', q.subtotal_minor], ['Discount', q.discount_minor]];
    if (q.rounding_minor) rows.push(['Rounding', q.rounding_minor]);
    for (const [label, key] of [['VAT', 'vat'], ['SD', 'sd'], ['Service charge', 'service']]) {
        if (q[key + '_minor']) rows.push([label, q[key + '_minor']]);
        if (q[key + '_incl_minor']) rows.push([label + ' (already in price)', q[key + '_incl_minor']]);
    }
    for (const [label, amount] of rows) {
        const row = document.createElement('div');
        const name = document.createElement('span');
        const value = document.createElement('span');
        name.textContent = label;
        value.textContent = format(amount);
        row.append(name, value);
        breakdown.append(row);
    }
    showChange(cart, format(totals.total));
}

/** The server prices the cart: discount, VAT, SD and service charge are never calculated in the browser. */
function refreshQuote() {
    quote = null;
    renderTotals();
    clearTimeout(quoteTimer);
    if (!lines.length) return;
    const run = ++quoteRun;
    quoteTimer = setTimeout(async () => {
        try {
            const response = await fetch(connection.dataset.quote, {
                method: 'POST',
                headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': connection.dataset.csrf},
                body: JSON.stringify({
                    lines: lines.map(line => ({product_id: line.product_id, quantity: line.quantity, ...(line.comp ? {comp: line.comp} : {}), ...lineDiscount(line)})),
                    ...Object.fromEntries(moneyKeys.filter(key => cart.elements[key]).map(key => [key, valueOf(key)])),
                    ...discountFields(),
                }),
                cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout(8000),
            });
            const data = await response.json().catch(() => ({}));
            if (run !== quoteRun) return;
            if (!response.ok) {
                notice(Object.values(data.errors ?? {}).flat()[0] ?? data.message ?? 'The server could not price this order.');
                return;
            }
            quote = data;
            renderTotals();
        } catch {
            if (run === quoteRun) notice('Could not reach the server to price this order. Check the connection.');
        }
    }, 150);
}

function button(text, click) {
    const element = document.createElement('button');
    element.type = 'button';
    element.textContent = text;
    element.addEventListener('click', click);
    return element;
}

function renderCart() {
    const units = lines.reduce((sum, line) => sum + line.quantity, 0);
    document.querySelector('#cart-count').textContent = units;
    const badge = document.querySelector('#cart-count-badge');
    badge.textContent = units;
    badge.hidden = units === 0;
    const display = document.querySelector('#cart-lines');
    display.replaceChildren();
    if (!lines.length) {
        const empty = document.createElement('p');
        empty.className = 'empty';
        empty.textContent = 'Tap a food item to add it.';
        display.append(empty);
    }
    for (const line of lines) {
        const row = document.createElement('div');
        row.className = 'cart-row';
        const title = document.createElement('strong');
        title.textContent = line.name;
        const unit = document.createElement('small');
        unit.textContent = format(line.unit_price_minor) + ' each';
        const name = document.createElement('span');
        name.className = 'cart-name';
        name.append(title, unit);
        const stepper = document.createElement('span');
        stepper.className = 'stepper';
        const count = document.createElement('output');
        count.textContent = line.quantity;
        const change = delta => {
            const next = line.quantity + delta;
            if (delta < 0 && next < (line.comp || 0)) {
                notice('Remove or lower the complimentary count of ' + line.name + ' before reducing it further.');
                return;
            }
            if (next < 1) {
                lines.splice(lines.indexOf(line), 1);
                requirePaymentReview();
                renderCart();
                return;
            }
            if (next > 99) return;
            line.quantity = next;
            count.textContent = next;
            total.textContent = format(line.unit_price_minor * (next - (line.comp || 0)));
            requirePaymentReview();
            refreshQuote();
        };
        const minus = button('−', () => change(-1));
        minus.setAttribute('aria-label', 'One less ' + line.name);
        const plus = button('+', () => change(1));
        plus.setAttribute('aria-label', 'One more ' + line.name);
        stepper.append(minus, count, plus);
        const total = document.createElement('span');
        total.className = 'cart-total';
        total.textContent = format(line.unit_price_minor * (line.quantity - (line.comp || 0)));
        const remove = button('✕', () => {
            lines.splice(lines.indexOf(line), 1);
            requirePaymentReview();
            renderCart();
        });
        remove.className = 'remove';
        remove.setAttribute('aria-label', 'Remove ' + line.name);
        const noteBox = document.createElement('div');
        noteBox.className = 'cart-note';
        const note = document.createElement('input');
        note.maxLength = 250;
        note.value = line.note;
        note.placeholder = 'Item note (optional)';
        note.setAttribute('aria-label', 'Item note for ' + line.name);
        note.addEventListener('input', () => { line.note = note.value; });
        noteBox.append(note);
        const off = document.createElement('div');
        off.className = 'line-disc';
        off.hidden = !itemWise();
        const offLabel = document.createElement('span');
        offLabel.textContent = 'Discount';
        const offBox = document.createElement('input');
        offBox.inputMode = 'decimal';
        offBox.maxLength = 12;
        offBox.placeholder = '0';
        offBox.value = line.disc;
        offBox.setAttribute('aria-label', 'Discount for ' + line.name);
        const offUnit = button(line.unit === 'percent' ? '%' : 'Tk', () => {
            line.unit = line.unit === 'percent' ? 'amount' : 'percent';
            offUnit.textContent = line.unit === 'percent' ? '%' : 'Tk';
            requirePaymentReview();
            refreshQuote();
        });
        offUnit.className = 'unit-flip';
        offUnit.setAttribute('aria-label', 'Switch between percent and taka');
        offBox.addEventListener('input', () => {
            line.disc = offBox.value.trim();
            requirePaymentReview();
            refreshQuote();
        });
        off.append(offLabel, offBox, offUnit);
        const free = document.createElement('span');
        free.className = 'cart-free';
        free.hidden = !line.comp;
        free.textContent = line.comp ? line.comp + ' complimentary' : '';
        if (cart.dataset.comp) {
            const c = button('C', () => openComplimentary(line));
            c.className = 'comp-btn' + (line.comp ? ' on' : '');
            c.setAttribute('aria-label', 'Complimentary for ' + line.name);
            c.title = 'Complimentary';
            row.append(name, stepper, c, total, remove, free, off, noteBox);
        } else {
            row.append(name, stepper, total, remove, free, off, noteBox);
        }
        display.append(row);
    }
    refreshQuote();
}

/** The complimentary dialog: how many of this line's units are free, and a private reason. The server prices it; the reason is never shown back. */
function openComplimentary(line) {
    const box = document.createElement('dialog');
    box.className = 'comp-dialog';
    box.setAttribute('aria-label', 'Complimentary ' + line.name);
    const form = document.createElement('form');
    form.method = 'dialog';
    const head = document.createElement('h2');
    head.textContent = 'Complimentary: ' + line.name;
    const info = document.createElement('p');
    info.textContent = 'Ordered quantity: ' + line.quantity + '. Free units are still prepared and delivered but cost nothing.';
    const qtyLabel = document.createElement('label');
    qtyLabel.textContent = 'Free quantity';
    const qty = document.createElement('input');
    qty.type = 'number'; qty.min = '1'; qty.max = String(line.quantity); qty.step = '1';
    qty.value = String(line.comp || 1);
    qtyLabel.append(qty);
    const shown = document.createElement('p');
    shown.className = 'comp-count';
    const reasonLabel = document.createElement('label');
    reasonLabel.textContent = 'Private reason (owner only)';
    const reason = document.createElement('textarea');
    reason.maxLength = 300; reason.rows = 3; reason.required = true;
    reason.value = line.comp_reason || '';
    reasonLabel.append(reason);
    const error = document.createElement('p');
    error.className = 'comp-error'; error.setAttribute('role', 'alert');
    const update = () => { shown.textContent = (Number(qty.value) || 0) + ' of ' + line.quantity + ' free'; };
    qty.addEventListener('input', update);
    update();
    const save = button('Save', () => {
        const n = Number(qty.value);
        if (!Number.isInteger(n) || n < 1 || n > line.quantity) { error.textContent = 'Enter a whole number from 1 to ' + line.quantity + '.'; return; }
        if (!reason.value.trim()) { error.textContent = 'A private reason is required.'; return; }
        line.comp = n; line.comp_reason = reason.value.trim();
        requirePaymentReview();
        box.close();
        renderCart();
    });
    const actions = document.createElement('div');
    actions.className = 'comp-actions';
    actions.append(save);
    if (line.comp) {
        actions.append(button('Remove complimentary', () => {
            line.comp = 0; line.comp_reason = '';
            requirePaymentReview();
            box.close();
            renderCart();
        }));
    }
    actions.append(button('Cancel', () => box.close()));
    form.append(head, info, qtyLabel, shown, reasonLabel, error, actions);
    box.append(form);
    box.addEventListener('close', () => box.remove());
    document.body.append(box);
    box.showModal();
    qty.focus();
}

// One line under the title says what the order is; the pop-up changes it (order type, table, waiter, delivery details)
function syncSetup() {
    const info = document.querySelector('#setup-info');
    if (!info || !cart.elements.order_type) return;
    const chosen = select => select?.selectedOptions[0]?.value ? select.selectedOptions[0].textContent.split(' · ')[0].trim() : '';
    const type = cart.elements.order_type;
    const parts = [type.selectedOptions[0].textContent.trim()];
    if (type.value === 'dine_in' && cart.elements.table_id) parts.push(chosen(cart.elements.table_id) || 'No table yet');
    if (type.value === 'delivery' && cart.elements.delivery_channel) parts.push(cart.elements.delivery_channel.selectedOptions[0].textContent.trim());
    if (cart.elements.waiter_id) parts.push(chosen(cart.elements.waiter_id) || 'No waiter');
    info.textContent = parts.join(' · ');
}

function addProduct(product) {
    requirePaymentReview();
    const row = lines.find(item => item.product_id === Number(product.id) && !item.note
        && item.unit_price_minor === Number(product.price_minor) && item.quantity < 99);
    if (row) {
        row.quantity += 1;
    } else {
        if (lines.length >= 50) {
            notice('This order has reached its line limit.');
            return;
        }
        lines.push({product_id: Number(product.id), name: product.name, unit_price_minor: Number(product.price_minor), quantity: 1, note: '', disc: '', unit: 'percent', comp: 0, comp_reason: ''});
    }
    renderCart();
}

async function refreshMenu(page = menuPage) {
    if (!navigator.onLine) return;
    menuRequest?.abort();
    const controller = new AbortController();
    menuRequest = controller;
    const url = new URL(cart.dataset.menu);
    url.search = new URLSearchParams({q: cart.elements.search.value, category: cart.elements.category.value, page});
    try {
        const response = await fetch(url, {
            headers: {'Accept': 'application/json'}, cache: 'no-store',
            signal: AbortSignal.any([controller.signal, AbortSignal.timeout(8000)]),
        });
        if (!response.ok) throw new Error('Menu unavailable');
        const {products, categories, more} = await response.json();
        if (controller.signal.aborted) return;
        const category = cart.elements.category;
        const selection = category.value;
        category.replaceChildren(new Option('All categories', ''), ...categories.map(item => new Option(item.name, String(item.id))));
        category.value = categories.some(item => String(item.id) === selection) ? selection : '';
        const strip = document.querySelector('#pos-categories');
        strip.replaceChildren(...[{id: '', name: 'All menu'}, ...categories].map(item => {
            const chip = button(item.name, () => {
                category.value = String(item.id);
                refreshMenu(1);
            });
            chip.classList.toggle('on', String(item.id) === category.value);
            return chip;
        }));
        const grid = document.querySelector('#pos-products');
        if (products.length) {
            grid.replaceChildren(...products.map(product => {
                const card = document.createElement('button');
                card.type = 'button';
                card.className = 'product-card';
                const art = document.createElement('span');
                art.className = 'pc-art tint-' + (Number(product.category_id) % 6);
                if (product.photo) {
                    const picture = document.createElement('img');
                    picture.src = product.photo;
                    picture.alt = '';
                    picture.loading = 'lazy';
                    art.append(picture);
                } else {
                    art.classList.add('nophoto');
                    art.textContent = String(product.name).trim().charAt(0).toUpperCase();
                }
                const name = document.createElement('span');
                name.className = 'pc-name';
                name.textContent = product.name;
                const price = document.createElement('span');
                price.className = 'pc-price';
                price.textContent = 'BDT ' + format(Number(product.price_minor));
                const plus = document.createElement('span');
                plus.className = 'pc-plus';
                plus.setAttribute('aria-hidden', 'true');
                plus.textContent = '+';
                const foot = document.createElement('span');
                foot.className = 'pc-foot';
                foot.append(price, plus);
                card.append(art, name, foot);
                if (product.description) card.title = product.description;
                card.addEventListener('click', () => addProduct(product));
                return card;
            }));
        } else {
            const none = document.createElement('p');
            none.textContent = 'No products match.';
            grid.replaceChildren(none);
        }
        menuPage = page;
        document.querySelector('#products-previous').hidden = page <= 1;
        document.querySelector('#products-next').hidden = !more;
    } catch {
        if (!controller.signal.aborted && !pending && result.hidden) notice('Menu could not be loaded. Check the connection and refresh the menu.');
    }
}

if (cart) {
    cart.elements.search.addEventListener('input', () => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => refreshMenu(1), 140);
    });
    cart.elements.search.addEventListener('keydown', event => {
        if (event.key === 'Enter') {
            event.preventDefault();
            document.querySelector('#pos-products button')?.focus();
        }
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'F2' && !cart.elements.search.disabled && !pending) {
            event.preventDefault();
            cart.elements.search.focus();
        }
    });
    document.querySelector('#pay-open')?.addEventListener('click', event => {
        event.preventDefault();
        if (!lines.length) {
            notice('Add a food item before taking payment.');
            return;
        }
        if (!calculate().valid) {
            notice('The server is still working out the total. Wait a moment, then press Pay again.');
            return;
        }
        showChange(cart, format(calculate().total));
        openPay();
    });
    cart.elements.category.addEventListener('change', () => refreshMenu(1));
    const advances = JSON.parse(cart.dataset.advances || '{}');
    const showAdvance = table => {
        const held = advances[table];
        document.querySelector('#advance-box').hidden = !held;
        document.querySelector('#advance-amount').textContent = held ? 'BDT ' + format(held) : '';
        document.querySelector('#advance-note').textContent = held
            ? ' It is taken off the bill when the bill is settled.'
            : '';
    };
    showAdvance(cart.dataset.contextTable);
    cart.elements.table_id?.addEventListener('change', () => showAdvance(cart.elements.table_id.value));
    document.querySelector('#token-free')?.addEventListener('click', () => {
        cart.elements.collection_token.value = document.querySelector('#token-free').textContent.trim();
        requirePaymentReview();
    });
    cart.elements.order_type?.addEventListener('change', () => {
        const type = cart.elements.order_type.value;
        const pick = document.querySelector('#table-pick');
        if (pick) pick.hidden = type !== 'dine_in';
        document.querySelector('#delivery-fields').hidden = type !== 'delivery';
        syncSetup();
        for (const chip of cart.querySelectorAll('.type-chip')) chip.setAttribute('aria-pressed', chip.dataset.type === type ? 'true' : 'false');
    });
    // The order-type buttons drive the same field, so every existing rule keeps working
    for (const chip of cart.querySelectorAll('.type-chip')) chip.addEventListener('click', () => {
        cart.elements.order_type.value = chip.dataset.type;
        cart.elements.order_type.dispatchEvent(new Event('change', {bubbles: true}));
        requirePaymentReview();
    });
    for (const scope of cart.querySelectorAll('[name=discount_scope]')) scope.addEventListener('change', () => {
        const each = itemWise();
        cart.elements.discount_value.hidden = each;
        document.querySelector('#full-unit').hidden = each;
        requirePaymentReview();
        renderCart();
    });
    // Drag (or arrow keys) to give the order list more or less room; kept only while the page is open
    const split = document.querySelector('#op-split'), sum = document.querySelector('#op-sum');
    if (split && sum) {
        const setH = height => {
            const room = Math.max(120, cart.querySelector('.pos-order').clientHeight - 260);
            sum.style.maxHeight = height === null ? '' : 'none';
            sum.style.height = height === null ? '' : Math.max(70, Math.min(room, height)) + 'px';
            split.setAttribute('aria-valuenow', String(Math.round(sum.offsetHeight)));
        };
        let startY = 0, startH = 0;
        split.addEventListener('pointerdown', event => { startY = event.clientY; startH = sum.offsetHeight; split.setPointerCapture(event.pointerId); split.classList.add('drag'); });
        split.addEventListener('pointermove', event => { if (split.hasPointerCapture(event.pointerId)) setH(startH - (event.clientY - startY)); });
        split.addEventListener('pointerup', () => split.classList.remove('drag'));
        split.addEventListener('dblclick', () => setH(null));
        split.addEventListener('keydown', event => {
            const step = {ArrowUp: 24, ArrowDown: -24}[event.key];
            if (step) { event.preventDefault(); setH(sum.offsetHeight + step); }
            else if (event.key === 'Home') { event.preventDefault(); setH(70); }
            else if (event.key === 'End') { event.preventDefault(); setH(9999); }
        });
    }
    const setup = document.querySelector('#setup-dialog');
    if (setup) {
        for (const field of [cart.elements.table_id, cart.elements.waiter_id, cart.elements.delivery_channel]) field?.addEventListener('change', syncSetup);
        document.querySelector('#setup-start').addEventListener('click', () => { syncSetup(); setup.close(); cart.elements.search.focus(); });
        document.querySelector('#setup-close').addEventListener('click', () => setup.close());
        document.querySelector('#setup-open').addEventListener('click', () => setup.showModal());
        setup.addEventListener('close', syncSetup);
        syncSetup();
        setup.showModal();
    }
    document.querySelector('#cart-clear').addEventListener('click', () => {
        if (!lines.length || !confirm('Remove every item from this order?')) return;
        lines.length = 0;
        requirePaymentReview();
        renderCart();
    });
    document.querySelector('#products-previous').addEventListener('click', () => refreshMenu(menuPage - 1));
    document.querySelector('#products-next').addEventListener('click', () => refreshMenu(menuPage + 1));
    document.querySelector('#products-refresh').addEventListener('click', () => refreshMenu(1));
    for (const field of [...moneyKeys.map(key => cart.elements[key]), cart.elements.discount_value, ...cart.querySelectorAll('[name=discount_unit]')]) field?.addEventListener('input', () => {
        requirePaymentReview();
        refreshQuote();
    });
    cart.querySelector('.pay-rows')?.addEventListener('input', () => {
        requirePaymentReview();
        showChange(cart, format(calculate().total));
    });
    cart.addEventListener('submit', event => {
        event.preventDefault();
        if (!lines.length) {
            notice('Add a product before sending an order.');
            return;
        }
        const totals = calculate();
        if (!totals.valid) {
            notice('The server is still working out the total. Wait a moment, then confirm again.');
            return;
        }
        const data = new FormData(cart);
        if (data.get('additional_order') && !String(data.get('collection_token') ?? '').trim()) {
            closePay();
            notice('Type the token the customer still holds, or untick Additional order.');
            cart.elements.collection_token.focus();
            return;
        }
        if (totals.total === 0 && !window.confirm('Every item is complimentary, so nothing is due and no payment will be recorded. Send this order?')) return;
        const type = data.get('order_type');
        submit({
            action: 'order', mode: cart.dataset.mode,
            ...(type ? {order_type: type} : {}),
            ...(data.get('waiter_id') ? {waiter_id: Number(data.get('waiter_id'))} : {}),
            ...(data.get('order_note')?.trim() ? {order_note: data.get('order_note').trim()} : {}),
            ...(type === 'dine_in' && data.get('table_id') ? {table_id: Number(data.get('table_id'))} : {}),
            ...(type === 'delivery' ? {delivery_channel: data.get('delivery_channel'), delivery_phone: data.get('delivery_phone'), delivery_address: data.get('delivery_address')} : {}),
            bill_id: cart.dataset.visit ? Number(cart.dataset.visit) : null,
            ...(cart.dataset.tableVisit ? {table_visit_id: Number(cart.dataset.tableVisit)} : {}),
            ...(cart.dataset.guestRequest ? {guest_request_id: Number(cart.dataset.guestRequest)} : {}),
            lines: lines.map(({name, disc, unit, comp, comp_reason, ...line}) => ({...line, ...(comp ? {comp, comp_reason} : {}), ...lineDiscount({disc, unit})})),
            expected_total: format(totals.total),
            ...(cart.dataset.mode === 'pay_first' && totals.total > 0 ? {payments: collectPayments(cart, format(totals.total))} : {}),
            ...Object.fromEntries(['visit_label', 'collection_token', 'customer_name', 'customer_phone', ...moneyKeys].map(field => [field, data.get(field)])),
            ...discountFields(),
            confirmed: true,   // pressing Confirm payment and order is the confirmation
            ...(data.has('additional_order') ? {additional_order: true} : {}),
            ...(data.has('marketing_consent') ? {marketing_consent: true} : {}),
        });
    });
    if (cart.dataset.prefill) {
        for (const line of JSON.parse(cart.dataset.prefill)) lines.push(line);
    }
    renderCart();
    refreshMenu();
    if (cart.dataset.guestRequest && lines.length) {
        // A guest request accepted from the popup opens the usual payment window as soon as the server has priced the order.
        let tries = 0;
        const timer = setInterval(() => {
            tries += 1;
            if (calculate().valid) {
                clearInterval(timer);
                document.querySelector('#pay-open')?.click();
            } else if (tries > 25) {
                clearInterval(timer);
            }
        }, 300);
    }
}

if (!navigator.onLine) notice('Connection lost. Transactions require a live connection.');
controls();
