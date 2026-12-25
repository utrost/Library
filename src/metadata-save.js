import { t } from '@nextcloud/l10n'

// A missing response cannot tell us whether the server committed the edit.
export async function saveBookMetadata(url, body) {
  let response
  let result
  try {
    response = await fetch(url, { method: 'POST', credentials: 'same-origin', body })
    result = await response.json()
  } catch {
    throw new Error(t('library', 'Could not confirm the save. Reload the book details before trying again.'))
  }
  if (!response.ok || !result?.saved) throw new Error(result?.error || t('library', 'Metadata was not saved.'))
  return result
}
