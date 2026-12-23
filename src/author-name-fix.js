// A comma or an existing name part supplies a boundary for compound surnames.
// With only a display-order credit, infer a boundary for two words or middle initials.
const initial = /^(?:\p{Lu}\.)*\p{Lu}\.?$/u
const word = /^\p{L}[\p{L}\p{M}]*(?:[-‐‑’']\p{L}[\p{L}\p{M}]*)*$/u
const nonPerson = new Set(('the and und et of various unknown anonymous staff editorial editors authors books press publishing publishers verlag éditions media group team society association committee foundation university institute department school council company ltd limited inc llc gmbh corporation comics collective productions museum agency organization organisation board services national international jr sr ii iii iv md phd dr prof').split(' '))

export function authorNameFix({ display_name: display, sort_name: sort, given_name: given, family_name: family }) {
  const credit = display || sort
  if (!credit) return null
  const inverted = [display, sort].find(value => value?.includes(','))
  let preferred, ordered, first, last
  if (inverted) {
    const parts = inverted.split(',').map(part => part.trim())
    if (parts.length !== 2) return null
    ;[last, first] = parts
    preferred = first + ' ' + last
    ordered = inverted
    if (display && display !== inverted && display !== preferred) return null
    if (sort && sort !== inverted && sort !== preferred) return null
  } else {
    if (display && sort && display !== sort) return null
    const splits = [...credit.matchAll(/\s+/gu)].map(match => [
      credit.slice(0, match.index), credit.slice(match.index + match[0].length),
    ])
    const matches = splits.filter(([g, f]) => {
      if (given || family) return (!given || given === g) && (!family || family === f)
      return !/\s/u.test(f) && g.split(/\s+/u).slice(1).every(token => initial.test(token))
    })
    if (matches.length !== 1) return null
    ;[first, last] = matches[0]
    preferred = credit
    ordered = last + ', ' + first
  }
  if ((given && given !== first) || (family && family !== last)) return null
  const givenTokens = first.split(/\s+/u), familyTokens = last.split(/\s+/u)
  if (!givenTokens.every(t => word.test(t) || initial.test(t)) || !familyTokens.every(t => word.test(t))) return null
  if ([...givenTokens, ...familyTokens].some(t => nonPerson.has(t.replaceAll('.', '').toLowerCase()))) return null
  if (!inverted && !given && !family && /^\p{L}\.?$/u.test(last)) return null
  if ([preferred, ordered, first, last].some(value => value.length > 255)) return null
  if (display === preferred && sort === ordered && given === first && family === last) return null
  return { display_name: preferred, sort_name: ordered, given_name: first, family_name: last }
}
