import { afterEach, expect, it, vi } from 'vitest'
import { mount, flushPromises, enableAutoUnmount } from '@vue/test-utils'
import MetadataLookup from './MetadataLookup.vue'
enableAutoUnmount(afterEach)
afterEach(() => vi.unstubAllGlobals())
const response = data => ({ ok: true, json: async () => data })
async function compare(edition, language = '', onStage = vi.fn()) {
  const fetch = vi.fn(async url => {
    if (url.endsWith('/last-run')) return response({ run: null })
    if (url.endsWith('/edition')) return response({ ...edition, lookup: { jobId: 'a'.repeat(32), reviewVersion: 1 } })
    return response({ results: [{ editionId: 'OL1M', title: 'Example' }] })
  })
  vi.stubGlobal('fetch', fetch)
  const wrapper = mount(MetadataLookup, { attachTo: document.body, props: { onStage, item: { id: 1, title: 'Example' }, draft: { language, identifiers: [] }, baseUrl: '/apps/library', requestToken: 'fixture-token' } })
  wrapper.get('details').element.open = true
  expect(fetch).not.toHaveBeenCalled()
  await wrapper.get('form').trigger('submit'); await flushPromises()
  await wrapper.get('.library-metadata-lookup-results button').trigger('click'); await flushPromises()
  return wrapper
}
it('shows raw language evidence and normalized comparison, staging only after approval', async () => {
  const staged = vi.fn()
  const wrapper = await compare({ editionId: 'OL1M', url: 'https://openlibrary.org/books/OL1M', fields: { language: 'de; en' }, languages: ['ger', 'eng'] }, 'fr; en', staged)
  expect(wrapper.text()).toContain('ger, eng')
  expect(wrapper.get('.library-metadata-lookup-field').text()).toContain('fr; en')
  expect(wrapper.get('.library-metadata-lookup-field').text()).toContain('de; en')
  expect(wrapper.text()).toContain('The suggested language differs from this book')
  expect(staged).not.toHaveBeenCalled()
  await wrapper.get('input[type=checkbox]').setValue(true)
  await wrapper.findAll('button').find(button => button.text() === 'Stage selected details').trigger('click')
  expect(staged).toHaveBeenCalledExactlyOnceWith({ language: 'de; en' }, { jobId: 'a'.repeat(32), reviewVersion: 1, fields: ['language'] })
})
it('retains unsupported language evidence without offering an editable field', async () => {
  const staged = vi.fn()
  const wrapper = await compare({ editionId: 'OL1M', fields: {}, languages: ['3ng'] }, '', staged)
  expect(wrapper.text()).toContain('3ng')
  expect(wrapper.text()).toContain('Unrecognized language evidence')
  expect(wrapper.find('input[type=checkbox]').exists()).toBe(false)
  expect(staged).not.toHaveBeenCalled()
})
it('does not warn about a different language when only the order changes', async () => {
  const wrapper = await compare({ editionId: 'OL1M', fields: { language: 'de; en' }, languages: ['ger', 'eng'] }, 'en; de')
  expect(wrapper.text()).not.toContain('The suggested language differs from this book')
})
it('searches DNB only on request and stages DNB proposals with their approval', async () => {
  const staged = vi.fn()
  const fetch = vi.fn()
    .mockResolvedValueOnce(response({ results: [{ provider: 'DNB', editionId: '123456789X', title: 'Fixture book', url: 'https://d-nb.info/123456789X' }] }))
    .mockResolvedValueOnce(response({ provider: 'DNB', editionId: '123456789X', url: 'https://d-nb.info/123456789X', fields: { publisher: 'Fixture Verlag' }, lookup: { jobId: 'd'.repeat(32), reviewVersion: 1 } }))
  vi.stubGlobal('fetch', fetch)
  const wrapper = mount(MetadataLookup, { props: { onStage: staged, item: { id: 1, title: 'Fixture book' }, draft: { publisher: '', identifiers: [] }, baseUrl: '/apps/library', requestToken: 'fixture-token' } })
  expect(wrapper.findAll('select')[1].findAll('option').map(option => option.attributes('value'))).toEqual(['isbn', 'title'])
  await wrapper.get('select').setValue('dnb')
  expect(fetch).not.toHaveBeenCalled()
  expect(wrapper.text()).toContain('Search DNB (German National Library)')
  expect(wrapper.text()).not.toContain('Other editions requests')
  await wrapper.get('form').trigger('submit'); await flushPromises()
  expect(fetch.mock.calls[0][1].body.get('provider')).toBe('dnb')
  await wrapper.get('.library-metadata-lookup-results button').trigger('click'); await flushPromises()
  expect(fetch.mock.calls[1][1].body.get('editionId')).toBe('123456789X')
  expect(staged).not.toHaveBeenCalled()
  expect(wrapper.find('.library-lookup-cover').exists()).toBe(false)
  await wrapper.get('input[type=checkbox]').setValue(true)
  await wrapper.findAll('button').find(button => button.text() === 'Stage selected details').trigger('click')
  expect(staged).toHaveBeenCalledExactlyOnceWith({ publisher: 'Fixture Verlag' }, { jobId: 'd'.repeat(32), reviewVersion: 1, fields: ['publisher'] })
})
it('searches LoC only on request and stages LoC proposals with their approval', async () => {
  const staged = vi.fn()
  const fetch = vi.fn()
    .mockResolvedValueOnce(response({ results: [{ provider: 'Library of Congress', editionId: '2025000001', title: 'Fixture book', url: 'https://lccn.loc.gov/2025000001' }] }))
    .mockResolvedValueOnce(response({ provider: 'Library of Congress', editionId: '2025000001', url: 'https://lccn.loc.gov/2025000001', fields: { publisher: 'Fixture Press' }, lookup: { jobId: 'd'.repeat(32), reviewVersion: 1 } }))
  vi.stubGlobal('fetch', fetch)
  const wrapper = mount(MetadataLookup, { props: { onStage: staged, item: { id: 1, title: 'Fixture book' }, draft: { publisher: '', identifiers: [] }, baseUrl: '/apps/library', requestToken: 'fixture-token' } })
  expect(wrapper.findAll('select')[1].findAll('option').map(option => option.attributes('value'))).toEqual(['isbn', 'title'])
  await wrapper.get('select').setValue('loc')
  expect(fetch).not.toHaveBeenCalled()
  expect(wrapper.text()).toContain('Search Library of Congress')
  expect(wrapper.text()).not.toContain('Other editions requests')
  await wrapper.get('form').trigger('submit'); await flushPromises()
  expect(fetch.mock.calls[0][1].body.get('provider')).toBe('loc')
  await wrapper.get('.library-metadata-lookup-results button').trigger('click'); await flushPromises()
  expect(fetch.mock.calls[1][1].body.get('editionId')).toBe('2025000001')
  expect(staged).not.toHaveBeenCalled()
  expect(wrapper.find('.library-lookup-cover').exists()).toBe(false)
  await wrapper.get('input[type=checkbox]').setValue(true)
  await wrapper.findAll('button').find(button => button.text() === 'Stage selected details').trigger('click')
  expect(staged).toHaveBeenCalledExactlyOnceWith({ publisher: 'Fixture Press' }, { jobId: 'd'.repeat(32), reviewVersion: 1, fields: ['publisher'] })
})

