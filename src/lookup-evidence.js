import { isbnComparisonKey } from './path-inference.js'

export function matchedIsbn(candidate, query) {
  const key = isbnComparisonKey(query)
  return key && candidate.match === 'isbn'
    ? candidate.isbn?.find(code => isbnComparisonKey(code) === key) || '' : ''
}
