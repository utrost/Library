import { afterEach, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import LookupReceipts from './LookupReceipts.vue'

enableAutoUnmount(afterEach)
afterEach(() => vi.unstubAllGlobals())

it('shows cached no-match searches and retries only the selected book file', async () => {
  const reply = data => ({ ok: true, json: async () => data })
  const history = {
    receipts: [],
    runs: [{ started: '1733495121000000', provider: 'loc', outcome: 'no_match', cached: 1 }],
    files: [{ id: 'fixture-write', provider: 'loc', status: 'failed', reason: 'backup_limit' }],
  }
  let retried = false
  const fetch = vi.fn(async url => {
    if (url.endsWith('/retry-file')) { retried = true; return reply({ status: 'pending' }) }
    return reply(retried ? { ...history, files: [{ ...history.files[0], status: 'pending', reason: '' }] } : history)
  })
  vi.stubGlobal('fetch', fetch)
  const wrapper = mount(LookupReceipts, { props: { itemId: 7, requestToken: 'test' } })
  expect(fetch).not.toHaveBeenCalled()
  const details = wrapper.get('details')
  details.element.open = true
  await details.trigger('toggle')
  await flushPromises()
  expect(wrapper.text()).toContain('No match')
  expect(wrapper.text()).toContain('Cached result')
  await wrapper.get('button').trigger('click')
  await flushPromises()
  expect(fetch.mock.calls[1][0]).toContain('/items/7/metadata-lookup/retry-file')
  expect(JSON.parse(fetch.mock.calls[1][1].body)).toEqual({ id: 'fixture-write' })
  expect(wrapper.text()).toContain('File write pending')
})
