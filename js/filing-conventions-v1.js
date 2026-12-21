document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('library-convention-editor')
    if (!form) return
    const values = form.querySelector('[data-preview-values]')
    const error = form.querySelector('[data-preview-error]')
    const folder = form.querySelector('[data-example-folder]')
    const filename = form.querySelector('[data-example-filename]')
    const fallback = form.querySelector('[data-convention-fallback]')
    const policy = form.elements.namedItem('form[missing]')
    const folderInput = form.elements.namedItem('form[folder]')
    let timer, pending

    function showError(message) {
        values.hidden = true
        error.textContent = message
        error.hidden = false
    }

    function preview() {
        clearTimeout(timer)
        pending?.abort()
        timer = setTimeout(async () => {
            const request = new AbortController()
            pending = request
            try {
                const response = await fetch(form.dataset.preview, {
                    method: 'POST',
                    body: new FormData(form),
                    headers: { requesttoken: OC.requestToken },
                    signal: request.signal,
                })
                const result = await response.json()
                if (request.signal.aborted) return
                if (!response.ok || !result.path) {
                    showError(result.error || t('library', 'Example unavailable'))
                    return
                }
                const separator = result.path.lastIndexOf('/')
                folder.textContent = folderInput.value.trim()
                    ? (separator < 0 ? folder.dataset.root : result.path.slice(0, separator))
                    : folder.dataset.keepLabel
                filename.textContent = result.path.slice(separator + 1)
                error.hidden = true
                values.hidden = false
            } catch {
                if (!request.signal.aborted) showError(t('library', 'Example unavailable'))
            }
        }, 180)
    }

    for (const select of form.querySelectorAll('[data-tag-for]')) {
        select.addEventListener('change', () => {
            if (!select.value) return
            const input = form.elements.namedItem('form[' + select.dataset.tagFor + ']')
            input.setRangeText(select.value, input.selectionStart, input.selectionEnd, 'end')
            select.value = ''
            input.focus()
            preview()
        })
    }
    for (const button of form.querySelectorAll('button[data-keep]')) {
        button.addEventListener('click', () => {
            const input = form.elements.namedItem('form[' + button.dataset.keep + ']')
            input.value = ''
            input.focus()
            preview()
        })
    }
    function showFallback() {
        fallback.hidden = policy.value !== 'fallback'
    }
    form.addEventListener('input', event => {
        if (event.target.name === 'name' || event.target.matches('[data-tag-for]')) return
        showFallback()
        preview()
    })
    showFallback()
    preview()
})
