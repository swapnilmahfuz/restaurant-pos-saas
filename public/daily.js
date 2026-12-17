'use strict';

// Draws the saved daily report on a canvas and downloads it as a picture. Nothing is sent anywhere or kept in the browser.
const sheet = document.querySelector('#report-sheet');
document.querySelector('#print-btn')?.addEventListener('click', () => window.print());

document.querySelector('#png-btn')?.addEventListener('click', () => {
    const data = JSON.parse(sheet.dataset.sheet);
    const scale = 2, width = 1000, pad = 48;
    const colors = {matched: '#23815f', tolerance: '#a85f00', mismatch: '#b43a30', unknown: '#79665c'};
    const lines = [];
    const add = (text, kind = 'p', color) => lines.push({text, kind, color});
    add(data.restaurant, 'brand');
    add('Daily Cash Checking Report', 'title');
    add(data.date + ' · ' + data.branch, 'p');
    for (const r of data.reports) {
        if (data.shifts) { add('', 'rule'); add(r.name + ' shift', 'h'); }
        add('Cash Summary', 'h');
        add('Starting cash: ' + r.starting);
        add('Net sales: ' + r.sales);
        if (r.advance) add('Reservation advances (cash): ' + r.advance);
        add('Expenses paid: ' + r.paid);
        add('Bank POS: ' + r.bank);
        add('bKash: ' + r.bkash);
        add('Other Payments: ' + r.other);
        add('Savings / Owner Transfer: ' + r.savings);
        add('Expected cash: ' + r.expected);
        add('Actual cash: ' + r.actual);
        add('Difference: ' + r.difference, 'bold', colors[r.band]);
        add('Expenses Paid ' + (data.shifts ? 'in this shift' : 'Today'), 'h');
        if (r.expenses.length === 0) add('No cash expenses were paid.');
        for (const e of r.expenses) add(e.name + ' (' + e.type + ')  —  ' + e.amount);
        add('Total paid: ' + r.paid, 'bold');
        add('Cash Update', 'h');
        add('Previous closing: ' + r.previous);
        add('Actual cash: ' + r.actual);
    }
    const height = {brand: 62, title: 48, h: 56, rule: 30, p: 38, bold: 42};
    const total = pad * 2 + lines.reduce((sum, l) => sum + height[l.kind], 0);
    const canvas = document.createElement('canvas');
    canvas.width = width * scale;
    canvas.height = Math.min(total, 30000) * scale;
    const ctx = canvas.getContext('2d');
    ctx.scale(scale, scale);
    ctx.fillStyle = '#faf7f3';
    ctx.fillRect(0, 0, width, total);
    ctx.textBaseline = 'alphabetic';
    let y = pad;
    for (const l of lines) {
        y += height[l.kind];
        if (l.kind === 'rule') {
            ctx.strokeStyle = '#dccabc'; ctx.setLineDash([6, 6]); ctx.beginPath(); ctx.moveTo(pad, y - 14); ctx.lineTo(width - pad, y - 14); ctx.stroke(); ctx.setLineDash([]);
            continue;
        }
        ctx.fillStyle = l.color || (l.kind === 'brand' || l.kind === 'h' ? '#a0583e' : '#2b211b');
        ctx.font = {brand: '800 36px Arial, sans-serif', title: '800 26px Arial, sans-serif', h: '800 24px Arial, sans-serif', p: '20px Arial, sans-serif', bold: '800 22px Arial, sans-serif'}[l.kind];
        ctx.fillText(l.text, pad, y - 12, width - pad * 2);
    }
    canvas.toBlob(blob => {
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = 'daily-cash-' + data.date + '.png';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    }, 'image/png');
});
