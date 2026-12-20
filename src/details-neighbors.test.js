import { afterEach, describe, expect, it, vi } from 'vitest'
import { bookNeighbors, catalogueNeighborPages } from './details-neighbors.js'

vi.mock('@nextcloud/router', () => ({ generateUrl: path => path }))

const catalogue = '/apps/library/'
const source = catalogue + '?q=Rowan&searchScope=author'
const second = source + '&page=2&cursor=next'
const books = [
  { id: 8, title: 'First' },
  { id: 3, title: 'Second' },
  { id: 10, title: 'Third', shareGrant: 52 },
]

afterEach(() => vi.unstubAllGlobals())

describe('Book Details catalogue neighbors', () => {
  it('uses the visible order, titles and shared access without fetching the current page', async () => {
    const fetch = vi.fn()
    vi.stubGlobal('fetch', fetch)
    const pages = catalogueNeighborPages(new URL(source, location.origin).href, books, { page: 1 })

    await expect(bookNeighbors(catalogue, source, 3, undefined, pages)).resolves.toEqual({
      previous: { id: 8, shareGrant: 0, title: 'First', returnTo: source },
      next: { id: 10, shareGrant: 52, title: 'Third', returnTo: source },
    })
    expect(fetch).not.toHaveBeenCalled()
  })

  it('fetches only the adjacent cursor page and retains it while browsing details', async () => {
    const fetch = vi.fn().mockResolvedValue({
      ok: true,
      json: async () => ({
        items: [{ id: 12, title: 'Fourth' }, { id: 15, title: 'Fifth' }],
        cataloguePagination: { previousUrl: source + '&page=1&cursor=backward' },
      }),
    })
    vi.stubGlobal('fetch', fetch)
    const pages = catalogueNeighborPages(new URL(source, location.origin).href, books, { page: 1, nextUrl: second })

    const edge = await bookNeighbors(catalogue, source, 10, undefined, pages)
    expect(edge.next).toEqual({ id: 12, shareGrant: 0, title: 'Fourth', returnTo: second })
    expect(fetch).toHaveBeenCalledTimes(1)
    expect(fetch).toHaveBeenCalledWith('/apps/library/catalogue' + new URL(second, location.origin).search, expect.any(Object))

    const adjacent = await bookNeighbors(catalogue, edge.next.returnTo, edge.next.id, undefined, pages)
    expect(adjacent.previous).toEqual({ id: 10, shareGrant: 52, title: 'Third', returnTo: source })
    expect(adjacent.next.id).toBe(15)
    expect(fetch).toHaveBeenCalledTimes(1)
  })

  it('fetches the source page for directly opened details', async () => {
    const fetch = vi.fn().mockResolvedValue({ ok: true, json: async () => ({ items: books }) })
    vi.stubGlobal('fetch', fetch)

    const result = await bookNeighbors(catalogue, source, 3)
    expect(result.next.id).toBe(10)
    expect(fetch).toHaveBeenCalledWith('/apps/library/catalogue' + new URL(source, location.origin).search, expect.any(Object))
  })
})
