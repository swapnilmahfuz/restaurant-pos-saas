'use strict';

// Keeps the guest-request count fresh. Every change itself is a normal page request to the server.
const badge = document.querySelector('#pending-count');

async function refresh() {
    if (!badge || !navigator.onLine) return;
    try {
        const response = await fetch(badge.dataset.url, {headers: {'Accept': 'application/json'}, cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout(8000)});
        if (!response.ok) return;
        const data = await response.json();
        if (Number.isInteger(data.pending)) badge.textContent = '(' + data.pending + ')';
    } catch {
        // keep the last known number; the next poll tries again
    }
}

if (badge) setInterval(refresh, 10000);

// Plan colours follow the server: free, busy, guest request waiting, inactive. Checked every 10 seconds; the page is never stored.
const plan = document.querySelector('#plan[data-states]');

async function refreshPlan() {
    if (!plan || !navigator.onLine || document.hidden) return;
    try {
        const response = await fetch(plan.dataset.states, {headers: {'Accept': 'application/json'}, cache: 'no-store', redirect: 'error', signal: AbortSignal.timeout(8000)});
        if (!response.ok) return;
        const data = await response.json();
        for (const block of plan.querySelectorAll('.pl-table[href]')) {
            const state = data.tables?.[block.getAttribute('href').replace('#table-', '')];
            if (!state) continue;
            block.classList.toggle('busy', state === 'busy');
            block.classList.toggle('req', state === 'req');
            block.classList.toggle('off', state === 'off');
        }
    } catch {
        // keep the colours shown; the next check tries again
    }
}

if (plan) setInterval(refreshPlan, 10000);
