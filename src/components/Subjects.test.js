import { afterEach, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import Subjects from './Subjects.vue'

enableAutoUnmount(afterEach)
afterEach(() => {
  vi.unstubAllGlobals()
  window.history.replaceState(null, '', '/')
})

function mountDirectory(...responses) {
  window.history.replaceState(null, '', '/apps/library/?subjects=1')
  const fetch = vi.fn()
  for (const response of responses) fetch.mockResolvedValueOnce({ ok: true, json: async () => response })
  vi.stubGlobal('fetch', fetch)
  const wrapper = mount(Subjects, { props: { catalogueUrl: '/apps/library/', filters: {} } })
  return { wrapper, fetch }
}

const subject = label => ({ label, count: 1 })
const subjectList = wrapper => wrapper.get('.library-subject-directory > ul.subject-list')
const button = (wrapper, label) => wrapper.findAll('button').find(button => button.text() === label)

it('pages the topic branch independently of the subject results', async () => {
  const subjects = [subject('Recorded subject')]
  const { wrapper, fetch } = mountDirectory(
    { subjects, branch: [subject('First topic')], nextBranch: 40, nextOffset: null },
    { subjects, branch: [subject('Last topic')], nextBranch: null, nextOffset: null },
    { subjects, branch: [subject('First topic')], nextBranch: 40, nextOffset: null },
  )
  await flushPromises()
  const branch = wrapper.get('.subject-branch')
  await button(branch, 'Next').trigger('click')
  await flushPromises()
  const params = new URL(fetch.mock.calls[1][0], window.location.origin).searchParams
  expect(params.get('branchOffset')).toBe('40')
  expect(params.has('subjectOffset')).toBe(false)
  expect(branch.text()).toContain('Last topic')
  expect(branch.text()).not.toContain('First topic')
  expect(subjectList(wrapper).text()).toContain('Recorded subject')
  expect(window.location.search).toContain('branchPage=2')
  await button(branch, 'Previous').trigger('click')
  await flushPromises()
  expect(branch.text()).toContain('First topic')
  expect(window.location.search).not.toContain('branchPage')
})

it('pages counted shared subjects and still lets the user count the next book window', async () => {
  const labels = Array.from({ length: 41 }, (_, index) => `Subject ${String(index + 1).padStart(2, '0')}`)
  const { wrapper, fetch } = mountDirectory(
    { shared: true, grantScope: 'fixture', nextCursor: 'another-window', matches: [{ id: 1, labels }] },
    { shared: true, grantScope: 'fixture', nextCursor: '', matches: [{ id: 2, labels: ['Subject 42'] }] },
  )
  await flushPromises()
  expect(subjectList(wrapper).findAll('li')).toHaveLength(40)
  await button(wrapper, 'Next').trigger('click')
  expect(subjectList(wrapper).findAll('li')).toHaveLength(1)
  expect(subjectList(wrapper).text()).toContain('Subject 41')
  expect(fetch).toHaveBeenCalledTimes(1)
  await button(wrapper, 'Continue counting').trigger('click')
  await flushPromises()
  expect(new URL(fetch.mock.calls[1][0], window.location.origin).searchParams.get('subjectCursor')).toBe('another-window')
  expect(subjectList(wrapper).findAll('li')).toHaveLength(2)
  await button(wrapper, 'Previous').trigger('click')
  expect(subjectList(wrapper).findAll('li')).toHaveLength(40)
})

it('restores the directory page after cancelling a separate merge search', async () => {
  const page = (label, nextOffset = null) => ({ mayEdit: true, subjects: [subject(label)], nextOffset })
  const { wrapper, fetch } = mountDirectory(
    page('First subject', 40),
    page('Second subject'),
    page('First merge choice'),
    page('Search match'),
    page('Second subject'),
  )
  await flushPromises()
  await button(wrapper, 'Next').trigger('click')
  await flushPromises()
  await button(wrapper, 'Select subjects to merge').trigger('click')
  await flushPromises()
  await wrapper.get('input[type=search]').setValue('merge search')
  await wrapper.get('form').trigger('submit')
  await flushPromises()
  await button(wrapper, 'Cancel').trigger('click')
  await flushPromises()
  const directoryQuery = new URL(fetch.mock.calls.at(-1)[0], window.location.origin).searchParams
  expect(directoryQuery.get('subjectOffset')).toBe('40')
  expect(directoryQuery.has('findSubject')).toBe(false)
  expect(subjectList(wrapper).text()).toContain('Second subject')
  expect(window.location.search).toContain('subjectPage=2')
})


it('returns to page one when removals empty the requested subject page', async () => {
  const { wrapper, fetch } = mountDirectory(
    { subjects: [subject('Before removal')], nextOffset: 40 },
    { subjects: [subject('Removed subject')], nextOffset: null },
    { subjects: [], nextOffset: null },
    { subjects: [subject('Remaining subject')], nextOffset: null },
  )
  await flushPromises()
  await button(wrapper, 'Next').trigger('click')
  await flushPromises()
  expect(window.location.search).toContain('subjectPage=2')

  window.dispatchEvent(new PopStateEvent('popstate'))
  await flushPromises()
  const offsets = fetch.mock.calls.map(([url]) => new URL(url, window.location.origin).searchParams.get('subjectOffset'))
  expect(offsets).toEqual([null, '40', '40', null])
  expect(subjectList(wrapper).text()).toContain('Remaining subject')
  expect(window.location.search).not.toContain('subjectPage')
  expect(button(wrapper, 'Next').attributes('disabled')).toBeDefined()
})

it('restores a sorted literal search after visiting a topic or its management page', async () => {
  const page = { mayEdit: true, subjects: [subject('100%')], branch: [subject('100%')], nextOffset: null }
  const { wrapper, fetch } = mountDirectory(page, page, page, { ...page, subjects: [], focus: '100%' }, page)
  await flushPromises()
  await wrapper.get('input[type=search]').setValue('%')
  await wrapper.get('form').trigger('submit')
  await wrapper.get('#subject-directory-sort').setValue('name_desc')
  await flushPromises()
  const directory = new URL(location.href)
  expect(directory.searchParams.get('subjectSort')).toBe('name_desc')
  expect(directory.searchParams.get('findSubject')).toBe('%')
  expect(new URL(fetch.mock.calls.at(-1)[0], location.origin).searchParams.get('subjectSort')).toBe('name_desc')
  const manage = wrapper.findAll('a').find(link => link.text() === 'Group spellings and translations')
  expect(new URL(manage.attributes('href'), location.origin).searchParams.get('directoryQuery')).toBe(directory.search)
  await wrapper.get('button[aria-label="Expand 100%"]').trigger('click')
  await flushPromises()
  await button(wrapper, 'All subjects').trigger('click')
  await flushPromises()
  expect(location.search).toBe(directory.search)
  expect(wrapper.get('input[type=search]').element.value).toBe('%')
})
