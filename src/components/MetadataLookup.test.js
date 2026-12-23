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
  expect(fetch).not.toHaveBeenCalled()
  await wrapper.get('form').trigger('submit'); await flushPromises()
  await wrapper.get('.library-metadata-lookup-results button').trigger('click'); await flushPromises()
  return wrapper
}
it('shows readable language evidence and comparison, staging only after approval', async () => {
  const staged = vi.fn()
  const wrapper = await compare({ editionId: 'OL1M', url: 'https://openlibrary.org/books/OL1M', fields: { language: 'de; en' }, languages: ['ger', 'eng'] }, 'fr; en', staged)
  expect(wrapper.text()).toContain('German, English')
  expect(wrapper.get('.library-metadata-lookup-field').text()).toContain('French, English')
  expect(wrapper.get('.library-metadata-lookup-field').text()).toContain('German, English')
  expect(wrapper.text()).toContain('The suggested language differs from this book')
  expect(staged).not.toHaveBeenCalled()
  await wrapper.get('input[type=checkbox]').setValue(true)
  await wrapper.findAll('button').find(button => /^Add \d+ fields? to draft$/.test(button.text())).trigger('click')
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
  const fetch = vi.fn(async url => {
    if (url.endsWith('/last-run')) return response({ run: null })
    if (url.endsWith('/edition')) return response({ provider: 'DNB', editionId: '123456789X', url: 'https://d-nb.info/123456789X', fields: { publisher: 'Fixture Verlag' }, lookup: { jobId: 'd'.repeat(32), reviewVersion: 1 } })
    return response({ results: [{ provider: 'DNB', editionId: '123456789X', title: 'Fixture book', url: 'https://d-nb.info/123456789X' }] })
  })
  vi.stubGlobal('fetch', fetch)
  const wrapper = mount(MetadataLookup, { props: { onStage: staged, item: { id: 1, title: 'Fixture book' }, draft: { publisher: '', identifiers: [] }, baseUrl: '/apps/library', requestToken: 'fixture-token' } })
  expect(wrapper.findAll('select')[1].findAll('option').map(option => option.attributes('value'))).toEqual(['isbn', 'title'])
  await wrapper.get('select').setValue('dnb')
  expect(fetch.mock.calls.every(([url]) => url.endsWith('/last-run'))).toBe(true)
  expect(wrapper.text()).toContain('Search DNB (German National Library)')
  await wrapper.get('form').trigger('submit'); await flushPromises()
  expect(fetch.mock.calls.find(([url]) => url.endsWith('/metadata-lookup'))[1].body.get('provider')).toBe('dnb')
  await wrapper.get('.library-metadata-lookup-results button').trigger('click'); await flushPromises()
  expect(fetch.mock.calls.find(([url]) => url.endsWith('/edition'))[1].body.get('editionId')).toBe('123456789X')
  expect(staged).not.toHaveBeenCalled()
  expect(wrapper.find('.library-lookup-cover').exists()).toBe(false)
  await wrapper.get('input[type=checkbox]').setValue(true)
  await wrapper.findAll('button').find(button => /^Add \d+ fields? to draft$/.test(button.text())).trigger('click')
  expect(staged).toHaveBeenCalledExactlyOnceWith({ publisher: 'Fixture Verlag' }, { jobId: 'd'.repeat(32), reviewVersion: 1, fields: ['publisher'] })
})
it('searches LoC only on request and stages LoC proposals with their approval', async () => {
  const staged = vi.fn()
  const fetch = vi.fn(async url => {
    if (url.endsWith('/last-run')) return response({ run: null })
    if (url.endsWith('/edition')) return response({ provider: 'Library of Congress', editionId: '2025000001', url: 'https://lccn.loc.gov/2025000001', fields: { publisher: 'Fixture Press' }, lookup: { jobId: 'd'.repeat(32), reviewVersion: 1 } })
    return response({ results: [{ provider: 'Library of Congress', editionId: '2025000001', title: 'Fixture book', url: 'https://lccn.loc.gov/2025000001' }] })
  })
  vi.stubGlobal('fetch', fetch)
  const wrapper = mount(MetadataLookup, { props: { onStage: staged, item: { id: 1, title: 'Fixture book' }, draft: { publisher: '', identifiers: [] }, baseUrl: '/apps/library', requestToken: 'fixture-token' } })
  expect(wrapper.findAll('select')[1].findAll('option').map(option => option.attributes('value'))).toEqual(['isbn', 'title'])
  await wrapper.get('select').setValue('loc')
  expect(fetch.mock.calls.every(([url]) => url.endsWith('/last-run'))).toBe(true)
  expect(wrapper.text()).toContain('Search Library of Congress')
  await wrapper.get('form').trigger('submit'); await flushPromises()
  expect(fetch.mock.calls.find(([url]) => url.endsWith('/metadata-lookup'))[1].body.get('provider')).toBe('loc')
  await wrapper.get('.library-metadata-lookup-results button').trigger('click'); await flushPromises()
  expect(fetch.mock.calls.find(([url]) => url.endsWith('/edition'))[1].body.get('editionId')).toBe('2025000001')
  expect(staged).not.toHaveBeenCalled()
  expect(wrapper.find('.library-lookup-cover').exists()).toBe(false)
  await wrapper.get('input[type=checkbox]').setValue(true)
  await wrapper.findAll('button').find(button => /^Add \d+ fields? to draft$/.test(button.text())).trigger('click')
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
  expect(wrapper.get('input').element.value).toBe('9780306406157')
  expect(wrapper.text()).toContain('ISBN suggested from the saved title')
  await wrapper.get('select').setValue('googlebooks')
  expect(wrapper.get('button[type=submit]').element.disabled).toBe(true)
  expect(wrapper.text()).toContain('Add your Google Books API key')
  await wrapper.get('form').trigger('submit')
  expect(fetch.mock.calls.every(([url]) => url.endsWith('/last-run'))).toBe(true)
  await wrapper.setProps({ item: { ...item, metadataRevision: 'next', identifiers: [{ scheme: 'isbn', displayValue: '0306406152' }] } })
  expect(wrapper.get('input').element.value).toBe('0306406152')
  expect(wrapper.text()).not.toContain('ISBN suggested from the saved title')
})

