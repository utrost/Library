/* SPDX-License-Identifier: AGPL-3.0-or-later */
(() => {
    function start() {
        const panel = document.getElementById('library-reading-apps')
        if (!panel) return
        const status = panel.querySelector('[data-feedback]')
        const format = seconds => new Date(seconds * 1000).toLocaleString()
        for (const button of panel.querySelectorAll('button[data-check]')) {
            button.addEventListener('click', async () => {
                button.disabled = true
                status.textContent = t('library', 'Loading…')
                try {
                    const response = await fetch(status.dataset.checkUrl, {method:'POST', credentials:'same-origin',
                        headers:{requesttoken:document.head.dataset.requesttoken || window.OC?.requestToken || ''},
                        body:new URLSearchParams({login:button.dataset.check})})
                    if (response.status === 404) {
                        status.textContent = t('library','This device registration has been removed.')
                        return
                    }
                    if (!response.ok) throw Error()
                    const device = await response.json()
                    const messages = [device.lastRequest
                        ? t('library','Last successful device request: {time}',{time:format(device.lastRequest)})
                        : t('library','Awaiting first request')]
                    if (device.adapter === 'koreader') messages.push(device.lastSync
                        ? t('library','Last position sync: {time}',{time:format(device.lastSync)})
                        : t('library','This device has not synced a book yet.'))
                    if (device.checkedAt - device.lastRequest > 300) {
                        if (device.lastRequest) messages.push(t('library','No request in the last five minutes.'))
                        messages.push(t('library','Refresh the catalogue or pull a paired book on your device, then check again.'))
                    }
                    status.textContent = messages.join(' · ')
                } catch {
                    status.textContent = t('library','Device status is temporarily unavailable. Try again.')
                } finally { button.disabled = false }
            })
        }
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded',start,{once:true})
    else start()
})()
