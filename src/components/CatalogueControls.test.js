import { afterAll, afterEach, expect, it, vi } from 'vitest'
import { enableAutoUnmount, mount } from '@vue/test-utils'
import CatalogueBulkForms from './CatalogueBulkForms.vue'
import CatalogueFilterControls from './CatalogueFilterControls.vue'

enableAutoUnmount(afterEach)
const rendered = {}
afterAll(() => {
  const runtime = globalThis.process.getBuiltinModule('process')
  if (runtime.env.LIBRARY_TEST_CONTROLS) runtime.stdout.write('CATALOGUE_CONTROLS=' + JSON.stringify(rendered) + '\n')
})

it.each([false, true])('applies the chosen sort and view on mobile=%s', async mobile => {
  const activeFilters = { q: 'term', view: 'compact', sort: 'title', workflowStatus: '', starred: '1' }
  const view = vi.fn()
  const apply = vi.fn(event => new FormData(event.currentTarget.form || event.currentTarget))
  const wrapper = mount(CatalogueFilterControls, { props: {
    mobile, activeFilters, onApply: apply, onView: view, quickHiddenFilters: [{ key: 'tag', value: 'blue' }],
    workflowStatuses: [{ value: 'reading', label: 'Reading' }], viewMode: 'compact',
  } })
  expect(wrapper.get('form').attributes('aria-label')).toBe(mobile ? 'Mobile catalogue filters' : 'Catalogue toolbar')
  rendered[mobile ? 'mobile' : 'desktop'] = wrapper.html()
  const sort = wrapper.get('select[name="sort"]')
  expect(sort.findAll('option').map(o => o.element.value)).toEqual(['relevance', 'title', 'recent', 'publicationDate', 'publication', 'lastOpened', 'format', 'workflowStatus'])
  await sort.setValue('lastOpened')
  expect(apply.mock.results.at(-1).value.get('sort')).toBe('lastOpened')
  if (mobile) {
    await wrapper.get('select[name="view"]').setValue('list')
    expect(apply.mock.results.at(-1).value.get('view')).toBe('list')
  } else {
    await wrapper.get('select[name="workflowStatus"]').setValue('reading')
    expect(Object.fromEntries(apply.mock.results.at(-1).value)).toMatchObject({ q: 'term', tag: 'blue', starred: '1', workflowStatus: 'reading' })
    await wrapper.get('button[data-library-view-mode="list"]').trigger('click')
    expect(view).toHaveBeenCalledWith('list')
  }
})

it.each(['tag', 'untag', 'reset', 'edit', 'covers'])('submits the %s action with its fields and selected scope', async action => {
  const edit = vi.fn()
  const urls = { tag: '/add', untag: '/remove', reset: '/reset', covers: '/covers' }
  const wrapper = mount(CatalogueBulkForms, { props: {
    action, urls, onEdit: edit, requestToken: 'token', filters: [{ key: 'q', value: 'subject' }], modelValue: 'inherit',
  } })
  rendered[action] = wrapper.html()
  const form = wrapper.get('form')
  expect(form.attributes('action')).toBe(urls[action])
  if (action === 'tag' || action === 'untag') await form.get('[name=nextcloudTagName]').setValue('Reviewed')
  if (action === 'edit') {
    await form.get('[name=bulkEditField]').setValue('publisher')
    await form.get('[name=bulkEditValue]').setValue('Example')
    await form.trigger('submit')
    expect(edit).toHaveBeenCalledTimes(1)
  }
  const submitted = Object.fromEntries(new FormData(form.element))
  expect(submitted.requesttoken).toBe('token')
  if (['tag', 'untag'].includes(action)) expect(submitted.nextcloudTagName).toBe('Reviewed')
  else expect(submitted.q).toBe('subject')
  if (action === 'reset') expect(submitted.scannerConflicts).toBe('1')
  if (action === 'edit') expect(submitted).toMatchObject({ bulkEditField: 'publisher', bulkEditValue: 'Example' })
})
