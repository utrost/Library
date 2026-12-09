const {chromium,firefox,webkit}=require('playwright')
const fs=require('node:fs/promises'), http=require('node:http'),path=require('node:path'),zlib=require('node:zlib')
if (!process.argv[2]) throw Error('Supply a synthetic engine fixture directory')
const root=path.resolve(process.argv[2])
;(async()=>{
 const server=http.createServer(async(req,res)=>{
  try{
   const name=decodeURIComponent(new URL(req.url,'http://localhost').pathname)
   if(name==='/'){res.setHeader('content-type','text/html');res.end('<!doctype html><meta charset="utf-8"><div id="view" style="width:640px;height:720px"></div>');return}
   const file=path.resolve(root,'.'+name)
   if(!file.startsWith(root+'/'))throw Error()
   res.setHeader('content-type',name.endsWith('.js')?'application/javascript':name.endsWith('.epub')?'application/epub+zip':'application/octet-stream')
   res.end(await fs.readFile(file))
  }catch{res.statusCode=404;res.end()}
 })
 await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve))
 const url='http://127.0.0.1:'+server.address().port
 let browser
 try{
  browser=await ({chromium,firefox,webkit})[process.argv[3]||'chromium'].launch()
  for(const engine of ['epubjs','foliate'])for(const edition of [2,3]){
   const page=await browser.newPage()
   try{
    await page.goto(url)
    if(engine==='epubjs'){
     await page.addScriptTag({url:url+'/jszip/dist/jszip.min.js'})
     await page.addScriptTag({url:url+'/epubjs/dist/epub.min.js'})
    }
    const result=await page.evaluate(async({engine,edition})=>{
     const src='/Reader-'+edition+'.epub'
     let image,contents,next
     if(engine==='epubjs'){
      const book=ePub(await (await fetch(src)).arrayBuffer());await book.ready
      const rendition=book.renderTo('view',{width:640,height:720})
      await rendition.display()
      image=rendition.getContents()[0].document.querySelector('img')
      contents=book.navigation.toc.length
      next=async()=>{await rendition.display(book.spine.get(1).href);return rendition.getContents()[0].document}
     }else{
      await import('/foliate/view.js')
      const view=document.createElement('foliate-view');view.style.cssText='display:block;width:640px;height:720px';document.querySelector('#view').append(view)
      await view.open(new File([await (await fetch(src)).blob()],'Reader.epub',{type:'application/epub+zip'}))
      await view.goTo(0);contents=view.book.toc.length
      image=view.renderer.getContents()[0].doc.querySelector('img')
      next=async()=>{await view.goTo(1);return view.renderer.getContents()[0].doc}
     }
     if(!image)throw Error('illustration absent')
     await image.decode()
     const pixels=image.naturalWidth
     const second=await next()
     return {contents,pixels,bridge:second.body.textContent.includes('The river turned beneath'),scripts:performance.getEntriesByType('resource').map(e=>e.name).filter(u=>u.endsWith('.js'))}
    },{engine,edition})
    if(!result.bridge || result.contents!==2 || result.pixels!==1)throw Error('Expected two sections and an illustration: '+JSON.stringify(result))
    const sources=await Promise.all([...new Set(result.scripts)].map(u=>fs.readFile(path.join(root,new URL(u).pathname))))
    const bytes=Buffer.concat(sources)
    console.log(JSON.stringify({version:browser.version(),engine,edition,contents:result.contents,illustration:result.pixels,laterChapter:result.bridge,requestedModules:sources.length,jsBytes:bytes.length,combinedGzip:zlib.gzipSync(bytes).length}))
   }finally{await page.close()}
  }
 }finally{if(browser)await browser.close();await new Promise(r=>server.close(r))}
})().catch(err=>{console.error(err.message);process.exitCode=1})
