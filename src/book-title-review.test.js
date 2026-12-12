import { expect, it } from 'vitest'
import { isbnFromTitle, reviewPdfTitle } from './book-title-review.js'

const pdf = { extension: 'pdf', metadataSource: 'pdf-info', title: '9780306406157.pdf', creators: 'Test Author',
  cachedPath: '/shelf/Test Author - Example Title_ Example Subtitle (2001).pdf' }

it('compares the cached filename with the imported title and splits an unambiguous subtitle', () => {
  expect(reviewPdfTitle(pdf)).toEqual({ basename: pdf.cachedPath.split('/').pop(), title: 'Example Title', subtitle: 'Example Subtitle' })
})
it.each(['1984', '2666', '9780306406158.pdf', 'An existing title'])('preserves the published title %s', title => {
  expect(reviewPdfTitle({ ...pdf, title })).toBeNull()
})
it('protects OPF precedence and reviewed values', () => {
  expect(reviewPdfTitle({ ...pdf, fieldSources: { title: 'opf' } })).toBeNull()
  expect(reviewPdfTitle({ ...pdf, userEdited: true, fieldValues: { title: 'Original' } })).toBeNull()
})
it.each(['9780306406157.pdf', 'Unknown - Maybe a title.pdf', 'Title: A: B.pdf'])('leaves an ambiguous basename for manual review', cachedPath => {
  expect(reviewPdfTitle({ ...pdf, cachedPath })?.title).toBe('')
})
it('accepts formatted ISBNs with valid checksums', () => {
  expect(isbnFromTitle('ISBN-10: 0-306-40615-2')).toBe('0306406152')
  expect(isbnFromTitle('9780306406157.pdf')).toBe('9780306406157')
  expect(isbnFromTitle('4006381333931')).toBe('')
})
