/* SPDX-License-Identifier: AGPL-3.0-or-later */
const tr = message => globalThis.t?.('library', message) ?? message

export function node(tag, text = '') {
    const element = document.createElement(tag)
    element.textContent = text
    return element
}
export function button(text, fn) {
    const el = node('button', text)
    el.type = 'button'
    el.onclick = fn
    return el
}
export function checkbox(parent, text, checked = false) {
    const label = node('label'), input = node('input')
    input.type = 'checkbox'
    input.checked = checked
    label.append(input, ' ', text)
    parent.append(label)
    return input
}
export async function json(url, data, signal) {
    const options = {signal, credentials:'same-origin', cache:'no-store', headers:{
        requesttoken: document.head.dataset.requesttoken || globalThis.OC?.requestToken || document.documentElement.dataset.requesttoken || ''}}
    if (data !== undefined) {
        options.method = 'POST'
        options.headers['Content-Type'] = 'application/json'
        options.body = JSON.stringify(data)
    }
    const response = await fetch(url, options)
    if (!response.ok) throw Object.assign(Error(), {status:response.status})
    return response.json()
}
export function storage(key, fallback, value) {
    try {
        if (value !== undefined) sessionStorage.setItem(key, JSON.stringify(value))
        else return JSON.parse(sessionStorage.getItem(key)) ?? fallback
    } catch { return fallback }
}

