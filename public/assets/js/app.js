(() => {
    'use strict';

    // After a failed submission, put the cursor on the first field to correct.
    document.querySelector('[aria-invalid="true"]')?.focus();

    const root = document.documentElement;

    document.querySelectorAll('input[name="theme"]').forEach((input) => {
        input.checked = input.value === (root.dataset.theme ?? 'system');

        input.addEventListener('change', () => {
            if (input.value === 'system') {
                delete root.dataset.theme;
            } else {
                root.dataset.theme = input.value;
            }

            try {
                localStorage.setItem('theme', input.value);
            } catch {
                // The choice still applies to the current page.
            }
        });
    });

    document.querySelectorAll('[data-reveal]').forEach((button) => {
        const field = document.getElementById(button.getAttribute('aria-controls'));
        const show = (visible) => {
            field.type = visible ? 'text' : 'password';
            button.setAttribute('aria-pressed', String(visible));
        };

        button.addEventListener('click', () => show(field.type === 'password'));
        // Submit as a password field, so that password managers recognise it.
        field.form.addEventListener('submit', () => show(false));
    });

    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-dismiss]');
        if (button === null) {
            return;
        }

        // Keep keyboard users in place instead of dropping focus on the body.
        document.getElementById('main').focus({ preventScroll: true });
        button.closest('.alert').remove();
    });
})();
