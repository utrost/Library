import { afterEach, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import MetadataBatchLookup from './MetadataBatchLookup.vue'

vi.mock('../confirm-action.js', () => ({ confirmAction: vi.fn(async () => true) }))

enableAutoUnmount(afterEach)
afterEach(() => vi.unstubAllGlobals())

it('requires an explicit provider and offers only its applicable fields', async () => {
  const fetch = vi.fn().mockResolvedValueOnce({ ok: true, json: async () => ({
    options: {
      providers: ['openlibrary', 'dnb'], unavailable: { googlebooks: 'key_missing' }, defaultProvider: '', limit: 50,
      fieldsByProvider: { openlibrary: ['title', 'language', 'cover'], dnb: ['title', 'language'] },
    }, jobs: [],
  }) }).mockResolvedValueOnce({ ok: true, json: async () => ({ id: 'a'.repeat(32), status: 'running', rows: [], fields: ['title', 'language'], provider: 'dnb' }) })
  vi.stubGlobal('fetch', fetch)
  const wrapper = mount(MetadataBatchLookup, { props: { itemIds: [7], requestToken: 'fixture-token' } })
  await flushPromises()
  expect(fetch).toHaveBeenCalledTimes(1)
  expect(wrapper.find('fieldset').exists()).toBe(false)
  expect(wrapper.get('button[type=submit]').attributes('disabled')).toBeDefined()
  expect(wrapper.text()).toContain('Add your Google Books API key in Personal settings → Library.')
  await wrapper.get('select').setValue('dnb')
  expect(wrapper.findAll('input[type=checkbox]').map(input => input.attributes('value'))).toEqual(['title', 'language'])
  await wrapper.get('form').trigger('submit')
  await flushPromises()
  expect(fetch).toHaveBeenCalledTimes(2)
  const body = JSON.parse(fetch.mock.calls[1][1].body)
  expect(body).toMatchObject({ ids: [7], provider: 'dnb', policy: 'missing', fields: ['title', 'language'] })
})

it('compares candidate evidence against the batch snapshot, including language aliases', async () => {
  const id = 'b'.repeat(32)
  const respond = data => ({ ok: true, json: async () => data })
  const job = { id, status: 'review', provider: 'openlibrary', fields: ['language'], rows: [{
    id: 8, selected: [], title: 'Fixture title', status: 'matches', languageReview: { current: 'DE' },
    bookIsbns: ['9780140328721'], results: [{ editionId: 'OL1M', title: 'Example', languages: ['ger'], isbn: ['9780306406157'] }],
  }] }
  vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce(respond({ options: { providers: [], limit: 50 }, jobs: [{ id, status: 'review' }] })).mockResolvedValueOnce(respond(job)))
  const wrapper = mount(MetadataBatchLookup, { props: { requestToken: 'fixture' } })
  await flushPromises()
  await wrapper.get('li button').trigger('click')
  await flushPromises()
  expect(wrapper.get('.library-metadata-lookup-results').text()).toContain('ISBN differs · Language matches')
})

it('opens a receipt from the apply result and identifies a later edit that blocks Undo', async () => {
  window.history.replaceState({}, '', '/apps/library/?metadataLookup=1')
  const id = 'c'.repeat(32)
  const ready = { id: 12, title: 'Synthetic book', provider: 'openlibrary', status: 'ready', reviewVersion: 2, selected: ['publisher'],
    edition: { fields: { title: 'Synthetic book' } }, results: [], proposals: [{ key: 'publisher', before: 'Old', after: 'New' }] }
  const job = row => ({ id, status: 'review', provider: 'openlibrary', fields: ['publisher'], rows: [row] })
  const applied = { ...ready, status: 'applied', receipt: { before: { publisher: 'Old' }, after: { publisher: 'New' } } }
  const ok = data => ({ ok: true, json: async () => data })
  const fetch = vi.fn().mockResolvedValueOnce(ok({ options: { providers: [], limit: 50 }, jobs: [{ id, status: 'review' }] }))
    .mockResolvedValueOnce(ok(job(ready))).mockResolvedValueOnce(ok(job(applied)))
    .mockResolvedValueOnce({ ok: false, json: async () => ({ error: 'undo_conflict', bookId: 12, fields: ['publisher'] }) })
  vi.stubGlobal('fetch', fetch)
  const wrapper = mount(MetadataBatchLookup, { attachTo: document.body, props: { requestToken: 'fixture' } })
  await flushPromises()
  await wrapper.get('li button').trigger('click'); await flushPromises()
  expect(wrapper.get('.field-change').text()).toContain('Replace')
  await wrapper.findAll('button').find(b => b.text() === 'Apply now').trigger('click'); await flushPromises()
  const outcome = wrapper.get('section[aria-live="polite"]')
  expect(outcome.text()).toContain('Books changed: 1')
  await outcome.findAll('button').find(b => b.text() === 'View receipt').trigger('click'); await flushPromises()
  expect(wrapper.get('#lookup-receipt-12').element.open).toBe(true)
  await outcome.findAll('button').find(b => b.text() === 'Undo').trigger('click'); await flushPromises()
  expect(wrapper.get('[role=alert]').text()).toContain('Cannot undo changes to Synthetic book. Changed since approval: Publisher.')
})

