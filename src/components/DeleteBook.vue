<script setup>
import { computed, nextTick, onBeforeUnmount, ref, useId } from 'vue'
import { n, t } from '@nextcloud/l10n'
import { deletionWarnings } from '../book-deletion.js'

const props = defineProps({ url: String, books: Array, requestToken: String, disabled: Boolean, marked: Boolean, externalTrigger: Boolean })
const emit = defineEmits(['deleted', 'mark-requested', 'selection-deleted', 'dismissed'])
const dialog = ref(null), rows = ref([]), phase = ref('idle')
const heading = useId()
const ready = computed(() => rows.value.filter(row => row.plan && !row.error && !row.result))
const completed = computed(() => rows.value.filter(row => row.result))
const label = computed(() => (props.books?.length || 0) > 1 ? t('library', 'Delete selected books') : t('library', 'Delete book'))
let controller
onBeforeUnmount(() => controller?.abort())

async function responseMessage(response, fallback) {
  const code = (await response.json().catch(() => ({})))?.error
  if (code === 'not_permitted') return t('library', 'Nextcloud does not allow you to delete this file. Check its storage or share permissions in Files.')
  if (code === 'trash_unavailable') return t('library', 'Nextcloud Deleted files is unavailable for this source.')
  if (code === 'locking_disabled') return t('library', 'Book deletion requires transactional file locking to be enabled by the server administrator.')
  if (code === 'not_found') return t('library', 'This file is unavailable in Nextcloud Files. Check its storage connection or rescan the folder.')
  return fallback
}

async function preview() {
  if (props.disabled || dialog.value.open) return
  const targets = props.books || [{ url: props.url }]
  if (!targets.length) return
  rows.value = targets.map(({ id, title, url }) => ({ id, title, url, plan: null, error: '', result: null, canMark: false }))
  const queue = rows.value.values()
  phase.value = 'preview'
  controller = new AbortController()
  const { signal } = controller
  dialog.value.showModal()
  const fallback = t('library', 'The file is unavailable or cannot be deleted. Refresh the book and check its permissions.')
  async function worker() {
    for (const row of queue) {
      if (signal.aborted) return
      try {
        const response = await fetch(row.url, { credentials: 'same-origin', cache: 'no-store', signal })
        if (!response.ok) {
          row.canMark = response.status === 403 && !props.books
          row.error = await responseMessage(response, fallback)
          continue
        }
        const plan = await response.json()
        if (!plan?.token || !plan.file) throw new Error()
        row.plan = plan
      } catch { if (!signal.aborted) row.error = fallback }
    }
  }
  await Promise.all(Array.from({ length: Math.min(3, targets.length) }, worker))
  if (!signal.aborted) phase.value = 'review'
}

