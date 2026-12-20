document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('library-convention-editor')
    if (!form) return
    const output = form.querySelector('output')
    let timer, revision = 0
    function preview() {
        const request = ++revision
        clearTimeout(timer)
        timer = setTimeout(async () => {
            try {
                const response = await fetch(form.dataset.preview, { method: 'POST', body: new FormData(form), headers: { requesttoken: OC.requestToken } })
                const result = await response.json()
                if (revision === request) output.textContent = result.path || result.error
            } catch {
                if (revision === request) output.textContent = t('library', 'Example unavailable')
            }
        }, 180)
    }
    for (const select of form.querySelectorAll('[data-tag-for]')) {
        select.addEventListener('change', () => {
            const input = form.elements.namedItem('form[' + select.dataset.tagFor + ']')
            input.setRangeText(select.value, input.selectionStart, input.selectionEnd, 'end')
            select.value = ''
            input.focus()
            preview()
        })
    }
    form.querySelectorAll('[data-keep]').forEach(button => button.addEventListener('click', () => {
        const input = form.elements.namedItem('form[' + button.dataset.keep + ']')
        input.value = ''
        input.focus()
        preview()
    }))
    form.addEventListener('input', preview)
    preview()
})
