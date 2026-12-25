<script setup>
import { t } from '@nextcloud/l10n'

defineProps({
  mobile: Boolean, activeFilters: Object, loading: Boolean,
  quickHiddenFilters: Array, workflowStatuses: Array, viewMode: String,
})
defineEmits(['apply', 'view'])
</script>

<template>
  <form method="get" :class="mobile ? 'library-mobile-filter-form' : 'library-quick-filter-bar library-catalogue-toolbar'"
    :aria-label="mobile ? t('library', 'Mobile catalogue filters') : t('library', 'Catalogue toolbar')"
    @submit.prevent="!mobile && $emit('apply', $event)">
    <slot />
    <template v-if="!mobile">
      <input type="hidden" name="q" :value="activeFilters.q">
      <input type="hidden" name="starred" :value="activeFilters.starred">
      <input v-for="hidden in quickHiddenFilters" :key="hidden.key" type="hidden" :name="hidden.key" :value="hidden.value">
      <label class="library-reading-status-control" data-library-control="reading-status">{{ t('library', 'Reading status') }}
        <select v-model="activeFilters.workflowStatus" name="workflowStatus" @change="$emit('apply', $event)">
          <option value="">{{ t('library', 'All statuses') }}</option>
          <option v-for="status in workflowStatuses" :key="`toolbar-workflow-${status.value}`" :value="status.value">{{ t('library', status.label) }}</option>
        </select>
      </label>
    </template>
    <label :class="mobile ? undefined : 'library-sort-control'" :data-library-control="mobile ? undefined : 'sort'">{{ t('library', 'Sort') }}
      <select v-model="activeFilters.sort" name="sort" @change="$emit('apply', $event)">
        <option v-if="activeFilters.q" value="relevance">{{ t('library', 'Relevance') }}</option>
        <option value="title">{{ t('library', 'Title') }}</option>
        <option value="recent">{{ t('library', 'Date added') }}</option>
        <option value="publicationDate">{{ t('library', 'Publication date') }}</option>
        <option value="publication">{{ t('library', 'Series') }}</option>
        <option value="lastOpened">{{ t('library', 'Recently opened') }}</option>
        <option value="format">{{ t('library', 'Format') }}</option>
        <option value="workflowStatus">{{ t('library', 'Reading status (to read first)') }}</option>
      </select>
      <span v-if="loading" class="library-inline-spinner" aria-hidden="true" />
    </label>
    <label v-if="mobile">{{ t('library', 'View') }}
      <select v-model="activeFilters.view" name="view" @change="$emit('apply', $event)">
        <option value="compact">{{ t('library', 'Covers') }}</option>
        <option value="list">{{ t('library', 'List') }}</option>
      </select>
    </label>
    <template v-else>
      <small v-if="activeFilters.sort === 'workflowStatus'" class="library-status-sort-help">{{ t('library', 'Order: To read → Reading → Paused → Needs action → Finished → Reference → Abandoned → Not set.') }}</small>
      <nav class="library-view-mode-toggle" data-library-control="view" :aria-label="t('library', 'View')">
        <button type="button" data-library-view-mode="compact" :class="{ active: viewMode === 'compact' }" :aria-pressed="viewMode === 'compact' ? 'true' : 'false'" @click="$emit('view', 'compact')">{{ t('library', 'Covers') }}</button>
        <button type="button" data-library-view-mode="list" :class="{ active: viewMode === 'list' }" :aria-pressed="viewMode === 'list' ? 'true' : 'false'" @click="$emit('view', 'list')">{{ t('library', 'List') }}</button>
      </nav>
    </template>
    <slot name="clear" />
  </form>
</template>
