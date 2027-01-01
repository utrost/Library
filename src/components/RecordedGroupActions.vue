<script setup>
import DirectoryActions from './DirectoryActions.vue'
import EntityPicker from './EntityPicker.vue'
import { generateUrl } from '@nextcloud/router'
import { ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { curationRequest } from '../curation-api.js'

const props = defineProps({ row: Object, requestToken: String, field: String })
const source = ref(props.row.credits[0])
const action = ref(''), query = ref(''), name = ref(''), busy = ref(false), error = ref('')
let requestId = ''
watch(() => props.row.credits, credits => {
  if (!credits.includes(source.value)) source.value = credits[0]
})
watch(source, () => { action.value = ''; error.value = '' })
watch(name, () => { requestId = ''; error.value = '' })
async function destinations(query, signal) {
  const url = generateUrl('/apps/library/value-mappings/publisher-values') + '?' + new URLSearchParams({ field: props.field, search: query })
  const response = await fetch(url, { signal, cache: 'no-store' })
  if (!response.ok) throw new Error()
  return (await response.json()).filter(label => label !== source.value).map(label => ({ label }))
}
function openEditor(mode) {
  action.value = mode
  requestId = ''
  error.value = query.value = ''
  name.value = mode === 'rename' ? source.value : ''
}
function cancel() {
  action.value = ''
  error.value = ''
}
async function preview() {
  if (busy.value || !name.value.trim() || name.value.trim() === source.value) return
  busy.value = true
  error.value = ''
  try {
    requestId ||= Array.from(crypto.getRandomValues(new Uint8Array(16)), byte => byte.toString(16).padStart(2, '0')).join('')
    const job = await curationRequest('/jobs/group-change', props.requestToken, { field: props.field, action: action.value, source: source.value, name: name.value.trim(), requestId })
    const url = new URL(location.href)
    url.searchParams.delete('groupName')
    url.searchParams.set('curation', '1')
    url.searchParams.set('curationTab', 'jobs')
    url.searchParams.set('curationJob', job.id)
    location.assign(url.href)
  } catch (e) { error.value = e.message } finally { busy.value = false }
}
</script>

<template>
  <DirectoryActions :name="row.label">
    <label v-if="row.credits.length > 1">{{ t('library', 'Recorded publisher') }}
      <select v-model="source" :disabled="busy"><option v-for="credit in row.credits" :key="credit">{{ credit }}</option></select>
    </label>
    <bdi v-else-if="source !== row.label">{{ source }}</bdi>
    <template v-if="!action">
      <button type="button" @click="openEditor('rename')">{{ t('library', 'Edit') }}</button>
      <button type="button" @click="openEditor('merge')">{{ t('library', 'Merge') }}</button>
    </template>
    <form v-else @submit.prevent="preview">
      <label v-if="action === 'rename'">{{ field === 'publisher' ? t('library', 'New publisher name') : t('library', 'New publication name') }}
        <input v-model="name" maxlength="512" required :disabled="busy">
      </label>
      <template v-else>
        <EntityPicker v-model="query" :label="field === 'publisher' ? t('library', 'Publisher to keep') : t('library', 'Publication to keep')"
          :minimum="1" :search="destinations" :disabled="busy" @update:model-value="name = ''" @choose="name = $event.label" />
        <p v-if="name"><bdi>{{ source }}</bdi> → <bdi>{{ name }}</bdi></p>
      </template>
      <p>{{ field === 'publication' ? t('library', 'Review matching magazine and journal issues across all your shelves.') : t('library', 'Review matching books across all your shelves.') }}</p>
      <button type="submit" :disabled="busy || !name.trim() || name.trim() === source">{{ t('library', 'Review change') }}</button>
      <button type="button" :disabled="busy" @click="cancel">{{ t('library', 'Cancel') }}</button>
      <p v-if="error" role="alert">{{ error }}</p>
    </form>
  </DirectoryActions>
</template>
