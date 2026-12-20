export function subjectTopicUrl(directory, topic, grant = 0) {
  const url = new URL(directory, window.location.href)
  url.searchParams.set('subjects', '1')
  url.searchParams.set('topic', topic)
  if (grant) url.searchParams.set('share', String(grant))
  return url.pathname + url.search
}

export function subjectFilters(value) {
  try {
    const labels = JSON.parse(value || '[]')
    return Array.isArray(labels) ? labels.filter(label => typeof label === 'string').slice(0, 8) : []
  } catch {
    return []
  }
}

export function setSubjectFilters(params, labels) {
  params.delete('subject')
  params.delete('subjectFilters')
  const chosen = Array.from(new Map(labels.filter(Boolean).map(label => [label.toLowerCase(), label])).values()).slice(0, 8)
  if (chosen.length === 1) params.set('subject', chosen[0])
  else if (chosen.length) params.set('subjectFilters', JSON.stringify(chosen))
  return params
}