it('undoes eligible batch receipts and reports a later edit without hiding restored books', async () => {
  window.history.replaceState({}, '', '/apps/library/?metadataLookup=1')
  const id = 'd'.repeat(32)
  const receipt = { before: { publisher: 'Old' }, after: { publisher: 'New' } }
  const rows = [
    { id: 21, title: 'First fixture', status: 'applied', reviewVersion: 3, receipt, selected: [] },
    { id: 22, title: 'Later correction', status: 'applied', reviewVersion: 4, receipt, selected: [] },
    { id: 23, title: 'Unapplied fixture', status: 'skipped', reviewVersion: 1, selected: [] },
  ]
  const job = { id, status: 'review', provider: 'openlibrary', fields: ['publisher'], rows: rows.map(row => ({ proposals: [], results: [], ...row })) }
  const [first, second, third] = job.rows
  const after = { ...job, rows: [{ ...first, status: 'undone' }, { ...second, undoFields: ['publisher'] }, third] }
  const ok = data => ({ ok: true, json: async () => data })
  const fetch = vi.fn()
    .mockResolvedValueOnce(ok({ options: { providers: [], limit: 50 }, jobs: [{ id, status: 'review' }] }))
    .mockResolvedValueOnce(ok(job))
    .mockResolvedValueOnce(ok({ job: after, outcomes: [{ id: 21, status: 'undone' }, { id: 22, status: 'conflict' }] }))
  vi.stubGlobal('fetch', fetch)
  const changed = vi.fn()
  const wrapper = mount(MetadataBatchLookup, { attachTo: document.body, props: { requestToken: 'fixture', onChanged: changed } })
  await flushPromises()
  await wrapper.get('li button').trigger('click'); await flushPromises()
  await wrapper.findAll('button').find(button => button.text() === 'Undo catalogue changes in 2 books').trigger('click')
  await flushPromises()
  expect(fetch.mock.calls[2][0]).toContain(`/${id}/undo`)
  expect(JSON.parse(fetch.mock.calls[2][1].body).rows).toEqual([{ id: 21, reviewVersion: 3 }, { id: 22, reviewVersion: 4 }])
  const results = wrapper.get('#library-batch-undo-results')
  expect(results.text()).toContain('First fixture · Undone')
  expect(results.text()).toContain('Cannot undo changes to Later correction. Changed since approval: Publisher.')
  expect(document.activeElement).toBe(results.element)
  expect(changed).toHaveBeenCalledOnce()
})

it('submits the entire selection once and links its file sync without relying on Undo receipts', async () => {
  window.history.replaceState({}, '', '/apps/library/?metadataLookup=1')
  const id = 'a'.repeat(32), syncRun = 'b'.repeat(32)
  const rows = Array.from({ length: 11 }, (_, i) => ({
    id: i + 1, title: 'Book ' + i, provider: 'loc', status: 'ready', reviewVersion: 1,
    selected: ['publisher'], fileEligible: true, edition: { fields: { publisher: 'Press' } }, results: [], proposals: [],
  }))
  const job = { id, status: 'review', provider: 'loc', fields: ['publisher'], retainUndo: false, rows }
  const chunks = []
  const respond = data => ({ ok: true, json: async () => structuredClone(data) })
  vi.stubGlobal('fetch', vi.fn(async (url, init) => {
    if (url.endsWith('/queue-approvals')) {
      const body = JSON.parse(init.body)
      chunks.push(body)
      for (const row of body.parts[id]) Object.assign(rows[row.id - 1], { status: 'applied', changed: true, syncRun })
      return respond({ queued:body.parts[id].length,skipped:0 })
    }
    return respond(url.endsWith(id) ? job : { options: { providers: [], limit: 50 }, jobs: [job] })
  }))
  const wrapper = mount(MetadataBatchLookup, { props: { requestToken: 'fixture' } })
  await flushPromises()
  await wrapper.get('li button').trigger('click'); await flushPromises()
  await wrapper.findAll('label').find(el => el.text().includes('File updates')).get('select').setValue('write')
  await wrapper.findAll('button').find(el => el.text().includes('Apply selected fields in 11 books')).trigger('click')
  await flushPromises()
  expect(chunks).toHaveLength(1)
  expect(chunks[0].parts[id]).toHaveLength(11)
  expect(chunks[0].approvalGroup).toMatch(/^[a-f0-9]{32}$/)
  expect(chunks[0].writeFiles).toBe(true)
  expect(wrapper.findAll('a[href*="fileSyncRun"]')).toHaveLength(1)
  expect(wrapper.get('a[href*="fileSyncRun"]').text()).toContain('11 books')
  expect(wrapper.findAll('button').some(button => button.text().startsWith('Undo'))).toBe(false)
})
