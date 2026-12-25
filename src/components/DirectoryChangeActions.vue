<script setup>
import { ref } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'

const props = defineProps({ field: { type: String, required: true }, selection: { type: Object, required: true }, requestToken: String, disabled: Boolean })
const busy = ref(false), error = ref('')
async function preview(files) {
  if (busy.value || props.disabled) return
  busy.value = true; error.value = ''
  const { job, ids } = props.selection
  const seriesOperation = props.field === 'series' && job
  const endpoint = files ? '/apps/library/api/file-sync' : seriesOperation ? '/apps/library/api/filing/seriesChangePreview' : '/apps/library/api/filing/authorChangePreview'
  const body = files
    ? job ? { action: 'previewDirectoryChange', id: job, selection: { field: props.field } } : { action: 'preview', selection: { ids, fields: [props.field] } }
    : props.selection
  try {
    const response = await fetch(generateUrl(endpoint), {
      method: 'POST', headers: { 'Content-Type': 'application/json', requesttoken: props.requestToken }, body: JSON.stringify(body),
    })
    if (!response.ok) {
      const problem = await response.json().catch(() => ({}))
      if (problem.error === 'assignment_changed') error.value = t('library', 'The assignment changed. Review the current books before trying again.')
      else if (response.status === 404) error.value = t('library', 'This operation is no longer available. Refresh the history.')
      else if (response.status === 403) error.value = t('library', 'Permission denied')
      else if (response.status === 423 || problem.error === 'worker_busy') error.value = t('library', 'The worker is busy. Try again shortly.')
      else throw Error()
      return
    }
    const result = await response.json()
    const url = new URL(location.href)
    if (files) url.searchParams.set('fileSyncRun', result.id)
    else { url.searchParams.set('moves', '1'); url.searchParams.set('filing', result.id) }
    location.assign(url.href)
  } catch {
    error.value = files ? t('library', 'Could not prepare file comparison.') : t('library', 'Could not prepare filing preview.')
  } finally { busy.value = false }
}
</script>
<template>
  <button type="button" :disabled="disabled || busy" @click="preview(false)">{{ selection.filenameOnly ? t('library', 'Rename file in current folder') : t('library', 'Refile and rename in current shelf') }}</button>
  <button v-if="selection.reviewFiles !== false" type="button" :disabled="disabled || busy" @click="preview(true)">{{ field === 'series' ? t('library', 'Review series changes in files') : t('library', 'Review author changes in files') }}</button>
  <span v-if="error" role="alert">{{ error }}</span>
</template>
