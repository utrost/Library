<script setup>
import { ref } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'

const props = defineProps({ selection: { type: Object, required: true }, requestToken: String, disabled: Boolean })
const busy = ref(false), error = ref('')
async function preview() {
  if (busy.value || props.disabled) return
  busy.value = true; error.value = ''
  try {
    const response = await fetch(generateUrl('/apps/library/api/filing/authorChangePreview'), {
      method: 'POST', headers: { 'Content-Type': 'application/json', requesttoken: props.requestToken }, body: JSON.stringify(props.selection),
    })
    if (!response.ok) throw Error()
    const job = await response.json()
    location.assign(generateUrl('/apps/library/') + '?moves=1&filing=' + encodeURIComponent(job.id))
  } catch { error.value = t('library', 'Could not prepare filing preview.') } finally { busy.value = false }
}
</script>
<template>
  <button type="button" :disabled="disabled || busy" @click="preview">{{ selection.filenameOnly ? t('library', 'Rename file in current folder') : t('library', 'Refile and rename in current shelf') }}</button>
  <span v-if="error" role="alert">{{ error }}</span>
</template>
