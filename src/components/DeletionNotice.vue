<script setup>
import { ref } from 'vue'
import { t } from '@nextcloud/l10n'
const notice = ref(null)
try { notice.value = JSON.parse(sessionStorage.getItem('library-deletion-result') || 'null'); sessionStorage.removeItem('library-deletion-result') } catch { /* Storage may be disabled. */ }
import { deletionWarnings } from '../book-deletion.js'
</script>
<template><section v-if="notice?.deleted" class="library-deletion-notice" role="status"><strong>{{ t('library', 'Book deleted.') }}</strong><p v-for="code in notice.warnings || []" :key="code">{{ deletionWarnings[code] }}</p><button type="button" class="button secondary" @click="notice = null">{{ t('library', 'Dismiss') }}</button></section></template>
<style scoped>.library-deletion-notice { margin: 20px; padding: 16px; border: 1px solid var(--color-border); border-radius: 8px }.library-deletion-notice button { margin-inline-start: 12px }</style>