it('cancels a pending search and ignores its late response', async () => {
  let signal, finish
  const fetch = vi.fn((url, options) => {
    if (url.endsWith('/last-run')) return Promise.resolve(response({ run: null }))
    signal = options.signal
    return new Promise(resolve => { finish = resolve })
  })
  vi.stubGlobal('fetch', fetch)
  const wrapper = mount(MetadataLookup, { props: { item: { id: 1, title: 'Book' }, draft: {},
    baseUrl: '/book', requestToken: 'fixture' } })
  await wrapper.get('form').trigger('submit')
  expect(signal.aborted).toBe(false)
  await wrapper.findAll('button').find(button => button.text() === 'Cancel').trigger('click')
  expect(signal.aborted).toBe(true)
  finish(response({ results: [{ editionId: 'stale', title: 'Late result' }] }))
  await flushPromises()
  expect(wrapper.text()).not.toContain('Late result')
})

it('compares a single exact ISBN result and saves only selected details on request', async () => {
  const save = vi.fn()
  const lookup = { jobId: 'a'.repeat(32), reviewVersion: 1, fileEligible: true }
  const exact = { editionId: 'OL1M', title: 'Provider title', match: 'isbn', isbn: ['9780140328721'] }
  const fetch = vi.fn(async url => {
    if (url.endsWith('/last-run')) return response({ run: null })
    if (url.endsWith('/edition')) return response({ ...exact, fields: { title: 'Provider title', publisher: 'Fixture Press' }, lookup })
    return response({ results: [exact] })
  })
  vi.stubGlobal('fetch', fetch)
  const wrapper = mount(MetadataLookup, { props: {
    item: { id: 1, title: 'Current title' },
    draft: { title: 'Current title', identifiers: [{ scheme: 'isbn', displayValue: '0-14-032872-6' }] },
    baseUrl: '/book', requestToken: 'fixture', canSave: true, onSave: save,
  } })
  expect(fetch).not.toHaveBeenCalled()
  await wrapper.get('form').trigger('submit')
  await flushPromises()
  expect(fetch.mock.calls.map(([url]) => url).filter(url => !url.endsWith('/last-run'))).toEqual(['/book/metadata-lookup', '/book/metadata-lookup/edition'])
  expect(wrapper.get('input[value="publisher"]').element.checked).toBe(true)
  expect(wrapper.get('input[value="title"]').element.checked).toBe(false)
  expect(wrapper.get('input[value^="isbn:"]').element.checked).toBe(false)
  expect(save).not.toHaveBeenCalled()
  expect(wrapper.get('.library-lookup-search').element.style.display).toBe('none')
  await wrapper.get('input[value="title"]').setValue(true)
  await wrapper.get('.library-lookup-save label input').setValue(true)
  const button = wrapper.findAll('button').find(button => button.text() === 'Save metadata')
  await button.trigger('click')
  expect(save).toHaveBeenCalledExactlyOnceWith({ title: 'Provider title', publisher: 'Fixture Press' },
    { ...lookup, fields: ['title', 'publisher'], destination: 'file' }, true)
  expect(wrapper.get('input[value="title"]').element.checked).toBe(true)
  await wrapper.findAll('button').find(button => button.text() === 'Back to results').trigger('click')
  expect(wrapper.get('.library-lookup-search').element.style.display).not.toBe('none')
  expect(wrapper.find('.library-metadata-lookup-review').exists()).toBe(false)
  expect(fetch.mock.calls.filter(([url]) => url.endsWith('/edition'))).toHaveLength(1)
})

