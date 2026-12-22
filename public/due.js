'use strict';

// Draws the due list on a canvas and downloads it as a picture. Nothing is sent anywhere or kept in the browser.
const sheet = document.querySelector('#due-sheet');

document.querySelector('#due-png')?.addEventListener('click', () => {
    const data = JSON.parse(sheet.dataset.sheet);
    const scale = 2, width = 1000, pad = 48, top = 150, row = 44;
    const total = top + 70 + Math.max(1, data.rows.length) * row + 110;
    const canvas = document.createElement('canvas');
    canvas.width = width * scale;
    canvas.height = Math.min(total, 30000) * scale;
    const ctx = canvas.getContext('2d');
    ctx.scale(scale, scale);
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, width, total);
    ctx.fillStyle = '#9a4f32';
    ctx.fillRect(0, 0, width, 112);
    ctx.fillStyle = '#fff';
    ctx.font = '800 34px Arial, sans-serif';
    ctx.fillText(data.restaurant + ' · ' + data.branch, pad, 52, width - pad * 2);
    ctx.font = '22px Arial, sans-serif';
    ctx.fillText('Daily due list: total due till ' + data.date, pad, 90, width - pad * 2);
    ctx.fillStyle = '#79665c';
    ctx.font = '700 15px Arial, sans-serif';
    ctx.fillText('DATE', pad, top + 8);
    ctx.fillText('EXPENSE', pad + 130, top + 8);
    ctx.fillText('TYPE', pad + 560, top + 8);
    ctx.textAlign = 'right';
    ctx.fillText('DUE', width - pad, top + 8);
    ctx.strokeStyle = '#e8dfd8';
    ctx.beginPath(); ctx.moveTo(pad, top + 20); ctx.lineTo(width - pad, top + 20); ctx.stroke();
    let y = top + 20;
    ctx.fillStyle = '#2b211b';
    ctx.font = '19px Arial, sans-serif';
    if (data.rows.length === 0) {
        ctx.textAlign = 'left';
        y += row;
        ctx.fillText('No unpaid expenses.', pad, y);
    }
    for (const r of data.rows) {
        y += row;
        ctx.textAlign = 'left';
        ctx.fillText(r.date, pad, y);
        ctx.fillText(r.name, pad + 130, y, 410);
        ctx.fillText(r.type, pad + 560, y, 230);
        ctx.textAlign = 'right';
        ctx.fillText(r.due, width - pad, y);
    }
    ctx.strokeStyle = '#9a4f32';
    ctx.beginPath(); ctx.moveTo(pad, y + 18); ctx.lineTo(width - pad, y + 18); ctx.stroke();
    ctx.font = '800 26px Arial, sans-serif';
    ctx.textAlign = 'left';
    ctx.fillText('Total due', pad, y + 60);
    ctx.textAlign = 'right';
    ctx.fillText(data.total, width - pad, y + 60);
    ctx.textAlign = 'left';
    ctx.fillStyle = '#79665c';
    ctx.font = '14px Arial, sans-serif';
    ctx.fillText('Generated from the server records. Amounts in BDT.', pad, total - 24);
    canvas.toBlob(blob => {
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = 'due-list-' + data.date + '.png';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 4000);
    }, 'image/png');
});
