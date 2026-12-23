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

    // Elapsed time, not calendar words: "yesterday" would be wrong for something 47 hours old.
    const relative = new Intl.RelativeTimeFormat('en', { numeric: 'always' });
    const units = [['year', 31536000], ['month', 2592000], ['day', 86400], ['hour', 3600], ['minute', 60]];

    document.querySelectorAll('time[data-relative]').forEach((time) => {
        const seconds = (Date.parse(time.dateTime) - Date.now()) / 1000;
        if (Number.isNaN(seconds)) {
            return;
        }

        const unit = units.find(([, length]) => Math.abs(seconds) >= length);
        time.title = time.textContent.trim();
        time.textContent = unit === undefined ? 'just now' : relative.format(Math.trunc(seconds / unit[1]), unit[0]);
    });

    // Another row for the order form, copied from the last one and renumbered.
    document.querySelector('[data-add-line]')?.addEventListener('click', (event) => {
        const list = document.querySelector('[data-lines]');
        const index = list.children.length;
        const max = Number(event.currentTarget.dataset.maxLines);
        if (index >= max) {
            return;
        }
        event.currentTarget.disabled = index + 1 >= max;
        const row = list.lastElementChild.cloneNode(true);

        row.querySelector('legend').textContent = `Line ${index + 1}`;
        row.querySelectorAll('.field__error').forEach((error) => error.remove());
        row.querySelectorAll('label').forEach((label) => {
            label.htmlFor = label.htmlFor.replace(/\.\d+\./, `.${index}.`);
        });
        row.querySelectorAll('input').forEach((input) => {
            input.value = '';
            input.removeAttribute('aria-invalid');
            input.removeAttribute('aria-describedby');
            input.id = input.id.replace(/\.\d+\./, `.${index}.`);
            input.name = input.name.replace(/\[\d+\]/, `[${index}]`);
        });

        list.append(row);
        row.querySelector('input').focus();
    });

    // "/" jumps to the search field of the page, unless the key is being typed into a field.
    const search = document.querySelector('main input[type="search"]');
    if (search !== null) {
        search.setAttribute('aria-keyshortcuts', '/');

        document.addEventListener('keydown', (event) => {
            if (event.key !== '/' || event.ctrlKey || event.metaKey || event.altKey) {
                return;
            }
            if (event.target.closest('input, select, textarea, [contenteditable]') !== null) {
                return;
            }

            event.preventDefault();
            search.focus();
            search.select();
        });
    }
})();
