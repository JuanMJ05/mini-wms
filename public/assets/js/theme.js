// Loaded in <head> without defer so that a saved theme applies before the first paint.
(() => {
    'use strict';

    const root = document.documentElement;
    root.classList.add('js');

    try {
        const theme = localStorage.getItem('theme');
        if (theme === 'light' || theme === 'dark') {
            root.dataset.theme = theme;
        }
    } catch {
        // Storage can be blocked; the system preference then applies.
    }
})();
