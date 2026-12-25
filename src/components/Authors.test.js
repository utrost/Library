import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { mount, flushPromises, enableAutoUnmount } from '@vue/test-utils'
import Authors from './Authors.vue'
vi.mock('@nextcloud/router', () => ({ generateUrl: path => path }))
enableAutoUnmount(afterEach)
const author = { id: 7, display_name: 'Beth Pickens', sort_name: 'Pickens, Beth' }
const response = data => ({ ok: true, json: async () => data })
const button = (wrapper, name) => wrapper.findAll('button').find(b => b.text() === name)
let fetchMock
beforeEach(() => {
  vi.useFakeTimers()
  window.history.replaceState({}, '', '/?authors=1&authorId=1')
  fetchMock = vi.fn(async url => response(url.includes('/1?') ? { author: { id: 1, display_name: 'Source author' }, books: [], bookCount: 0, canEdit: true } : url.includes('?search=') ? { authors: [author] } : []))
  vi.stubGlobal('fetch', fetchMock)
})
afterEach(() => { vi.useRealTimers(); vi.unstubAllGlobals(); window.history.replaceState({}, '', '/') })
async function open() {
  const wrapper = mount(Authors, { props: { catalogueUrl: '/apps/library/', requestToken: 'token' }, global: { stubs: { AuthorConflicts: true, CatalogueCover: true, LabelHelp: true } } })
  await flushPromises()
  expect(wrapper.get('.author-actions').findAll('button').map(action => action.text())).toEqual(['Edit author', 'Merge or reassign'])
  await button(wrapper, 'Merge or reassign').trigger('click')
  return wrapper
}
const searches = () => fetchMock.mock.calls.filter(([url]) => url.includes('?search='))
async function type(wrapper, value) {
  await wrapper.get('#target-search').setValue(value)
  await vi.advanceTimersByTimeAsync(250)
  await flushPromises()
}
it('debounces three Unicode letters, selects by keyboard and merges only on Apply', async () => {
  const w = await open()
  await type(w, 'Be12'); expect(searches()).toHaveLength(0)
  await w.get('#target-search').setValue('Bét')
  await vi.advanceTimersByTimeAsync(150)
  await w.get('#target-search').setValue('Béth')
  await vi.advanceTimersByTimeAsync(249); expect(searches()).toHaveLength(0)
  await vi.advanceTimersByTimeAsync(1); await flushPromises()
  expect(searches()).toHaveLength(1)
  expect(button(w, 'Create new author')).toBeUndefined()
  await w.get('#target-search').trigger('keydown', { key: 'ArrowDown' })
  expect(w.get('#target-search').attributes('aria-activedescendant')).toBe('target-option-0')
  await w.get('#target-search').trigger('keydown', { key: 'Enter' })
  expect(w.get('#target-search').element.value).toBe('Beth Pickens')
  expect(button(w, 'Review change').element.disabled).toBe(true)
  await w.findAll('input[name=assignment-mode]')[1].setValue()
  expect(button(w, 'Review change').element.disabled).toBe(false)
  const posts = () => fetchMock.mock.calls.filter(([, options]) => options.method === 'POST')
  expect(posts()).toHaveLength(0)
  let finishPreview
  fetchMock.mockImplementationOnce(() => new Promise(resolve => { finishPreview = resolve }))
  await button(w, 'Review change').trigger('click')
  expect(button(w, 'Review change').element.disabled).toBe(true)
  expect(posts()).toHaveLength(1)
  fetchMock.mockResolvedValueOnce(response({ queued: true }))
  finishPreview(response({ token: 'merge-token', bookCount: 0 })); await flushPromises()
  expect(posts()).toHaveLength(1)
  await button(w, 'Confirm author change').trigger('click'); await flushPromises()
  expect(posts().map(([url, options]) => [url, JSON.parse(options.body)])).toEqual([
    ['/apps/library/api/authors/1/preview', { target: 7, items: [] }],
    ['/apps/library/api/authors/1/assign', { target: 7, items: [], token: 'merge-token' }],
  ])
  expect(w.text()).toContain('Author change queued.')
})
it('keeps checked books across pages and leaves an empty reassignment when the last book is cleared', async () => {
  fetchMock.mockImplementation(async (raw, options) => {
    const url = new URL(raw, location.origin)
    if (url.pathname.endsWith('/1/preview')) return response({ token: 'checked', bookCount: JSON.parse(options.body).items.length })
    if (url.pathname.endsWith('/1')) {
      const page = Number(url.searchParams.get('page') || 1)
      return response({ author: { id: 1, display_name: 'Source' }, books: [{ id: page, title: 'Book ' + page }], bookCount: 2, hasNext: page === 1, canEdit: true })
    }
    return response(url.searchParams.has('search') ? { authors: [author] } : [])
  })
  const w = await open()
  await type(w, 'Beth'); await w.get('[role=option]').trigger('click')
  const check = () => w.get('.author-books input[type=checkbox]')
  await check().setValue(true)
  await button(w, 'Next').trigger('click'); await flushPromises()
  await check().setValue(true)
  await button(w, 'Review change').trigger('click'); await flushPromises()
  expect(JSON.parse(fetchMock.mock.calls.find(([url]) => url.endsWith('/preview'))[1].body).items).toEqual([1, 2])
  await check().setValue(false)
  expect(w.find('.author-review').exists()).toBe(false)
  await button(w, 'Previous').trigger('click'); await flushPromises()
  await check().setValue(false)
  expect(button(w, 'Review change').element.disabled).toBe(true)
  expect(w.findAll('input[name=assignment-mode]')[0].element.checked).toBe(true)
})

