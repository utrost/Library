document.addEventListener('DOMContentLoaded', () => {
    const review = document.querySelector('[data-shelf-review]')
    if (!review) return

    const choiceForm = 'form[data-shelf-review-choice]'
    const status = review.querySelector('[data-shelf-review-status]')
    const parts = ['[data-shelf-review-counts]', '[data-shelf-review-missing]', '[data-shelf-review-results]']
    let saving = false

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
        }
    })
})