it('compares the current draft with a candidate before any edition request', async () => {
  const fetch = vi.fn().mockResolvedValue(response({ results: [
    { editionId: 'OL1M', title: 'Fixture', languages: ['ger'], isbn: ['9780140328721'] },
    { editionId: 'OL2M', title: 'Unknown evidence', languages: ['3ng'], isbn: [] },
  ] }))
  vi.stubGlobal('fetch', fetch)
  const wrapper = mount(MetadataLookup, { props: { item: { title: 'Fixture' },
    draft: { language: 'EN', identifiers: [{ scheme: 'isbn', displayValue: '0-14-032872-6' }] }, baseUrl: '/library', requestToken: 'fixture' } })
  await wrapper.get('form').trigger('submit')
  await flushPromises()
  const rows = wrapper.findAll('.library-metadata-lookup-results li')
  expect(rows[0].text()).toContain('ISBN matches')
  expect(rows[0].text()).toContain('Language differs')
  expect(rows[0].get('details').element.open).toBe(false)
  expect(rows[1].text()).not.toMatch(/ISBN matches|ISBN differs|Language differs|Language matches/)
  expect(fetch).toHaveBeenCalledTimes(1)
})

it('seeds a title-derived ISBN locally, prefers a saved ISBN and prevents unconfigured searches', async () => {
  const fetch = vi.fn(async () => response({ run: null }))
  vi.stubGlobal('fetch', fetch)
  const item = { id: 1, title: '9780306406157.pdf' }
  const wrapper = mount(MetadataLookup, { props: { item, draft: { title: 'Edited title' }, baseUrl: '/book', requestToken: 'fixture',
    options: { providers: ['openlibrary'], unavailable: { googlebooks: 'key_missing' } } } })
  await wrapper.vm.openLookup()
  expect(wrapper.get('input').element.value).toBe('9780306406157')
  expect(wrapper.text()).toContain('ISBN suggested from the saved title')
  await wrapper.get('select').setValue('googlebooks')
  expect(wrapper.get('button[type=submit]').element.disabled).toBe(true)
  expect(wrapper.text()).toContain('needs a server API key')
  await wrapper.get('form').trigger('submit')
  expect(fetch.mock.calls.every(([url]) => url.endsWith('/last-run'))).toBe(true)
  await wrapper.setProps({ item: { ...item, metadataRevision: 'next', identifiers: [{ scheme: 'isbn', displayValue: '0306406152' }] } })
  expect(wrapper.get('input').element.value).toBe('0306406152')
  expect(wrapper.text()).not.toContain('ISBN suggested from the saved title')
})

it('cancels a pending search when the lookup closes and ignores its late response', async () => {
  let signal, finish
  const fetch = vi.fn((url, options) => {
    if (url.endsWith('/last-run')) return Promise.resolve(response({ run: null }))
    signal = options.signal
    return new Promise(resolve => { finish = resolve })
  })
  vi.stubGlobal('fetch', fetch)
  const wrapper = mount(MetadataLookup, { props: { item: { id: 1, title: 'Book' }, draft: {},
    baseUrl: '/book', requestToken: 'fixture' } })
  const panel = wrapper.get('details')
  panel.element.open = true
  await panel.trigger('toggle')
  await wrapper.get('form').trigger('submit')
  expect(signal.aborted).toBe(false)
  panel.element.open = false
  await panel.trigger('toggle')
  expect(signal.aborted).toBe(true)
  finish(response({ results: [{ editionId: 'stale', title: 'Late result' }] }))
  await flushPromises()
  expect(wrapper.text()).not.toContain('Late result')
})
