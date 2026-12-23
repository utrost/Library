import { afterEach, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import MetadataQuality from './MetadataQuality.vue'

const summary = { total:2, counts:{author:2,refile:0,subject:1}, profile:{pins:[],languages:'',cutoff:1700},
  roots:[{id:7,label:'Books',path:'/Books'}], byShelf:{7:1}, pdfs:0,assessed:0 }
const records = [{id:15,title:'First book',path:'/Books/first.pdf'}, {id:19,title:'Second book',path:'/Books/second.pdf'}]
function setup(route,handler,onAction) {
  history.replaceState({},'','/apps/library/?quality=1'+route)
  vi.stubGlobal('fetch',vi.fn(async (url,options)=>{
    const params=new URL(url,location.origin).searchParams
    const response=handler ? handler(params,options) : params.has('queue') ? {items:records,more:false} : summary
    return {ok:response!==null,status:response===null ? 503 : 200,json:async()=>response}
  }))
  return mount(MetadataQuality,{props:{catalogueUrl:'/apps/library/',requestToken:'test-token',onAction}})
}
afterEach(()=>{ vi.unstubAllGlobals(); history.replaceState({},'','/') })
it('restores a scoped queue and only passes selected IDs to provider review',async()=>{
  const onAction=vi.fn()
  const view=setup('&q_queue=author&q_formats=pdf&q_root=7',undefined,onAction)
  await flushPromises()
  expect(fetch.mock.calls.every(([url])=>new URL(url,location.origin).searchParams.get('formats')==='pdf')).toBe(true)
  expect(view.findAll('article')).toHaveLength(2)
  await view.find('article input').setValue(true)
  await view.findAll('button').find(b=>b.text()==='Find book details (1)').trigger('click')
  expect(onAction).toHaveBeenCalledWith('lookup',[15])
  const link=new URL(view.find('article a').attributes('href'),location.origin)
  expect(link.searchParams.get('returnTo')).toContain('q_queue=author')
  expect(link.searchParams.get('returnTo')).toContain('q_formats=pdf')
  await view.findAll('button').find(b=>b.text()==='Skip for now').trigger('click')
  expect(view.findAll('article')).toHaveLength(1)
  expect(view.text()).toContain('Publications with open findings · 2')
  view.unmount()
})
it('keeps unavailable counts separate from zero and allows retry',async()=>{
  let failed=true
  const view=setup('',()=>failed ? null : {...summary,total:0})
  await flushPromises()
  expect(view.get('[role=alert]').text()).toContain('Retry')
  expect(view.text()).not.toContain('No open findings')
  failed=false
  await view.get('[role=alert] button').trigger('click')
  await flushPromises()
  expect(view.text()).toContain('No open findings in this scope.')
  view.unmount()
})