it('shows provider failure beside the comparison that failed and clears it on a successful retry', async () => {
  const candidates = [
    { editionId: 'book1', title: 'First edition' },
    { editionId: 'book2', title: 'Second edition' },
  ]
  let unavailable = true
  vi.stubGlobal('fetch', vi.fn(async url => {
    if (url.endsWith('/last-run')) return response({ run: null })
    if (!url.endsWith('/edition')) return response({ results: candidates })
    if (unavailable) return { ok: false, status: 502, json: async () => ({ error: 'provider_unavailable' }) }
    return response({ ...candidates[1], fields: { publisher: 'Fixture Press' } })
  }))
  const wrapper = mount(MetadataLookup, { props: {
    item: { id: 1, title: 'Book' }, draft: {}, baseUrl: '/book', requestToken: 'fixture',
    options: { defaultProvider: 'googlebooks' },
  } })
  await wrapper.get('form').trigger('submit')
  await flushPromises()
  const [first, second] = wrapper.findAll('.library-metadata-lookup-results > li')
  await second.get('button').trigger('click')
  await flushPromises()
  expect(first.find('[role="alert"]').exists()).toBe(false)
  expect(second.get('[role="alert"]').text()).toContain('Google Books is unavailable')
  unavailable = false
  await second.get('button').trigger('click')
  await flushPromises()
  expect(second.find('[role="alert"]').exists()).toBe(false)
  expect(wrapper.get('.library-metadata-lookup-review').text()).toContain('Fixture Press')
})

