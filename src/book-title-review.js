import { validIsbn } from './path-inference.js'

export function isbnFromTitle(title) {
  const match = String(title || '').trim().match(/^(?:isbn(?:-1[03])?[\s:]+)?([\dX][\dX -]+)(?:\.pdf)?$/i)
  const code = match?.[1].replace(/[\s-]/g, '').toUpperCase()
  if (!code || (code.length === 13 && !/^97[89]/.test(code))) return ''
  return validIsbn(code) ? code : ''
}

export function reviewPdfTitle(item) {
  if (item?.extension?.toLowerCase() !== 'pdf' || !isbnFromTitle(item.title)) return null
  const source = item.fieldSources?.title || item.metadataSource
  if (source !== 'pdf-info' || (item.userEdited && item.fieldValues?.title !== item.title)) return null
  return filenameCandidate(item)
}

export function filenameCandidate(item) {
  const basename = String(item.cachedPath || '').split('/').pop()
  let text = basename.replace(/\.(?:pdf|epub)$/i, '').replace(/\s+\(\d{4}\)$/, '').trim()
  const bylines = [item.creators, ...(item.canonicalAuthors || []).map(author => author.name)].filter(Boolean)
  const parts = text.split(' - ')
  if (parts.length > 1) {
    if (parts.length !== 2 || !bylines.some(author => author.trim().toLowerCase() === parts[0].trim().toLowerCase())) text = ''
    else text = parts[1].trim()
  }
  if (!/\p{L}{2}/u.test(text) || isbnFromTitle(text)) return { basename, title: '', subtitle: '' }
  const [title, subtitle = '', ...extra] = text.split(/:\s+|_\s+/)
  if (extra.length || !title.trim()) return { basename, title: '', subtitle: '' }
  return { basename, title: title.trim(), subtitle: subtitle.trim() }
}
