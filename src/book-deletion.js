import { t } from '@nextcloud/l10n'

export const deletionWarnings = {
  opf_shared: t('library', 'The OPF is shared with another publication and will be kept.'),
  opf_retained: t('library', 'The book was deleted, but its OPF could not be removed.'),
  folder_retained: t('library', 'The book was deleted, but the parent folder was kept.'),
  catalogue_cleanup: t('library', 'The file was deleted, but catalogue cleanup needs a rescan. You can then forget the missing publication.'),
  reconciliation_pending: t('library', 'The file was deleted. Run a scan to refresh the catalogue status.'),
}
