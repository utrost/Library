import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { mount, flushPromises, enableAutoUnmount } from '@vue/test-utils'
import { confirmAction } from '../confirm-action.js'
import WriteBack from './WriteBack.vue'
vi.mock('../confirm-action.js', () => ({ confirmAction: vi.fn(async () => true) }))
enableAutoUnmount(afterEach)
afterEach(() => vi.unstubAllGlobals())
const reply = data => ({ ok: true, json: async () => data })
const job = (name = 'Original fixture.epub', status = 'preview') => ({ id: 'fixture-job', name, status, itemId: 1, confirmUntil: Date.now() / 1000 + 300, expiresAt: Date.now() / 1000 + 3600, backupUrl: '/fixture-backup', review: { entry: 'content.opf', before: { title: ['Original'] }, after: { title: ['Changed'] } } })
let fetchMock
beforeEach(() => { fetchMock = vi.fn(); vi.stubGlobal('fetch', fetchMock) })
function component(extra = {}) { return mount(WriteBack, { props: { itemId: 1, revision: 'one', requestToken: 'fixture', ...extra } }) }
async function open(wrapper) { wrapper.get('details').element.open = true; await wrapper.get('details').trigger('toggle'); await flushPromises() }
const button = (wrapper, text) => wrapper.findAll('button').find(node => node.text() === text)

it('disables source changes while the parent editor has unsaved changes', async () => {
  fetchMock.mockResolvedValue(reply({ jobs: [job('Fixture.epub', 'applied')] }))
  const wrapper = component({ disabled: true }); await open(wrapper)
  expect(button(wrapper, 'Write to EPUB').attributes('disabled')).toBeDefined()
  expect(button(wrapper, 'Restore original').attributes('disabled')).toBeDefined()
  expect(wrapper.findAll('input').every(input => input.attributes('disabled') !== undefined)).toBe(true)
})

it('shows a useful error when the server returns a non-JSON failure', async () => {
  fetchMock.mockResolvedValue({ ok: false, status: 502, json: async () => { throw new SyntaxError('Unexpected token <') } })
  const wrapper = component(); await open(wrapper)
  expect(wrapper.get('[role=alert]').text()).toContain('Inspect the retained job before retrying')
  expect(wrapper.text()).not.toContain('Unexpected token')
})

it('explains the remote-storage restriction while retaining ordinary metadata editing', async () => {
  fetchMock.mockResolvedValueOnce(reply({ jobs: [] })).mockResolvedValue({ ok: false, status: 422, json: async () => ({ error: 'storage_not_supported' }) })
  const wrapper = component(); await open(wrapper)
  await button(wrapper, 'Write to EPUB').trigger('click'); await flushPromises()
  expect(wrapper.get('[role=alert]').text()).toContain('writable local filesystem storage')
  expect(wrapper.get('[role=alert]').text()).toContain('Library metadata edits still work')
  expect(wrapper.find('[role=status] a').exists()).toBe(false)
})

it('names the selected EPUB field whose refinements must be preserved', async () => {
  fetchMock.mockResolvedValueOnce(reply({ jobs: [] })).mockResolvedValue({ ok: false, status: 422, json: async () => ({ error: 'complex_metadata', field: 'authors' }) })
  const wrapper = component(); await open(wrapper)
  await button(wrapper, 'Write to EPUB').trigger('click'); await flushPromises()
  expect(wrapper.get('[role=alert]').text()).toContain('Authors: A selected field has complex EPUB refinements')
  expect(wrapper.get('[role=alert]').text()).toContain('Deselect that field')
  expect(wrapper.find('[role=status] a').exists()).toBe(false)
})

it('ignores a late queue acknowledgement after switching books', async () => {
  let finishOld
  fetchMock.mockResolvedValueOnce(reply({ jobs: [] }))
    .mockImplementationOnce(() => new Promise(resolve => { finishOld = resolve }))
    .mockResolvedValue(reply({ jobs: [job('Current fixture.epub', 'restored')] }))
  const wrapper = component(); await open(wrapper)
  await button(wrapper, 'Write to EPUB').trigger('click'); await flushPromises()
  await wrapper.setProps({ itemId: 2, revision: 'two' }); await flushPromises()
  finishOld(reply({ jobs: [job('Stale fixture.epub')] })); await flushPromises()
  expect(wrapper.text()).toContain('Current fixture.epub')
  expect(wrapper.text()).not.toContain('Stale fixture.epub')
})

