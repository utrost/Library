import { catalogueRules } from './catalogue-rules.js'
import { setSubjectFilters, subjectFilters } from './subject-filters.js'

export function isDefaultCatalogueSort(sort, query) {
  return sort === (query ? 'relevance' : 'title')
}

export function encodePresence(values) {
  const entries = Object.entries(values).filter(([, mode]) => mode === 'missing' || mode === 'present')
  entries.sort(([first], [second]) => first < second ? -1 : Number(first > second))
  return entries.length ? JSON.stringify(Object.fromEntries(entries)) : ''
}

export function catalogueFormParams(params, activeFilters, appliedQuery) {
  for (const key of ['share', 'sharedFolder', 'shelf', 'classificationBranch', 'statistic', 'presence','rules']) {
    if (activeFilters[key]) params.set(key, activeFilters[key])
    else params.delete(key)
  }
  params.delete('publicationSearch')
  params.delete('creatorSearch')
  params.delete('subjectSearch')
  params.delete('publisherSearch')
  params.delete('classificationSearch')
  params.delete('tagSearch')
  params.delete('folderSearch')
  params.delete('yearSearch')
  for (const key of Array.from(params.keys())) {
    if (String(params.get(key) || '').trim() === '') {
      params.delete(key)
    }
  }
  params.delete('page')
  if (params.get('view') === 'compact') {
    params.delete('view')
  }
  if (!params.has('sort') && !isDefaultCatalogueSort(activeFilters.sort, appliedQuery)) {
    params.set('sort', activeFilters.sort)
  }
  const sort = params.get('sort')
  if (isDefaultCatalogueSort(sort, params.get('q')) || (sort === 'title' && !appliedQuery) || (sort === 'relevance' && !params.has('q'))) {
    params.delete('sort')
  }
  return params
}

export function remainingFilterParams(key, activeFilters, presenceValues, limit) {
  const params = new URLSearchParams()
  if (limit) params.set('limit',limit)
  const query = key === 'q' ? '' : activeFilters.q
  for (const [param, value] of Object.entries(activeFilters)) {
    const normalized = String(value || '').trim()
    const defaultSort = param === 'sort' && (isDefaultCatalogueSort(normalized, query) || (!query && normalized === 'relevance'))
    if (normalized !== '' && param !== key && !(param === 'searchScope' && !query) && !defaultSort && !(param === 'view' && normalized === 'compact')) {
      params.set(param, normalized)
    }
  }
  if (key.startsWith('rules:')) {
    const group = catalogueRules({ rules: activeFilters.rules })
    group.rows.splice(Number(key.slice(6)), 1)
    if (group.rows.length) params.set('rules', JSON.stringify(group))
    else params.delete('rules')
  }
  if (key.startsWith('subjectFilters:')) {
    const label = key.slice('subjectFilters:'.length)
    setSubjectFilters(params, [activeFilters.subject, ...subjectFilters(activeFilters.subjectFilters).filter(value => value !== label)])
  }
  if (key.startsWith('presence:')) {
    const field = key.slice('presence:'.length)
    const presence = encodePresence({ ...presenceValues, [field]: '' })
    if (presence) params.set('presence', presence)
    else params.delete('presence')
  }
  return params
}
