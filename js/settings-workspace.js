/* SPDX-License-Identifier: AGPL-3.0-or-later */
(() => {
    const settings = document.getElementById('library-settings');
    if (!settings) return;

    const shelfFilter = settings.querySelector('[data-library-shelf-filter]');
    if (shelfFilter) {
        const rows = [...settings.querySelectorAll('[data-library-shelf-row]')];
        shelfFilter.closest('label').hidden = false;
        shelfFilter.addEventListener('input', () => {
            const query = shelfFilter.value.trim().toLocaleLowerCase();
            for (const row of rows) row.hidden = !row.querySelector('[data-library-shelf-identity]').textContent.toLocaleLowerCase().includes(query);
            settings.querySelector('[data-library-shelf-empty]').hidden = rows.some(row => !row.hidden);
        });
    }

    function reveal(id) {
        const target = id && document.getElementById(id);
        if (!target || !settings.contains(target)) return;
        for (let section = target; section && section !== settings; section = section.parentElement) {
            if (section instanceof HTMLDetailsElement) section.open = true;
        }
        if (target.matches('[data-library-shelf-row]')) {
            if (target.hidden && shelfFilter) {
                shelfFilter.value = '';
                shelfFilter.dispatchEvent(new Event('input'));
            }
            const details = target.querySelector('.library-settings-shelf-actions');
            details.open = true;
            details.querySelector('summary').focus({ preventScroll: true });
        }
        target.scrollIntoView({ block: 'start' });
    }

    const key = 'library-settings-return';
    let previous = '';
    try {
        previous = sessionStorage.getItem(key) || '';
        sessionStorage.removeItem(key);
    } catch { /* Navigation still works without browser storage. */ }
    if (location.hash || previous) reveal(location.hash.slice(1) || previous);
    addEventListener('hashchange', () => reveal(location.hash.slice(1)));
    settings.addEventListener('submit', event => {
        const section = event.target.closest('[id^="library-root-"], #library-scan-settings, #library-reading-apps, .library-settings-section');
        const anchor = section?.id || section?.querySelector(':scope > summary')?.id;
        if (anchor) {
            try { sessionStorage.setItem(key, anchor); } catch { /* Optional scroll restoration. */ }
        }
    }, true);

    settings.addEventListener('click', async event => {
        const button = event.target.closest('[data-library-copy]');
        if (!button) return;
        const field = document.getElementById(button.dataset.libraryCopy);
        const status = button.nextElementSibling;
        try {
            if (navigator.clipboard?.writeText) await navigator.clipboard.writeText(field.value);
            else {
                field.select();
                if (!document.execCommand('copy')) throw new Error();
                button.focus();
            }
            status.textContent = button.dataset.copied;
        } catch {
            field.focus();
            field.select();
            status.textContent = button.dataset.copyManual;
        }
    });
})();
