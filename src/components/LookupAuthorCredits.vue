<script setup>
import { computed, ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'

const props = defineProps({ current: Array, credits: Array, matches: Object, disabled: Boolean })
const emit = defineEmits(['change'])
const final = ref([])
const offered = ref(''), identity = ref(''), position = ref(-1)
const candidates = computed(() => props.matches?.[offered.value] || [])
watch(() => props.current, value => { final.value = [...(value || [])]; emit('change', null) }, { immediate: true })
watch(offered, () => {
  identity.value = candidates.value.length === 1 ? String(candidates.value[0].id) : candidates.value.length ? '' : 'create'
})
const choice = computed(() => identity.value === 'create'
  ? { id: null, name: offered.value, create: true }
  : candidates.value.find(row => row.id === Number(identity.value)))
const canAdd = computed(() => offered.value && choice.value && !final.value.some(row =>
  choice.value.id ? row.id === choice.value.id : row.create && row.name === offered.value))
function publish() {
  const unchanged = final.value.length === props.current.length && final.value.every((row, i) => row.id === props.current[i].id && row.name === props.current[i].name)
  emit('change', unchanged ? null : [...final.value])
  position.value = -1
}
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
      <div><strong>{{ t('library', 'Provider credits') }}</strong><ul><li v-for="row in credits" :key="row.name">{{ row.name }} <small v-if="row.roles?.length">({{ row.roles.join(', ') }})</small></li></ul></div>
    </div>
    <label>{{ t('library', 'Choose a credit') }}
      <select v-model="offered"><option value="">—</option><option v-for="row in credits" :key="row.name" :value="row.name">{{ row.name }}</option></select>
    </label>
    <template v-if="offered">
      <label>{{ t('library', 'Library author') }} <select v-model="identity">
        <option v-if="!identity" value="">—</option>
        <option v-for="row in candidates" :key="row.id" :value="String(row.id)">{{ row.name }} · {{ row.sort }} · #{{ row.id }}</option>
        <option value="create">{{ t('library', 'Create author') }}</option>
      </select></label>
      <label>{{ t('library', 'Assignment') }} <select v-model="position">
        <option :value="-1">{{ t('library', 'Add author') }}</option>
        <option v-for="(row, index) in final" :key="row.id ?? row.name" :value="index">{{ t('library', 'Replace {name}', { name: row.name }) }}</option>
      </select></label>
      <button type="button" :disabled="!canAdd" @click="add">{{ t('library', 'Update preview') }}</button>
    </template>
    <strong>{{ t('library', 'Credits after saving') }}</strong>
    <ol><li v-for="(row, index) in final" :key="row.id ?? row.name">{{ row.name }}
      <button type="button" :aria-label="t('library', 'Remove {name}', { name: row.name })" @click="remove(index)">{{ t('library', 'Remove') }}</button>
    </li></ol>
  </fieldset>
</template>

<style scoped>
.lookup-author-credits { display:grid; gap:.5rem; min-width:0; }
.lookup-credit-columns { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(12rem,100%),1fr)); gap:1rem; }
.lookup-author-credits ol,.lookup-author-credits ul { padding-inline-start:1.5rem; }
.lookup-author-credits button { justify-self:start; }
</style>
