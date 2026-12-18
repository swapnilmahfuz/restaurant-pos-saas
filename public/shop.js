'use strict';

// Storefront helpers. Everything works without this file (number boxes and a plain "Order now" button); the script only makes
// quantity buttons, search, the section bar and the cart bar friendlier. Nothing is stored in the browser: the order is sent
// to the server when "Order now" is pressed, and the server prices it again.
document.documentElement.classList.add('js');
const form = document.querySelector('#order-form');
if (form) {
    const charge = Number(form.dataset.charge || 0);
    const bar = document.querySelector('#st-bar');
    const barQty = document.querySelector('#st-bar-q');
    const barTotal = document.querySelector('#st-bar-t');
    const money = (minor) => 'Tk ' + (minor / 100).toFixed(2);

    const totals = () => {
        let count = 0;
        let sum = 0;
        form.querySelectorAll('.qty').forEach((box) => {
            const quantity = Number(box.querySelector('input').value) || 0;
            count += quantity;
            sum += quantity * Number(box.dataset.price);
        });
        return [count, sum];
    };

    const refreshBar = () => {
        if (!bar) return;
        const [count, sum] = totals();
        bar.classList.toggle('show', count > 0);
        barQty.textContent = count + (count === 1 ? ' item' : ' items');
        barTotal.textContent = money(sum + charge);
    };

    const draw = (box) => {
        const input = box.querySelector('input');
        const quantity = Math.max(0, Math.min(20, Number(input.value) || 0));
        input.value = quantity;
        input.type = 'hidden';   // the buttons replace the number box; the value still goes to the server
        box.querySelector('.ctl')?.remove();
        const ctl = document.createElement('span');
        ctl.className = 'ctl';
        const name = input.closest('.st-item').querySelector('b').textContent;
        const button = (text, label, delta, className) => {
            const node = document.createElement('button');
            node.type = 'button';
            node.textContent = text;
            node.className = className || '';
            node.setAttribute('aria-label', label + ' ' + name);
            node.addEventListener('click', () => {
                input.value = Math.max(0, Math.min(20, quantity + delta));
                draw(box);
                refreshBar();
            });
            return node;
        };
        if (quantity === 0) {
            ctl.append(button('Add +', 'Add', 1, 'add'));
        } else {
            const step = document.createElement('span');
            step.className = 'step';
            const count = document.createElement('span');
            count.textContent = quantity;
            step.append(button('−', 'Less of', -1), count, button('+', 'More of', 1));
            ctl.append(step);
        }
        box.append(ctl);
    };

    form.querySelectorAll('.qty').forEach(draw);
    refreshBar();

    // search inside this restaurant only
    const search = form.querySelector('[data-js]');
    const field = document.querySelector('#st-q');
    const none = document.querySelector('#st-nores');
    if (search && field) {
        search.hidden = false;
        field.addEventListener('input', () => {
            const term = field.value.trim().toLowerCase();
            let any = false;
            form.querySelectorAll('.st-item').forEach((item) => {
                const match = term === '' || item.dataset.search.includes(term);
                item.hidden = !match;
                any ||= match;
            });
            form.querySelectorAll('[data-section]').forEach((section) => {
                section.hidden = section.querySelectorAll('.st-item:not([hidden])').length === 0;
            });
            none.hidden = any;
        });
        field.addEventListener('keydown', (event) => event.key === 'Enter' && event.preventDefault());
    }
}

// the bar below the header follows the page: highlight the section being read
const header = document.querySelector('.st-top');
const links = [...document.querySelectorAll('#st-stick a')];
if (header && links.length) {
    const offset = () => header.offsetHeight + 70;
    const spy = () => {
        let current = links[0].dataset.id;
        document.querySelectorAll('[data-section]').forEach((section) => {
            if (!section.hidden && section.getBoundingClientRect().top < offset()) current = section.id;
        });
        links.forEach((link) => link.classList.toggle('act', link.dataset.id === current));
        links.find((link) => link.classList.contains('act'))?.scrollIntoView({block: 'nearest', inline: 'center'});
    };
    const place = () => {
        document.documentElement.style.setProperty('--hh', header.offsetHeight + 'px');
        spy();
    };
    addEventListener('scroll', spy, {passive: true});
    addEventListener('resize', place);
    place();
}
