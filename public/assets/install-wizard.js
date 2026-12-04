(() => {
    'use strict';

    for (const form of document.querySelectorAll('[data-install-wizard]')) {
        const steps = [...form.querySelectorAll('[data-install-step]')];
        const tabs = [...form.querySelectorAll('[data-install-step-tab]')];
        const password = form.querySelector('#admin_password');
        const confirmation = form.querySelector('#admin_password_confirm');
        let current = 0;
        let furthest = 0;

        if (steps.length === 0 || tabs.length !== steps.length) {
            continue;
        }

        form.classList.add('is-enhanced');

        const updateReview = () => {
            for (const output of form.querySelectorAll('[data-review-value]')) {
                const input = form.elements.namedItem(output.dataset.reviewValue);
                output.textContent = input instanceof HTMLInputElement && input.value.trim() !== ''
                    ? input.value.trim()
                    : 'Not entered';
            }
        };

        const activate = (index, focus = true) => {
            if (!Number.isInteger(index) || index < 0 || index >= steps.length) {
                return;
            }
            current = index;
            furthest = Math.max(furthest, current);
            steps.forEach((step, stepIndex) => {
                step.hidden = stepIndex !== current;
                step.setAttribute('aria-hidden', stepIndex === current ? 'false' : 'true');
            });
            tabs.forEach((tab, tabIndex) => {
                if (tabIndex === current) {
                    tab.setAttribute('aria-current', 'step');
                } else {
                    tab.removeAttribute('aria-current');
                }
                tab.disabled = tabIndex > furthest;
            });
            if (current === steps.length - 1) {
                updateReview();
            }
            if (focus) {
                steps[current].querySelector('legend')?.focus({preventScroll: true});
                steps[current].scrollIntoView({behavior: 'smooth', block: 'start'});
            }
        };

        const passwordsMatch = () => {
            if (!(password instanceof HTMLInputElement) || !(confirmation instanceof HTMLInputElement)) {
                return true;
            }
            const matches = confirmation.value === '' || confirmation.value === password.value;
            confirmation.setCustomValidity(matches ? '' : 'Administrator passwords must match.');
            return matches;
        };

        const validStep = (step) => {
            passwordsMatch();
            for (const input of step.querySelectorAll('input, select, textarea')) {
                if (!input.checkValidity()) {
                    input.reportValidity();
                    return false;
                }
            }
            return true;
        };

        form.addEventListener('click', (event) => {
            const submit = event.target.closest('button[type="submit"]');
            if (submit && form.contains(submit)) {
                const invalidIndex = steps.findIndex(step => !validStep(step));
                if (invalidIndex !== -1) {
                    event.preventDefault();
                    activate(invalidIndex, false);
                }
                return;
            }
            const next = event.target.closest('[data-install-next]');
            if (next && form.contains(next)) {
                if (validStep(steps[current])) {
                    activate(current + 1);
                }
                return;
            }
            const previous = event.target.closest('[data-install-prev]');
            if (previous && form.contains(previous)) {
                activate(current - 1);
                return;
            }
            const tab = event.target.closest('[data-install-step-tab]');
            if (tab && form.contains(tab) && !tab.disabled) {
                activate(Number(tab.dataset.installStepTab));
            }
        });
        form.addEventListener('input', () => {
            passwordsMatch();
            updateReview();
        });
        form.addEventListener('invalid', (event) => {
            const step = event.target.closest('[data-install-step]');
            const index = steps.indexOf(step);
            if (index !== -1 && index !== current) {
                activate(index, false);
            }
        }, true);

        for (const legend of form.querySelectorAll('.install-step legend')) {
            legend.tabIndex = -1;
        }
        updateReview();
        activate(0, false);
    }
})();