it('keeps the form open after a stale merge and validates a retry again', async () => {
  const w = await open()
  await type(w, 'Beth'); await w.get('[role=option]').trigger('click')
  await w.findAll('input[name=assignment-mode]')[1].setValue()
  fetchMock.mockResolvedValueOnce(response({ token: 'old-token', bookCount: 0 }))
  fetchMock.mockResolvedValueOnce({ ok: false, status: 409, clone: () => response({}) })
  await button(w, 'Review change').trigger('click'); await flushPromises()
  await button(w, 'Confirm author change').trigger('click'); await flushPromises()
  expect(w.text()).toContain('The author or affected books changed.')
  expect(w.get('#target-search').element.value).toBe(author.display_name)
  fetchMock.mockRejectedValueOnce(new Error('Offline'))
  await button(w, 'Review change').trigger('click'); await flushPromises()
  expect(w.text()).toContain('Offline')
  expect(fetchMock.mock.calls.filter(([url]) => url.endsWith('/preview'))).toHaveLength(2)
  expect(fetchMock.mock.calls.filter(([url]) => url.endsWith('/assign'))).toHaveLength(1)
})

it('creates only after a successful empty search, then selects the new author without assigning books', async () => {
  const w = await open()
  expect(button(w, 'Create new author')).toBeUndefined()
  fetchMock.mockResolvedValueOnce(response({ authors: [] }))
  await w.get('#target-search').setValue('New person')
  expect(button(w, 'Create new author')).toBeUndefined()
  await vi.advanceTimersByTimeAsync(250); await flushPromises()
  fetchMock.mockResolvedValueOnce(response({ ...author, display_name: 'New person' }))
  await button(w, 'Create new author').trigger('click'); await flushPromises()
  expect(JSON.parse(fetchMock.mock.calls.at(-1)[1].body)).toEqual({ name: 'New person' })
  expect(button(w, 'Review change').element.disabled).toBe(true)
  expect(fetchMock.mock.calls.some(([url]) => url.endsWith('/assign'))).toBe(false)
})
it('ignores out-of-order results even when the server ignores cancellation', async () => {
  const w = await open(); let resolveOld
  fetchMock.mockImplementationOnce(() => new Promise(resolve => { resolveOld = resolve }))
  await type(w, 'Older')
  const oldSignal = searches()[0][1].signal
  fetchMock.mockResolvedValueOnce(response({ authors: [{ ...author, display_name: 'Latest' }] }))
  await type(w, 'Latest')
  expect(oldSignal.aborted).toBe(true)
  resolveOld(response({ authors: [] })); await flushPromises()
  expect(w.get('[role=option]').text()).toContain('Latest')
  expect(button(w, 'Create new author')).toBeUndefined()
})
it('shows search failures without offering creation or retaining an old destination', async () => {
  const w = await open(); await type(w, 'Beth')
  await w.get('[role=option]').trigger('click')
  fetchMock.mockRejectedValueOnce(new Error('Offline'))
  await type(w, 'Other')
  expect(w.get('[role=alert]').text()).toContain('Offline')
  expect(button(w, 'Retry')).toBeDefined()
  expect(button(w, 'Create new author')).toBeUndefined()
  expect(button(w, 'Review change').attributes('disabled')).toBeDefined()
})
it('excludes the source author, closes with Escape and resets on cancel', async () => {
  const w = await open()
  fetchMock.mockResolvedValueOnce(response({ authors: [{ ...author, id: 1 }, author] }))
  await type(w, 'Beth'); expect(w.findAll('[role=option]')).toHaveLength(1)
  await w.get('#target-search').trigger('keydown', { key: 'Escape' }); expect(w.find('[role=listbox]').exists()).toBe(false)
  await w.get('#target-search').trigger('focus'); expect(w.find('[role=listbox]').exists()).toBe(true)
  await button(w, 'Cancel').trigger('click')
  await button(w, 'Merge or reassign').trigger('click')
  expect(w.get('#target-search').element.value).toBe('')
  expect(button(w, 'Review change').attributes('disabled')).toBeDefined()
})
it('aborts search on unmount and cancels pending debounce on cancel', async () => {
  const w = await open()
  await w.get('#target-search').setValue('Beth'); await button(w, 'Cancel').trigger('click')
  await vi.advanceTimersByTimeAsync(1000); expect(searches()).toHaveLength(0)
  await button(w, 'Merge or reassign').trigger('click')
  fetchMock.mockImplementationOnce(() => new Promise(() => {}))
  await type(w, 'Beth'); const signal = searches()[0][1].signal
  w.unmount(); expect(signal.aborted).toBe(true)
})

