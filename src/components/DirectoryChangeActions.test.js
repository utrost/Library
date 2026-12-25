import { afterEach, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import DirectoryChangeActions from './DirectoryChangeActions.vue'

enableAutoUnmount(afterEach)
afterEach(() => vi.unstubAllGlobals())

it.each([
  [409, 'assignment_changed', 'Review the current books'],
  [404, '', 'Refresh the history'],
  [403, '', 'Permission denied'],
  [409, 'worker_busy', 'Try again shortly'],
  [500, 'internal detail', 'Could not prepare filing preview'],
])('explains a failed directory filing request (%i, %s)', async (status, error, message) => {
  vi.stubGlobal('fetch', vi.fn(async () => ({ ok: false, status, json: async () => ({ error }) })))
  const wrapper = mount(DirectoryChangeActions, { props: { field: 'authors', selection: { job: 'reviewed' } } })
  await wrapper.find('button').trigger('click')
  await flushPromises()
  expect(wrapper.get('[role=alert]').text()).toContain(message)
  expect(wrapper.find('button').element.disabled).toBe(false)
})
