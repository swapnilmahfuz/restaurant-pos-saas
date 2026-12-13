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
