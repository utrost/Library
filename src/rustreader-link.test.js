import { expect, test, vi } from 'vitest'
import { rustreaderLink } from './rustreader-link.js'

vi.mock('@nextcloud/router', () => ({
  generateUrl: (path, { id }) => '/cloud/index.php' + path.replace('{id}', id),
}))

test('opens the Nextcloud file ID under the installation prefix and port', () => {
  expect(rustreaderLink({ id: 8, extension: 'PDF' }, 93, 'https://books.test:7443'))
    .toBe('rustreader://books.test:7443/cloud/index.php/f/93')
})

test('only offers the handoff for identified, supported files over HTTPS', () => {
  const item = { extension: 'epub' }
  for (const id of [null, 0, 'bad', '3/4']) expect(rustreaderLink(item, id, 'https://books.test')).toBe('')
  expect(rustreaderLink(item, 3, 'http://books.test')).toBe('')
  expect(rustreaderLink({ extension: 'txt' }, 3, 'https://books.test')).toBe('')
  expect(rustreaderLink({ ...item, scanStatus: 'missing' }, 3, 'https://books.test')).toBe('')
})
