import choices from '../lib/Service/catalogue-filter-choices.json'
import fields from '../lib/Service/catalogue-filter-fields.json'
import operators from '../lib/Service/catalogue-filter-operators.json'
import { subjectFilters } from './subject-filters.js'

export { fields, operators, choices }
export const labels = {
  exact: 'Is exactly', starts: 'Starts with', contains: 'Contains', notContains: 'Does not contain', gt: 'Greater than', lt: 'Less than',
  notExact: 'Is not exactly', notStarts: 'Does not start with', ends: 'Ends with', gte: 'At least', lte: 'At most',
  between: 'Between (inclusive)', missing: 'Is blank', present: 'Is not blank', yes: 'Is true', no: 'Is false',
  any: 'Includes any of', all: 'Includes all of', none: 'Includes none of', within: 'In folder',
  topic: 'Includes topic and narrower subjects', identity: 'Selected directory entry', legacy: 'Catalogue match',
  blankCredit: 'Has no imported credit',
}
export const legacyKeys = [...Object.keys(fields).filter(key => key !== 'shelf' && key !== 'folder'), 'presence', 'subjectFilters', 'authorId', 'noCreator', 'noPublication', 'noDate', 'noDescription']
const flagPresence = ['starred','manuallyEdited','needsMetadata','coverReview','titleFromFilename','weakMetadata','unreviewedImports']
export function catalogueRules(filters) {
  const group = filters.rules ? JSON.parse(filters.rules) : { match: 'all', rows: [] }
  // Legacy query parameters outside an existing group are independent AND constraints.
  // They keep their own removable chips, including when the row group uses Match any.
  if (group.rows.length) return group
  const add = (field, op, ...values) => group.rows.push({ field, op, values })
  for (const [field, mode] of Object.entries(JSON.parse(filters.presence || '{}'))) {
    add(field, flagPresence.includes(field) ? (mode === 'present' ? 'yes' : 'no') : mode)
  }
  for (const value of subjectFilters(filters.subjectFilters)) add('subject','topic',value)
  for (const key of legacyKeys) {
    const value = filters[key]
    if (!value || key === 'presence' || key === 'subjectFilters') continue
    if (key === 'authorId') add('creator','identity',value)
    else if (['genreId','seriesId'].includes(key)) add(key,'identity',value)
    else if (key === 'subject') add(key,'topic',value)
    else if (key === 'noCreator') add('creator','blankCredit')
    else if (key === 'noPublication') add('publication','legacy','1')
    else if (key === 'noDate') add('year','legacy','1')
    else if (key === 'noDescription') add('description','legacy','1')
    else if (key === 'creator' || key === 'publisher') add(key,'legacy',value)
    else if (key === 'workflowStatus' && value === 'not-set') add(key,'missing')
    else if (fields[key]?.[1] === 'flag') add(key,'yes')
    else add(key, key === 'folder' ? 'within' : 'exact',value)
  }
  return group
}

// Paths address the applied tree, so identical rules in separate groups stay independent.
export function removeRuleAt(group, path, expected) {
  const [index,...rest] = path
  const row = group.rows[index]
  if (!row) return false
  if (rest.length) {
    if (!row.rows || !removeRuleAt(row, rest, expected)) return false
    if (row.rows.length) return true
  } else if (expected && JSON.stringify(row) !== JSON.stringify(expected)) {
    return false
  }
  group.rows.splice(index, 1)
  return true
}

export function ruleParams(current, group) {
  const params = new URLSearchParams(current)
  if (!params.has('rules')) for (const key of legacyKeys) params.delete(key)
  for (const key of ['rules','cursor','page']) params.delete(key)
  if (group.rows.length) params.set('rules', JSON.stringify(group))
  return params
}