export function readingTools(config, reader) {
    const launcher = document.getElementById('reading-tools')
    const more = document.getElementById('reader-more')
    const toolbar = launcher.closest('nav')
    const narrow = matchMedia('(max-width: 700px)')
    const fileActions=Array.from(document.querySelectorAll('.lr-header a:not(.lr-back):not(.lr-details)'), link=>{
        const home=document.createComment('')
        link.before(home)
        return {link,home}
    })
    const updateToolbar = () => {
        for (const {link,home} of fileActions) {
            link.classList.toggle('reader-file-action',narrow.matches)
            if (narrow.matches) toolbar.append(link)
            else home.after(link)
        }
        more.hidden = !narrow.matches
        more.setAttribute('aria-expanded','false')
        toolbar.classList.remove('show-more')
    }
    more.onclick = () => more.setAttribute('aria-expanded', String(toolbar.classList.toggle('show-more')))
    toolbar.addEventListener('keydown', event => {
        if (event.key==='Escape' && !event.defaultPrevented && !document.querySelector('dialog[open],.lr-appearance[open],.lr-contents[open]') && toolbar.classList.contains('show-more')) {
            updateToolbar(); more.focus()
        }
    })
    narrow.addEventListener('change', updateToolbar)
    updateToolbar()
    const panel = node('dialog')
    panel.className = 'reader-tools-dialog'
    panel.setAttribute('aria-label', tr('Reading tools'))
    launcher.after(panel)
    const close = button(tr('Close'), () => panel.close())
    panel.append(close)
    const message = node('p')
    message.setAttribute('role','status')
    panel.append(message)
    function report(error) {
        message.textContent = error?.status === 409
            ? tr('This changed elsewhere. Reopen Reading tools to review the latest version.')
            : tr('This action could not be completed. Check your access and try again.')
    }
    const section = name => {
        const details = node('details')
        details.append(node('summary',name))
        panel.append(details)
        return details
    }
    const find = reader.find?.(section(tr('Find')),panel)
    const marks = section(tr('Bookmarks and notes'))
    let version = null, entries = [], meta = {}, editing = null, selected = null, saving = false
    const input = node('textarea')
    input.maxLength = 2000
    input.setAttribute('aria-label',tr('Note'))
    const saved = node('ul')
    const marksUrl = new URL(config.tools,location.href)
    marksUrl.searchParams.set('revision',config.revision)
    function endpoint(action) {
        const url = new URL(marksUrl)
        url.pathname = url.pathname.replace(/\/marks$/,'/'+action)
        return url
    }
    const reference = point => {
        if (!point.external) return (config.epub ? tr('Section') : tr('Page')) + ' ' + (point.section + 1)
        const {anchor, location, label} = point.external
        const source = location || (anchor.page !== undefined ? tr('Page') + ' ' + (anchor.page + 1) : anchor.spine + ' · ' + anchor.offset)
        return ['RustReader', source, label === source ? '' : label].filter(Boolean).join(' · ')
    }
    function quote(point, cite) {
        const authors = Array.isArray(meta.author) ? meta.author.join(', ') : meta.author
        return [point.quote, point.note, cite && [meta.title,authors,reference(point)].filter(Boolean).join(' · ')].filter(Boolean).join('\n\n')
    }
    async function write(next) {
        if (!version || saving) return false
        saving = true
        try {
            const result = await json(marksUrl,{entries:next,version})
            version = result.version
            entries = next
            reader.changed?.()
            render()
            message.textContent = tr('Saved')
            return true
        } catch (error) { report(error); return false }
        finally { saving = false }
    }
    let refreshRustReader = () => {}
    function render() {
        reader.paint?.(entries.filter(m=>m.revision === config.revision && !m.external))
        refreshRustReader()
        saved.replaceChildren()
        for (const mark of entries) {
            const row = node('li')
            const label = reference(mark) + ' · ' + (mark.note || mark.quote || tr('Bookmark')).slice(0,120)
            const jump = button(label, () => { panel.close(); reader.jump(mark) })
            jump.disabled = mark.revision !== config.revision
            if (mark.external) {
                row.append(node('span', label), button(tr('Preview imported quotation'), () => {
                    importedPreview = mark
                    exports.open = true
                    show(quote(mark, cite.checked))
                    preview.focus()
                }))
            } else {
                row.append(jump)
                if (jump.disabled) row.append(node('span',tr('Earlier edition')))
            }
            row.append(button(tr('Edit'), () => { editing = mark.id; input.value = mark.note; input.focus(); edit.hidden = false }),
                button(tr('Remove'), async () => { if (await write(entries.filter(m=>m.id !== mark.id)) && editing === mark.id) reset() }))
            saved.append(row)
        }
    }
    function reset() { editing = null; input.value = ''; edit.hidden = true }
    const edit = button(tr('Save changes'), async () => {
        if (await write(entries.map(m=>m.id===editing ? {...m,note:input.value} : m))) reset()
    })
    edit.hidden = true
    async function add(kind, point = selected || reader.point(), note = input.value) {
        if (!point || (kind==='highlight' && !point.quote) || (kind==='note' && !note.trim())) {
            message.textContent = tr('Select a passage or enter a note first.')
            return
        }
        const points = point.parts || [point]
        const added = points.map(part => {
            const id = Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join('')
            const mark = {...part,id,kind,revision:config.revision,note}
            if (kind!=='highlight') delete mark.rects
            return mark
        })
        if (await write([...entries,...added])) { reset(); return added }
    }
    const saveNote=button(tr('Add note'),()=>add('note'))
    marks.append(input,edit,button(tr('Add bookmark'),()=>add('bookmark')),button(tr('Save highlight'),()=>add('highlight')),saveNote,saved)
    const exports = section(tr('Quotations and export'))
    const cite = checkbox(exports,tr('Include attribution'),true)
    const preview = node('textarea')
    preview.readOnly = true
    preview.setAttribute('aria-label',tr('Preview'))
    const destination = node('select')
    destination.setAttribute('aria-label',tr('Linked note'))
    const details = node('p')
    let digest = '', appendedText = ''
    const confirm = button(tr('Confirm append'),async () => {
        confirm.disabled = true
        try {
            await json(endpoint('append'),{fileId:Number(destination.value),text:appendedText,digest})
            digest = ''
            message.textContent = tr('Saved')
        } catch (e) { report(e) }
    })
    confirm.disabled = true
    function invalidate() { digest = ''; confirm.disabled = true; details.textContent = '' }
    function show(value) { preview.value = value; invalidate() }
    const selectedPreview = () => show(selected ? quote({...selected,note:''},cite.checked) : '')
    cite.onchange = () => importedPreview ? show(quote(importedPreview, cite.checked)) : selectedPreview()
    exports.append(button(tr('Preview selection'),()=>{importedPreview=null; selectedPreview()}),button(tr('Preview all notes'),()=>{importedPreview=null; show(entries.map(m=>quote(m,cite.checked)).join('\n\n——\n\n'))}),
        preview,button(tr('Copy'),async () => {
            if (!preview.value) return
            try {
                if (navigator.clipboard?.writeText) await navigator.clipboard.writeText(preview.value)
                else { preview.focus(); preview.select(); if (!document.execCommand('copy')) throw Error() }
                message.textContent=tr('Copied')
            } catch (e) { preview.focus(); preview.select(); report(e) }
        }),button(tr('Download'),()=>{
            if (!preview.value) return
            const a=node('a'), url=URL.createObjectURL(new Blob([preview.value],{type:'text/plain;charset=utf-8'}))
            a.href=url; a.download='reading-notes.txt'; a.click(); setTimeout(()=>URL.revokeObjectURL(url),1000)
        }))
    if (Number(config.grant)===0) {
        exports.append(destination,button(tr('Preview append'),async () => {
            invalidate()
            if (!destination.value || !preview.value) return
            try {
                // Markdown destinations must not turn quoted book text into active links or embeds.
                const value = preview.value.split('\n').map(line=>'    '+line).join('\n')
                const id = destination.value
                const result=await json(endpoint('append'),{fileId:Number(id),text:value})
                if (destination.value!==id || preview.value.split('\n').map(line=>'    '+line).join('\n')!==value) return
                digest=result.digest; appendedText=value
                details.textContent=tr('Anyone with access to this note can read the addition.')+' '+result.name+'\n\n'+value
                confirm.disabled=false
            } catch(e) { report(e) }
        }),details,confirm)
        destination.onchange=invalidate
    }
    let importedPreview = null
    exports.ontoggle=async () => {
        if (!exports.open) return
        if (!importedPreview) selectedPreview()
        if (Number(config.grant)!==0) return
        try {
            destination.replaceChildren()
            for (const note of await json(endpoint('notes'))) if (note.available) destination.add(new Option(note.name,note.id))
        } catch(e) { report(e) }
    }

    if (Number(config.grant)===0) {
        const area = section(tr('Import RustReader annotations'))
        import('./rustreader-import.mjs?v=8').then(({importRustReader}) => {
            refreshRustReader = importRustReader(area, endpoint('rustreader-import'), () => entries, () => !!version, write, reference)
            if (location.hash==='#import-rustreader') {
                launcher.click(); area.open=true; area.querySelector('input')?.focus()
            }
        }).catch(report)
    }
    import('./passage-exchange.mjs?v=11').then(({exchange})=>exchange(config,reader,section,panel)).catch(report)
    if(reader.rangeText) import('./range-tools.mjs?v=7').then(({rangeTools})=>rangeTools(config,reader,section,panel)).catch(report)
    if(config.pdf) import('./research.mjs?v=7').then(({research})=>research(config,reader,section)).catch(report)
    import('./offline.mjs?v=7').then(({offline})=>offline(config,reader,section)).catch(report)
    import('./passage-tools.mjs?v=7').then(({passageTools})=>passageTools(config,reader,section,panel)).catch(report)
    if(reader.progress) import('./reading-progress.mjs?v=1').then(({readingProgress})=>
        readingProgress(config,section(tr('Reading progress')),reader.progress)).catch(report)
    const workspace=section(tr('Reading workspace')), books=node('ul')
    workspace.append(books)
    const key='library-open-books:'+config.userKey
    const pair=config.item+'-'+config.grant
    const readOpen=()=>[].concat(storage(key,[]) || []).filter(p=>typeof p==='string' && /^\d+-\d+$/.test(p)).slice(0,6)
    storage(key,[],[pair,...readOpen().filter(p=>p!==pair)].slice(0,6))
    let workspaceGeneration=0
    workspace.ontoggle=async () => {
        const generation=++workspaceGeneration
        if (!workspace.open) return
        const url=new URL(config.workspace,location.href)
        url.searchParams.set('open',readOpen().join(','))
        books.replaceChildren()
        try {
            const recent=await json(url)
            if (generation!==workspaceGeneration) return
            for (const book of recent) {
                const li=node('li'), a=node('a',book.title)
                a.href=book.url
                a.onclick=async event=>{
                    if (event.ctrlKey || event.metaKey || event.shiftKey) return
                    event.preventDefault()
                    await reader.leave()
                    if (window===window.top) location.assign(a.href)
                    else window.parent.postMessage({type:'library-switch-book',item:book.id,grant:book.grant,
                        reader:new URL(a.href).pathname.endsWith('/read')?'read':'fixed'},location.origin)
                }
                li.append(a)
                if (book.id+'-'+book.grant===pair) li.append(' · '+tr('Current book'))
                books.append(li)
            }
        } catch(e) { report(e) }
    }
    const earlier=button(tr('View notes from an earlier edition'),()=>{launcher.click();marks.open=true})
    earlier.hidden=true
    launcher.after(earlier)
    let generation=0
    async function load() {
        const seq=++generation
        try {
            const data=await json(marksUrl)
            if (seq!==generation || saving) return
            version=data.version; entries=data.entries; meta=data; render()
            saveNote.disabled=false
            if (entries.some(m=>m.revision!==config.revision)) earlier.hidden=false
            if (exports.open && !importedPreview) selectedPreview()
            return true
        } catch(e) { report(e) }
    }
    if (config.epub || config.pdf) {
        const bar=node('div'), status=node('output')
        bar.className='library-selection-actions'
        bar.hidden=true
        status.setAttribute('aria-live','polite')
        let selection=null, lastSaved=null
        const undo=button(tr('Undo'),async()=>{
            const saved=lastSaved
            if (!saved) return
            if (!await load()) { status.textContent=message.textContent; return }
            const unchanged=saved.every(mark=>{
                const current=entries.find(entry=>entry.id===mark.id)
                return current && current.note===mark.note && current.quote===mark.quote && current.revision===mark.revision
            })
            if (!unchanged) {
                status.textContent=tr('This changed elsewhere. Reopen Reading tools to review the latest version.')
                return
            }
            const ids=new Set(saved.map(mark=>mark.id))
            if (await write(entries.filter(entry=>!ids.has(entry.id)))) {
                lastSaved=null; undo.hidden=true; status.textContent=tr('Highlight removed')
            } else status.textContent=message.textContent
        })
        const highlight=button(tr('Highlight'),async()=>{
            const point=getSelection()?.isCollapsed ? selection : reader.selection()
            highlight.disabled=true
            try {
                if (!await load()) { status.textContent=message.textContent; return }
                const mark=point && await add('highlight',point,'')
                if (mark) {
                    lastSaved=mark; undo.hidden=false; status.textContent=tr('Private highlight saved')
                } else status.textContent=message.textContent
            } finally { highlight.disabled=false }
        })
        const note=button(tr('Add note'),()=>{
            selected=selection; input.value=''; marks.open=true; saveNote.disabled=true
            panel.showModal(); void load(); input.focus()
        })
        undo.hidden=true
        bar.append(highlight,note,undo,status,button(tr('Close'),()=>{bar.hidden=true;launcher.focus()}))
        launcher.after(bar)
        const update=()=>{
            if (panel.open || (bar.contains(document.activeElement) && getSelection()?.isCollapsed)) return
            const range=getSelection()
            const owner=range?.anchorNode?.parentElement
            if (!range?.isCollapsed && owner && reader.selectionContains(owner)) {
                const current=reader.selection()
                if (current?.quote) {
                    selection=current; highlight.hidden=note.hidden=false; bar.hidden=false
                    return
                }
            }
            selection=null
            highlight.hidden=note.hidden=true
            bar.hidden=!lastSaved
        }
        highlight.setAttribute('aria-keyshortcuts','Alt+Shift+H')
        document.addEventListener('keydown',event=>{
            if (event.altKey && event.shiftKey && event.key.toLowerCase()==='h' && !bar.hidden && !highlight.hidden) {
                event.preventDefault(); highlight.focus()
            }
        })
        document.addEventListener('selectionchange',update)
        bar.addEventListener('pointerdown',event=>{if(event.target.tagName==='BUTTON')event.preventDefault()})
    }
    launcher.onclick=()=>{
        selected=reader.selection()
        version=null; importedPreview=null; message.textContent=''; invalidate()
        saved.replaceChildren()
        panel.showModal()
        void load()
    }
    let returnFocus=launcher
    panel.onclose=()=>{ find?.stop(); returnFocus.focus(); returnFocus=launcher }
    const listButton=document.getElementById('notes')
    if (listButton) listButton.onclick=()=>{
        launcher.click(); returnFocus=listButton; marks.open=true; marks.querySelector('summary').focus()
    }
    const bookmark=document.getElementById('bookmark-page')
    if (bookmark) bookmark.onclick=async()=>{
        const page=reader.point()
        bookmark.disabled=true
        try {
            if (!await load()) { document.getElementById('feedback').textContent=message.textContent; return }
            const existing=entries.some(mark=>mark.kind==='bookmark' && !mark.external && mark.revision===config.revision && mark.section===page.section)
            if (existing || await add('bookmark',page,'')) document.getElementById('feedback').textContent=tr('Page bookmarked')
            else document.getElementById('feedback').textContent=message.textContent
        } finally { bookmark.disabled=false }
    }
    if (bookmark) bookmark.disabled=false
    if (listButton) listButton.disabled=false
    window.addEventListener('pageshow',event=>{if (event.persisted) location.reload()})
    launcher.hidden=false
    // Restore saved passage decoration without delaying the first readable paint.
    const linkedMark = /^#annotation-([a-f0-9]{32})$/.exec(location.hash)
    void load().then(ok => {
        if (!linkedMark) return
        const mark = ok && entries.find(entry => entry.id === linkedMark[1])
        if (mark && mark.revision === config.revision && !mark.external) reader.jump(mark)
        else {
            panel.showModal()
            message.textContent = tr('This annotation is unavailable for this edition.')
        }
    })
    function openFind() {
        if (!panel.open) launcher.click()
        find?.open()
    }
    const search=document.getElementById('reader-find')
    if (search && find) {
        search.hidden=false
        search.onclick=()=>{openFind(); returnFocus=search}
    }
    return {openFind}
}

export function patternFor(query,exact,word) {
    const letters=/[\p{L}\p{M}]/u
    const literal=c=>c.replace(/[.*+?^\$\{\}()|[\]\\]/g,'\\$&')
    const join='(?:\\u00ad|-\\r?\\n)?'
    let source=query.trim().split(/\s+/u).map(part=>{
        const chars=[...part]
        return chars.map((c,i)=>(i && letters.test(chars[i-1]) && letters.test(c) ? join : '')+literal(c)).join('')
    }).join('\\s+')
    const w='[\\p{L}\\p{M}\\p{N}_]'
    if (word) source='(?<!'+w+')(?<!'+w+'-\\n)(?<!'+w+'-\\r\\n)(?<!\\u00ad)'+source
        +'(?!'+w+'|\\u00ad|-\\r?\\n'+w+')'
    return new RegExp(source,exact?'gu':'giu')
}
