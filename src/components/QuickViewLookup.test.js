import { afterEach, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, shallowMount } from '@vue/test-utils'
import QuickViewLookup from './QuickViewLookup.vue'

enableAutoUnmount(afterEach)
afterEach(() => vi.unstubAllGlobals())

it.each([false, true])('saves a lookup author from Quick View with direct refile %s', async move => {
  const item = { id: 8, title: 'Book', metadataRevision: 'old', updateUrl: '/save', canonicalAuthors: [{ id: 2, name: 'Old author' }] }
  const author = { id: 4, name: 'New author' }
  const refreshed = { ...item, metadataRevision: 'new', canonicalAuthors: [author] }
  const job = { id: 'job', status: 'finished', counts: { moved: 1 }, rows: [{ id: 8, status: 'moved' }] }
  const fetch = vi.fn(async url => ({ ok: true, json: async () =>
    url === '/save' ? { saved: true, filingJob: move ? job : null } : url.endsWith('/sidebar') ? { item: refreshed } : {} }))
  vi.stubGlobal('fetch', fetch)
  const onSaved = vi.fn()
  const wrapper = shallowMount(QuickViewLookup, {
    props: { item, onSaved, requestToken: 'test' },
    global: { stubs: { MetadataLookup: { name: 'MetadataLookup', emits: ['save'], methods: { clearComparison() {} }, template: '<div><slot name="notice" /></div>' } } },
  })
  await flushPromises()
  const preview = { state: 'ready', approval: 'a'.repeat(64), mode: 'author-title-year' }
  wrapper.getComponent({ name: 'MetadataLookup' }).vm.$emit('save', { authorLinks: [author] }, { fields: ['authors'] }, false, move ? preview : undefined)
  await flushPromises()
  const body = fetch.mock.calls.find(([url]) => url === '/save')[1].body
  expect(body.get('fileChangeApproval')).toBe(move ? preview.approval : null)
  expect(body.get('fileChangeRule')).toBe(move ? preview.mode : null)
  expect(body.get('queueFileSync')).toBe('0')
  expect(JSON.parse(body.get('editorLinks')).authors).toEqual([4])
  expect(wrapper.text()).toContain(move ? 'Book details saved and file refiled.' : 'Book details saved')
  expect(onSaved).toHaveBeenCalledWith(item, refreshed)
  expect(fetch.mock.calls.some(([url]) => url.includes('authorChangePreview'))).toBe(false)
})
