import { afterEach, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import InlineFileChange from './InlineFileChange.vue'

afterEach(() => { vi.useRealTimers(); vi.unstubAllGlobals() })

it('requests a preview only after opting in and discards late results when an edit or convention changes', async () => {
  vi.useFakeTimers()
  const pending = []
  vi.stubGlobal('fetch', vi.fn((url, options) => new Promise(resolve => {
    pending.push({ url, options, reply: value => resolve({ ok: true, json: async () => value }) })
  })))
  const draft = { title: 'First edit', authorLinks: [], publicationDate: '1971' }
  const wrapper = mount(InlineFileChange, { props: {
    modelValue: null, item: { id: 8 }, draft, selection: { filenameOnly: true }, requestToken: 'test',
    'onUpdate:modelValue': value => wrapper.setProps({ modelValue: value }),
  } })
  expect(fetch).not.toHaveBeenCalled()
  await wrapper.get('input').setValue(true)
  await vi.advanceTimersByTimeAsync(250)
  await wrapper.setProps({draft: {...draft, title: 'Second edit'}})
  await vi.advanceTimersByTimeAsync(250)
  expect(pending[0].options.signal.aborted).toBe(true)
  pending[1].reply({state:'blocked',reason:'pattern'})
  await flushPromises()
  expect(wrapper.text()).toContain('No usable shelf rule')
  await wrapper.get('select').setValue('author-title-year')
  await vi.advanceTimersByTimeAsync(250)
  expect(JSON.parse(pending[2].options.body)).toMatchObject({item:8,filenameOnly:true,rename:'author-title-year',draft:{title:'Second edit'}})
  pending[2].reply({state:'ready',source:'/a/old.epub',target:'/b/new.epub',approval:'current'})
  pending[0].reply({state:'ready',source:'/a/old.epub',target:'/a/stale.epub',approval:'stale'})
  await flushPromises()
  expect(wrapper.get('strong').text()).toBe('new.epub')
  expect(wrapper.text()).toContain('/a/ → /b/')
  await wrapper.get('input').setValue(false)
  expect(wrapper.props('modelValue')).toBeNull()
  expect(wrapper.find('strong').exists()).toBe(false)
  wrapper.unmount()
})
