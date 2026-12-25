import { afterEach, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import FileMetadataSync from './FileMetadataSync.vue'

enableAutoUnmount(afterEach)
afterEach(() => vi.unstubAllGlobals())

it('starts conflicts unchecked and submits only the chosen destination across pages', async () => {
  const calls = []
  vi.stubGlobal('fetch', vi.fn(async (_url, init) => {
    const command = JSON.parse(init.body)
    calls.push(command)
    const page = command.page
    const destinations = ['pdf', 'opf'].map(format => ({ name: 'journal.' + format, format, differs: true, before: {}, after: {} }))
    return { ok: true, json: async () => ({ id: 'run', phase: 'review', allowedActions: ['cancel', 'approve'], counts: { conflict: 2, ready: 1 },
      rows: [{ item: page, name: 'Journal', status: 'conflict', destinations }], more: page === 1 }) }
  }))
  const wrapper = mount(FileMetadataSync, { props: { initialRun: 'run', requestToken: 'test' } })
  await flushPromises()
  expect(calls[0]).toMatchObject({ action: 'show', id: 'run' })
  const boxes = () => wrapper.findAll('input[type=checkbox]')
  expect(boxes().every(box => !box.element.checked)).toBe(true)
  await boxes()[1].setValue(true)
  const click = async name => {
    await wrapper.findAll('button').find(button => button.text() === name).trigger('click')
    await flushPromises()
  }
  await click('Next')
  expect(boxes().every(box => !box.element.checked)).toBe(true)
  await click('Previous')
  expect(boxes()[1].element.checked).toBe(true)
  await click('Approve writing original files')
  expect(calls.at(-1)).toMatchObject({ action: 'approve', destinations: ['1:opf'] })
})

it('filters to exceptions and retries just the chosen failed book', async () => {
  const calls = []
  vi.stubGlobal('fetch', vi.fn(async (_url, init) => {
    calls.push(JSON.parse(init.body))
    return {ok:true, json:async () => ({id:'run', phase:'complete', catalogueApplied:3, pendingIndex:1,
      counts:{failed:1, changed:1, applied:1}, exceptions:2,
      rows:[{item:9, name:'Failed book', status:'failed', allowedActions:['retryItem']},{item:10, name:'Changed book', status:'changed'}]})}
  }))
  const wrapper = mount(FileMetadataSync, {props:{initialRun:'run', requestToken:'test'}})
  await flushPromises()
  await wrapper.findAll('button').find(button => button.text().includes('Needs attention')).trigger('click')
  await flushPromises()
  expect(calls.at(-1)).toMatchObject({action:'show',status:'attention',page:1})
  const retry=wrapper.findAll('li button').filter(button=>button.text()==='Retry')
  expect(retry).toHaveLength(1)
  await retry[0].trigger('click')
  expect(calls.at(-1)).toMatchObject({action:'retryItem',destinations:[9]})
})

it('previews only inherited subjects for the selected books and can cancel before comparison finishes', async () => {
  const calls = []
  vi.stubGlobal('fetch', vi.fn(async (_url, init) => {
    const body = JSON.parse(init.body)
    calls.push(body)
    const result = body.action === 'list' ? { fields: ['title', 'subjects'], runs: [] }
      : { id: 'preview', allowedActions: body.action === 'cancel' ? [] : ['cancel', 'pause'], phase: body.action === 'cancel' ? 'complete' : 'previewing', counts: { queued: 2 }, rows: [] }
    return { ok: true, json: async () => result }
  }))
  const wrapper = mount(FileMetadataSync, { props: { filters: { subject: 'Fiction' }, ids: [7, 9], requestToken: 'test' } })
  await flushPromises()
  const click = async name => {
    await wrapper.findAll('button').find(button => button.text() === name).trigger('click')
    await flushPromises()
  }
  await click('Preview inherited subjects in files')
  expect(calls.at(-1)).toMatchObject({
    action: 'preview', subject: 'Fiction', selection: { fields: ['subjects'], refreshParents: true, ids: [7, 9] },
  })
  await click('Cancel')
  expect(calls.map(call => call.action)).toEqual(['list', 'preview', 'cancel'])
})

it.each([[2, 0], [1, 1], [0, 2]])('reopens a restore outcome with %i restored and %i needing attention', async (restored, failed) => {
  const calls = []
  const entry = { id: 'restore-run', phase: 'restored', created_at: 20, counts: { restored, restore_failed: failed } }
  vi.stubGlobal('fetch', vi.fn(async (_url, init) => {
    const command = JSON.parse(init.body)
    calls.push(command)
    return { ok: true, json: async () => command.action === 'list' ? { runs: [entry], fields: [] } : { ...entry, rows: [] } }
  }))
  const wrapper = mount(FileMetadataSync, { props: { accountHistory: true, requestToken: 'test' }, global: { stubs: { WriteBack: true } } })
  await flushPromises()
  const summary = wrapper.get('li button')
  expect(summary.text()).toContain(restored + ' restored · ' + failed + ' need attention')
  await summary.trigger('click')
  await flushPromises()
  expect(calls.at(-1).status).toBe(failed ? 'attention' : '')
  expect(wrapper.get('[role=status]').text()).toContain(restored + ' restored · ' + failed + ' need attention')
})
