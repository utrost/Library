<script setup>
import { t } from '@nextcloud/l10n'

defineProps({ page: { type: Number, required: true }, hasNext: Boolean, disabled: Boolean, label: String })
const emit = defineEmits(['change'])
</script>

<template>
  <nav class="directory-pagination" :aria-label="label || t('library', 'Pagination')">
    <button type="button" :disabled="disabled || page === 1" @click="emit('change', page - 1)">{{ t('library', 'Previous') }}</button>
    <span>{{ t('library', 'Page {page}', { page }) }}</span>
    <button type="button" :disabled="disabled || !hasNext" @click="emit('change', page + 1)">{{ t('library', 'Next') }}</button>
  </nav>
</template>

<style scoped>
.directory-pagination { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; margin-block: 20px; }
</style>
