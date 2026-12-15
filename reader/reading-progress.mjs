/* SPDX-License-Identifier: AGPL-3.0-or-later */
import {button,checkbox,node,storage} from './reading-tools.mjs?v=11'

const tr=s=>globalThis.t?.('library',s)??s
const dayMs=86400000
const minute=60000
const idleAfter=60000
const interval=5000

export function localDay(timestamp) {
    const date=new Date(timestamp)
    return new Date(timestamp-date.getTimezoneOffset()*minute).toISOString().slice(0,10)
}

export function remainingMinutes(milliseconds, units, remaining) {
    if (milliseconds<30000 || units<0.08 || remaining<=0) return null
    return Math.max(1,Math.min(999,Math.ceil(milliseconds/units*remaining/minute)))
}

export function readingProgress(config, area, progress) {
    const key='library-reading-progress:'+config.userKey
    const sampleKey='library-reading-sample:'+config.userKey
    const scope=config.item+':'+config.revision
    const initial={enabled:false,goal:20,days:{}}
    const read=()=>{
        try {
            const saved=JSON.parse(localStorage.getItem(key))
            return saved?.days ? saved : initial
        } catch {return initial}
    }
    const write=value=>localStorage.setItem(key,JSON.stringify(value))
    const enabled=checkbox(area,tr('Track active reading on this device'),read().enabled)
    const goal=node('input')
    goal.type='number';goal.min='1';goal.max='300';goal.value=read().goal
    const goalLabel=node('label',tr('Daily goal in minutes')+' ')
    goalLabel.append(goal)
    const totals=node('p'), estimate=node('p'), notice=node('output')
    notice.setAttribute('role','status')
    const clear=button(tr('Clear reading statistics'),()=>{
        try {
            write({...read(),days:{}})
            storage(sampleKey,null,{})
            reset()
            paint()
        } catch {unavailable()}
    })
    area.append(goalLabel,totals,estimate,clear,notice)
    let lastInput=0, lastTick=Date.now(), active=0, point=progress()
    let record=loadSample()
    function loadSample() {
        const previous=storage(sampleKey,null)
        return previous?.scope===scope && Date.now()-previous.at<dayMs
            ? previous : {scope,ms:0,units:0,at:0}
    }
    const reset=()=>{
        lastInput=0;lastTick=Date.now();active=0;point=progress();record=loadSample()
    }
    const unavailable=()=>{notice.textContent=tr('Reading statistics could not be saved on this device.')}
    const number=new Intl.NumberFormat(document.documentElement.lang || undefined)
    const minutes=ms=>number.format(Math.floor(ms/minute))
    function paint() {
        const data=read(), now=Date.now(), today=localDay(now)
        const week=Object.entries(data.days).filter(([date])=>date>=localDay(now-6*dayMs))
            .reduce((sum,[,ms])=>sum+ms,0)
        enabled.checked=data.enabled
        const elapsed=data.days[today]||0
        goalLabel.hidden=totals.hidden=estimate.hidden=clear.hidden=!data.enabled
        totals.textContent=tr('Minutes today')+' '+minutes(elapsed)+' / '+number.format(data.goal)+' · '+tr('Minutes in the last seven days')+' '+minutes(week)
        const current=progress()
        const book=remainingMinutes(record.ms,record.units,current.total-current.index-(config.epub?current.fraction:1))
        const section=config.epub ? remainingMinutes(record.ms,record.units,1-current.fraction) : null
        estimate.textContent=book===null ? tr('Read a little more to estimate time remaining.')
            : [tr('Estimated minutes left in this book')+' '+number.format(book),
                section===null?'':tr('Estimated minutes left in this section')+' '+number.format(section)].filter(Boolean).join(' · ')
    }
    enabled.onchange=()=>{
        try {
            write({...read(),enabled:enabled.checked})
            if(!enabled.checked) storage(sampleKey,null,{})
            reset()
            if(enabled.checked) lastInput=Date.now()
            paint()
        } catch {enabled.checked=false;unavailable()}
    }
    goal.onchange=()=>{
        try {
            const value=Number(goal.value)
            if(Number.isInteger(value) && value>=1 && value<=300) write({...read(),goal:value})
            goal.value=read().goal
            paint()
        } catch {unavailable()}
    }
    function tick() {
        const now=Date.now(), data=read()
        // Credit only the recent foreground interval following an actual reader interaction.
        const ms=Math.min(now-lastTick,interval,Math.max(0,lastInput+idleAfter-lastTick),Math.max(0,now-lastInput))
        lastTick=now
        if (!data.enabled || !(ms>0) || document.hidden || !document.hasFocus()) {
            active=0;point=progress()
            return
        }
        try {
            const today=localDay(now)
            const days=Object.fromEntries(Object.entries(data.days).filter(([date])=>date>=localDay(now-365*dayMs)))
            days[today]=(days[today]||0)+ms
            write({...data,days})
        } catch {unavailable();return}
        active+=ms
        const current=progress()
        const units=current.index+current.fraction-point.index-point.fraction
        if (units!==0) {
            // Skip backtracking, long jumps, and jumps too fast to estimate reading speed.
            if (units>0 && units<=1 && active>=Math.max(1000,units*15000)) {
                record={scope,at:now,ms:record.ms+active,units:record.units+units}
                storage(sampleKey,null,record)
            }
            active=0;point=current
        }
        if(area.open) paint()
    }
    const interact=event=>{if(event.isTrusted && !document.hidden) lastInput=Date.now()}
    for(const type of ['pointerdown','keydown','wheel','touchstart']) document.addEventListener(type,interact,{passive:true})
    document.addEventListener('visibilitychange',()=>{
        lastTick=Date.now();lastInput=0
        if(!document.hidden && area.open) paint()
    })
    window.addEventListener('storage',event=>{
        if(event.key===key) { reset();paint() }
    })
    window.addEventListener('pagehide',tick)
    setInterval(tick,interval)
    area.addEventListener('toggle',()=>{if(area.open) paint()})
    paint()
}
