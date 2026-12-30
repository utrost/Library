import { ref } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'

export function useEditedFileSync(onStarted) {
  const busy = ref(false)
  const error = ref('')
  async function start(requestToken, { ids, filters, fields, convertCbr, catalogueWins }) {
    if (busy.value) return
    busy.value = true
    error.value = ''
    try {
      const response = await fetch(generateUrl('/apps/library/api/file-sync'), {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', requesttoken: requestToken },
        body: JSON.stringify({ ...filters, action: fields ? 'preview' : 'compareEdited', selection: { ids, fields, convertCbr, catalogueWins } }),
      })
      const run = await response.json()
      if (!response.ok || !run.id) throw new Error(run.error === 'empty_selection'
        ? t('library', 'No matching books are available to sync.') : t('library', 'Could not start file sync.'))
      onStarted(run.id)
    } catch (cause) {
      error.value = cause.message
    } finally {
      busy.value = false
    }
  }
  return { busy, error, start }
}
