import { t } from '@nextcloud/l10n'

const outcomes = { one_match: t('library', 'One match'), multiple_matches: t('library', 'Multiple matches'), no_match: t('library', 'No match'), failed: t('library', 'Search failed'), edition_selected: t('library', 'Edition selected'), catalogue_saved: t('library', 'Saved to catalogue'), no_change: t('library', 'Reviewed without changes') }
export const runLabel = code => outcomes[code] || code

const fileStates = { pending: t('library', 'File write pending'), verified: t('library', 'File write verified'), failed: t('library', 'File write failed'), restored: t('library', 'Original restored') }
export const fileState = code => fileStates[code] || code
export function fileReason(code) {
  if (!code) return ''
  if (code === 'backup_limit') return t('library', 'The backup limit was reached. Free a backup slot and retry.')
  if (['source_changed','metadata_changed','preview_expired'].includes(code)) return t('library', 'The book changed. Start a fresh review.')
  if (['complex_metadata','protected_pdf','protected_epub','unsupported_pdf','unsupported_epub','storage_not_supported','not_found'].includes(code)) return t('library', 'This source cannot be updated safely. The catalogue change was saved.')
  return t('library', 'Inspect the retained original before retrying.')
}