async function remove() {
  if (phase.value !== 'review' || !ready.value.length) return
  const approved = [...ready.value]
  phase.value = 'deleting'
  const fallback = t('library', 'Deletion could not be completed. Close this dialog and refresh the book before trying again.')
  for (const row of approved) {
    if (controller.signal.aborted) return
    try {
      const body = new FormData()
      body.set('token', row.plan.token)
      body.set('requesttoken', props.requestToken)
      const response = await fetch(row.url, { method: 'POST', credentials: 'same-origin', body, signal: controller.signal })
      if (!response.ok) { row.error = await responseMessage(response, fallback); continue }
      const result = await response.json()
      if (!result.deleted) throw new Error()
      row.result = result
    } catch { row.error = fallback }
  }
  phase.value = 'done'
  if (!props.books && completed.value.length) {
    emit('deleted', completed.value[0].result)
    dialog.value?.close()
  } else {
    await nextTick()
    dialog.value?.querySelector('button')?.focus()
  }
}
function close() {
  if (phase.value === 'deleting') return
  controller?.abort()
  dialog.value.close()
  emit('dismissed')
  if (props.books && completed.value.length) emit('selection-deleted', completed.value.map(row => row.id))
}
defineExpose({ preview })
function markForDeletion() { close(); emit('mark-requested') }
</script>
<template>
  <button v-if="!externalTrigger" type="button" class="button secondary library-delete-trigger" :disabled="disabled" @click="preview"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7M14 10v7" /></svg>{{ label }}</button>
  <dialog ref="dialog" class="library-delete-dialog" :aria-labelledby="heading" @cancel.prevent="close" @keydown.escape.stop.prevent="close">
    <h2 :id="heading">{{ rows.length > 1 ? t('library', 'Delete selected books?') : t('library', 'Delete book?') }}</h2>
    <p v-if="phase === 'preview' || phase === 'deleting'" role="status">{{ t('library', 'Please wait…') }}</p>
    <p v-if="phase === 'done' && books" role="status">{{ n('library', '%n book deleted', '%n books deleted', completed.length) }}</p>
    <div v-for="row in rows" :key="row.url">
      <strong v-if="books"><bdi>{{ row.title || row.id }}</bdi></strong>
      <p v-if="row.error" role="alert">{{ row.error }}</p>
      <template v-else-if="row.result">
        <p>{{ t('library', 'Book deleted.') }}</p>
        <p v-for="warning in row.result.warnings" :key="warning">{{ deletionWarnings[warning] }}</p>
      </template>
      <template v-else-if="row.plan">
        <p>{{ t('library', 'These files will be deleted:') }}</p>
        <ul><li><bdi dir="ltr">{{ row.plan.file }}</bdi></li><li v-if="row.plan.opf && !row.plan.keepOpf"><bdi dir="ltr">{{ row.plan.opf }}</bdi></li></ul>
        <p v-if="row.plan.keepOpf === 'shared'">{{ t('library', 'The OPF is shared with another publication and will be kept.') }}</p>
        <p v-if="row.plan.keepOpf === 'permission'">{{ t('library', 'The OPF cannot be deleted with your permissions and will be kept.') }}</p>
        <p v-if="row.plan.parent">{{ t('library', 'The immediate parent folder will be removed only if empty:') }} <bdi dir="ltr">{{ row.plan.parent }}</bdi></p>
      </template>
      <p v-if="row.canMark && !marked">{{ t('library', 'You can mark this book for deletion in Library. It will be hidden from browsing; the file will remain in Nextcloud Files.') }}</p>
    </div>
    <template v-if="phase === 'review' && ready.length">
      <p>{{ t('library', 'Saved Library details are kept for recovery. Unsaved changes are discarded.') }}</p>
      <p>{{ t('library', 'Recovery through Nextcloud Deleted files depends on your storage and retention settings.') }}</p>
    </template>
    <div class="library-delete-actions">
      <button type="button" class="button secondary" :disabled="phase === 'deleting'" @click="close">{{ phase === 'done' ? t('library', 'Close') : t('library', 'Cancel') }}</button>
      <button v-if="rows[0]?.canMark && !marked" type="button" class="button secondary" @click="markForDeletion">{{ t('library', 'Mark for deletion') }}</button>
      <button v-if="phase === 'review' && ready.length" type="button" class="button primary" @click="remove">{{ books ? n('library', 'Delete %n book', 'Delete %n books', ready.length) : t('library', 'Delete book') }}</button>
    </div>
  </dialog>
</template>
<style scoped>
.library-delete-trigger { display: inline-flex; align-items: center; gap: 6px; margin-inline-start: 12px; color: var(--color-error-text, #b00020) }
.library-delete-dialog { position: fixed; inset: 0; margin: auto; width: min(560px, calc(100vw - 32px)); max-height: calc(100dvh - 48px); overflow: auto; box-sizing: border-box; padding: 24px; border: 1px solid var(--color-border); border-radius: 12px; background: var(--color-main-background); color: var(--color-main-text); overflow-wrap: anywhere }
.library-delete-dialog:not([open]) { display: none }
.library-delete-dialog::backdrop { background: #0009 }
.library-delete-dialog h2 { margin-top: 0 }
.library-delete-dialog p, .library-delete-dialog ul { margin: 12px 0 }
.library-delete-dialog ul { padding-inline-start: 20px; list-style: disc }
.library-delete-actions { display: flex; justify-content: end; gap: 12px; flex-wrap: wrap }
.library-delete-actions .primary { background: #b00020; color: white }
</style>
