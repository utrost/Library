import { t } from '@nextcloud/l10n'

export function metadataSaveFeedback(result) {
  return result.fileSyncStatus ? fileSaveFeedback(result.fileSyncStatus) : t('library', 'Book details saved')
}

export function fileSaveFeedback(status) {
  switch (status) {
    case 'queued': return t('library', 'Book details saved. The file update is queued.')
    case 'unchanged': return t('library', 'Book details saved. There are no file changes to queue.')
    case 'unavailable': return t('library', 'Book details saved. File sync is unavailable for this book.')
    default: return t('library', 'Metadata saved.')
  }
}
