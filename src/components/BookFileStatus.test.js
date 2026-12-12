import { expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import BookFileStatus from './BookFileStatus.vue'

it('links the book to its specific run and opens the selected provider receipt', async () => {
  const wrapper = mount(BookFileStatus, { props: { itemId: 7, writes: {
    sync: { id: 'abc', status: 'conflict', created: 1 },
    provider: { id: 'receipt', provider: 'loc', status: 'verified', created_at: 3000000 },
  }, catalogueUrl: '/apps/library', requestToken: 'test', revision: 'r' },
  global: { stubs: { LookupReceipts: true } } })
  const link = new URL(wrapper.get('a').element.href)
  expect(link.searchParams.get('details')).toBe('7')
  expect(link.searchParams.get('fileSyncRun')).toBe('abc')
  expect(wrapper.text()).toContain('Needs review')
  await wrapper.findAll('button').find(button => button.text() === 'View receipt').trigger('click')
  expect(wrapper.findComponent({ name: 'LookupReceipts' }).props('initialFile')).toBe('receipt')
  wrapper.unmount()
})
