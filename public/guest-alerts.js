'use strict';

// Shows new guest QR requests as a popup on every staff page. Each decision is a normal form submission to the server;
// nothing is stored in the browser, and the list is asked from the server every 10 seconds.
const host = document.querySelector('#guest-alerts');
const baseTitle = document.title;
let audio = null;
let ringing = null;
let waiting = 0;
let sheetOpen = false;
const requestBar = document.querySelector('#guest-bar');
const scrim = document.querySelector('#guest-scrim');

// On a phone the requests wait in a bar under the header; tapping it opens them in a bottom sheet.
function setSheet(open) {
    sheetOpen = open && waiting > 0;
    host?.classList.toggle('open', sheetOpen);
    scrim?.classList.toggle('open', sheetOpen);
}
requestBar?.addEventListener('click', () => setSheet(true));
scrim?.addEventListener('click', () => setSheet(false));


function beep() {
    try {
        audio ??= new (window.AudioContext || window.webkitAudioContext)();
        if (audio.state === 'suspended') audio.resume();
        const tone = audio.createOscillator();
        const gain = audio.createGain();
        tone.connect(gain);
        gain.connect(audio.destination);
        tone.frequency.value = 880;
        gain.gain.value = 0.08;
        tone.start();
        tone.stop(audio.currentTime + 0.2);
    } catch {
        // the browser may keep sound blocked until the page is clicked once
    }
}

function element(tag, text, className) {
    const node = document.createElement(tag);
    if (text !== undefined) node.textContent = text;
    if (className) node.className = className;
    return node;
}

function form(action, csrf, extra) {
    const node = element('form');
    node.method = 'POST';
    node.action = action;
    for (const [name, value] of Object.entries({_token: csrf, ...extra})) {
        const input = element('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        node.append(input);
    }
    return node;
}

function deliveryCard(request, csrf) {
    const box = element('section', undefined, 'guest-alert is-home');
    box.append(element('h3', 'New HOME DELIVERY request'));
    box.append(element('p', request.name));
    const call = element('a', 'Call ' + request.phone);
    call.href = 'tel:' + request.phone;
    box.append(call);
    box.append(element('p', request.address, 'guest-alert-note'));
    const list = element('ul');
    request.items.forEach((item) => list.append(element('li', item)));
    box.append(list);
    if (request.note) box.append(element('p', 'Note: ' + request.note, 'guest-alert-note'));
    box.append(element('p', request.total + ' (delivery charge ' + request.charge + ' included) · cash on delivery', 'guest-alert-total'));
    box.append(element('p', 'You may call the customer first. Accept sends the order to the kitchen.', 'guest-alert-note'));
    const row = element('div', undefined, 'guest-alert-actions');
    if (request.can_accept) {
        const accept = form(request.take, csrf);
        const ok = element('button', 'Accept', 'guest-alert-accept');
        accept.append(ok);
        row.append(accept);
    }
    const decline = form(request.reject, csrf);
    const reason = element('input');
    reason.name = 'reason';
    reason.maxLength = 250;
    reason.placeholder = 'Reason (optional)';
    reason.setAttribute('aria-label', 'Reason for declining (optional)');
    decline.append(reason, element('button', 'Decline', 'guest-alert-decline'));
    row.append(decline);
    box.append(row);
    return box;
}

function card(request, csrf) {
    if (request.kind === 'delivery') return deliveryCard(request, csrf);
    const box = element('section', undefined, 'guest-alert');
    box.append(element('h3', 'New guest request · Table ' + request.table));
    const list = element('ul');
    request.items.forEach((item) => list.append(element('li', item)));
    box.append(list);
    if (request.note) box.append(element('p', 'Note: ' + request.note, 'guest-alert-note'));
    box.append(element('p', request.total, 'guest-alert-total'));
    box.append(element('p', request.pay_first ? 'Accept opens the payment window. The kitchen gets the order after payment.' : 'Accept sends the order to the kitchen; the table pays later.', 'guest-alert-note'));

    const row = element('div', undefined, 'guest-alert-actions');
    if (request.can_accept) {
        const accept = form(request.take, csrf);
        accept.append(element('button', 'Accept'));
        accept.querySelector('button').className = 'guest-alert-accept';
        row.append(accept);
    }
    const decline = form(request.reject, csrf, {popup: '1'});
    const reason = element('input');
    reason.name = 'reason';
    reason.maxLength = 250;
    reason.placeholder = 'Reason (optional)';
    reason.setAttribute('aria-label', 'Reason for declining (optional)');
    const button = element('button', 'Decline', 'guest-alert-decline');
    decline.append(reason, button);
    row.append(decline);
    box.append(row);
    return box;
}

async function refresh() {
    if (!host || !navigator.onLine) return;
    try {
        const urls = [host.dataset.url, host.dataset.deliveryUrl].filter(Boolean);
        const lists = await Promise.all(urls.map(async (url) => {
            const response = await fetch(url, {headers: {'Accept': 'application/json'}, cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout(8000)});
            if (!response.ok) return null;
            const data = await response.json();
            return Array.isArray(data.requests) ? data.requests : null;
        }));
        if (lists.some((list) => list === null)) return;
        const paying = new URLSearchParams(location.search).get('guest_request');
        const shown = lists.flat().filter((request) => request.kind === 'delivery' || String(request.id) !== paying);
        waiting = shown.length;
        if (waiting && !ringing) {
            beep();
            ringing = setInterval(() => (waiting ? beep() : (clearInterval(ringing), ringing = null)), 3000);
        }
        const typing = host.contains(document.activeElement) && document.activeElement.tagName === 'INPUT';
        if (requestBar) {
            requestBar.hidden = waiting === 0;
            requestBar.replaceChildren(element('span', waiting === 1 ? '1 guest request waiting' : waiting + ' guest requests waiting'), element('span', String(waiting), 'n'));
        }
        if (!typing) {
            const head = element('div', undefined, 'guest-sheet-head');
            const close = element('button', 'Close', 'secondary');
            close.type = 'button';
            close.addEventListener('click', () => setSheet(false));
            head.append(element('span', waiting + (waiting === 1 ? ' guest request' : ' guest requests')), close);
            host.replaceChildren(...(shown.length ? [head] : []), ...shown.map((request) => card(request, host.dataset.csrf)));
        }
        if (!waiting) setSheet(false);
        document.title = shown.length ? '(' + shown.length + ') New request · ' + baseTitle : baseTitle;
    } catch {
        // keep what is shown; the next check tries again
    }
}

if (host) {
    document.addEventListener('click', () => audio?.state === 'suspended' && audio.resume(), {once: true});
    refresh();
    setInterval(refresh, 10000);
}
