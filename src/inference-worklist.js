import { issuePathPreview } from './issue-path-preview.js'
import { inferPath } from './path-inference.js'
import { inferRule } from './path-inference-rule.js'

export function previewDefinition(item, definition, folder = '') {
  if (!definition) return { status: 'unmatched', changes: [] }
  if (definition.mode === 'issue') return issuePathPreview(item) || { status: 'unmatched', changes: [] }
  const path = definition.shelfRelative && folder ? folder + '/' + item.path : item.path
  return definition.mode === 'guided'
    ? inferRule(path, definition.rule, item.current)
    : inferPath(path, definition.pattern, item.current, definition.replaceUnderscores || false)
}

export function isCompleteMatch(result) {
  return ['ready', 'conflict', 'unchanged'].includes(result.status) && result.changes.length > 0
}

// Prefer definitions extracting more fields. Equal strongest matches need a human choice.
export function suggestChoice(item, choices, folder = '') {
  const matched = choices.map(choice => ({ choice, result: previewDefinition(item, choice, folder) }))
    .filter(entry => isCompleteMatch(entry.result))
  if (!matched.length) return { id: '', ambiguous: false }
  const score = entry => entry.result.changes.length
  const strongest = Math.max(...matched.map(score))
  const top = matched.filter(entry => score(entry) === strongest)
  const stored = top.filter(entry => !entry.choice.shelfRelative)
  const best = stored.length ? stored : top
  return { id: best.length === 1 ? best[0].choice.id : '', ambiguous: best.length > 1 }
}

export function mixedReviewContext(items, choices, assigned, selected, rootId, folder) {
  const definitions = {}, assignments = {}
  for (const item of items) {
    if (!selected.some(key => key.startsWith(`${item.id}:`))) continue
    const choice = choices.find(entry => entry.id === assigned[item.id])
    if (!choice) continue
    if (choice.mode === 'issue') definitions[choice.id] = { mode: 'issue' }
    else if (choice.mode === 'guided') definitions[choice.id] = { mode: 'guided', rule: choice.rule, ...(choice.shelfRelative ? { shelfRelative: true } : {}) }
    else definitions[choice.id] = { mode: 'pattern', pattern: choice.pattern, replaceUnderscores: choice.replaceUnderscores || false }
    assignments[item.id] = choice.id
  }
  return JSON.stringify({ mode: 'mixed', rootId: Number(rootId), folder, definitions, assignments })
}
