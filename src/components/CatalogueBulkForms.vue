<script setup>
import { t } from '@nextcloud/l10n'
import FileWriteMode from './FileWriteMode.vue'

const props = defineProps({ action: String, urls: Object, requestToken: String, filters: Array, error: String, busy: Boolean })
const emit = defineEmits(['edit'])
const batchFileMode = defineModel()
const formClasses = {
  tag: 'library-batch-tag-form',
  untag: 'library-batch-tag-remove-form',
  reset: 'library-batch-metadata-reset-form',
  edit: 'library-batch-action-card--wide library-batch-metadata-edit-preview-form',
  covers: 'library-batch-cover-refresh-form',
}
function submit(event) {
  if (props.action === 'edit') {
    event.preventDefault()
    emit('edit', event)
  }
}
</script>

<template>
  <form v-if="['tag', 'untag', 'reset', 'edit', 'covers'].includes(action)"
    :method="action === 'edit' ? undefined : 'post'" :action="urls[action]"
    class="library-batch-action-card" :class="formClasses[action]" @submit="submit">
    <input type="hidden" name="requesttoken" :value="requestToken">
    <template v-if="action === 'tag' || action === 'untag'">
      <label>
        <span>{{ action === 'tag' ? t('library', 'Add tag') : t('library', 'Remove tag') }}</span>
        <input type="text" name="nextcloudTagName" list="library-nextcloud-tag-suggestions" :placeholder="t('library', 'e.g. Review')" autocomplete="off">
      </label>
      <button v-if="action === 'tag'" type="submit" class="button primary" :title="t('library', 'Applies only to the selected publications.')">{{ t('library', 'Apply') }}</button>
      <button v-else type="submit" class="button secondary" :title="t('library', 'Removes the tag only from the selected publications.')">{{ t('library', 'Remove') }}</button>
    </template>
    <template v-else>
      <input v-for="filter in filters" :key="filter.key" type="hidden" :name="filter.key" :value="filter.value">
      <template v-if="action === 'reset'">
        <input type="hidden" name="scannerConflicts" value="1">
        <p>{{ t('library', 'Reset conflicting fields in the selected publications to the last scanned values. This updates the catalogue record.') }}</p>
        <button type="submit" class="button secondary">{{ t('library', 'Reset metadata') }}</button>
      </template>
      <button v-else-if="action === 'covers'" type="submit" class="button secondary" :title="t('library', 'Batch actions for selected publications')">{{ t('library', 'Fresh covers') }}</button>
      <template v-else>
        <label>
          <span>{{ t('library', 'Metadata field') }}</span>
          <select name="bulkEditField">
            <option value="title">{{ t('library','Title') }}</option>
            <option value="publicationType">{{ t('library', 'Publication type') }}</option>
            <option value="subtitle">{{ t('library', 'Subtitle') }}</option>
            <option value="creators">{{ t('library', 'Source author credits') }}</option>
            <option value="publication">{{ t('library', 'Publication / periodical') }}</option>
            <option value="series">{{ t('library', 'Source series name') }}</option>
            <option value="seriesNumber">{{ t('library', 'Source part in series') }}</option>
            <option value="genre">{{ t('library', 'Source genre') }}</option>
            <option value="publicationDate">{{ t('library', 'Publication date') }}</option>
            <option value="language">{{ t('library', 'Language') }}</option>
            <option value="publisher">{{ t('library', 'Publisher') }}</option>
            <option value="sourceSubjects">{{ t('library', 'Subjects') }}</option>
            <option value="classifications">{{ t('library', 'Classifications') }}</option>
          </select>
        </label>
        <label>
          <span>{{ t('library', 'Value') }}</span>
          <input type="text" name="bulkEditValue" :placeholder="t('library', 'magazine, de, photography…')" autocomplete="off">
        </label>
        <FileWriteMode v-model="batchFileMode" />
        <p v-if="error" role="alert">{{ error }}</p>
        <button type="submit" class="button primary" :disabled="busy">{{ busy ? t('library','Saving…') : t('library','Apply') }}</button>
      </template>
    </template>
  </form>
</template>
