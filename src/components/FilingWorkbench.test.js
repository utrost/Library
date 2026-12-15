import { mount, flushPromises, enableAutoUnmount } from '@vue/test-utils'
import { afterEach, expect, it, vi } from 'vitest'
import FilingWorkbench from './FilingWorkbench.vue'

enableAutoUnmount(afterEach)
afterEach(() => vi.unstubAllGlobals())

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
