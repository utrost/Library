import { afterEach, expect, it, vi } from 'vitest'
import { saveBookMetadata } from './metadata-save.js'

afterEach(() => vi.unstubAllGlobals())

it('preserves the server conflict message and never retries a write', async () => {
  const fetch = vi.fn(async () => new Response(JSON.stringify({ error: 'The book changed.' }), { status: 409 }))
  vi.stubGlobal('fetch', fetch)
  await expect(saveBookMetadata('/save', new FormData())).rejects.toThrow('The book changed.')
  expect(fetch).toHaveBeenCalledOnce()
})

it('reports an unconfirmed save when the response cannot be read', async () => {
  vi.stubGlobal('fetch', async () => new Response('Bad gateway', { status: 502 }))
  await expect(saveBookMetadata('/save', new FormData())).rejects.toThrow('Reload the book details')
})
