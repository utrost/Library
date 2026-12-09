/* SPDX-License-Identifier: AGPL-3.0-or-later */
(() => {
    function start() {
        const panel = document.getElementById('library-reading-apps')
        if (!panel) return
        const form = panel.querySelector('form')
        const feedback = panel.querySelector('[data-feedback]')
        const submit = form.querySelector('button')
        const headers = {requesttoken: document.head.dataset.requesttoken || window.OC?.requestToken || ''}
        form.addEventListener('submit', async event => {
            event.preventDefault()
            submit.disabled = true
            feedback.textContent = t('library', 'Loading…')
            try {
                const r = await fetch(form.action, {method:'POST', credentials:'same-origin', headers, body:new FormData(form)})
                if (r.status === 409) {
                    feedback.textContent = t('library', 'Disconnect an unused device before adding another.')
                    submit.disabled = false
                    return
                }
                if (r.status === 422 || r.status === 400) {
                    feedback.textContent = r.status === 422 ? t('library', 'This app password is already connected.')
                        : t('library', 'Check the device name and use an app password with Files access.')
                    submit.disabled = false
                    return
                }
                if (!r.ok) throw Error()
                form.reset()
                location.reload()
            } catch {
                feedback.textContent = t('library', 'The reader login could not be created. Try again.')
                submit.disabled = false
            }
        })
        async function post(url, body) {
            return fetch(url, {method:'POST', credentials:'same-origin', headers, body})
        }
        const ko = panel.querySelector('[data-ko-create]')
        const secret = panel.querySelector('[data-ko-secret]')
        function clearSecret() {
            secret.hidden = true
            for (const field of secret.querySelectorAll('input')) field.value = ''
        }
        window.addEventListener('pagehide', clearSecret)
        secret.querySelector('[data-done]').addEventListener('click', () => {
            clearSecret()
            location.reload()
        })
        ko.addEventListener('submit', async event => {
            event.preventDefault()
            const submit = ko.querySelector('button')
            submit.disabled = true
            try {
                const response = await post(ko.action,new FormData(ko))
                if (response.status === 409) {
                    feedback.textContent = t('library', 'Disconnect an unused device before adding another.')
                    submit.disabled = false
                    return
                }
                if (!response.ok) throw Error()
                const device = await response.json()
                secret.querySelector('[name=login]').value = device.login
                secret.querySelector('[name=password]').value = device.password
                secret.hidden = false
                secret.querySelector('input').focus()
                feedback.textContent = ''
            } catch {
                feedback.textContent = t('library', 'The reader login could not be created. Try again.')
                submit.disabled = false
            }
        })
        const bind = panel.querySelector('[data-bind]')
        const documents = panel.querySelector('[data-documents]')
        bind.addEventListener('submit', async event => {
            event.preventDefault()
            const button = bind.querySelector('button')
            button.disabled = true
            try {
                const data = new FormData(bind)
                const response = await post(bind.action,data)
                if (response.status === 409) {
                    feedback.textContent = t('library', 'This file matches another binding. Review your synced books before changing it.')
                } else if (response.ok) {
                    const {document: digest} = await response.json()
                    if (!Array.from(documents.querySelectorAll('[data-forget]')).some(el => el.dataset.forget === digest)) {
                        const li = document.createElement('li')
                        li.textContent = t('library', 'Library publication number') + ' ' + data.get('itemId') + ' '
                        const remove = document.createElement('button')
                        remove.type = 'button'
                        remove.dataset.forget = digest
                        remove.textContent = t('library', 'Stop syncing this book')
                        const review = document.createElement('button')
                        review.type = 'button'
                        review.dataset.restored = digest
                        review.textContent = t('library', 'Review archived place')
                        li.append(review,remove)
                        documents.append(li)
                    }
                    feedback.textContent = t('library', 'Book ready for progress sync.')
                } else throw Error()
            } catch {
                feedback.textContent = t('library', 'Check the publication number, shared grant and file access, then try again.')
            } finally { button.disabled = false }
        })
        const clear = panel.querySelector('[data-clear-url]')
        clear.addEventListener('click', async () => {
            if (!window.confirm(t('library', 'Clear your saved positions, checkpoints and sync pairings for every book?'))) return
            clear.disabled = true
            try {
                const response = await post(clear.dataset.clearUrl,new URLSearchParams({confirmation:'clear-reading-positions'}))
                if (!response.ok) throw Error()
                documents.replaceChildren()
                feedback.textContent = t('library', 'Reading history cleared.')
            } catch {
                feedback.textContent = t('library', 'Reading history could not be cleared. Try again.')
            } finally { clear.disabled = false }
        })
        documents.addEventListener('click', async event => {
            const button = event.target.closest('[data-restored]')
            if (!button) return
            button.disabled = true
            try {
                const data = new URLSearchParams({document:button.dataset.restored})
                const result = await post(documents.dataset.restoredUrl,data)
                if (result.status === 409) {
                    feedback.textContent = t('library', 'This edition has no archived KOReader place ready to sync.')
                    return
                }
                if (!result.ok) throw Error()
                const place = await result.json()
                if (!window.confirm(t('library', 'Publish the archived place at {percent}% to your KOReader devices?', {percent:Math.round(place.percentage*100)}))) return
                data.set('version',place.version)
                if (!(await post(documents.dataset.restoredUrl,data)).ok) throw Error()
                feedback.textContent = t('library', 'Archived place ready. Pull progress in KOReader.')
            } catch {
                feedback.textContent = t('library', 'The reading position could not be restored.')
            } finally { button.disabled = false }
        })
        documents.addEventListener('click', async event => {
            const button = event.target.closest('[data-forget]')
            if (!button) return
            button.disabled = true
            try {
                const response = await post(documents.dataset.forgetUrl,new URLSearchParams({document:button.dataset.forget}))
                if (!response.ok) throw Error()
                button.closest('li').remove()
                feedback.textContent = t('library', 'Book disconnected.')
                bind.querySelector('input').focus()
            } catch {
                feedback.textContent = t('library', 'The device could not be disconnected. Try again.')
                button.disabled = false
            }
        })
        for (const button of panel.querySelectorAll('[data-revoke]')) {
            button.addEventListener('click', async () => {
                button.disabled = true
                try {
                    const r = await fetch(feedback.dataset.revokeUrl, {method:'POST', credentials:'same-origin', headers,
                        body:new URLSearchParams({login:button.dataset.revoke})})
                    if (!r.ok) throw Error()
                    button.closest('li').remove()
                    feedback.textContent = t('library', 'Device disconnected.')
                    form.querySelector('input').focus()
                } catch {
                    feedback.textContent = t('library', 'The device could not be disconnected. Try again.')
                    button.disabled = false
                }
            })
        }
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, {once:true})
    else start()
})()
