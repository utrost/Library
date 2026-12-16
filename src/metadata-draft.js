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

export function metadataSaveBody({ requestToken, item, draft, original, approval, intent }) {
  const body = new FormData()
  body.set('requesttoken', requestToken)
  body.set('metadataAutosave', '1')
  body.set('metadataRevision', item?.metadataRevision || '')
  body.set('simpleEditor', '1')
  body.set('useFileSyncPreference', '1')
  if (intent === 'fileSync') body.set('queueFileSync', '1')
  if (intent === 'review') body.set('reviewRevision', item.reviewRevision)
  if (approval) body.set('lookupApproval', JSON.stringify({ ...approval, writeFile: intent === 'providerFile' }))
  body.set('editorLinks', JSON.stringify({
    beforeAuthors: (item.canonicalAuthors || []).map(author => Number(author.id)),
    authors: draft.authorLinks.map(author => author.id == null ? author.name : Number(author.id)),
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
