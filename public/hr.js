/* HR pages: search boxes filter the table next to them, and the salary lock chip counts down. Nothing is stored in the browser;
   when the time runs out the page is reloaded so the server hides salary again. */
(function () {
    'use strict';
    document.querySelectorAll('input[data-filter]').forEach(function (box) {
        var table = document.getElementById(box.getAttribute('data-filter'));
        if (!table) { return; }
        var apply = function () {
            var q = box.value.trim().toLowerCase();
            table.querySelectorAll('tbody tr[data-search]').forEach(function (row) {
                row.classList.toggle('hr-hide', q !== '' && row.getAttribute('data-search').indexOf(q) === -1);
            });
        };
        box.addEventListener('input', apply);
        apply();
    });
    document.querySelectorAll('select[data-pick]').forEach(function (select) {
        var box = document.getElementById(select.getAttribute('data-pick'));
        if (!box) { return; }
        box.addEventListener('input', function () {
            var q = box.value.trim().toLowerCase();
            Array.prototype.forEach.call(select.options, function (o) {
                var show = q === '' || o.text.toLowerCase().indexOf(q) !== -1;
                o.hidden = !show;
                o.disabled = !show;
            });
            var first = Array.prototype.find.call(select.options, function (o) { return !o.disabled; });
            if (select.selectedOptions[0] && select.selectedOptions[0].disabled && first) { select.value = first.value; }
        });
    });
    document.querySelectorAll('select[data-autosubmit]').forEach(function (select) {
        select.addEventListener('change', function () { select.form.submit(); });
    });
    document.querySelectorAll('form[data-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (!window.confirm(form.getAttribute('data-confirm'))) { event.preventDefault(); }
        });
    });
    document.querySelectorAll('input[data-autosubmit-input]').forEach(function (input) {
        input.addEventListener('change', function () { input.form.submit(); });
    });
    var toMin = function (t) { var p = (t || '00:00').split(':'); return parseInt(p[0], 10) * 60 + parseInt(p[1], 10); };
    var toTime = function (m) { m = Math.max(0, Math.min(1439, m)); return String(Math.floor(m / 60)).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0'); };
    document.querySelectorAll('form.hr-att').forEach(function (form) {
        var start = form.getAttribute('data-start');
        var time = form.querySelector('input[type="time"]');
        var mark = function () {
            var late = toMin(time.value) - toMin(start);
            form.querySelectorAll('[data-late]').forEach(function (c) { c.classList.toggle('on', parseInt(c.getAttribute('data-late'), 10) === late); });
        };
        form.addEventListener('click', function (event) {
            var b = event.target.closest('button[data-late], button[data-step]');
            if (!b) { return; }
            if (b.hasAttribute('data-late')) { time.value = toTime(toMin(start) + parseInt(b.getAttribute('data-late'), 10)); }
            else { time.value = toTime(toMin(time.value || start) + parseInt(b.getAttribute('data-step'), 10)); }
            mark();
        });
        time.addEventListener('input', mark);
        mark();
    });
    var chip = document.querySelector('[data-lock-left]');
    if (chip) {
        var left = parseInt(chip.getAttribute('data-lock-left'), 10);
        var text = chip.querySelector('[data-lock-text]');
        var tick = setInterval(function () {
            left -= 1;
            if (left <= 0) { clearInterval(tick); window.location.reload(); return; }
            text.textContent = 'Salary unlocked · locks in ' + Math.floor(left / 60) + ':' + String(left % 60).padStart(2, '0');
        }, 1000);
    }
}());
