<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { generateUrl } from '@nextcloud/router'
import EntityPicker from './EntityPicker.vue'
import { t } from '@nextcloud/l10n'

const props = defineProps({ current: Array, credits: Array, matches: Object, disabled: Boolean })
const emit = defineEmits(['change'])
const final = ref([])
const identitySelect = ref(null)
async function resolveCredit(name) {
  offered.value = name
  await nextTick()
  identitySelect.value?.focus()
}
const offered = ref(''), identity = ref(''), position = ref(-1)
const searchTerm = ref(''), picked = ref(null)
const candidates = computed(() => {
  const exact = props.matches?.[offered.value] || []
  return picked.value && !exact.some(row => row.id === picked.value.id) ? [...exact, picked.value] : exact
})
async function searchAuthors(value, signal) {
  const url = generateUrl('/apps/library/api/authors') + '?search=' + encodeURIComponent(value)
  const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', signal })
  if (!response.ok) throw Error()
  const { authors } = await response.json()
  return authors.map(row => ({ id: Number(row.id), name: row.display_name, sort: row.sort_name, label: row.display_name + ' · #' + row.id }))
}
function chooseAuthor(row) { picked.value = row; identity.value = String(row.id) }
watch(() => props.current, value => { final.value = [...(value || [])]; emit('change', null) }, { immediate: true })
watch(offered, () => {
  picked.value = null; searchTerm.value = ''
  identity.value = candidates.value.length === 1 ? String(candidates.value[0].id) : candidates.value.length ? '' : 'create'
})
const choice = computed(() => identity.value === 'create'
  ? { id: null, name: offered.value, create: true }
  : candidates.value.find(row => row.id === Number(identity.value)))
const canAdd = computed(() => offered.value && choice.value && !alreadyAssigned(choice.value))
function publish() {
  const unchanged = final.value.length === props.current.length && final.value.every((row, i) => row.id === props.current[i].id && row.name === props.current[i].name)
  emit('change', unchanged ? null : [...final.value])
  position.value = -1
}
function alreadyAssigned(row) {
  return final.value.some(author => row.id ? row.id === author.id : author.create && author.name === row.name)
}
function availableCredit(credit) {
  const matches = props.matches?.[credit.name] || []
  if (matches.length > 1) return null
  const row = matches[0] || { id: null, name: credit.name, create: true }
  return alreadyAssigned(row) ? null : row
}
function assignCredit(credit, index = -1) {
  const row = availableCredit(credit)
  if (props.disabled || !row || !Number.isInteger(index) || index < -1 || index >= final.value.length) return
  const link = { id: row.id, name: row.name, ...(row.create ? { create: true } : {}) }
  if (index === -1) final.value.push(link)
  else final.value.splice(index, 1, link)
  publish()
}
const addsAuthor = computed(() => final.value.some(row =>
  !(props.current || []).some(author => row.id === author.id && row.name === author.name)))
function add() {
  if (!canAdd.value || props.disabled) return
  const { id, name, create } = choice.value
  final.value.splice(position.value < 0 ? final.value.length : position.value, position.value < 0 ? 0 : 1, { id, name, ...(create ? { create } : {}) })
  publish()
}
function remove(index) { final.value.splice(index, 1); publish() }
</script>

<template>
  <fieldset :disabled="disabled" class="lookup-author-credits">
    <legend>{{ t('library', 'Authors') }}</legend>
    <div class="lookup-credit-columns">
      <div><strong>{{ t('library', 'Local record') }}</strong><ol><li v-for="row in current" :key="row.id ?? row.name">{{ row.name }}</li></ol></div>
      <div><strong>{{ t('library', 'Provider credits') }}</strong><ul><li v-for="row in credits" :key="row.name">{{ row.name }} <small v-if="row.roles?.length">({{ row.roles.join(', ') }})</small>
        <template v-if="availableCredit(row)">
          <button type="button" @click="assignCredit(row)">{{ t('library', 'Add {name} as author', { name: row.name }, { escape: false, sanitize: false }) }}</button>
          <button v-if="final.length === 1" type="button" @click="assignCredit(row, 0)">{{ t('library', 'Replace {current} with {credit}', { current: final[0].name, credit: row.name }, { escape: false, sanitize: false }) }}</button>
          <select v-else-if="final.length > 1" :aria-label="t('library', 'Replace a book author with {credit}', { credit: row.name }, { escape: false, sanitize: false })" value="" @change="assignCredit(row, Number($event.target.value))">
            <option value="" disabled>{{ t('library', 'Replace an author…') }}</option>
            <option v-for="(author, index) in final" :key="author.id ?? author.name" :value="index">{{ author.name }}</option>
          </select>
        </template>
        <button v-else-if="matches?.[row.name]?.length > 1" type="button" @click="resolveCredit(row.name)">{{ t('library', 'Choose identity for {name}', { name: row.name }, { escape: false, sanitize: false }) }}</button>
      </li></ul></div>
    </div>
    <label>{{ t('library', 'Choose a credit') }}
      <select v-model="offered"><option value="">—</option><option v-for="row in credits" :key="row.name" :value="row.name">{{ row.name }}</option></select>
    </label>
    <template v-if="offered">
      <label>{{ t('library', 'Library author') }} <select ref="identitySelect" v-model="identity">
        <option v-if="!identity" value="">—</option>
        <option v-for="row in candidates" :key="row.id" :value="String(row.id)">{{ row.name }} · {{ row.sort }} · #{{ row.id }}</option>
        <option value="search">{{ t('library', 'Search authors') }}</option>
        <option value="create">{{ t('library', 'Create author') }}</option>
      </select></label>
      <EntityPicker v-if="identity === 'search'" v-model="searchTerm" :search="searchAuthors" :label="t('library', 'Search authors')" :disabled="disabled" @choose="chooseAuthor" />
      <label>{{ t('library', 'Assignment') }} <select v-model="position">
        <option :value="-1">{{ t('library', 'Add author') }}</option>
        <option v-for="(row, index) in final" :key="row.id ?? row.name" :value="index">{{ t('library', 'Replace {name}', { name: row.name }, { escape: false, sanitize: false }) }}</option>
      </select></label>
      <button type="button" :disabled="!canAdd" @click="add">{{ t('library', 'Update preview') }}</button>
    </template>
    <strong>{{ t('library', 'Credits after saving') }}</strong>
    <p v-if="!addsAuthor" role="status">{{ t('library', 'No author will be added.') }}</p>
    <ol v-if="final.length"><li v-for="(row, index) in final" :key="row.id ?? row.name">{{ row.name }}
      <button type="button" :aria-label="t('library', 'Remove {name}', { name: row.name }, { escape: false, sanitize: false })" @click="remove(index)">{{ t('library', 'Remove') }}</button>
    </li></ol>
  </fieldset>
</template>

<style scoped>
.lookup-author-credits { display:grid; gap:.5rem; min-width:0; }
.lookup-credit-columns { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(12rem,100%),1fr)); gap:1rem; }
.lookup-author-credits ol,.lookup-author-credits ul { padding-inline-start:1.5rem; }
.lookup-author-credits button { justify-self:start; }
</style>
