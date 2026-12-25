import { afterEach, expect, it, vi } from 'vitest'
import { enableAutoUnmount, mount } from '@vue/test-utils'
import PublisherMergePicker from './PublisherMergePicker.vue'

enableAutoUnmount(afterEach)
afterEach(() => { vi.useRealTimers(); vi.unstubAllGlobals() })

it('picks exact recorded credits by keyboard and excludes the destination and selected sources', async () => {
  vi.useFakeTimers()
  const selection = vi.fn()
  const lookup = vi.fn().mockResolvedValue({ ok: true, json: async () => ['A', 'a', 'A Press'] })
  vi.stubGlobal('fetch', lookup)
  const wrapper = mount(PublisherMergePicker, {
    props: { url: '/publisher-values', initialSources: 'A', initialTarget: 'A Press', onSelection: selection },
  })
  const input = wrapper.get('input')
  await input.setValue('a')
  await vi.advanceTimersByTimeAsync(250)
  expect(lookup.mock.calls[0][0].searchParams.get('search')).toBe('a')
  expect(wrapper.findAll('[role=option]').map(option => option.text())).toEqual(['a'])
  await input.trigger('keydown', { key: 'Enter' })
  expect(selection.mock.lastCall).toEqual([['A', 'a'], 'A Press'])
  await wrapper.get('button[aria-label="Remove A"]').trigger('click')
  expect(selection.mock.lastCall).toEqual([['a'], 'A Press'])
})

it('allows seven sources and makes room for a replacement when one is removed', async () => {
  const sources = ['A','B','C','D','E','F','G']
  const wrapper = mount(PublisherMergePicker, {
    props: { url: '/publisher-values', initialSources: sources.join('\n'), initialTarget: 'H' },
  })
  expect(wrapper.find('[role=combobox]').exists()).toBe(false)
  await wrapper.get('button[aria-label="Remove A"]').trigger('click')
  expect(wrapper.get('[role=combobox]').exists()).toBe(true)
})
