<script setup>
import { t } from '@nextcloud/l10n'

const mode = defineModel({ type: String, required: true })
defineProps({ disabled: Boolean })
</script>

<template>
  <label>{{ t('library', 'File updates') }}
    <select v-model="mode" :disabled="disabled">
      <option value="inherit">{{ t('library', 'Use shelf or personal settings') }}</option>
      <option value="catalogue">{{ t('library', 'Catalogue only') }}</option>
      <option value="write">{{ t('library', 'Write eligible files') }}</option>
    </select>
  </label>
</template>
