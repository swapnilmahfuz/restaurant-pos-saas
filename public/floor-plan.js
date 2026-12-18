'use strict';

// Plan editor: drag, rotate, resize, add and delete blocks. Nothing is stored in the browser:
// "Save layout" sends the whole arrangement to the server as a normal form post, which checks every block.
const plan = document.querySelector('#plan');
const tools = document.querySelector('#plan-tools');
if (plan && tools) {
    const cols = Number(plan.dataset.cols);
    const rows = Number(plan.dataset.rows);
    const note = document.querySelector('#plan-note');
    const buttons = {rotate: '#plan-rotate', wider: '#plan-wider', narrower: '#plan-narrower', taller: '#plan-taller', shorter: '#plan-shorter', remove: '#plan-delete'};
    let selected = null;

    const blocks = () => [...plan.querySelectorAll('.pl')];
    const read = (el) => ({x: Number(el.dataset.x), y: Number(el.dataset.y), w: Number(el.dataset.w), h: Number(el.dataset.h)});
    const solid = (el) => el.dataset.kind === 'table' || el.dataset.kind === 'counter';

    function put(el, box) {
        for (const prefix of ['x', 'y', 'w', 'h']) {
            for (const name of [...el.classList]) if (name.startsWith('pl-' + prefix) && /^\d+$/.test(name.slice(4))) el.classList.remove(name);
            el.classList.add('pl-' + prefix + box[prefix]);
            el.dataset[prefix] = box[prefix];
        }
    }

    function overlaps(a, b) {
        return a.x < b.x + b.w && b.x < a.x + a.w && a.y < b.y + b.h && b.y < a.y + a.h;
    }

    // tables and counters may not overlap each other or a wall; doors may sit anywhere
    function free(el, box) {
        if (!solid(el) && el.dataset.kind !== 'wall') return true;
        if (box.x < 0 || box.y < 0 || box.x + box.w > cols || box.y + box.h > rows) return false;
        if (el.dataset.kind === 'wall') return true;
        return !blocks().some((other) => other !== el && (solid(other) || other.dataset.kind === 'wall') && overlaps(box, read(other)));
    }

    const sideKeys = {top: 't', right: 'r', bottom: 'b', left: 'l'};
    const tableForm = document.querySelector('#plan-table-form');

    function renderChairs(el) {
        for (const [side, key] of Object.entries(sideKeys)) {
            const box = el.querySelector('.chairs.' + side);
            box.replaceChildren(...Array.from({length: Math.min(Number(el.dataset[key]), 12)}, () => document.createElement('i')));
        }
    }

    function select(el) {
        plan.querySelectorAll('.sel').forEach((other) => other.classList.remove('sel'));
        selected = el;
        el?.classList.add('sel');
        const table = el?.dataset.kind === 'table';
        if (tableForm) {
            tableForm.hidden = !table;
            if (table) {
                document.querySelector('#pt-id').value = el.dataset.id;
                document.querySelector('#pt-code').value = el.dataset.code;
                document.querySelector('#pt-seats').value = el.dataset.seats;
                document.querySelector('#pt-shape').value = el.dataset.shape;
            }
        }
        document.querySelector(buttons.rotate).disabled = !el;
        for (const name of ['wider', 'narrower', 'taller', 'shorter']) document.querySelector(buttons[name]).disabled = !el;
        document.querySelector(buttons.remove).disabled = !el || table;
    }

    // Dragging a seat dot toward another side of its table moves that seat there.
    function dragChair(event, el) {
        event.preventDefault();
        let from = ['top', 'right', 'bottom', 'left'].find((side) => event.target.closest('.chairs').classList.contains(side));
        plan.setPointerCapture(event.pointerId);
        plan.onpointermove = (move) => {
            const box = el.getBoundingClientRect();
            const nx = (move.clientX - (box.left + box.width / 2)) / (box.width / 2);
            const ny = (move.clientY - (box.top + box.height / 2)) / (box.height / 2);
            const to = Math.abs(ny) > Math.abs(nx) ? (ny < 0 ? 'top' : 'bottom') : (nx < 0 ? 'left' : 'right');
            if (to === from || Number(el.dataset[sideKeys[from]]) < 1) return;
            el.dataset[sideKeys[from]] = Number(el.dataset[sideKeys[from]]) - 1;
            el.dataset[sideKeys[to]] = Number(el.dataset[sideKeys[to]]) + 1;
            from = to;
            renderChairs(el);
        };
        plan.onpointerup = () => { plan.onpointermove = null; plan.onpointerup = null; };
    }

    plan.addEventListener('pointerdown', (event) => {
        const el = event.target.closest('.pl');
        if (el?.dataset.kind === 'table' && event.target.closest('.chairs i')) { select(el); dragChair(event, el); return; }
        if (!el) { select(null); return; }
        event.preventDefault();
        select(el);
        const start = {x: event.clientX, y: event.clientY, box: read(el)};
        const cell = plan.getBoundingClientRect().width / cols;
        el.setPointerCapture(event.pointerId);
        el.onpointermove = (move) => {
            const box = {...start.box, x: start.box.x + Math.round((move.clientX - start.x) / cell), y: start.box.y + Math.round((move.clientY - start.y) / cell)};
            box.x = Math.max(0, Math.min(cols - box.w, box.x));
            box.y = Math.max(0, Math.min(rows - box.h, box.y));
            if (free(el, box)) put(el, box);
        };
        el.onpointerup = () => { el.onpointermove = null; el.onpointerup = null; };
    });

    document.querySelector(buttons.rotate).addEventListener('click', () => {
        const box = read(selected);
        const turned = {x: Math.min(box.x, cols - box.h), y: Math.min(box.y, rows - box.w), w: box.h, h: box.w};
        if (free(selected, turned)) put(selected, turned);
    });
    // one grid block at a time, on either side of the length / width ratio
    const resize = (axis, step) => {
        const box = read(selected);
        const next = {...box, [axis]: Math.max(1, Math.min(axis === 'w' ? cols - box.x : rows - box.y, box[axis] + step))};
        if (free(selected, next)) put(selected, next);
        else note.textContent = 'There is no room to change this block that way.';
    };
    document.querySelector(buttons.wider).addEventListener('click', () => resize('w', 1));
    document.querySelector(buttons.narrower).addEventListener('click', () => resize('w', -1));
    document.querySelector(buttons.taller).addEventListener('click', () => resize('h', 1));
    document.querySelector(buttons.shorter).addEventListener('click', () => resize('h', -1));
    document.querySelector(buttons.remove).addEventListener('click', () => { selected.remove(); select(null); });

    tools.querySelectorAll('[data-add]').forEach((button) => button.addEventListener('click', () => {
        const kind = button.dataset.add;
        const box = {x: 1, y: 1, w: kind === 'door' ? 3 : 6, h: kind === 'counter' ? 2 : 1};
        const el = document.createElement('div');
        el.className = 'pl pl-' + kind;
        el.dataset.kind = kind;
        el.textContent = kind === 'door' ? 'Door' : (kind === 'counter' ? 'Bar counter' : '');
        el.dataset.label = '';
        let found = kind === 'wall' || kind === 'door';
        for (let y = 1; y < rows - box.h && !found; y++) {
            for (let x = 1; x < cols - box.w && !found; x++) {
                if (free(el, {...box, x, y})) { box.x = x; box.y = y; found = true; }
            }
        }
        if (!found) { note.textContent = 'There is no free space for a bar counter.'; return; }
        put(el, box);
        plan.append(el);
        select(el);
        note.textContent = '';
    }));

    document.querySelector('#plan-form').addEventListener('submit', () => {
        const layout = {tables: [], items: []};
        for (const el of blocks()) {
            const box = read(el);
            if (el.dataset.kind === 'table') layout.tables.push({id: Number(el.dataset.id), ...box, seats: {top: Number(el.dataset.t), right: Number(el.dataset.r), bottom: Number(el.dataset.b), left: Number(el.dataset.l)}});
            else layout.items.push({kind: el.dataset.kind, label: el.dataset.label || null, ...box});
        }
        document.querySelector('#plan-layout').value = JSON.stringify(layout);
    });
}
