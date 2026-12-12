(() => {
    const panel = document.querySelector('#library-background-jobs');
    if (!panel?.dataset.jobsUrl) return;
    const connection = panel.querySelector('[data-connection]');
    const time = stamp => new Date(stamp * 1000).toLocaleString(document.documentElement.lang || undefined);
    let timer, request, lastRefresh;

    async function refresh(event) {
        clearTimeout(timer);
        request?.abort();
        if (document.hidden) return;
        const controller = new AbortController();
        request = controller;
        let delay = 30000;
        try {
            const response = await fetch(panel.dataset.jobsUrl, {
                headers: { Accept: 'application/json' }, credentials: 'same-origin',
                cache: 'no-store', signal: controller.signal,
            });
            if (!response.ok) throw new Error();
            const jobs = await response.json();
            if (controller.signal.aborted) return;
            document.dispatchEvent(new CustomEvent('library-scan-state', { detail: jobs.scans.status }));
            for (const card of panel.querySelectorAll('[data-job]')) {
                const job = jobs[card.dataset.job];
                if (job.remaining === null || job.remaining > 0) delay = 5000;
                for (const field of card.querySelectorAll('[data-field]')) {
                    const key = field.dataset.field;
                    let value = job[key];
                    if (key === 'lastWorkerRun') value = value ? time(value) : panel.dataset.never;
                    if (key === 'lastProgress') value = value ? time(value) : panel.dataset.noProgress;
                    if (key === 'remaining' && value === null) value = panel.dataset.discovering;
                    if (field.textContent !== String(value)) field.textContent = String(value);
                }
                card.querySelector('[data-job-failure]').hidden = !job.failed;
            }
            lastRefresh = Date.now() / 1000;
            connection.textContent = event?.type === 'click' ? panel.dataset.updated + ' ' + time(lastRefresh) : '';
        } catch {
            if (controller.signal.aborted) return;
            connection.textContent = [panel.dataset.disconnected, lastRefresh && panel.dataset.updated + ' ' + time(lastRefresh)].filter(Boolean).join(' ');
        } finally {
            if (!controller.signal.aborted && !document.hidden) timer = setTimeout(refresh, delay);
        }
    }

    panel.querySelector('[data-refresh]').addEventListener('click', refresh);
    document.addEventListener('visibilitychange', refresh);
    refresh();
})();
