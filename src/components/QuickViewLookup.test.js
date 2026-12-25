import { afterEach, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, shallowMount } from '@vue/test-utils'
import QuickViewLookup from './QuickViewLookup.vue'

enableAutoUnmount(afterEach)
afterEach(() => vi.unstubAllGlobals())

it('offers a separate refile after a successful author save in Quick View', async () => {
  const item = { id: 8, title: 'Book', metadataRevision: 'old', updateUrl: '/save', canonicalAuthors: [{ id: 2, name: 'Old author' }] }
  const author = { id: 4, name: 'New author' }
  const refreshed = { ...item, metadataRevision: 'new', canonicalAuthors: [author] }
  const offer = { item: 8, token: 'saved' }
  const fetch = vi.fn(async url => ({ ok: true, json: async () =>
    url === '/save' ? { saved: true, refileOffer: offer } : url.endsWith('/sidebar') ? { item: refreshed } : {} }))
  vi.stubGlobal('fetch', fetch)
  const onSaved = vi.fn()
  const wrapper = shallowMount(QuickViewLookup, {
    props: { item, onSaved, requestToken: 'test' },
    global: { stubs: { MetadataLookup: { name: 'MetadataLookup', emits: ['save'], methods: { clearComparison() {} }, template: '<div><slot name="notice" /></div>' } } },
  })
  await flushPromises()
  wrapper.getComponent({ name: 'MetadataLookup' }).vm.$emit('save', { authorLinks: [author] }, { fields: ['authors'] }, false)
  await flushPromises()
  const body = fetch.mock.calls.find(([url]) => url === '/save')[1].body
  expect(body.get('fileChangeApproval')).toBeNull()
  expect(body.get('offerRefile')).toBe('1')
  expect(body.get('saveDestination')).toBe('catalogue')
  expect(JSON.parse(body.get('editorLinks')).authors).toEqual([4])
  expect(wrapper.text()).toContain('Book details saved')
  expect(wrapper.getComponent({ name: 'InlineFileChange' }).props('offer')).toEqual(offer)
  expect(fetch.mock.calls.some(([url]) => url.includes('refileNow'))).toBe(false)
  expect(onSaved).toHaveBeenCalledWith(item, refreshed)
  expect(fetch.mock.calls.some(([url]) => url.includes('authorChangePreview'))).toBe(false)
})

it('retains the queued file outcome and refile offer after a failed sidebar read', async () => {
  const item = { id: 8, title: 'Book', metadataRevision: 'old', updateUrl: '/save', canonicalAuthors: [] }
  const offer = { item: 8, token: 'after-save' }
  const clearComparison = vi.fn()
  let reads = 0
  const fetch = vi.fn(async url => {
    if (url === '/save') return { ok: true, json: async () => ({ saved: true, fileSyncStatus: 'queued', refileOffer: offer }) }
    if (url.endsWith('/sidebar')) return { ok: ++reads > 1, json: async () => ({ item }) }
    return { ok: true, json: async () => ({ outcomes: { stamps: { 8: 'book-context' } } }) }
  })
  vi.stubGlobal('fetch', fetch)
  const wrapper = shallowMount(QuickViewLookup, {
    props: { item, onSaved: vi.fn(), requestToken: 'test' },
    global: { stubs: { MetadataLookup: { name: 'MetadataLookup', emits: ['save'], methods: { clearComparison }, template: '<div><slot name="notice"/></div>' } } },
  })
  await flushPromises()
  wrapper.getComponent({ name: 'MetadataLookup' }).vm.$emit('save', { title: 'Revised' }, { fields: ['title'] }, true)
  await flushPromises()
  const posted = fetch.mock.calls.find(([url]) => url === '/save')[1].body
  expect(posted.get('saveDestination')).toBe('file')
  expect(posted.get('outcomeStamp')).toBe('book-context')
  expect(wrapper.text()).toContain('could not be reloaded')
  await wrapper.findAll('button').find(button => button.text() === 'Retry').trigger('click')
  await flushPromises()
  expect(wrapper.text()).toContain('The file update is queued')
  expect(wrapper.getComponent({ name: 'InlineFileChange' }).props('offer')).toEqual(offer)
  expect(clearComparison).toHaveBeenCalledOnce()
  expect(fetch.mock.calls.filter(([url]) => url === '/save')).toHaveLength(1)
})
