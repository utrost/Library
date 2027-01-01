document.addEventListener('DOMContentLoaded', () => {
    const review = document.querySelector('[data-shelf-review]')
    if (!review) return

    const choiceForm = 'form[data-shelf-review-choice]'
    const status = review.querySelector('[data-shelf-review-status]')
    const parts = ['[data-shelf-review-counts]', '[data-shelf-review-missing]', '[data-shelf-review-results]']
    let saving = false
    const page = review.closest('.library-shelf-sync')
    const toggle = review.querySelector('[data-live-toggle]')
    const message = review.querySelector('[data-progress-message]')
    let timer
    let request

    function stopPolling() {
        clearTimeout(timer)
        request?.abort()
        request = null
    }

    function schedulePoll() {
        clearTimeout(timer)
        if (toggle.checked && !document.hidden && !saving) timer = setTimeout(refreshProgress, 30000)
    }

    async function refreshProgress() {
        if (document.hidden || !toggle.checked || saving) return
        const controller = new AbortController()
        request = controller
        const timeout = setTimeout(() => controller.abort(), 15000)
        try {
            const response = await fetch(review.dataset.progressUrl, { cache: 'no-store', signal: controller.signal })
            if (!response.ok) throw new Error()
            const data = await response.json()
            if (request !== controller || saving || document.hidden || !toggle.checked) return
            if (typeof data.context !== 'string' || !data.books || !data.filing) throw new Error()
            if (data.context !== review.dataset.progressContext) {
                toggle.checked = false
                const apply = page.querySelector('[data-progress-apply]')
                if (apply) apply.disabled = true
                message.textContent = t('library', 'Shelf settings changed. Refresh the page to see the current shelf.')
                return
            }
            for (const cell of page.querySelectorAll('[data-progress-count]')) {
                const [area, key] = cell.dataset.progressCount.split('.')
                cell.textContent = String(data[area][key] ?? 0)
            }
            for (const time of review.querySelectorAll('[data-progress-time]')) {
                time.textContent = data[time.dataset.progressTime]
                time.parentElement.hidden = !time.textContent
            }
            const apply = page.querySelector('[data-progress-apply]')
            if (apply) apply.disabled = data.filingState !== 'ready'
            for (const note of page.querySelectorAll('[data-filing-note]')) {
                note.hidden = note.dataset.filingNote !== data.filingState
            }
            review.querySelector('#library-shelf-mount-access').hidden = !data.books.mount
            message.textContent = ''
        } catch {
            if (request === controller && toggle.checked && !document.hidden && !saving) {
                message.textContent = t('library', 'Could not refresh counters. Showing the last values and retrying automatically.')
            }
        } finally {
            clearTimeout(timeout)
            if (request === controller) {
                request = null
                schedulePoll()
            }
        }
    }

    function resumePolling() {
        stopPolling()
        if (toggle.checked && !document.hidden && !saving) refreshProgress()
    }

    review.querySelector('[data-live-control]').hidden = false
    toggle.addEventListener('change', () => {
        message.textContent = ''
        resumePolling()
    })
    document.addEventListener('visibilitychange', resumePolling)
    schedulePoll()

    function scroller(element) {
        for (let node = element.parentElement; node && node !== document.body; node = node.parentElement) {
            if (/^(auto|scroll|overlay)$/.test(getComputedStyle(node).overflowY) && node.scrollHeight > node.clientHeight) {
                return node
            }
        }
        return document.scrollingElement
    }

    review.addEventListener('submit', async event => {
        const form = event.target
        const button = event.submitter
        if (!form.matches(choiceForm) || !button) return

        event.preventDefault()
        if (saving) return
        saving = true
        stopPolling()
        const initialFocus = document.activeElement
        button.setAttribute('aria-disabled', 'true')
        status.textContent = ''
        form.querySelector('[role="alert"]')?.remove()

        try {
            const response = await fetch(form.getAttribute('action'), { method: 'POST', body: new FormData(form, button) })
            if (!response.ok) throw new Error()

            const page = new DOMParser().parseFromString(await response.text(), 'text/html')
            const updated = parts.map(selector => [review.querySelector(selector), page.querySelector(selector)])
            if (updated.some(([before, after]) => !before || !after)) throw new Error()

            const results = updated.at(-1)[1]
            const forms = [...review.querySelectorAll(choiceForm)]
            const index = forms.indexOf(form)
            const later = forms.slice(index + 1).find(candidate => page.getElementById(candidate.id))
            const earlier = forms.slice(0, index).reverse().find(candidate => page.getElementById(candidate.id))
            const next = (later && page.getElementById(later.id))
                || (earlier && page.getElementById(earlier.id))
                || results.querySelector(choiceForm)

            for (const input of review.querySelectorAll('input[name="path"]')) {
                const article = input.closest('article')
                const replacement = page.getElementById(article.id)?.querySelector('input[name="path"]')
                if (replacement) replacement.value = input.value
            }

            const container = scroller(form)
            const viewport = container === document.scrollingElement
                ? { top: 0, bottom: window.innerHeight }
                : container.getBoundingClientRect()
            const position = form.getBoundingClientRect()
            const focusStayed = form.contains(document.activeElement) || document.activeElement === initialFocus
            const reviewing = focusStayed && position.bottom > viewport.top && position.top < viewport.bottom
            const positionInView = Math.max(viewport.top, position.top)
            for (const [before, after] of updated) before.replaceWith(after)
            status.textContent = t('library', 'Choice queued.')

            if (reviewing && next) {
                const fieldset = next.querySelector('fieldset')
                fieldset.focus({ preventScroll: true })
                container.scrollTop += fieldset.getBoundingClientRect().top - positionInView
            } else if (reviewing) {
                review.querySelector('select[name="filter"]').focus({ preventScroll: true })
            }
        } catch {
            const error = document.createElement('p')
            error.setAttribute('role', 'alert')
            error.textContent = t('library', 'Could not confirm the choice. Refresh the list before trying again.')
            form.querySelector('fieldset').append(error)
        } finally {
            button.removeAttribute('aria-disabled')
            saving = false
            schedulePoll()
        }
    })
})
