<script setup>
import { n, t } from '@nextcloud/l10n'
import DirectoryActions from './DirectoryActions.vue'
import DirectoryRow from './DirectoryRow.vue'

defineProps({
  row: { type: Object, required: true }, href: String, groupHref: String, branch: Boolean, merging: Boolean,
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
      <a v-else class="directory-name subject-name" :href="groupHref"
        @click.exact.prevent="emit('inspect')"><bdi>{{ row.caption || row.label }}</bdi></a>
    </template>
    <template #count>
      <span v-if="merging">{{ n('library', '%n publication', '%n publications', row.count) }}</span>
      <a v-else class="directory-count" :href="href">{{ n('library', '%n publication', '%n publications', row.count) }}</a>
    </template>
    <template v-if="!merging" #controls>
      <button v-if="showFilter" type="button" :aria-pressed="checked" :disabled="selectionFull && !checked"
        :aria-label="t('library', 'Toggle subject filter {subject}', { subject: row.label })"
        @click="emit('toggle')">{{ t('library', 'Filter') }}</button>
      <DirectoryActions v-if="mayEdit && row.recorded" :name="row.label">
        <button type="button" @click="emit('edit', 'replace')">{{ t('library', 'Edit') }}</button>
        <button type="button" @click="emit('edit', 'merge')">{{ t('library', 'Merge') }}</button>
        <button type="button" :aria-label="t('library', 'Remove recorded subject {subject}', { subject: row.label }, { escape: false })" @click="emit('edit', 'remove')">{{ t('library', 'Remove subject') }}</button>
      </DirectoryActions>
    </template>
  </DirectoryRow>
</template>
