import { expect, it } from 'vitest'
import { issuePathPreview } from './issue-path-preview.js'

it('compares server-parsed values to existing fields for individual review', () => {
  const values = { series: 'Jack Cross', printedIssue: '03', publicationDate: '2005-11' }
  const row = issuePathPreview({ issueValues: values, current: { series: 'Jack Cross', publicationDate: '2005' } })
  expect(row.status).toBe('conflict')
  expect(row.changes.map(change => change.status)).toEqual(['unchanged', 'ready', 'conflict'])
  expect(issuePathPreview({ current: {} })).toBeNull()
})
