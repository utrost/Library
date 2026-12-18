<script setup>
import { t } from '@nextcloud/l10n'

const mode = defineModel({ type: String, default: '' })
defineProps({ disabled: Boolean })
</script>

<template>
  <div class="filing-rename-options">
    <label><input type="checkbox" :checked="!!mode" :disabled="disabled" @change="mode = $event.target.checked ? 'destination' : ''"> {{ t('library', 'Rename files when filing') }}</label>
    <template v-if="mode">
      <label>{{ t('library', 'Filename convention') }}
        <select v-model="mode" :disabled="disabled">
          <option value="destination">{{ t('library', 'Use the destination convention when available') }}</option>
          <option value="author-title-year">{{ t('library', 'Surname, Given name - Title (Year)') }}</option>
        </select>
      </label>
      <p>{{ t('library', 'Uses Surname, Given name - Title (Year) by default. Books missing required metadata keep their filenames.') }}</p>
    </template>
  </div>
</template>
