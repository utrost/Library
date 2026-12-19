import { mount, flushPromises, enableAutoUnmount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import FilingWorkbench from './FilingWorkbench.vue'

enableAutoUnmount(afterEach)
afterEach(() => {
  vi.unstubAllGlobals()
  history.replaceState(null, '', '/')
})

it('regroups a reviewed book immediately and leaves unresolved books in Intake', async () => {
  const roots = [{ id: 8, label: 'History' }, { id: 9, label: 'Travel' }]
  const reviewed = [1, 2, 3].map(id => ({ id, title: 'Book ' + id, decisionId: id + 10, genres: [] }))
  const api = vi.fn(async url => ({ ok: true, json: async () => url.endsWith('/browse') ? { roots } : url.endsWith('/reviewedPreview') ? { id: 'preview',rows:[],counts:{},status:'review' } : [] }))
  vi.stubGlobal('fetch', api)
  const page = mount(FilingWorkbench, { props: { itemIds: [], reviewed, requestToken: 'test' } })
  await flushPromises()
  const unassigned = () => page.findAll('section section').find(section => section.get('h4').text().startsWith('Choose a shelf'))
  await unassigned().findAll('select')[1].setValue('8')
  await unassigned().findAll('select')[1].setValue('9')
  expect(page.findAll('h4').map(h => h.text())).toEqual(['History (1)', 'Travel (1)', 'Choose a shelf (1)'])
  await page.findAll('button').find(button => button.text() === 'Preview move').trigger('click')
  await flushPromises()
  const request = api.mock.calls.find(([url]) => url.endsWith('/reviewedPreview'))
  expect(JSON.parse(request[1].body).rows).toEqual([{ id:1, decision:11, target:8 }, { id:2, decision:12, target:9 }])
})

it.each([['selected', [4, 5], '/preview'], ['matching', [], '/filing-matching-preview']])('previews %s books in author folders', async (scope, itemIds, endpoint) => {
  const roots = [{ id: 8, label: 'English fiction', path: '/Fiction' }]
  const api = vi.fn(async (url, request) => ({
    ok: true,
    json: async () => url.endsWith('/browse')
      ? (JSON.parse(request.body).rootId ? { folders: [], writable: true } : { roots })
      : url.endsWith(endpoint) ? { id: 'authors', rows: [], counts: {}, status: 'review' } : [],
  }))
  vi.stubGlobal('fetch', api)
  const page = mount(FilingWorkbench, { props: { itemIds, filters: { title: 'Book' }, requestToken: 'test' } })
  await flushPromises()
  const select = label => page.findAll('label').find(node => node.text().startsWith(label)).get('select')
  expect(select('Books to move').element.value).toBe(scope)
  await select('Destination shelf').setValue('8')
  await flushPromises()
  const toggle = page.findAll('label').find(node => node.text().startsWith('File into author folders'))
  await toggle.get('input').setValue(true)
  await select('Author folder layout').setValue('initial')
  await page.findAll('label').find(node => node.text().startsWith('Rename files when filing')).get('input').setValue(true)
  await select('Filename convention').setValue('author-title-year')
  await page.findAll('button').find(button => button.text() === 'Preview move').trigger('click')
  await flushPromises()
  const request = api.mock.calls.find(([url]) => url.endsWith(endpoint))
  expect(JSON.parse(request[1].body)).toEqual({ rootId: 8, path: '/Fiction', name: '', authorLayout: 'initial', rename: 'author-title-year', ...(itemIds.length ? { ids: itemIds } : { title: 'Book' }) })
})

it.each(['list', 'review'])('recovers the same %s after a non-JSON maintenance response', async destination => {
  const id = destination === 'review' ? 'persisted-job' : ''
  history.replaceState(null, '', '/?moves=1' + (id ? '&filing=' + id : ''))
  const api = vi.fn()
    .mockResolvedValueOnce(new Response('Nextcloud maintenance in progress', { status: 403 }))
    .mockResolvedValueOnce(Response.json(id ? {id,status:'review',rows:[],counts:{}} : []))
  vi.stubGlobal('fetch', api)
  const page = mount(FilingWorkbench, { props: {itemIds:[],historyOnly:true,requestToken:'test'} })
  await flushPromises()
  expect(page.get('[role="alert"]').text()).toContain('Refresh to try again')
  expect(page.text()).not.toContain('No moves yet.')
  await page.findAll('button').find(button => button.text() === 'Refresh').trigger('click')
  await flushPromises()
  expect(page.find('[role="alert"]').exists()).toBe(false)
  expect(api.mock.calls.map(([url]) => url.split('/').pop())).toEqual(Array(2).fill(id ? 'show' : 'recent'))
  expect(page.text()).toContain(id ? 'Review move' : 'No moves yet.')
  if (id) expect(JSON.parse(api.mock.calls[1][1].body).job).toBe(id)
})
