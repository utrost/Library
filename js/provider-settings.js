(() => {
    const section = document.querySelector('.library-usage[data-test-url]');
    if (!section) return;
    section.addEventListener('click', async event => {
        const button = event.target.closest('button[data-test]');
        if (!button || button.disabled) return;
        const row = button.closest('[data-provider]');
        const status = row.querySelector('output');
        button.disabled = true;
        status.dataset.state = 'pending';
        status.textContent = section.dataset.testing;
        try {
            const response = await fetch(section.dataset.testUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', requesttoken: document.head.dataset.requesttoken || OC.requestToken },
                body: new URLSearchParams({ provider: row.dataset.provider }),
            });
            if (!response.ok) throw new Error();
            const result = await response.json();
            if (typeof result.message !== 'string' || typeof result.ok !== 'boolean') throw new Error();
            status.textContent = result.message;
            status.dataset.state = result.ok ? 'success' : 'error';
            row.querySelector('[data-used]').textContent = String(result.used);
            row.querySelector('[data-month]').textContent = String(result.month);
        } catch {
            status.textContent = section.dataset.failed;
            status.dataset.state = 'error';
        } finally {
            button.disabled = false;
        }
    });
})();
