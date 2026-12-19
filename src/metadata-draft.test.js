import { expect, it } from 'vitest'
import { reactive } from 'vue'
import { metadataSaveBody, useMetadataDraft } from './metadata-draft.js'

const item = {
  metadataRevision: 'metadata-revision', reviewRevision: 'review-revision',
  canonicalAuthors: [{ id: 2 }, { id: 5 }],
  canonicalSeries: [{ id: 6, part: '01' }],
  canonicalGenres: [{ id: 7 }, { id: 8 }],
}
const previous = {
  title: 'Unchanged', subtitle: 'Remove this', language: 'en', subjects: '', classifications: '',
  authorLinks: item.canonicalAuthors, seriesLink: item.canonicalSeries[0], seriesPart: '01',
  genres: item.canonicalGenres, identifiers: [],
}

it('keeps unspecified fields omitted and sends cleared fields and ordered relationships', () => {
  const draft = { ...previous, subtitle: '', language: '', subjects: '  First\nSecond  ', authorLinks: [...previous.authorLinks].reverse() }
  const body = metadataSaveBody({ requestToken: 'token', item, draft, original: previous, intent: 'catalogue' })
  expect(body.has('title')).toBe(false)
  expect(body.get('subtitle')).toBe('')
  expect(body.get('language')).toBe('')
  expect(body.getAll('subjects[]')).toEqual(['First', 'Second'])
  expect(body.get('metadataRevision')).toBe(item.metadataRevision)
  expect(body.has('reviewRevision')).toBe(false)
  expect(JSON.parse(body.get('editorLinks'))).toEqual({
    beforeAuthors: [2, 5], authors: [5, 2], beforeSeries: 6, series: 6, beforePart: '01', part: '01',
    beforeGenres: [7, 8], genres: [7, 8],
  })
})

it.each(['catalogue', 'providerFile', 'fileSync', 'review'])('keeps the %s request distinct', intent => {
  const approval = intent === 'fileSync' ? null : { jobId: 'staged', fields: ['publisher'] }
  const body = metadataSaveBody({ requestToken: 'token', item, draft: previous, original: previous, approval, intent })
  expect(body.get('queueFileSync')).toBe(intent === 'fileSync' ? '1' : null)
  expect(body.get('reviewRevision')).toBe(intent === 'review' ? item.reviewRevision : null)
  if (approval) expect(JSON.parse(body.get('lookupApproval'))).toEqual({ ...approval, writeFile: intent === 'providerFile' })
  else expect(body.has('lookupApproval')).toBe(false)
})

it('tracks dirty edits and staged approvals against the saved snapshot', () => {
  const draft = reactive({ ...previous })
  const { dirty, lookupApproval, original, markSaved } = useMetadataDraft(draft)
  markSaved()
  expect(dirty.value).toBe(false)
  lookupApproval.value = { jobId: 'chosen' }
  expect(dirty.value).toBe(true)
  draft.title = 'New title'
  expect(original().title).toBe('Unchanged')
  markSaved()
  expect(dirty.value).toBe(false)
  expect(lookupApproval.value).toBeNull()
  expect(original().title).toBe('New title')
})

it.each([true, false])('uses the operation file-write choice (%s) independently of the preference', writeFiles => {
  const body = metadataSaveBody({requestToken:'token', item, draft:previous, original:previous, intent:'catalogue', writeFiles})
  expect(body.get('queueFileSync')).toBe(writeFiles ? '1' : '0')
  expect(body.has('useFileSyncPreference')).toBe(false)
})
