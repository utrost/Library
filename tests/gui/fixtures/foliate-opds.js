// SPDX-License-Identifier: AGPL-3.0-or-later
// Append to the installed Foliate launcher after pkg.useResource initialization.
import Adw from 'gi://Adw'
import WebKit from 'gi://WebKit'
Adw.init()
await import(pkg.moduleuri('library.js'))
const builder=new Gtk.Builder()
builder.add_from_string('<interface><object class="FoliateOPDSView" id="catalogue"/></interface>',-1)
const view=builder.get_object('catalogue')
const win=new Adw.Window({default_width:640,default_height:600,content:view})
win.present()
view.init()
const endpoint=GLib.getenv('SYNTH_URL')
const match = /^http:\/\/127\.0\.0\.1:(\d+)$/.exec(endpoint)
if (!match) throw Error('Use a disposable loopback HTTP endpoint')
const port = Number(match[1])
let authCount=0
view.child.connect('authenticate',(_,req)=>{
    if(req.get_host()!=='127.0.0.1' || req.get_port()!==port || req.is_retry()) {req.cancel();return true}
    req.authenticate(WebKit.Credential.new(GLib.getenv('SYNTH_USER'),GLib.getenv('SYNTH_PASS'),WebKit.CredentialPersistence.FOR_SESSION))
    authCount++
    return true
})
const sleep=ms=>new Promise(resolve=>GLib.timeout_add(GLib.PRIORITY_DEFAULT,ms,()=>{resolve();return GLib.SOURCE_REMOVE}))
async function until(exp) {
    for(let i=0;i<100;i++){
        try{if(await view.child.eval(exp))return}catch{}
        await sleep(100)
    }
    const state=await view.child.eval('({title:document.title,error:document.querySelector("#error p")?.textContent?.slice(0,320),links:[...document.querySelectorAll("opds-nav,opds-pub")].map(e=>[e.tagName,e.getAttribute("heading")]).slice(0,8)})')
    throw Error('Timed out at '+exp+' '+JSON.stringify(state))
}
// Substitute only the desktop save dialog. The stock widget still generates the acquisition request.
const output=GLib.getenv('SYNTH_OUTPUT')
let downloaded=false, transferError=false
view.download=({href})=>{
    if(!href.startsWith(endpoint+'/apps/library/opds/'))throw Error('Unexpected acquisition target')
    const transfer=view.child.download_uri(href)
    transfer.connect('decide-destination',d=>{d.set_destination(output);return true})
    transfer.connect('finished',()=>{downloaded=true})
    transfer.connect('failed',()=>{transferError=true})
}
try{
    view.load(endpoint+'/apps/library/opds')
    await until('document.querySelectorAll("opds-nav").length>0')
    print('Stock Foliate parsed navigation feed')
    await view.child.run('location.assign([...document.querySelectorAll("opds-nav")].find(x=>x.getAttribute("heading")==="Books").getAttribute("href"))')
    await until('!!document.querySelector("opds-pub")')
    print('Stock Foliate browsed publications')
    view.search()
    await until('!!document.querySelector("#search input[data-param]")')
    await view.child.run('document.querySelector("#search input[data-param]").value="Reader";document.querySelector("#search form").requestSubmit()')
    await until('location.search.includes("Reader") && !!document.querySelector("opds-pub")')
    await view.child.run('location.assign(document.querySelector("opds-pub").getAttribute("href"))')
    await until('!!document.querySelector("opds-pub-full [slot=actions] button")')
    await view.child.run('document.querySelector("opds-pub-full [slot=actions] button").click()')
    for(let i=0;i<100 && !downloaded && !transferError;i++)await sleep(100)
    if(!downloaded||transferError)throw Error('No completed WebKit download')
    print('Stock Foliate searched, selected a book and downloaded the original; authentication prompts '+authCount)
}finally{win.destroy()}
