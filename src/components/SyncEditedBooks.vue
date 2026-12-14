<script setup>
import { ref } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'

const props = defineProps({ ids: Array, filters: Object, requestToken: String, disabled: Boolean })
const emit = defineEmits(['started'])
const busy = ref(false)
const error = ref('')
async function start() {
  if (busy.value || props.disabled) return
  busy.value = true
  error.value = ''
  try {
    const response = await fetch(generateUrl('/apps/library/api/file-sync'), {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', requesttoken: props.requestToken },
      body: JSON.stringify({ ...props.filters, action: 'syncEdits', selection: { ids: props.ids } }),
    })
    const run = await response.json()
    if (!response.ok || !run.id) throw new Error(run.error === 'empty_selection'
      ? t('library', 'No matching books are available to sync.') : t('library', 'Could not start file sync.'))
    emit('started', run.id)
  } catch (cause) {
    error.value = cause.message
  } finally { busy.value = false }
}
</script>
<template>
  <button type="button" :disabled="disabled || busy" @click="start"><slot /></button>
  <span v-if="error" role="alert">{{error}}</span>
</template>
