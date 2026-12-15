/* SPDX-License-Identifier: AGPL-3.0-or-later */
import {button,node,storage} from './reading-tools.mjs?v=11'
import {definition,localDictionary} from './dictionary.mjs?v=7'
const tr=s=>globalThis.t?.('library',s)??s

function safeLanguage(code){try{return Intl.getCanonicalLocales(code||[])[0]}catch{return undefined}}

export function sentenceAt(text,offset,language) {
    // Limit segmentation to a small window even if the chapter consists of one paragraph.
    const start=Math.max(0,offset-1000), sample=text.slice(start,offset+1600)
    const parts=typeof Intl.Segmenter==='function'
        ? new Intl.Segmenter(safeLanguage(language),{granularity:'sentence'}).segment(sample)
        : Array.from(sample.matchAll(/[^.!?。؟\n]+[.!?。؟\n]*/gu),m=>({index:m.index,segment:m[0]}))
    for(const part of parts) {
        const from=start+part.index, end=Math.min(text.length,from+part.segment.length)
        if(end<=offset || !part.segment.trim()) continue
        const begin=Math.max(from,offset)
        return {start:begin,end,text:text.slice(begin,end)}
    }
    const next=text.slice(offset).search(/\S/u)
    if(next<0) return null
    const begin=offset+next
    return {start:begin,end:Math.min(text.length,begin+500),text:text.slice(begin,begin+500)}
}
export function passageTools(config,reader,section,panel) {
    const dictionary=section(tr('Offline dictionary'))
    const language=node('select')
    language.add(new Option(tr('English'),'en'));language.add(new Option(tr('German'),'de'))
    language.setAttribute('aria-label',tr('Dictionary language'))
    const picker=node('input')
    picker.type='file';picker.accept='.tsv,.txt,.zip'
    picker.setAttribute('aria-label',tr('Choose a local dictionary'))
    const word=node('input'), result=node('output'), installed=node('p')
    word.maxLength=256;word.setAttribute('aria-label',tr('Word'))
    result.setAttribute('aria-live','polite');result.dir='auto';result.style.whiteSpace='pre-wrap'
    const missing=()=>tr('Choose a UTF-8 tab-separated or StarDict ZIP dictionary for this language.')
    let token=0
    async function refresh() {
        const generation=++token
        result.textContent=''
        try {
            const file=await localDictionary(config.userKey,language.value)
            if(generation===token) installed.textContent=file?.name||missing()
        } catch {installed.textContent=tr('Local dictionary storage is unavailable.')}
    }
    async function lookup() {
        const generation=++token
        try {
            const file=await localDictionary(config.userKey,language.value)
            if(generation!==token) return
            if(!file) {result.textContent=missing();return}
            const value=await definition(file,word.value)
            if(generation===token) result.textContent=value||tr('Word not found in this dictionary.')
        } catch {if(generation===token) result.textContent=tr('This dictionary could not be read.')}
    }
    dictionary.append(language,installed,picker,button(tr('Remove dictionary'),async()=>{
        try {await localDictionary(config.userKey,language.value,null);picker.value='';await refresh()} catch {installed.textContent=tr('Local dictionary storage is unavailable.')}
    }),word,button(tr('Look up'),lookup),result)
    picker.onchange=async()=>{
        const file=picker.files[0]
        if(!file) return
        if(file.size>64*1024*1024) {installed.textContent=tr('The dictionary exceeds 64 MiB.');return}
        try {await localDictionary(config.userKey,language.value,file);await refresh()} catch {installed.textContent=tr('Local dictionary storage is unavailable.')}
    }
    language.onchange=refresh
    dictionary.ontoggle=()=>{
        if(dictionary.open) {word.value=reader.selection()?.quote?.trim().slice(0,256)||'';void refresh()}
        else ++token
    }
    word.onkeydown=e=>{if(e.key==='Enter'){e.preventDefault();void lookup()}}
    if(!reader.speech) return

    const area=section(tr('Read aloud')), voices=node('select'), speed=node('select'), status=node('output')
    voices.setAttribute('aria-label',tr('Installed voice'));speed.setAttribute('aria-label',tr('Reading speed'))
    for(const rate of [0.75,1,1.25,1.5,2]) speed.add(new Option(rate+'×',rate))
    speed.value='1'
    const engine=globalThis.speechSynthesis
    const savedKey='library-speech:'+config.userKey
    const scope=()=>config.item+':'+config.revision+':'+reader.point().section
    let pos=null, speaking=false, seq=0, voiceList=[], utterance
    function updateVoices() {
        const prior=voices.value
        voiceList=(engine?.getVoices()||[]).filter(v=>v.localService)
        voices.replaceChildren(...voiceList.map(v=>new Option(v.name+' · '+v.lang,v.voiceURI)))
        const preferred=voiceList.find(v=>v.voiceURI===prior)||voiceList.find(v=>v.lang.split('-')[0]===reader.speech.lang.split('-')[0])
        if(preferred) voices.value=preferred.voiceURI
        resume.disabled=play.disabled=!voices.length
        if(!voices.length) status.textContent=tr('No installed offline voice is available in this browser.')
    }
    function stop(remember=true) {
        ++seq
        if(speaking) engine.cancel()
        speaking=false
        if(remember && pos!==null) storage(savedKey,null,{scope:scope(),pos})
        pause.disabled=true
    }
    function speak(begin) {
        stop(false)
        const voice=voiceList.find(v=>v.voiceURI===voices.value)
        if(!voice || !engine) return
        const generation=seq,section=scope()
        function next(offset) {
            if(seq!==generation) return
            if(scope()!==section){stop(false);pos=null;return}
            const s=sentenceAt(reader.speech.text(),offset,voice.lang)
            if(!s) {stop(false);pos=null;storage(savedKey,null,{});status.textContent=tr('End of section');return}
            pos=s.start;speaking=true;pause.disabled=false
            utterance=new SpeechSynthesisUtterance(s.text)
            utterance.voice=voice;utterance.lang=voice.lang;utterance.rate=Number(speed.value)
            utterance.onstart=()=>{if(generation===seq){reader.speech.highlight(s.start,s.end);status.textContent=s.text;storage(savedKey,null,{scope:scope(),pos})}}
            utterance.onend=()=>next(s.end)
            utterance.onerror=()=>{if(generation===seq){stop();status.textContent=tr('Speech stopped. Check the installed voice.')}}
            engine.speak(utterance)
        }
        next(begin)
    }
    const play=button(tr('Read from passage'),()=>{const p=reader.selection()||reader.point();speak(p.start);panel.close()})
    const pause=button(tr('Pause'),()=>{stop();status.textContent=tr('Paused')})
    const resume=button(tr('Resume'),()=>{
        const saved=storage(savedKey,null)
        speak(pos??(saved?.scope===scope()?saved.pos:reader.point().start))
        if(speaking) panel.close()
    })
    pause.disabled=true; status.setAttribute('aria-live','off')
    area.append(node('p',tr('Speech uses an installed voice on this device.')),voices,speed,play,pause,resume,status)
    area.ontoggle=()=>{if(area.open){updateVoices();resume.disabled=play.disabled}}
    speed.onchange=voices.onchange=()=>{if(speaking) speak(pos)}
    engine?.addEventListener('voiceschanged',updateVoices)
    document.addEventListener('keydown',e=>{
        if(e.altKey && e.shiftKey && e.code==='KeyR'){
            e.preventDefault()
            if(speaking) pause.click()
            else {updateVoices();if(voiceList.length) resume.click()}
        }
    })
    window.addEventListener('pagehide',()=>{stop();engine?.removeEventListener('voiceschanged',updateVoices)},{once:true})
}
