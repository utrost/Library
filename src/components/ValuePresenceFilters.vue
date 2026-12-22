<script setup>
import { ref, watch } from 'vue'
import { t } from '@nextcloud/l10n'

const props = defineProps({
  groups: { type: Array, required: true },
  values: { type: Object, required: true },
})
const emit = defineEmits(['apply'])
const field = ref('')
const mode = ref('missing')

watch(() => props.values[field.value], value => {
  mode.value = value || 'missing'
})

function selectField() {
  mode.value = props.values[field.value] || 'missing'
}

function apply(event) {
  emit('apply', field.value, mode.value, event)
}
</script>

<template>
  <details class="library-value-filters">
    <summary>{{ t('library', 'No value / Has value') }}</summary>
    <div class="library-value-filters-controls">
      <label>
        {{ t('library', 'Field') }}
        <select v-model="field" @change="selectField">
          <option value="" disabled>{{ t('library', 'Choose a field') }}</option>
          <optgroup v-for="group in groups" :key="group.label" :label="t('library', group.label)">
            <option v-for="option in group.fields" :key="option.key" :value="option.key">{{ t('library', option.label) }}</option>
          </optgroup>
        </select>
      </label>
      <label>
        {{ t('library', 'Value') }}
        <select v-model="mode" :disabled="!field">
          <option value="">{{ t('library', 'Any value') }}</option>
          <option value="missing">{{ t('library', 'No value') }}</option>
          <option value="present">{{ t('library', 'Has value') }}</option>
        </select>
      </label>
      <button type="button" class="button secondary" :disabled="!field" @click="apply">{{ t('library', 'Apply value filter') }}</button>
    </div>
  </details>
</template>

<style scoped>
.library-value-filters {
  margin-block: 0.25rem;
}
.library-value-filters summary {
  cursor: pointer;
  font-weight: 600;
}
.library-value-filters-controls {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 10rem), 1fr));
  align-items: end;
  gap: 0.5rem;
  padding-block: 0.5rem;
}
.library-value-filters-controls label {
  display: grid;
  min-inline-size: 0;
}
.library-value-filters-controls select {
  min-inline-size: 0;
  inline-size: 100%;
}
</style>
