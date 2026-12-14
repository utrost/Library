import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { mount, flushPromises, enableAutoUnmount } from '@vue/test-utils'
import BookActivity from './BookActivity.vue'
import { curationRequest } from '../curation-api.js'
vi.mock('../curation-api.js', () => ({ curationRequest: vi.fn() }))
enableAutoUnmount(afterEach)
beforeEach(() => { vi.mocked(curationRequest).mockReset() })
const history = { rows: [{ id: 1, kind: 'manual', created_at: 1, changes: { fields: ['title'], before: { title: 'Original title' }, after: { title: 'Corrected title' } } }], next: null }
const notes = { notes: [], capabilities: { text: true, notes: false } }
function component(section = 'history') { return mount(BookActivity, { props: { section, itemId: 1, requestToken: 'fixture' }, global: { stubs: { LookupReceipts: true } } }) }
async function open(wrapper) { wrapper.get('details').element.open = true; await wrapper.get('details').trigger('toggle'); await flushPromises() }
const createButton = wrapper => wrapper.findAll('button').find(button => button.text() === 'Create reading note')

it('keeps history visible when source access prevents loading notes, and retries', async () => {
  vi.mocked(curationRequest).mockImplementation(path => path.endsWith('/history') ? Promise.resolve(history) : Promise.reject(new Error('Note access unavailable')))
  const wrapper = component(); await open(wrapper)
  expect(wrapper.text()).toContain('Original title → Corrected title')
  expect(curationRequest.mock.calls.every(([url]) => url.endsWith('/history'))).toBe(true)
  const notePanel = component('notes')
  await open(notePanel)
  expect(notePanel.get('[role=alert]').text()).toContain('Note access unavailable')
  expect(createButton(notePanel).attributes('disabled')).toBeDefined()
  vi.mocked(curationRequest).mockResolvedValue(notes)
  await notePanel.get('[role=alert] button').trigger('click'); await flushPromises()
  expect(createButton(notePanel).attributes('disabled')).toBeUndefined()
})

it('ignores stale results and clears capabilities when navigating to another book', async () => {
  const pending = []
  vi.mocked(curationRequest).mockImplementation(() => new Promise(resolve => pending.push(resolve)))
  const wrapper = component(); await open(wrapper)
  const signal = curationRequest.mock.calls[0][3]
  await wrapper.setProps({ itemId: 2 })
  expect(signal.aborted).toBe(true)
  pending[0](history); await flushPromises()
  expect(wrapper.text()).not.toContain('Corrected title')
  pending[1]({ rows: [], next: null }); await flushPromises()
  expect(wrapper.text()).toContain('No recorded changes yet.')
})


it('does not refresh a different book when an earlier Undo finishes late', async () => {
  let finishUndo
  const changed = vi.fn()
  vi.mocked(curationRequest).mockImplementation(path => path.endsWith('/undo')
    ? new Promise(resolve => { finishUndo = resolve })
    : Promise.resolve(path.endsWith('/history') ? history : notes))
  const wrapper = mount(BookActivity, { props: { section: 'history', itemId: 1, requestToken: 'fixture', onChanged: changed }, global: { stubs: { LookupReceipts: true } } })
  await open(wrapper)
  await wrapper.findAll('button').find(button => button.text() === 'Undo catalogue edit').trigger('click')
  await wrapper.setProps({ itemId: 2 })
  finishUndo({ undone: true }); await flushPromises()
  expect(changed).not.toHaveBeenCalled()
})


it('keeps recovery available for a retained interrupted write after its scheduled expiry', async () => {
  const write = { id: 2, kind: 'source_write', created_at: 1, changes: {
    fields: [], source: { outcome: 'recovery_required', review: {}, name: 'book.epub' },
  } }
  curationRequest.mockResolvedValue({ rows: [
    { ...write, receipt: { id: 'retained', status: 'recovery_required', expires_at: 1 } },
    { ...write, id: 3, receipt: null },
  ], next: null })
  const wrapper = component()
  await open(wrapper)
  const entries = wrapper.findAll('.history-entry')
  expect(entries[0].get('button').text()).toBe('Restore original file')
  expect(entries[1].text()).toContain('The original backup is no longer retained')
  expect(entries[1].find('button').exists()).toBe(false)
})
