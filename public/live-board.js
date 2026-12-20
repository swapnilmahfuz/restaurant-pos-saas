'use strict';

// Active orders: pressing Ready / Delivered / Served and the automatic refresh update the board in place.
// The page does not reload, so it never jumps back to the top. Every change is still a real server round trip.
const board = document.querySelector('#live-board');
if (board) {
    let busy = false;

    const show = async reply => {
        if (!reply.ok && reply.status !== 422) throw new Error('refresh');
        const page = new DOMParser().parseFromString(await reply.text(), 'text/html');
        const fresh = page.querySelector('#live-board');
        if (!fresh) throw new Error('refresh');
        const x = window.scrollX, y = window.scrollY;
        board.innerHTML = fresh.innerHTML;
        document.querySelector('main > ul.errors')?.remove();
        const errors = page.querySelector('main > ul.errors');
        if (errors) board.before(document.importNode(errors, true));
        window.scrollTo(x, y);
    };

    const refresh = async () => {
        if (busy) return;
        busy = true;
        try {
            await show(await fetch(location.href, {credentials: 'same-origin', cache: 'no-store', headers: {'Accept': 'text/html'}, redirect: 'follow'}));
        } catch {
            // offline or signed out: leave what is on screen; the next try or a manual reload will show the state
        } finally {
            busy = false;
        }
    };

    board.addEventListener('submit', async event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || form.method.toLowerCase() !== 'post') return;
        event.preventDefault();
        if (busy) return;
        busy = true;
        for (const button of form.querySelectorAll('button')) button.disabled = true;
        try {
            // the answer to the POST is the board page itself (redirect), with the success message or the error
            await show(await fetch(form.action, {method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: {'Accept': 'text/html'}, redirect: 'follow'}));
        } catch {
            busy = false;
            form.submit();   // could not send in the background: fall back to the normal page round trip
            return;
        }
        busy = false;
    });

    const every = Math.max(5, Number(board.dataset.every) || 10) * 1000;
    setInterval(() => {
        const typing = board.contains(document.activeElement) && /^(INPUT|TEXTAREA|SELECT)$/.test(document.activeElement.tagName);
        if (!document.hidden && !typing) refresh();
    }, every);
}
