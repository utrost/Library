import { computed, ref } from 'vue'

export function useMetadataDraft(draft) {
  const snapshot = ref('')
  const lookupApproval = ref(null)
  const needsReload = ref(false)
  const dirty = computed(() => snapshot.value !== '' && (JSON.stringify(draft) !== snapshot.value || lookupApproval.value !== null))

  function markSaved() {
    lookupApproval.value = null
    snapshot.value = JSON.stringify(draft)
  }

  return { lookupApproval, needsReload, dirty, markSaved, original: () => JSON.parse(snapshot.value || '{}') }
}

export function metadataLines(value) { return String(value || '').split('\n').map(line => line.trim()).filter(Boolean) }

export function metadataFilingSelection(item, draft) {
  const previous = item.canonicalAuthors || []
  const sameAuthors = previous.length === draft.authorLinks.length && previous.every((row, i) => Number(row.id) === draft.authorLinks[i].id)
  if (sameAuthors) {
    const year = value => String(value || '').match(/^[0-9]{4}/)?.[0] || ''
    if ((item.title || '') === (draft.title || '') && year(item.publicationDate) === year(draft.publicationDate)) return null
    return { ids: [item.id], filenameOnly: true }
  }
  return { ids: [item.id], previous: previous.slice(0, 1).map(row => row.name), previousAuthor: Number(previous[0]?.id || 0) }
}

export function metadataSaveBody({ requestToken, item, draft, original, approval, intent, writeFiles, refile }) {
  const body = new FormData()
  body.set('requesttoken', requestToken)
  body.set('metadataAutosave', '1')
  body.set('metadataRevision', item?.metadataRevision || '')
  body.set('simpleEditor', '1')
  if (refile?.state === 'ready') {
    body.set('fileChangeApproval', refile.approval)
    body.set('fileChangeRule', refile.mode)
  }
  if (writeFiles === undefined) body.set('useFileSyncPreference', '1')
  else body.set('queueFileSync', writeFiles ? '1' : '0')
  if (intent === 'fileSync') body.set('queueFileSync', '1')
  if (intent === 'review') body.set('reviewRevision', item.reviewRevision)
  if (approval) body.set('lookupApproval', JSON.stringify({ ...approval, writeFile: intent === 'providerFile' }))
  body.set('editorLinks', JSON.stringify({
    beforeAuthors: (item.canonicalAuthors || []).map(author => Number(author.id)),
    authors: draft.authorLinks.map(author => author.create ? { create: author.name } : author.id == null ? author.name : Number(author.id)),
    beforeSeries: item.canonicalSeries?.[0] ? Number(item.canonicalSeries[0].id) : null,
    series: draft.seriesLink ? (draft.seriesLink.id == null ? draft.seriesLink.name : Number(draft.seriesLink.id)) : null,
    beforePart: String(item.canonicalSeries?.[0]?.part || ''),
    part: draft.seriesPart,
    beforeGenres: (item.canonicalGenres || []).map(genre => Number(genre.id)),
    genres: draft.genres.map(genre => Number(genre.id)),
  }))
  for (const key of ['publicationType', 'title', 'subtitle', 'publication', 'publicationDate', 'printedIssue', 'coverDateEnd', 'coverDateLabel', 'publisher', 'description', 'personalRating']) {
    if (draft[key] !== original[key]) body.set(key, String(draft[key] ?? ''))
  }
  for (const key of ['language', 'subjects', 'classifications']) {
    if (draft[key] === original[key]) continue
    const entries = metadataLines(draft[key])
    if (entries.length === 0) body.set(key, '')
    else entries.forEach(entry => body.append(`${key}[]`, entry))
  }
  const identifierValues = rows => (rows || []).map(row => [row.scheme, row.displayValue])
  if (JSON.stringify(identifierValues(draft.identifiers)) !== JSON.stringify(identifierValues(original.identifiers))) {
    body.set('identifiersPresent', '1')
    draft.identifiers.forEach((identifier, index) => {
      body.set(`identifiers[${index}][scheme]`, identifier.scheme)
      body.set(`identifiers[${index}][displayValue]`, identifier.displayValue)
    })
  }
  return body
}

function listText(value) {
  return Array.isArray(value) ? value.join('\n') : String(value || '').split(';').map(v => v.trim()).filter(Boolean).join('\n')
}
export function languageText(value) {
  return Array.isArray(value) ? value.join('\n') : String(value || '').split(/[;,\n]+/).map(v => v.trim()).filter(Boolean).join('\n')
}

export function metadataDraftForItem(source) {
  const draft = {}
  for (const key of ['publicationType', 'title', 'subtitle', 'publication', 'publicationDate', 'printedIssue', 'coverDateEnd', 'coverDateLabel', 'publisher', 'description']) draft[key] = source[key] || ''
  draft.authorLinks = (source.canonicalAuthors || []).map(author => ({ id: Number(author.id), name: author.name }))
  draft.seriesLink = source.canonicalSeries?.[0] ? { id: Number(source.canonicalSeries[0].id), name: source.canonicalSeries[0].name } : null
  draft.seriesPart = String(source.canonicalSeries?.[0]?.part || '')
  draft.genres = (source.canonicalGenres || []).map(genre => ({ id: Number(genre.id), name: genre.name }))
  draft.language = languageText(source.language)
  draft.subjects = listText(source.subjects)
  draft.classifications = listText(source.classifications)
  draft.personalRating = source.personalRating ?? ''
  draft.identifiers = Array.isArray(source.identifiers) ? source.identifiers.map(row => ({ scheme: row.scheme, displayValue: row.displayValue || '', valid: row.valid, originalScheme: row.scheme, originalDisplayValue: row.displayValue || '' })) : []
  return draft
}

export function applyLookupFields(draft, fields, comicVine) {
  if (Array.isArray(fields.authorLinks)) draft.authorLinks = fields.authorLinks.map(author => ({ ...author }))
  if (comicVine) {
    if (fields.series) {
      if (draft.seriesLink?.name !== fields.series) draft.seriesLink = { id: null, name: fields.series }
      draft.publication = fields.series
    }
    if (fields.printedIssue) {
      draft.printedIssue = fields.printedIssue
      if (draft.seriesLink) draft.seriesPart = fields.printedIssue
    }
    if (fields.coverDateLabel) {
      draft.coverDateLabel = fields.coverDateLabel
    }
    if (fields.authors) {
      draft.authorLinks = fields.authors.map(name => draft.authorLinks.find(author => author.name === name) || { id: null, name })
    }
  }
  for (const [key, value] of Object.entries(fields)) {
    if (['title', 'subtitle', 'publisher', 'publicationDate', 'description', 'subjects', 'classifications', 'language'].includes(key)) draft[key] = value
  }
  if (Array.isArray(fields.isbn)) {
    const known = new Set((draft.identifiers || []).filter(row => row.scheme === 'isbn').map(row => String(row.displayValue || '').replace(/[\s-]/g, '').toUpperCase()))
    for (const value of fields.isbn) {
      const normalized = String(value).replace(/[\s-]/g, '').toUpperCase()
      if (known.has(normalized)) continue
      draft.identifiers.push({ scheme: 'isbn', displayValue: value })
      known.add(normalized)
    }
  }
  if (Array.isArray(fields.ggkey)) {
    const known = new Set((draft.identifiers || []).filter(row => row.scheme === 'ggkey').map(row => String(row.displayValue || '')))
    for (const value of fields.ggkey) {
      if (known.has(value)) continue
      draft.identifiers.push({ scheme: 'ggkey', displayValue: value })
      known.add(value)
    }
  }
}
