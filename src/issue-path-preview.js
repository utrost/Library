import { validStoredField } from './path-inference.js'

// The sample and the final batch check use the same server-side path parser.
export function issuePathPreview(item) {
  const values = item.issueValues || {}
  if (!Object.keys(values).length) return null
  const changes = Object.entries(values).filter(([field, value]) => validStoredField(field, value)).map(([field, value]) => {
    const before = item.current[field] || ''
    return { field, value, before, status: before === value ? 'unchanged' : before ? 'conflict' : 'ready' }
  })
  const status = changes.some(change => change.status === 'conflict') ? 'conflict'
    : changes.some(change => change.status === 'ready') ? 'ready' : 'unchanged'
  return { ...item, changes, status }
}
