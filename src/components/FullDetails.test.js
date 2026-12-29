import { afterEach, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, shallowMount } from '@vue/test-utils'
import FullDetails from './FullDetails.vue'

enableAutoUnmount(afterEach)
afterEach(() => {
  vi.unstubAllGlobals()
  window.history.replaceState({}, '', '/')
})

it.each([
  ['Open', null, '/apps/library/items/7/read'],
  ['Resume reading', { resumeUrl: '/apps/library/items/7/read#saved-place' }, '/apps/library/items/7/read#saved-place'],
])('offers %s in a new tab while preserving a book details draft', async (label, readingActivity, href) => {
  const catalogueUrl = '/apps/library/'
  window.history.replaceState({}, '', catalogueUrl + '?details=7&edit=1')
  const item = {
    id: 7,
    title: 'The current title',
    publicationType: 'book',
    extension: 'epub',
    scanStatus: 'indexed',
    authorSyncStatus: 0,
    seriesSyncStatus: 0,
    coverUrl: '/apps/library/items/7/cover',
    openUrl: '/apps/library/items/7/read',
    recordOpenUrl: '/apps/library/items/7/opened',
    readingActivity,
  }
  const endpoints = {
    '/apps/library/items/7/sidebar': { item },
    '/apps/library/items/7/details-context': { actions: {}, comments: { count: 0 }, file: { fileId: 7 } },
    [item.recordOpenUrl]: {},
  }
  const fetch = vi.fn(async url => ({ ok: url in endpoints, json: async () => endpoints[url] }))
  vi.stubGlobal('fetch', fetch)
  const editor = shallowMount(FullDetails, { props: { itemId: '7', catalogueUrl, requestToken: 'test-token' } })
  await flushPromises()

  const title = editor.get('#library-full-details-metadata-form input[required]')
  await title.setValue('An unsaved title')
  const link = editor.get('.library-full-details-actions > a[target="_blank"]')
  expect(link.text()).toBe(label)
  expect(link.attributes('href')).toBe(href)
  expect(link.attributes('rel')).toBe('noopener')
  link.element.addEventListener('click', event => event.preventDefault(), { once: true })
  await link.trigger('click')

  expect(fetch).toHaveBeenCalledWith(item.recordOpenUrl, expect.objectContaining({ method: 'POST' }))
  expect(title.element.value).toBe('An unsaved title')
  expect(editor.text()).toContain('Save metadata')
})

it('keeps the file result and retries only the read after a committed metadata edit', async () => {
  const catalogueUrl = '/apps/library/'
  window.history.replaceState({}, '', catalogueUrl + '?details=7&edit=1')
  const item = { id: 7, title: 'Book', coverUrl: '/cover', publicationType: 'book', extension: 'epub', updateUrl: '/save', metadataRevision: 'old' }
  const context = { actions: {}, comments: { count: 0 }, file: { fileId: 7 }, outcomes: { stamps: { 7: 'reviewed' } } }
  let reads = 0
  const fetch = vi.fn(async url => {
    if (url === '/save') return { ok: true, json: async () => ({ saved: true, fileSyncStatus: 'unavailable' }) }
    if (url.endsWith('/sidebar')) return { ok: ++reads !== 2, json: async () => ({ item }) }
    return { ok: true, json: async () => context }
  })
  vi.stubGlobal('fetch', fetch)
  const editor = shallowMount(FullDetails, { props: { itemId: '7', catalogueUrl, requestToken: 'test' } })
  await flushPromises()
  await editor.get('#library-full-details-metadata-form input[required]').setValue('Revised')
  await editor.get('#library-full-details-metadata-form').trigger('submit')
  await flushPromises()
  expect(editor.text()).toContain('could not be reloaded')
  await editor.findAll('button').find(button => button.text() === 'Retry').trigger('click')
  await flushPromises()
  expect(editor.text()).toContain('File sync is unavailable for this book')
  const writes = fetch.mock.calls.filter(([url]) => url === '/save')
  expect(writes).toHaveLength(1)
  expect(writes[0][1].body.get('outcomeStamp')).toBe('reviewed')
})

it.each(['two-way', 'import'])('follows the %s shelf after a one-save catalogue exception', async mode => {
  const catalogueUrl = '/apps/library/'
  window.history.replaceState({}, '', catalogueUrl + '?details=7&edit=1')
  const item = { id: 7, title: 'Book', coverUrl: '/cover', publicationType: 'book', extension: 'epub', updateUrl: '/save', metadataRevision: 'old' }
  const context = { actions: {}, comments: { count: 0 }, file: { fileId: 7 }, shelfSync: { mode, status: 'pending' } }
  const destinations = []
  vi.stubGlobal('fetch', vi.fn(async (url, options) => {
    if (url === '/save') {
      destinations.push(options.body.get('saveDestination'))
      item.title = options.body.get('title')
      return { ok: true, json: async () => ({ saved: true }) }
    }
    return { ok: true, json: async () => url.endsWith('/sidebar') ? { item } : context }
  }))
  const editor = shallowMount(FullDetails, { props: { itemId: '7', catalogueUrl, requestToken: 'test' } })
  await flushPromises()
  const form = editor.get('#library-full-details-metadata-form')
  await form.get('input[required]').setValue('Local correction')
  expect(editor.find('.library-full-details-savebar-actions input[type=checkbox]').exists()).toBe(false)
  const exception = editor.get('button[value="catalogue-only"]')
  expect(exception.attributes('form')).toBe(form.attributes('id'))
  form.element.dispatchEvent(new SubmitEvent('submit', { bubbles: true, cancelable: true, submitter: exception.element }))
  await flushPromises()
  await form.get('input[required]').setValue('Next edit')
  await form.trigger('submit')
  await flushPromises()
  expect(destinations).toEqual(['catalogue', 'inherit'])
})
