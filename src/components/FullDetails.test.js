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
  expect(editor.text()).toContain('Save book details')
})
