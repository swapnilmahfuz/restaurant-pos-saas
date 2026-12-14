// Select-all tick for the license forms (works without it too: Enable all / Disable all buttons).
document.querySelectorAll('.license-form').forEach(function (form) {
    var all = form.querySelector('.select-all');
    var boxes = form.querySelectorAll('input[name="modules[]"]');
    var sync = function () { all.checked = Array.prototype.every.call(boxes, function (b) { return b.checked; }); };
    all.addEventListener('change', function () { boxes.forEach(function (b) { b.checked = all.checked; }); });
    boxes.forEach(function (b) { b.addEventListener('change', sync); });
    sync();
});
