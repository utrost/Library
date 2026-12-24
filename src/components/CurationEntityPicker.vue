<script setup>
import { ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import EntityPicker from './EntityPicker.vue'
const props = defineProps({ kind: String, modelValue: { type: Array, default: () => [] }, disabled: Boolean, single: Boolean, label: String, createAuthor: Boolean, requestToken: String })
const emit = defineEmits(['update:modelValue'])
const term = ref('')
const creating = ref(false)
const createError = ref('')
watch(term, () => { createError.value = '' })
async function create() {
  const name = term.value.trim()
  if (!props.createAuthor || !name || creating.value || props.disabled) return
  creating.value = true
  createError.value = ''
  try {
    const response = await fetch(generateUrl('/apps/library/api/authors'), {
      method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', requesttoken: props.requestToken },
      body: JSON.stringify({ name }),
    })
    if (!response.ok) throw new Error()
    const author = await response.json()
    select({ id: Number(author.id), label: author.display_name })
  } catch { createError.value = t('library', 'The author change could not be saved.') }
  finally { creating.value = false }
}
watch(() => props.kind, () => { term.value = '' })
async function search(value, signal) {
  const response = await fetch(generateUrl(`/apps/library/api/${props.kind}`) + `?search=${encodeURIComponent(value)}`, { credentials: 'same-origin', cache: 'no-store', signal })
  if (!response.ok) throw new Error('unavailable')
  const data = await response.json()
  return (data[props.kind] || []).map(row => ({ id: Number(row.id), label: row.displayName || row.display_name || row.name }))
}
function select(row) {
  if (props.disabled) return
  const entry = { id: row.id, name: row.label }
  if (props.single || props.kind === 'series') emit('update:modelValue', [entry])
  else if (!props.modelValue.some(value => value.id === entry.id)) emit('update:modelValue', [...props.modelValue, entry])
  term.value = ''
}
</script>
<template>
  <div class="curation-entity-picker">
    <ul v-if="modelValue.length" class="selected"><li v-for="row in modelValue" :key="row.id"><span>{{ row.name }}</span><button type="button" :disabled="disabled" :aria-label="`${t('library', 'Remove')}: ${row.name}`" @click="emit('update:modelValue', modelValue.filter(value => value.id !== row.id))">×</button></li></ul>
    <EntityPicker v-if="!createAuthor || !modelValue.length" :key="kind" :minimum="createAuthor ? 1 : 3" v-model="term" :label="label || t('library', 'Find an existing name')" :search="search" :disabled="disabled || creating" @choose="select" />
    <button v-if="createAuthor && !modelValue.length && term.trim()" type="button" :disabled="disabled || creating" @click="create">{{ t('library', 'Create “{name}”', { name: term.trim() }) }}</button>
    <p v-if="createError" role="alert">{{ createError }}</p>
  </div>
</template>
<style scoped>
.curation-entity-picker { max-width: 40rem; min-width: 0; }
.selected { display: flex; flex-wrap: wrap; gap: .5rem; list-style: none; padding: 0; }
.selected li { display: flex; align-items: center; gap: .25rem; border-radius: 12px; background: var(--color-background-dark); padding-inline-start: .5rem; max-width: 100%; overflow-wrap: anywhere; }
.selected span { min-width: 0; }
.selected button { flex-shrink: 0; }
</style>
