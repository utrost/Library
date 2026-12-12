<script setup>
import { computed } from 'vue'
import { t } from '@nextcloud/l10n'
const props = defineProps({ row: { type: Object, required: true } })
const values = computed(() => {
  const row = props.row
  const entries = [[t('library', 'Current'), row.current]]
  if (row.hasCandidate && (row.changed || row.rejected)) entries.push([t('library', 'Scanner candidate'), row.candidate])
  return entries
})
</script>
<template>
  <div class="library-scanner-evidence">
    <h3>{{ row.label }}</h3> {{ row.source || '—' }}
    <div v-for="[label, value] in values" :key="label">
      <details v-if="value.length > 160"><summary>{{ label }} · {{ value.slice(0, 80) }}…</summary><bdi>{{ value }}</bdi></details>
      <span v-else>{{ label }}: <bdi>{{ value || '—' }}</bdi></span>
    </div>
    <details v-if="row.sourceOriginal"><summary>{{ t('library', 'Original source value') }}</summary><bdi>{{ row.sourceOriginal }}</bdi></details>
    <p v-if="row.rejected">{{ t('library', 'This source value exceeds field limits. Edit the field instead.') }}</p>
  </div>
</template>
<style scoped>
.library-scanner-evidence { min-width: 0; overflow-wrap: anywhere; border-bottom: 1px solid var(--color-border); padding-block: .4rem; }
</style>