async function directory(query = '') {
  window.history.replaceState({}, '', '/apps/library/?authors=1' + query)
  fetchMock.mockImplementation(async url => response(url.includes('?page=') ? { authors: [{ ...author, book_count: 1, books: [{ id: 42, title: 'A book' }] }], migration: {}, hasNext: true } : []))
  const w = mount(Authors, { props: { catalogueUrl: '/apps/library/' }, global: { stubs: { AuthorConflicts: true, CatalogueCover: true, LabelHelp: true } } })
  await flushPromises(); return w
}
const directoryRequests = () => fetchMock.mock.calls.filter(([url]) => url.includes('?page='))
it('defaults to sort name order, includes bounded previews and links to the canonical editor', async () => {
  const w = await directory()
  expect(directoryRequests()[0][0]).toContain('sort=surname&previews=1&linkedOnly=1')
  expect(w.get('#author-directory-sort').element.value).toBe('surname')
  expect(location.search).not.toContain('authorSort')
  expect(w.get('.author-directory-name').text()).toBe('Pickens, Beth')
  expect(w.get('.author-directory-book').attributes('href')).toContain('?details=42&returnTo=')
  expect(w.get('.author-directory-count').attributes('href')).toContain('#author-books')
  await w.get('#author-directory-sort').setValue('name_desc'); await flushPromises()
  expect(directoryRequests().at(-1)[0]).toContain('sort=name_desc')
  expect(location.search).toContain('authorSort=name_desc')
  expect(w.get('.author-directory-name').text()).toBe('Beth Pickens')
  expect(fetchMock.mock.calls.filter(([url]) => url.endsWith('/history'))).toHaveLength(1)
})
it('restores directory state and carries it through author and book navigation', async () => {
  const w = await directory('&authorSearch=Beth&authorPage=2&authorSort=name&authorUnused=1')
  expect(directoryRequests()[0][0]).toContain('?page=2&search=Beth&unused=1&sort=name&')
  expect(directoryRequests()[0][0]).not.toContain('linkedOnly=1')
  expect(w.get('.author-directory-name').attributes('href')).toContain('authorSort=name')
  expect(w.get('#author-search').element.value).toBe('Beth')
  expect(w.get('.author-directory-name').attributes('href')).toContain('authorPage=2')
  expect(decodeURIComponent(w.get('.author-directory-book').attributes('href'))).toContain('authorPage=2')
})
it('submits directory searches, aborts obsolete requests and restores all authors on clear', async () => {
  const w = await directory()
  await w.get('#author-search').setValue('Be'); await vi.advanceTimersByTimeAsync(300)
  expect(directoryRequests()).toHaveLength(1)
  let resolveOld
  fetchMock.mockImplementationOnce(() => new Promise(resolve => { resolveOld = resolve }))
  await w.get('#author-search').setValue('Beth'); await w.get('form').trigger('submit'); await vi.advanceTimersByTimeAsync(250)
  const oldSignal = directoryRequests().at(-1)[1].signal
  await w.get('#author-search').setValue('New'); await w.get('form').trigger('submit'); await vi.advanceTimersByTimeAsync(250); await flushPromises()
  resolveOld(response({ authors: [], migration: {} })); await flushPromises()
  expect(oldSignal.aborted).toBe(true)
  expect(w.findAll('.author-directory-row')).toHaveLength(1)
  expect(location.search).toContain('authorSearch=New')
  await w.get('#author-search').setValue(''); await w.get('form').trigger('submit'); await vi.advanceTimersByTimeAsync(250); await flushPromises()
  expect(directoryRequests().at(-1)[0]).toContain('search=&')
  expect(location.search).not.toContain('authorSearch')
})

