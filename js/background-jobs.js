(() => {
    const panel = document.querySelector('#library-background-jobs');
    if (!panel?.dataset.jobsUrl) return;
    const connection = panel.querySelector('[data-connection]');
    const time = stamp => new Date(stamp * 1000).toLocaleString(document.documentElement.lang || undefined);
    const schedules = panel.querySelector('.library-work-schedules');
    const states = JSON.parse(schedules?.dataset.states || '{}');
    const intervals = JSON.parse(schedules?.dataset.intervals || '{}');
    let timer, request, lastRefresh;

    function updateText(element, value) {
        if (element && element.textContent !== String(value)) element.textContent = String(value);
    }

    function showQueueHealth(health) {
        for (const field of schedules.querySelectorAll('[data-queue-value]')) {
            updateText(field, health[field.dataset.queueValue]);
        }
        for (const field of schedules.querySelectorAll('[data-queue-time], [data-worker-time]')) {
            const stamp = field.dataset.workerTime
                ? health.workers[field.dataset.workerTime]?.lastFinished : health[field.dataset.queueTime];
            updateText(field, stamp ? time(stamp) : schedules.dataset.empty);
        }
    }

    function showInventory(inventory, workers = {}) {
        let active = false;
        for (const row of schedules.querySelectorAll('[data-worker]')) {
            const job = { ...inventory[row.dataset.worker], ...workers[row.dataset.worker] };
            const lastRun = job.lastFinished || job.lastRun;
            updateText(row.querySelector('[data-state]'), states[job.status] || job.status);
            updateText(row.querySelector('[data-last-run]'), lastRun ? time(lastRun) : panel.dataset.never);
            updateText(row.querySelector('[data-seconds]'), intervals[job.seconds] ?? '—');
            updateText(row.querySelector('[data-failed-books]'), job.failedBooks);
            updateText(row.querySelector('[data-ready]'), job.ready ?? '—');
            updateText(row.querySelector('[data-processed]'), job.processed ?? '—');
            const busy = ['reserved', 'running', 'building', 'queued', 'edit_queued', 'manual_compare', 'previewing', 'applying',
                'restoring', 'pending', 'writing', 'preparing', 'moving', 'undoing', 'exporting', 'validating'];
            active ||= busy.includes(job.status);
            for (const field of row.querySelectorAll('[data-counts]')) {
                const counts = Object.entries(job[field.dataset.counts] || {});
                updateText(field, counts.map(([key, count]) =>
                    (states[key] || key) + ' (' + count + ')').join(', ') || schedules.dataset.empty);
                active ||= counts.some(([key, count]) => count > 0 && busy.includes(key));
            }
            const form = row.querySelector('form');
            if (form && !form.dataset.saving) {
                if (!form.dataset.dirty) form.elements.seconds.value = String(job.seconds);
                form.elements.seconds.disabled = false;
                form.querySelector('button').disabled = form.elements.seconds.value === String(job.seconds);
            }
        }
        return active;
    }

    schedules?.addEventListener('change', event => {
        const form = event.target.closest('[data-interval-form]');
        if (!form) return;
        form.dataset.dirty = '1';
        form.querySelector('button').disabled = false;
        form.querySelector('[data-save-result]').textContent = '';
    });
    schedules?.addEventListener('submit', async event => {
        const form = event.target.closest('[data-interval-form]');
        if (!form) return;
        event.preventDefault();
        if (form.dataset.saving) return;
        const body = new FormData(form);
        form.dataset.saving = '1';
        form.elements.seconds.disabled = form.querySelector('button').disabled = true;
        const result = form.querySelector('[data-save-result]');
        try {
            const response = await fetch(form.action, { method: 'POST', credentials: 'same-origin', body,
                headers: { Accept: 'application/json', requesttoken: window.OC?.requestToken || body.get('requesttoken') } });
            if (!response.ok) throw new Error();
            const saved = await response.json();
            updateText(form.closest('[data-worker]').querySelector('[data-seconds]'), intervals[saved.seconds]);
            delete form.dataset.dirty;
            result.textContent = schedules.dataset.saved;
        } catch {
            result.textContent = schedules.dataset.error;
        } finally {
            delete form.dataset.saving;
            form.elements.seconds.disabled = false;
            form.querySelector('button').disabled = !form.dataset.dirty;
            refresh();
        }
    });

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
            if (schedules && jobs.inventory) {
                if (jobs.queueHealth) showQueueHealth(jobs.queueHealth);
                showInventory(jobs.inventory, jobs.queueHealth?.workers);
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
