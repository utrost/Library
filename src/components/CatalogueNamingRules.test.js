import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { register, unregister } from '@nextcloud/l10n'
import german from '../../l10n/de.json'
import CatalogueNamingRules from './CatalogueNamingRules.vue'

enableAutoUnmount(afterEach)
beforeEach(() => register('library', german.translations))
afterEach(() => { unregister('library'); vi.unstubAllGlobals() })
const labels = german.translations

it.each([{}, { ready: 1 }, { ready: 2, excluded: 1, seed: 3 }])('renders a German naming review with selected status counts', async counts => {
  const spec = { convention: 'literal', fields: 'both', filename: 'Issue-', filters: {} }
  const run = { id: 'one', status: 'review', spec, counts, rows: [] }
  vi.stubGlobal('fetch', vi.fn(async () => ({ ok: true, json: async () => run })))
  const wrapper = mount(CatalogueNamingRules, { props: { ids: [], filters: {}, initialRun: 'one' } })
  await flushPromises()
  expect(wrapper.text()).toContain(labels['Leave ambiguous labels for review'] + ' · ' + labels['Printed issue and cover date'])
  expect(wrapper.text()).toContain('Issue-')
  const expected = [counts.ready && labels['Ready to apply'] + ' (' + counts.ready + ')',
    counts.excluded && labels.Excluded + ' (' + counts.excluded + ')'].filter(Boolean).join(' · ')
  expect(wrapper.findAll('p').some(p => p.text() === expected)).toBe(true)
})

it('explains a rejected selection in German', async () => {
  vi.stubGlobal('fetch', vi.fn(async () => ({ ok: false, json: async () => ({ error: 'owned_books_only' }) })))
  const wrapper = mount(CatalogueNamingRules, { props: { ids: [], filters: {}, initialRun: 'one' } })
  await flushPromises()
  expect(wrapper.get('[role="alert"]').text()).toBe(labels['Choose books from your own library.'])
})
