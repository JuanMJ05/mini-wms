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

    // Barcode scanners end with Enter. Move on to the next empty field instead of
    // submitting a half-filled form.
    document.querySelectorAll('[data-scan]').forEach((input) => {
        input.addEventListener('keydown', (event) => {
            if (event.key !== 'Enter') {
                return;
            }

            const next = [...input.form.elements].find((field) => field !== input && field.required && !field.value);
            if (next !== undefined) {
                event.preventDefault();
                next.focus();
            }
        });
    });

    document.querySelectorAll('form[data-confirm]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (!window.confirm(form.dataset.confirm)) {
                event.preventDefault();
            }
        });
    });

    // A second click must not post the same change twice. Listening on the document runs after
    // the form's own handlers, so a cancelled confirmation leaves the button alone.
    document.addEventListener('submit', (event) => {
        if (event.defaultPrevented || event.target.method !== 'post') {
            return;
        }

        event.target.querySelectorAll('button[type="submit"]').forEach((button) => {
            button.disabled = true;
            button.dataset.submitting = '';
        });
    });

    // The back button can restore the page with the button still disabled.
    window.addEventListener('pageshow', () => {
        document.querySelectorAll('[data-submitting]').forEach((button) => {
            button.disabled = false;
            delete button.dataset.submitting;
        });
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
