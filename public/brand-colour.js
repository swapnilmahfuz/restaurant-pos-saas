// Shows the chosen brand colour at once, before it is saved. Nothing is stored in the browser.
document.querySelectorAll('#brand-colour-form input[name="color"]').forEach((input) => {
    input.addEventListener('change', () => {
        document.documentElement.setAttribute('data-accent', input.value);
    });
});
