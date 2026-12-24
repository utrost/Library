import { afterEach, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import AuthorNameQuality from './AuthorNameQuality.vue'

const path = '/apps/library/'
const source = path + '?quality=1&authorReview=1&aqSearch=Example'
const author = { id:7, display:'Zoe Example', sort:'Other, Person', imported:true,
  reasons:['different'], token:'reviewed-evidence', books:[{id:12,title:'First book'}] }
afterEach(() => { vi.unstubAllGlobals(); history.replaceState({},'',path) })

it('preserves the queue on author and book links and submits the reviewed evidence', async () => {
  history.replaceState({},'',source)
  const fetcher = vi.fn().mockResolvedValueOnce({ok:true,json:async()=>({items:[author],next:7})})
    .mockResolvedValueOnce({ok:true}).mockResolvedValueOnce({ok:true,json:async()=>({items:[]})})
  vi.stubGlobal('fetch', fetcher)
  const view = mount(AuthorNameQuality,{props:{catalogueUrl:path,requestToken:'csrf'}})
  await flushPromises()
  expect(fetcher.mock.calls[0][0]).toContain('search=Example')
  expect(view.text()).toContain('Imported sort name')
  expect(view.text()).toContain('Other, Person')
  const link = name => new URL(view.findAll('a').find(a=>a.text()===name).attributes('href'),location.origin)
  expect(link('Review author').searchParams.get('returnTo')).toBe(source)
  expect(link('First book').searchParams.get('returnTo')).toBe(source)
  expect(link('Next').searchParams.get('aqAfter')).toBe('7')
  await view.get('article button').trigger('click')
  await flushPromises()
  const [,options]=fetcher.mock.calls[1]
  expect(options.headers.requesttoken).toBe('csrf')
  expect(JSON.parse(options.body)).toEqual({id:7,token:'reviewed-evidence'})
  expect(view.text()).toContain('No matching author findings.')
  view.unmount()
})