it('leaves a single result requiring comparison when the candidate ISBN differs', async () => {
  const fetch = vi.fn(async () => response({
    results: [{ editionId: 'OL1M', title: 'Another edition', match: 'isbn', isbn: ['9780306406157'] }],
  }))
  vi.stubGlobal('fetch', fetch)
  const wrapper = mount(MetadataLookup, { props: {
    item: { id: 1, title: 'Book', identifiers: [{ scheme: 'isbn', displayValue: '9780140328721' }] },
    draft: {}, baseUrl: '/book', requestToken: 'fixture',
  } })
  await wrapper.get('form').trigger('submit')
  await flushPromises()
  expect(fetch).toHaveBeenCalledTimes(1)
  expect(wrapper.get('.library-metadata-lookup-results button').text()).toBe('Compare edition')
  expect(wrapper.find('.library-metadata-lookup-review').exists()).toBe(false)
})

it('previews the complete default query and preserves an explicitly typed author', async () => {
  const title = 'A long publication title that should remain readable before it is sent to a provider'
  const item = { id: 1, title, creators: 'Unbekannt' }
  const fetch = vi.fn().mockResolvedValue(response({ results: [] }))
  vi.stubGlobal('fetch', fetch)
  const wrapper = mount(MetadataLookup, { props: {
    item, draft: { authorLinks: [{ id: 7, name: 'Unbekannt' }] }, baseUrl: '/book', requestToken: 'fixture',
  } })
  const [titleInput, authorInput] = wrapper.findAll('.library-lookup-inputs input')
  expect(titleInput.element.value).toBe(title)
  expect(authorInput.element.value).toBe('')
  expect(fetch).not.toHaveBeenCalled()
  await authorInput.setValue('Unbekannt')
  await wrapper.setProps({ item: { ...item, metadataRevision: 'next' } })
  expect(authorInput.element.value).toBe('Unbekannt')
  await wrapper.get('form').trigger('submit')
  expect(fetch.mock.calls[0][1].body.get('author')).toBe('Unbekannt')
})

it('keeps staged book fields tied to their provider and explains Comic Vine availability', async () => {
  vi.stubGlobal('fetch', vi.fn(async () => response({ run: null })))
  const options = { enabled: false, configured: false, settings: '/settings/user/library#library-comicvine-key' }
  const wrapper = mount(MetadataLookup, { props: {
    item: { id: 1, title: 'Comic' }, draft: {}, baseUrl: '/book', requestToken: 'fixture',
    options: { defaultProvider: 'loc', providers: ['openlibrary', 'loc'] }, comicVine: options, staged: true,
  } })
  const picker = wrapper.get('select')
  expect(picker.element.value).toBe('loc')
  expect(picker.element.disabled).toBe(true)
  await wrapper.setProps({ staged: false })
  await picker.setValue('comicvine')
  expect(wrapper.get('[role="status"]').text()).toBe('Comic Vine lookup is disabled.')
  await wrapper.setProps({ comicVine: { ...options, enabled: true } })
  expect(wrapper.get('.comic-vine a').attributes('href')).toBe(options.settings)
  expect(fetch).not.toHaveBeenCalled()
})

it('separates additions from replacements and counts the default draft selection', async () => {
  const staged = vi.fn()
  const wrapper = await compare({ fields: { language: 'de', publisher: 'Example Press' }, isbn: ['9783499256356'] }, 'en', staged)
  expect(wrapper.findAll('thead th').map(cell => cell.text())).toEqual(['Field', 'Current', 'Open Library'])
  const [add, replace] = wrapper.findAll('tbody')
  expect(add.get('[scope=rowgroup]').text()).toBe('Add missing details')
  expect(replace.get('[scope=rowgroup]').text()).toBe('Replace existing details')
  expect(add.get('input[value=publisher]').element.checked).toBe(true)
  expect(add.get('input[value^="isbn:"]').element.checked).toBe(false)
  expect(replace.get('input[value=language]').element.checked).toBe(false)
  await replace.get('input').setValue(true)
  await wrapper.findAll('button').find(button => button.text() === 'Add 2 fields to draft').trigger('click')
  expect(staged.mock.calls[0][0]).toEqual({ language: 'de', publisher: 'Example Press' })
  expect(wrapper.emitted('save')).toBeUndefined()
})

