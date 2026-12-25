import { afterEach, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import InlineFileChange from './InlineFileChange.vue'

afterEach(() => { vi.useRealTimers(); vi.unstubAllGlobals() })

it('previews the saved book and moves it only on an explicit click', async () => {
  const calls = []
  vi.stubGlobal('fetch', vi.fn(async (url, options) => {
    const body = JSON.parse(options.body)
    calls.push({ url, body })
    const value = url.endsWith('/refileNow') ? { id: 'job', status: 'finished', rows: [{id:8,status:'moved'}] }
      : body.rename === 'current-shelf' ? { state:'blocked', reason:'pattern' }
        : {state:'ready',source:'/a/old.epub',target:'/b/new.epub',approval:'current'}
    return { ok:true, json:async () => value }
  }))
  const wrapper = mount(InlineFileChange, { props: { item:{id:8}, offer:{item:8,token:'receipt'}, requestToken:'test' } })
  await flushPromises()
  expect(calls.map(call => call.url.split('/').pop())).toEqual(['savedPreview','savedPreview'])
  expect(wrapper.text()).toContain('/a/ → /b/')
  await wrapper.get('button').trigger('click')
  await flushPromises()
  expect(calls[2].body).toEqual({ item:8, token:'receipt', rename:'author-title-year', approval:'current' })
  expect(calls[2].url).toMatch(/refileNow$/)
  expect(wrapper.text()).toContain('Moved')
  expect(wrapper.text()).not.toContain('Refile now')
  wrapper.unmount()
})

it('explains a numbered destination and retries the existing move', async () => {
  const calls = []
  vi.stubGlobal('fetch', async (url, options) => {
    const action = url.split('/').pop()
    calls.push([action, JSON.parse(options.body)])
    const target = '/Books/Title (2).epub'
    const responses = {
      savedPreview: { state: 'ready', numbered: true, source: '/Books/Old.epub', target, approval: 'reviewed' },
      refileNow: { id: 'existing', status: 'finished', rows: [{ status: 'attention', error: 'Destination could not be claimed' }] },
      retry: { id: 'existing', status: 'finished', rows: [{ status: 'moved', numbered: true, target }] },
    }
    return { ok: true, json: async () => responses[action] }
  })
  const wrapper = mount(InlineFileChange, { props: { item: { id: 8 }, offer: { token: 'receipt' } } })
  await flushPromises()
  expect(wrapper.text()).toContain('This numbered name keeps both files.')
  await wrapper.get('button').trigger('click')
  await flushPromises()
  expect(wrapper.text()).toContain('check the destination')
  await wrapper.get('button').trigger('click')
  await flushPromises()
  expect(calls.at(-1)).toEqual(['retry', { job: 'existing' }])
  expect(wrapper.text()).toContain('/Books/Title (2).epub')
  expect(wrapper.text()).not.toContain('Retry move')
  wrapper.unmount()
})
