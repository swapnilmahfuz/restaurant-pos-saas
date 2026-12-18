'use strict';

// Shows new guest QR requests as a popup on every staff page. Each decision is a normal form submission to the server;
// nothing is stored in the browser, and the list is asked from the server every 10 seconds.
const host = document.querySelector('#guest-alerts');
const baseTitle = document.title;
let audio = null;
let ringing = null;
let waiting = 0;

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

function card(request, csrf) {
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
        const response = await fetch(host.dataset.url, {headers: {'Accept': 'application/json'}, cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout(8000)});
        if (!response.ok) return;
        const data = await response.json();
        if (!Array.isArray(data.requests)) return;
        const paying = new URLSearchParams(location.search).get('guest_request');
        const shown = data.requests.filter((request) => String(request.id) !== paying);
        waiting = shown.length;
        if (waiting && !ringing) {
            beep();
            ringing = setInterval(() => (waiting ? beep() : (clearInterval(ringing), ringing = null)), 3000);
        }
        const typing = host.contains(document.activeElement) && document.activeElement.tagName === 'INPUT';
        if (!typing) host.replaceChildren(...shown.map((request) => card(request, host.dataset.csrf)));
        document.title = shown.length ? '(' + shown.length + ') Guest request · ' + baseTitle : baseTitle;
    } catch {
        // keep what is shown; the next check tries again
    }
}

if (host) {
    document.addEventListener('click', () => audio?.state === 'suspended' && audio.resume(), {once: true});
    refresh();
    setInterval(refresh, 10000);
}