it.each([false, true])('sends the chosen Comic Vine destination with file preference %s', async preferFile => {
  const onSave = vi.fn(), onStage = vi.fn()
  const run = { id: 1, name: 'Example series' }
  const issue = { id: 2, number: '2', name: 'Example issue' }
  const review = { fields: { title: issue.name, coverDateLabel: '2026-10' }, credits: [], reviewToken: 'review', fileFields: ['title'] }
  vi.stubGlobal('fetch', vi.fn(async (_url, init) => {
    const query = JSON.parse(init.body)
    return response(query.issue ? review : { rows: [query.run ? issue : run], next: null })
  }))
  const wrapper = mount(MetadataLookup, { props: {
    item: { id: 1 }, draft: {}, baseUrl: '/items/1', requestToken: 'fixture', canSave: true, preferFile, onSave, onStage,
    options: { defaultProvider: 'comicvine' },
    comicVine: { enabled: true, configured: true, defaults: { series: run.name, number: '2' }, url: '/lookup' },
  } })
  await wrapper.get('.comic-vine form').trigger('submit')
  await flushPromises()
  await wrapper.get('.comic-vine-results button').trigger('click')
  await flushPromises()
  const button = name => wrapper.findAll('button').find(candidate => candidate.text() === name)
  const file = wrapper.get('.comic-vine-result label input')
  expect(file.element.checked).toBe(preferFile)
  await file.setValue(true)
  await button('Save metadata').trigger('click')
  await file.setValue(false)
  await button('Save metadata').trigger('click')
  const approval = { comicVineToken: 'review', fields: ['title', 'coverDateLabel'] }
  expect(onSave.mock.calls).toEqual([[review.fields, approval, true], [review.fields, approval, false]])
  await wrapper.get('input[value="title"]').setValue(false)
  expect(button('Save and write to file')).toBeUndefined()
  await button('Save to catalogue').trigger('click')
  expect(onSave.mock.calls.at(-1)).toEqual([{ coverDateLabel: '2026-10' }, { ...approval, fields: ['coverDateLabel'] }, false])
  await button('Edit before saving').trigger('click')
  expect(onStage.mock.calls).toEqual([[{ coverDateLabel: '2026-10' }, { ...approval, fields: ['coverDateLabel'] }]])
})

it('saves an authors-only Google Books replacement after reviewing the edition', async () => {
  const onSave = vi.fn()
  vi.stubGlobal('fetch', vi.fn(async url => {
    if (url.endsWith('/last-run')) return response({ run: null })
    if (url.endsWith('/edition')) return response({ editionId: 'volume1', fields: {}, authors: ['Ada Quill'], lookup: { jobId: 'job', reviewVersion: 1 } })
    return response({ results: [{ editionId: 'volume1', title: 'Example' }] })
  }))
  const wrapper = mount(MetadataLookup, { props: {
    item: { id: 1, title: 'Example', authorSyncStatus: 0 }, draft: { identifiers: [], authorLinks: [{ id: 2, name: 'Unknown' }] },
    options: { defaultProvider: 'googlebooks', providers: ['googlebooks'] }, baseUrl: '/book', requestToken: 'test', onSave, canSave: true,
  } })
  await wrapper.get('form').trigger('submit'); await flushPromises()
  await wrapper.get('.library-metadata-lookup-results button').trigger('click'); await flushPromises()
  const button = name => wrapper.findAll('button').find(candidate => candidate.text() === name)
  await button('Replace Unknown with Ada Quill').trigger('click')
  expect(onSave).not.toHaveBeenCalled()
  await button('Save metadata').trigger('click')
  expect(onSave).toHaveBeenCalledWith(
    { authorLinks: [{ id: null, create: true, name: 'Ada Quill' }] },
    { jobId: 'job', reviewVersion: 1, fields: ['authors'], destination: 'catalogue' }, false)
})
