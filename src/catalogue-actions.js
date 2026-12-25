const inlineActions = new Set(['tag', 'untag', 'edit', 'covers', 'reset', 'sync-edits'])

export function catalogueActionsHandler({ ready, selected, eligibleForFiling, matching, batch, closeBatch, previewDelete, setScope, panels }) {
  return action => {
    if (!ready()) return
    if (inlineActions.has(action)) return batch(action)
    const checked = selected()
    const ids = action === 'filing' ? eligibleForFiling() : checked
    if (checked.length && !ids.length) return
    closeBatch()
    if (action === 'delete') return previewDelete()
    if (!panels[action]) return
    if (ids.length) {
      setScope({ ids: [...ids], filters: {}, chips: [], count: ids.length, excluded: checked.length - ids.length })
    } else {
      const { filters, chips, count } = matching()
      setScope({ ids: [], filters: Object.fromEntries(Object.entries(filters || {}).filter(([, value]) => value != null && value !== '')), chips: [...chips], count })
    }
    panels[action]()
  }
}
