<script setup>
import { ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { curationRequest } from '../curation-api.js'

const props = defineProps({ row: Object, requestToken: String, mappingsUrl: String, catalogueUrl: String })
const source = ref(props.row.credits[0])
const editing = ref(false), name = ref(''), busy = ref(false), error = ref('')
let requestId = ''
watch(() => props.row.credits, credits => {
  if (!credits.includes(source.value)) source.value = credits[0]
})
watch(source, () => { editing.value = false; error.value = '' })
watch(name, () => { requestId = ''; error.value = '' })
function openEditor() {
  name.value = source.value
  editing.value = true
}
function cancel() {
  editing.value = false
  error.value = ''
}
async function preview() {
  if (busy.value || !name.value.trim() || name.value.trim() === source.value) return
  busy.value = true
  error.value = ''
  try {
    requestId ||= Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('')
    const job = await curationRequest('/jobs/publisher-rename', props.requestToken, { source: source.value, name: name.value.trim(), requestId })
    location.assign(props.catalogueUrl + '?' + new URLSearchParams({ curation: '1', curationTab: 'jobs', curationJob: job.id }))
  } catch (e) { error.value = e.message } finally { busy.value = false }
}
</script>

<template>
  <details class="directory-actions">
    <summary :aria-label="t('library', 'Actions for {name}', { name: row.label }, { escape: false })">{{ t('library', 'Actions') }}</summary>
    <label v-if="row.credits.length > 1">{{ t('library', 'Recorded publisher') }}
      <select v-model="source" :disabled="busy"><option v-for="credit in row.credits" :key="credit">{{ credit }}</option></select>
    </label>
    <bdi v-else-if="source !== row.label">{{ source }}</bdi>
    <button v-if="!editing" type="button" @click="openEditor">{{ t('library', 'Rename publisher') }}</button>
    <form v-else @submit.prevent="preview">
      <label>{{ t('library', 'New publisher name') }} <input v-model="name" maxlength="512" required :disabled="busy"></label>
      <p>{{ t('library', 'Review books with this recorded publisher across all your shelves.') }}</p>
      <button type="submit" :disabled="busy || !name.trim() || name.trim() === source">{{ t('library', 'Review change') }}</button>
      <button type="button" :disabled="busy" @click="cancel">{{ t('library', 'Cancel') }}</button>
      <p v-if="error" role="alert">{{ error }}</p>
    </form>
    <a :href="mappingsUrl + '&merge=1&source=' + encodeURIComponent(source) + '#library-publisher-merge'">{{ t('library', 'Merge publishers') }}</a>
  </details>
</template>
