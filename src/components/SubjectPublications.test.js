import { afterEach, expect, it, vi } from 'vitest'
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import SubjectPublications from './SubjectPublications.vue'

enableAutoUnmount(afterEach)
afterEach(() => vi.unstubAllGlobals())

const book = id => ({ id, title: 'Book ' + id, creators: 'Pat', detailsUrl: '/apps/library/?details=' + id, coverUrl: '/cover/' + id })
const resultsUrl = window.location.origin + '/apps/library/?shelf=North&subject=Cameras'
const props = { label: 'Cameras', resultsUrl, catalogueUrl: '/apps/library/' }
function fixture(...pages) {
  const fetch = vi.fn()
  for (const page of pages) fetch.mockResolvedValueOnce({ ok: true, json: async () => page })
  vi.stubGlobal('fetch', fetch)
  return { wrapper: mount(SubjectPublications, { props }), fetch }
}

it('uses a bounded catalogue page and loads the exact owned count with identical filters', async () => {
  const { wrapper, fetch } = fixture({
    items: Array.from({ length: 12 }, (_, i) => book(i + 1)), cataloguePagination: { total: null, nextUrl: '?page=2' },
  }, { total: 702 })
  await flushPromises()
  expect(wrapper.get('[role=status]').text()).toBe('702 publications')
  expect(wrapper.findAll('.author-book-title')).toHaveLength(12)
  const [preview, count] = fetch.mock.calls.map(([url]) => new URL(url, resultsUrl).searchParams)
  expect(preview.get('limit')).toBe('12')
  expect(count.get('hydrate')).toBe('total')
  for (const params of [preview, count]) {
    expect(params.get('subject')).toBe('Cameras')
    expect(params.get('shelf')).toBe('North')
  }
  expect(wrapper.get('a.primary').attributes('href')).toBe(resultsUrl)
})

it('counts only verified shared books and keeps repeated IDs out of both the count and preview', async () => {
  const { wrapper, fetch } = fixture(
    { sharedCatalogue: true, items: [book(1)], cataloguePagination: { total: null, nextUrl: '?share=5&subject=Cameras&cursor=next&limit=12&page=2' } },
    { sharedCatalogue: true, items: [book(1), book(2)], cataloguePagination: { total: null, nextUrl: '' } },
  )
  await flushPromises()
  expect(wrapper.get('[role=status]').text()).toBe('Verified so far: 1')
  await wrapper.findAll('button').find(button => button.text() === 'Continue counting').trigger('click')
  await flushPromises()
  expect(new URL(fetch.mock.calls[1][0], resultsUrl).searchParams.get('cursor')).toBe('next')
  expect(wrapper.get('[role=status]').text()).toBe('2 publications')
  expect(wrapper.findAll('.author-book-title').map(link => link.text())).toEqual(['Book 1', 'Book 2'])
})