it('does not reload a new book when an earlier source-write refresh finishes', async () => {
  let finishOld
  const changed = vi.fn()
  fetchMock.mockResolvedValueOnce(reply({ jobs: [job('Original fixture.epub', 'applied')] }))
    .mockResolvedValueOnce(reply(job('Original fixture.epub', 'restored')))
    .mockImplementationOnce(() => new Promise(resolve => { finishOld = resolve }))
    .mockResolvedValue(reply({ jobs: [job('Current fixture.epub', 'restored')] }))
  const wrapper = component({ onChanged: changed }); await open(wrapper)
  await button(wrapper, 'Restore original').trigger('click'); await flushPromises()
  await wrapper.setProps({ itemId: 2, revision: 'two' }); await flushPromises()
  finishOld(reply({ jobs: [job('Stale fixture.epub', 'restored')] })); await flushPromises()
  expect(changed).not.toHaveBeenCalled()
  expect(wrapper.text()).toContain('Current fixture.epub')
  expect(wrapper.text()).not.toContain('Stale fixture.epub')
})

it('queues the chosen fields and the displayed revision once and exposes the receipt', async () => {
  fetchMock.mockResolvedValueOnce(reply({jobs:[]})).mockResolvedValueOnce(reply({id:'run-one'}))
  const wrapper=component(); await open(wrapper)
  await wrapper.get('input[value=publisher]').setValue(false)
  await button(wrapper,'Write to EPUB').trigger('click'); await flushPromises()
  expect(fetchMock.mock.calls[1][0]).toMatch(/books\/1\/queue$/)
  expect(JSON.parse(fetchMock.mock.calls[1][1].body)).toEqual({fields:['title'],revision:'one'})
  expect(wrapper.get('[role=status] a').attributes('href')).toContain('fileSyncRun=run-one')
})

it('requests the selected book and clears retained rows as soon as the book changes', async () => {
  let finish
  fetchMock.mockResolvedValueOnce(reply({ jobs: [job()], more: false }))
    .mockImplementationOnce(() => new Promise(resolve => { finish = resolve }))
  const wrapper = component({ extension: 'pdf' }); await open(wrapper)
  expect(JSON.parse(fetchMock.mock.calls[0][1].body)).toEqual({ itemId: 1, page: 1 })
  expect(wrapper.text()).toContain('Original fixture.epub')
  await wrapper.setProps({ itemId: 2 })
  expect(wrapper.text()).not.toContain('Original fixture.epub')
  expect(JSON.parse(fetchMock.mock.calls[1][1].body)).toEqual({ itemId: 2, page: 1 })
  finish(reply({ jobs: [], more: false })); await flushPromises()
  expect(wrapper.text()).toContain('No retained backups for this book.')
  expect(wrapper.get('a').attributes('href')).toContain('fileSyncHistory=1')
})

it('pages account history and identifies provider and OCR receipts', async () => {
  fetchMock.mockResolvedValueOnce(reply({ jobs: [{ ...job('Provider fixture.epub', 'applied'), source: 'googlebooks' }], more: true }))
    .mockResolvedValueOnce(reply({ jobs: [{ ...job('Scanned fixture.pdf', 'applied'), source: 'ocr' }], more: false }))
  const wrapper = component({ itemId: undefined, accountHistory: true }); await flushPromises()
  expect(JSON.parse(fetchMock.mock.calls[0][1].body)).toEqual({ scope: 'account', page: 1 })
  expect(wrapper.get('article').text()).toContain('Google Books')
  expect(button(wrapper, 'Write to EPUB')).toBeUndefined()
  await button(wrapper, 'Next').trigger('click'); await flushPromises()
  expect(JSON.parse(fetchMock.mock.calls[1][1].body)).toEqual({ scope: 'account', page: 2 })
  expect(wrapper.get('article').text()).toContain('PDF OCR')
  expect(wrapper.text()).not.toContain('Provider fixture.epub')
  expect(button(wrapper, 'Next').attributes('disabled')).toBeDefined()
})

it.each([false, true].flatMap(accountHistory => [
  ['epub', 'metadata', 'Write to EPUB', 'Changed archive entry'],
  ['pdf', 'metadata', 'Write to PDF', 'PDF metadata'],
  ['pdf', 'ocr', 'Apply reviewed PDF OCR', 'PDF OCR'],
].map(row => [...row, accountHistory])))('opens and confirms a %s %s preview with the correct action (%s, %s, history=%s)', async (format, operation, label, heading, accountHistory) => {
  const row = { ...job('Book.' + format), format, operation }
  if (operation === 'ocr') row.review = { ocr: { before: 'Original PDF', after: 'Reviewed searchable PDF' } }
  if (accountHistory) delete row.format // Older retained payload
  fetchMock.mockResolvedValue(reply({ jobs: [row] }))
  const wrapper = component({ extension: format, accountHistory })
  await open(wrapper)
  await button(wrapper, 'View review').trigger('click')
  const review = wrapper.get('section')
  expect(review.text()).toContain(heading)
  expect(review.text()).toContain(operation === 'ocr' ? 'Original PDF → Reviewed searchable PDF' : 'Original → Changed')
  expect(review.get('button').text()).toBe(label)
  vi.mocked(confirmAction).mockResolvedValueOnce(false)
  await review.get('button').trigger('click')
  expect(confirmAction).toHaveBeenLastCalledWith(expect.stringContaining(row.name), label)
})