it('refreshes linking status beside a partial editor while keeping its draft and original revision', async () => {
  let pending = 2
  fetchMock.mockImplementation(async url => {
    if (url.endsWith('/api/background-jobs')) return response({ authors: { remaining: pending, failed: 0, review: 1 } })
    if (url.includes('/1?')) return response({
      author: { id: 1, revision: 3, display_name: 'Sample Author' }, books: [], bookCount: 0,
      canEdit: false, canEditProfile: true, migration: { pending, failed: 0, conflict: 1 },
    })
    return response([])
  })
  const w = mount(Authors, { props: { catalogueUrl: '/apps/library/', settingsUrl: '/settings/user/library' } })
  await flushPromises()
  expect(w.get('#author-linking-status').text()).toContain('2 books')
  expect(w.get('a[href="/settings/user/library#library-background-jobs"]').exists()).toBe(true)
  expect(button(w, 'Merge or reassign').element.disabled).toBe(true)
  await button(w, 'Edit author').trigger('click')
  expect(w.get('#author-display').element.disabled).toBe(true)
  await w.get('#author-bio').setValue('Draft biography')
  pending = 0
  await vi.advanceTimersByTimeAsync(5000)
  await flushPromises()
  expect(w.get('#author-bio').element.value).toBe('Draft biography')
  expect(w.get('#author-display').element.disabled).toBe(false)
  expect(w.get('#author-linking-status').text()).toContain('Review imported author changes')
  expect(w.get('#author-linking-status').text()).not.toContain('paused')
})

it('fixes the current name draft and keeps Save and Discard in control', async () => {
  const who = { id: 1, revision: 6, display_name: 'Doe, John A.', sort_name: 'Doe, John A.' }
  fetchMock.mockImplementation(async url => response(url.includes('/1?')
    ? { author: who, books: [], bookCount: 0, canEdit: true } : []))
  const w = mount(Authors, { props: { catalogueUrl: '/apps/library/' } })
  await flushPromises()
  await button(w, 'Edit author').trigger('click')
  await w.get('#author-bio').setValue('Draft biography')
  await button(w, 'Fix Author').trigger('click')
  expect(w.get('#author-display').element.value).toBe('John A. Doe')
  expect(w.get('#author-bio').element.value).toBe('Draft biography')
  expect(button(w, 'Fix Author')).toBeUndefined()
  await button(w, 'Discard changes').trigger('click')
  await button(w, 'Edit author').trigger('click')
  expect(w.get('#author-display').element.value).toBe('Doe, John A.')
  expect(w.get('#author-given').element.value).toBe('')
  await w.get('#author-display').setValue('Jon A. Doe')
  expect(button(w, 'Fix Author')).toBeUndefined()
  await w.get('#author-sort').setValue('Jon A. Doe')
  await w.get('#author-bio').setValue('Keep this draft')
  await button(w, 'Fix Author').trigger('click')
  const posts = () => fetchMock.mock.calls.filter(([, options]) => options?.method === 'POST')
  expect(posts()).toHaveLength(0)
  await w.get('form.author-editor').trigger('submit')
  await flushPromises()
  expect(posts()).toHaveLength(1)
  expect(Object.fromEntries(posts()[0][1].body)).toMatchObject({
    display_name: 'Jon A. Doe', sort_name: 'Doe, Jon A.', given_name: 'Jon A.', family_name: 'Doe',
    biography: 'Keep this draft', revision: '6',
  })
})
