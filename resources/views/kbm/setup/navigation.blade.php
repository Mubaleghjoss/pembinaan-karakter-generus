<style>
    #kbm-setup [hidden] { display: none !important; }
    #kbm-setup h3 { scroll-margin-top: 7rem; }
</style>
<script>
(() => {
    const form = document.getElementById('kbm-setup');
    const steps = [...form.querySelectorAll('[data-step]')];
    const progress = form.querySelector('[data-progress]');
    const back = form.querySelector('[data-back]');
    const next = form.querySelector('[data-next]');
    const submit = form.querySelector('[type="submit"]');
    const minutes = [...form.querySelectorAll('[data-minutes]')];
    let current = 0;

    function show(index, focus = true) {
        current = index;
        steps.forEach((step, i) => step.hidden = i !== index);
        back.hidden = index === 0;
        next.hidden = index === steps.length - 1;
        submit.hidden = !next.hidden;
        progress.querySelector('span').textContent = `Langkah ${index + 1} dari 6`;
        progress.querySelector('progress').value = index + 1;
        if (focus) steps[index].querySelector('h3').focus();
    }

    function validate(step) {
        if (step.contains(minutes[0])) {
            minutes[0].setCustomValidity('');
            if (minutes.every(field => field.validity.valid)) {
                const total = minutes.reduce((sum, field) => sum + field.valueAsNumber, 0);
                if (total !== 90) minutes[0].setCustomValidity(`Total ${total} menit. Sesuaikan hingga 90 menit.`);
            }
        }
        const invalid = step.querySelector('input:invalid, select:invalid, textarea:invalid');
        if (!invalid) return true;
        if (step !== steps[current]) show(steps.indexOf(step));
        const details = invalid.closest('details');
        if (details) details.open = true;
        invalid.reportValidity();
        return false;
    }

    function advance() {
        if (current < steps.length - 1 && validate(steps[current])) show(current + 1);
    }

    minutes.forEach(field => field.addEventListener('input', () => minutes[0].setCustomValidity('')));
    back.addEventListener('click', () => show(current - 1));
    next.addEventListener('click', advance);
    form.addEventListener('submit', event => {
        // Enter on an earlier screen advances rather than creating a draft.
        if (current < steps.length - 1) {
            event.preventDefault();
            advance();
        } else if (!steps.every(validate)) {
            event.preventDefault();
        }
    });

    show(Math.max(0, steps.findIndex(step => step.hasAttribute('data-error'))), false);
    progress.hidden = false;
    // Reveal a failing step before invoking the browser's validation UI.
    form.noValidate = true;
})();
</script>
