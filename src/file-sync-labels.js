import { t } from '@nextcloud/l10n'

const states = {
  complete: 'Complete', previewing: 'Previewing', applying: 'Applying', restoring: 'Restoring', review: 'Needs review', edit_queued: 'Queued', manual_compare: 'Comparing edited fields',
  fields_needed: 'Choose fields for this earlier edit', queued: 'Queued', pending: 'Queued', ready: 'Ready', applied: 'Applied', unchanged: 'Already in sync',
  conflict: 'Needs review', changed: 'Changed since preview', unsupported: 'Unsupported or unavailable',
  failed: 'Failed', skipped: 'Skipped', paused: 'Paused', restored: 'Original restored',
  restore_pending: 'Restoring', restore_failed: 'Restore needs attention', recovery_required: 'Recovery required',
}

export function syncState(code) {
  return t('library', states[code] || 'Needs attention')
}
