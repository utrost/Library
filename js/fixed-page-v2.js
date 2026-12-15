(() => {
    const start = () => {
        const frame=document.querySelector('#fixed-reader-shell iframe')
        if (frame) {
            const followCitation=()=>{
                if ((location.hash.startsWith('#library-place=') && location.hash.length<=8192) || /^#rustreader-resume=[a-f0-9]{64}$/.test(location.hash) || /^#annotation-[a-f0-9]{32}$/.test(location.hash) || location.hash==='#import-rustreader') {
                    const target=new URL(frame.src)
                    target.hash=location.hash
                    if (target.href!==frame.src) frame.src=target.href
                }
            }
            followCitation()
            window.addEventListener('hashchange',followCitation)
            // The sandboxed renderer can request a Library book switch. Construct the
            // destination in the parent and keep arbitrary URLs outside this channel.
            window.addEventListener('message',event=>{
                const m=event.data
                if (event.origin===location.origin && event.source===frame.contentWindow && m?.type==='library-review-web-link') {
                    let url
                    try { url=new URL(m.url) } catch { return }
                    if (!['https:','http:'].includes(url.protocol) || url.username || url.password) return
                    const dialog=document.getElementById('reader-web-link'), link=dialog.querySelector('a')
                    link.href=url.href
                    link.textContent=url.href
                    link.onclick=()=>dialog.close()
                    if (!dialog.open) dialog.showModal()
                    link.focus()
                    return
                }
                if (event.origin===location.origin && event.source===frame.contentWindow && m?.type==='library-native-handoff'
                    && location.protocol==='https:' && /^[1-9]\d{0,18}$/.test(m.file) && /^[a-f0-9]{64}$/.test(m.generation)) {
                    const path=OC.generateUrl('/f/{id}',{id:m.file})
                    location.assign('rustreader://'+location.host+path+'#resume='+m.generation)
                    return
                }
                if (event.origin!==location.origin || event.source!==frame.contentWindow || m?.type!=='library-switch-book'
                    || !Number.isSafeInteger(m.item) || m.item<1 || !Number.isSafeInteger(m.grant) || m.grant<0
                    || !['read','fixed'].includes(m.reader)) return
                const dest=new URL(location.href)
                if (!/\/items\/\d+\/fixed\/?$/.test(dest.pathname)) return
                dest.pathname=dest.pathname.replace(/\/items\/\d+\/fixed\/?$/,'/items/'+m.item+'/'+m.reader)
                dest.search=''; dest.hash=''
                if (m.grant) dest.searchParams.set('grant',String(m.grant))
                location.assign(dest)
            })
            return
        }
        const root = document.getElementById('fixed-reader')
        if (!root) return
        const config = JSON.parse(root.dataset.config)
        import(config.module).then(module => module.start(config)).catch(() => {
            document.getElementById('feedback').textContent = t('library', 'The reader could not start.')
        })
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, {once:true})
    else start()
})()
