import { expect, it } from 'vitest'
import { authorNameFix } from './author-name-fix.js'

const draft = (display_name, sort_name = display_name, given_name = '', family_name = '') =>
  ({ display_name, sort_name, given_name, family_name })

it.each([
  ['Doe, John A.', 'Doe, John A.', '', '', 'John A. Doe', 'Doe, John A.', 'John A.', 'Doe'],
  ['Jon A Doe', 'Jon A Doe', '', '', 'Jon A Doe', 'Doe, Jon A', 'Jon A', 'Doe'],
  ['J.  R. R. Tolkien', 'J.  R. R. Tolkien', '', '', 'J.  R. R. Tolkien', 'Tolkien, J.  R. R.', 'J.  R. R.', 'Tolkien'],
  ['J.R.R. Tolkien', 'J.R.R. Tolkien', '', '', 'J.R.R. Tolkien', 'Tolkien, J.R.R.', 'J.R.R.', 'Tolkien'],
  ['Ana-María O’Neill', 'Ana-María O’Neill', '', '', 'Ana-María O’Neill', 'O’Neill, Ana-María', 'Ana-María', 'O’Neill'],
  ['Ursula K. Le Guin', 'Le Guin, Ursula K.', '', '', 'Ursula K. Le Guin', 'Le Guin, Ursula K.', 'Ursula K.', 'Le Guin'],
  ['Ursula K. Le Guin', 'Ursula K. Le Guin', '', 'Le Guin', 'Ursula K. Le Guin', 'Le Guin, Ursula K.', 'Ursula K.', 'Le Guin'],
])('fixes %s using the available name parts', (d, s, g, f, display, sort, given, family) => {
  const fixed = authorNameFix(draft(d, s, g, f))
  expect(fixed).toEqual(draft(display, sort, given, family))
  expect(authorNameFix(fixed)).toBeNull()
})

it.each([
  draft('Cher'), draft('Oxford University Press'), draft('Marvel Comics'), draft('Arthur Conan Doyle'),
  draft('Doe, John, Jr.'), draft('John Smith, Ph.D.'), draft('Jon A. Doe', 'Doe, John A.'),
  draft('John Doe', 'Doe, John', 'Jon'), draft('John Doe', 'John Doe', '', 'Smith'),
])('leaves ambiguous or conflicting names for manual editing', value => {
  expect(authorNameFix(value)).toBeNull()
})
