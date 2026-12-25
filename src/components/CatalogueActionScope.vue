<script setup>
import { n, t } from '@nextcloud/l10n'

defineProps({ scope: { type: Object, required: true } })
</script>

<template>
  <div class="library-action-scope">
    <strong v-if="scope.shelf">{{ t('library', 'Entire shelf · {shelf}', { shelf: scope.shelf }) }}</strong>
    <strong v-else-if="scope.ids.length">{{ n('library', '%n publication selected', '%n publications selected', scope.ids.length) }}</strong>
    <template v-else>
      <strong>{{ scope.count == null ? t('library', 'All matching publications') : t('library', 'All matching publications ({count})', { count: scope.count }) }}</strong>
      <ul v-if="scope.chips.length" :aria-label="t('library', 'Active filters')">
        <li v-for="chip in scope.chips" :key="chip.key">
          {{ chip.label }}<template v-if="chip.displayValue"> · <bdi>{{ chip.displayValue }}</bdi></template>
        </li>
      </ul>
    </template>
    <p v-if="scope.excluded">{{ t('library', 'Selected books excluded from filing: {count}', { count: scope.excluded }) }}</p>
  </div>
</template>

<style scoped>
.library-action-scope { margin-block: 0.75rem; }
.library-action-scope ul { display: flex; flex-wrap: wrap; gap: 0.5rem 1rem; margin-block: 0.25rem 0; padding: 0; list-style: none; }
</style>
