<script setup>
import { n, t } from '@nextcloud/l10n'
import DirectoryRow from './DirectoryRow.vue'

defineProps({
  row: { type: Object, required: true }, href: String, branch: Boolean, merging: Boolean,
  checked: Boolean, selectionFull: Boolean, showFilter: Boolean, mayEdit: Boolean,
})
const emit = defineEmits(['inspect', 'toggle', 'edit'])
</script>

<template>
  <DirectoryRow>
    <template #name>
      <label v-if="merging" class="directory-name merge-choice">
        <input type="checkbox" :checked="checked" :disabled="selectionFull && !checked" @change="emit('toggle')">
        <bdi>{{ row.label }}</bdi>
      </label>
      <button v-else-if="branch" type="button" class="directory-name subject-name"
        :aria-label="t('library', 'Expand {subject}', { subject: row.caption || row.label })"
        @click="emit('inspect')"><bdi>{{ row.caption || row.label }}</bdi></button>
      <a v-else class="directory-name subject-name" :href="href"><bdi>{{ row.label }}</bdi></a>
    </template>
    <template #count>
      <span v-if="merging">{{ n('library', '%n publication', '%n publications', row.count) }}</span>
      <a v-else class="directory-count" :href="href">{{ n('library', '%n publication', '%n publications', row.count) }}</a>
    </template>
    <template v-if="!merging" #controls>
      <button v-if="showFilter" type="button" :aria-pressed="checked" :disabled="selectionFull && !checked"
        :aria-label="t('library', 'Toggle subject filter {subject}', { subject: row.label })"
        @click="emit('toggle')">{{ t('library', 'Filter') }}</button>
      <button v-if="!branch" type="button" :aria-label="t('library', 'Browse topic {subject}', { subject: row.label })"
        @click="emit('inspect')">{{ t('library', 'Browse topic') }}</button>
      <details v-if="mayEdit && row.recorded" class="directory-actions">
        <summary :aria-label="t('library', 'Actions for {name}', { name: row.label }, { escape: false })">{{ t('library', 'Actions') }}</summary>
        <button type="button" :aria-label="t('library', 'Rename subject {subject}', { subject: row.label }, { escape: false })" @click="emit('edit', 'replace')">{{ t('library', 'Rename subject') }}</button>
        <button type="button" @click="emit('edit', 'merge')">{{ t('library', 'Merge subjects') }}</button>
        <button type="button" :aria-label="t('library', 'Remove recorded subject {subject}', { subject: row.label }, { escape: false })" @click="emit('edit', 'remove')">{{ t('library', 'Remove subject') }}</button>
      </details>
    </template>
  </DirectoryRow>
</template>
