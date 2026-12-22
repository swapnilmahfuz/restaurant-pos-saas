'use strict';

// Sales dashboard: hourly area chart (hover, tap or arrow keys show the exact amount) and the order-type bar widths.
// Nothing here changes data or talks to the server.

for (const segment of document.querySelectorAll('.dx-bar .seg[data-grow]')) {
    segment.style.flexGrow = segment.dataset.grow;
}

const svg = document.querySelector('#dx-hourly');
if (svg) {
    const hours = JSON.parse(svg.dataset.hours || '[]');
    const money = minor => (minor / 100).toFixed(2);
    const clock = hour => (hour % 12 || 12) + (hour < 12 ? ' AM' : ' PM');
    const peak = Math.max(0, ...hours);
    let hour = peak ? hours.indexOf(peak) : 12;
    const NS = 'http://www.w3.org/2000/svg';

    const make = (name, attributes = {}, text = '') => {
        const node = document.createElementNS(NS, name);
        for (const [key, value] of Object.entries(attributes)) node.setAttribute(key, value);
        if (text) node.textContent = text;
        return node;
    };

    const plot = () => {
        const width = Math.max(270, Math.round(svg.getBoundingClientRect().width));
        const left = width < 500 ? 62 : 84;
        const step = (width - left - 24) / 23;
        const x = i => left + i * step;
        const y = i => 222 - 186 * hours[i] / (peak || 1);
        let line = 'M' + x(0) + ' ' + y(0);
        const labels = make('g', {'text-anchor': 'middle'});
        for (let i = 1; i < 24; i++) {
            const mid = x(i) - step / 2;
            line += ' C' + mid + ' ' + y(i - 1) + ' ' + mid + ' ' + y(i) + ' ' + x(i) + ' ' + y(i);
            if (i % (width < 540 ? 6 : width < 900 ? 4 : 2) === 1) labels.append(make('text', {x: x(i), y: 247}, clock(i)));
        }
        svg.setAttribute('viewBox', '0 0 ' + width + ' 260');
        svg.replaceChildren();
        const defs = make('defs');
        const gradient = make('linearGradient', {id: 'dxShade', x2: 0, y2: 1});
        gradient.append(make('stop', {'stop-color': '#808080', 'stop-opacity': '.65'}), make('stop', {offset: 1, 'stop-color': '#aaa', 'stop-opacity': '.02'}));
        defs.append(gradient);
        svg.append(defs);
        for (const f of [0, .5, 1]) {
            svg.append(make('path', {d: 'M' + left + ' ' + (222 - 186 * f) + 'H' + x(23), stroke: '#e3e8ee'}));
            svg.append(make('text', {'text-anchor': 'end', x: left - 8, y: 226 - 186 * f}, peak || !f ? money(Math.round(peak * f)) : ''));
        }
        svg.append(labels, make('path', {d: line + ' V222 H' + left + 'Z', fill: 'url(#dxShade)'}), make('path', {d: line, fill: 'none', stroke: '#777', 'stroke-width': 1.4}));
        const tip = make('g', {visibility: 'hidden'});
        const card = make('g');
        card.append(make('rect', {width: 156, height: 57, rx: 10, fill: 'white', stroke: '#dde3ea'}), make('text', {x: 12, y: 21}), make('text', {x: 12, y: 43}));
        tip.append(make('circle', {r: 5, fill: '#666'}), card);
        svg.append(tip);

        const select = (i, show = true) => {
            hour = Math.max(0, Math.min(23, i));
            svg.setAttribute('aria-valuenow', hour);
            svg.setAttribute('aria-valuetext', clock(hour) + ' ' + money(hours[hour]));
            tip.setAttribute('visibility', show ? 'visible' : 'hidden');
            tip.querySelector('circle').setAttribute('transform', 'translate(' + x(hour) + ' ' + y(hour) + ')');
            card.setAttribute('transform', 'translate(' + Math.max(2, Math.min(width - 158, x(hour) + (x(hour) > width - 170 ? -168 : 12))) + ' ' + Math.min(194, y(hour) - 24) + ')');
            const texts = card.querySelectorAll('text');
            texts[0].textContent = clock(hour);
            texts[1].textContent = 'Sales  ' + money(hours[hour]);
        };
        select(hour, false);
        svg.onpointerdown = svg.onpointermove = event => select(Math.round((event.clientX - svg.getBoundingClientRect().left - left) / step));
        svg.onpointerleave = event => { if (event.pointerType === 'mouse') select(hour, false); };
        svg.onfocus = () => select(hour);
        svg.onblur = () => select(hour, false);
        svg.onkeydown = event => {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
            event.preventDefault();
            select({Home: 0, End: 23, ArrowLeft: hour - 1, ArrowRight: hour + 1}[event.key]);
        };
    };

    plot();
    new ResizeObserver(plot).observe(svg);
}

// The small "i" on each summary card opens a short explanation; a tap elsewhere or Escape closes it. Nothing is sent to the server.
const closeTips = except => {
    for (const button of document.querySelectorAll('.dx-info')) {
        if (button === except) continue;
        button.setAttribute('aria-expanded', 'false');
        document.getElementById(button.dataset.tip).hidden = true;
    }
};
document.addEventListener('click', event => {
    const button = event.target.closest('.dx-info');
    closeTips(button);
    if (!button) return;
    const tip = document.getElementById(button.dataset.tip);
    tip.hidden = !tip.hidden;
    button.setAttribute('aria-expanded', tip.hidden ? 'false' : 'true');
});
document.addEventListener('keydown', event => { if (event.key === 'Escape') closeTips(null); });
