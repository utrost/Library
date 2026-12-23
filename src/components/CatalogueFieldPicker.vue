<script setup>
import { computed, nextTick, ref, useId } from 'vue'
import { t } from '@nextcloud/l10n'
import { fields } from '../catalogue-rules.js'
import { pickerIndex } from '../picker-keyboard.js'

const props = defineProps({ field: { type: String, required: true } })
const emit = defineEmits(['select'])
const id = useId()
const input = ref(null)
const open = ref(false)
const query = ref(null)
const active = ref(-1)
const fieldOptions = computed(() => Object.entries(fields).map(([key, [label]]) => ({ key, label: t('library', label) })))
const selected = computed(() => fieldOptions.value.find(option => option.key === props.field)?.label ?? '')
const options = computed(() => {
  const term = query.value?.trim().toLocaleLowerCase() ?? ''
  return fieldOptions.value.filter(option => option.label.toLocaleLowerCase().includes(term))
})
const activeId = computed(() => open.value && options.value[active.value] ? optionId(options.value[active.value].key) : undefined)

function optionId(key) {
  return `${id}-option-${key}`
}
function scrollToActive() {
  nextTick(() => {
    if (activeId.value) document.getElementById(activeId.value)?.scrollIntoView?.({ block: 'nearest' })
  })
}
function show() {
  if (open.value) return
  open.value = true
  active.value = options.value.findIndex(option => option.key === props.field)
  input.value?.select()
  scrollToActive()
}
function clickInput() {
  show()
  if (query.value === null) input.value?.select()
}
function dismiss() {
  open.value = false
  query.value = null
  active.value = -1
}
function search(event) {
  query.value = event.target.value
  open.value = true
  active.value = query.value.trim() && options.value.length ? 0 : -1
}
function choose(option) {
  dismiss()
  emit('select', option.key)
}
function navigate(event) {
  if (event.isComposing) return
  switch (event.key) {
    case 'ArrowDown':
    case 'ArrowUp':
      event.preventDefault()
      show()
      active.value = pickerIndex(active.value, event.key, options.value.length)
      scrollToActive()
      break
    case 'Enter':
      event.preventDefault()
      if (!open.value) show()
      else if (options.value[active.value]) choose(options.value[active.value])
      break
    case 'Escape':
      if (!open.value) break
      event.preventDefault()
      event.stopPropagation()
      dismiss()
      break
  }
}
</script>

<template>
  <div class="catalogue-field-picker">
    <label :id="id + '-label'" :for="id">{{ t('library', 'Field') }}</label>
    <div class="catalogue-field-input">
      <input :id="id" ref="input" class="rule-field" type="search" role="combobox"
        :value="query ?? selected" :placeholder="t('library', 'Choose a field')" autocomplete="off"
        aria-autocomplete="list" :aria-expanded="open && options.length > 0" :aria-controls="open && options.length ? id + '-fields' : undefined"
        :aria-activedescendant="activeId" @focus="show" @click="clickInput" @blur="dismiss" @input="search" @keydown="navigate">
    </div>
    <ul v-if="open && options.length" :id="id + '-fields'" role="listbox" :aria-labelledby="id + '-label'">
      <li v-for="(option, index) in options" :id="optionId(option.key)" :key="option.key" role="option"
        :aria-selected="index === active" @mousedown.prevent @click="choose(option)">{{ option.label }}</li>
    </ul>
    <div role="status">
      <span v-if="open && !options.length" class="catalogue-field-empty">{{ t('library', 'No matches found.') }}</span>
    </div>
  </div>
</template>

<style scoped>
.catalogue-field-picker { flex: 1 1 100%; min-width: 0; }
.catalogue-field-picker label { display: block; }
.catalogue-field-input { position: relative; }
.catalogue-field-input::after {
  content: '';
  position: absolute;
  inset-inline-end: .85rem;
  inset-block-start: 50%;
  width: .4rem;
  height: .4rem;
  border: solid var(--color-main-text);
  border-width: 0 1px 1px 0;
  transform: translateY(-70%) rotate(45deg);
  pointer-events: none;
}
.rule-field { width: 100%; min-width: 0; padding-inline-end: 2rem; }
.catalogue-field-picker ul {
  max-height: min(36vh, 12rem);
  overflow: auto;
  margin: 0;
  padding: 3px;
  list-style: none;
  border: 1px solid var(--color-border);
  border-radius: var(--border-radius, 4px);
  background: var(--color-main-background);
}
.catalogue-field-picker li { padding: .5rem; min-height: 32px; cursor: pointer; overflow-wrap: anywhere; }
.catalogue-field-picker li:hover,
.catalogue-field-picker [aria-selected="true"] { background: var(--color-background-hover); }
.catalogue-field-empty { display: block; padding-block: .35rem; }
</style>
