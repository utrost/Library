import { t } from '@nextcloud/l10n'

const states = {
  verified: () => t('library', 'File write verified'),
  writing: () => t('library', 'Writing'),
  rolled_back: () => t('library', 'Original restored'),
  complete: () => t('library', 'Complete'),
  previewing: () => t('library', 'Previewing'),
  applying: () => t('library', 'Applying'),
  restoring: () => t('library', 'Restoring'),
  review: () => t('library', 'Needs review'),
  edit_queued: () => t('library', 'Queued'),
  manual_compare: () => t('library', 'Comparing edited fields'),
  fields_needed: () => t('library', 'Choose fields for this earlier edit'),
  queued: () => t('library', 'Queued'),
  pending: () => t('library', 'Queued'),
  ready: () => t('library', 'Ready'),
  applied: () => t('library', 'Applied'),
  unchanged: () => t('library', 'Already in sync'),
  conflict: () => t('library', 'Needs review'),
  changed: () => t('library', 'Changed since preview'),
  inaccessible: () => t('library', 'Read-only or unavailable file'),
  unsupported: () => t('library', 'Unsupported or unavailable'),
  failed: () => t('library', 'Failed'),
  skipped: () => t('library', 'Skipped'),
  paused: () => t('library', 'Paused'),
  restored: () => t('library', 'Original restored'),
  restore_pending: () => t('library', 'Restoring'),
  restore_failed: () => t('library', 'Restore needs attention'),
  recovery_required: () => t('library', 'Recovery required'),
}

export function syncState(code) {
  return Object.hasOwn(states, code) ? states[code]() : t('library', 'Needs attention')
}
