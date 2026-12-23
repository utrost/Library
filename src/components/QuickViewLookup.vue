<script setup>
import { useFileWriteChoice } from '../file-write-choice.js'
import InlineFileChange from './InlineFileChange.vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { fileSaveFeedback } from '../file-save-feedback.js'
import { applyLookupFields, metadataDraftForItem, metadataSaveBody } from '../metadata-draft.js'
import MetadataLookup from './MetadataLookup.vue'

const props = defineProps({
  item: { type: Object, required: true },
  requestToken: { type: String, required: true },
  onSaved: { type: Function, required: true },
})
const emit = defineEmits(['close'])
const headingId = 'library-quick-view-lookup-heading'
const { writeFiles, resetWriteChoice } = useFileWriteChoice()
const element = ref(null)
const lookupPanel = ref(null)
const context = ref(null)
const error = ref('')
const feedback = ref('')
const filingJob = ref(null)
const feedbackElement = ref(null)
const busy = ref(false)
const needsReload = ref(false)
const baseUrl = generateUrl('/apps/library/items/{id}', { id: props.item.id })
const currentDraft = computed(() => metadataDraftForItem(props.item))
const contextRequest = new AbortController()

async function read(path, options = {}) {
  const response = await fetch(baseUrl + path, { credentials: 'same-origin', cache: 'no-store', ...options })
  if (!response.ok) throw new Error(t('library', 'Could not load publication details. Try again.'))
  return response.json()
}

async function loadContext() {
  error.value = ''
  try {
    context.value = await read('/details-context', { signal: contextRequest.signal })
    if (context.value?.shelfSync) resetWriteChoice(context.value.shelfSync.mode === 'two-way')
    const restoreFocus = element.value?.contains(document.activeElement)
    await nextTick()
    if (restoreFocus) element.value?.querySelector('#' + headingId)?.focus()
  } catch (cause) {
    if (cause?.name !== 'AbortError') error.value = t('library', 'Could not load publication details. Try again.')
  }
}

onMounted(() => {
  element.value?.querySelector('#' + headingId)?.focus()
  void loadContext()
})
onBeforeUnmount(() => contextRequest.abort())

async function reloadItem(item = props.item) {
  try {
    const { item: refreshed } = await read('/sidebar')
    if (refreshed?.id !== item.id) throw new Error()
    props.onSaved(item, refreshed)
    needsReload.value = false
  } catch {
    needsReload.value = true
    error.value = t('library', 'Metadata was saved, but details could not be reloaded.')
  }
}

async function save(fields, approval, write, refile) {
  if (busy.value || needsReload.value) return
  const item = props.item
  const draft = metadataDraftForItem(item)
  applyLookupFields(draft, fields, Boolean(approval.comicVineToken))
  const body = metadataSaveBody({ requestToken: props.requestToken, item, draft, original: currentDraft.value, approval, writeFiles: write ?? writeFiles.value, refile })
  if (write === undefined) body.set('inheritShelf', '1')
  busy.value = true
  error.value = ''
  feedback.value = ''
  try {
    const response = await fetch(item.updateUrl, { method: 'POST', credentials: 'same-origin', body })
    const result = await response.json()
    if (!response.ok || !result.saved) throw new Error(result.error || t('library', 'Metadata was not saved.'))
    filingJob.value = result.filingJob ?? null
    await reloadItem(item)
    if (!needsReload.value) {
      lookupPanel.value?.clearComparison()
      if (result.filingError) error.value = t('library', 'Book details saved. The file could not be refiled.')
      feedback.value = result.filingJob?.counts?.moved ? t('library', 'Book details saved and file refiled.')
        : result.fileSyncStatus ? fileSaveFeedback(result.fileSyncStatus) : t('library', 'Book details saved')
    }
  } catch (cause) {
    error.value = cause.message || t('library', 'Metadata was not saved.')
  } finally {
    busy.value = false
    const focusWasInside = element.value?.contains(document.activeElement) || document.activeElement === document.body
    await nextTick()
    if (focusWasInside) feedbackElement.value?.focus()
  }
}

async function retryItem() {
  busy.value = true
  error.value = ''
  await reloadItem()
  if (!needsReload.value) feedback.value = t('library', 'Book details saved')
  busy.value = false
}
</script>

<template>
  <div id="library-quick-view-lookup" ref="element" class="library-quick-view-lookup" @keydown.esc.stop="emit('close')">
    <MetadataLookup v-if="context" ref="lookupPanel" :heading-id="headingId" :comic-vine="context.comicVine" :options="context.lookupOptions"
      :item="item" :draft="currentDraft" :base-url="baseUrl" :request-token="requestToken"
      :disabled="busy || needsReload" :can-save="true" :allow-stage="false" :prefer-file="writeFiles" @save="save" @close="emit('close')">
      <template #notice>
        <p v-if="error" ref="feedbackElement" role="alert" tabindex="-1">{{ error }}</p>
        <p v-else-if="busy" role="status">{{ t('library', 'Saving…') }}</p>
        <p v-else-if="feedback" ref="feedbackElement" role="status" tabindex="-1">{{ feedback }}</p>
        <button v-if="needsReload" type="button" :disabled="busy" @click="retryItem">{{ t('library', 'Retry') }}</button>
        <InlineFileChange v-if="filingJob" :job="filingJob" :item="item" :request-token="requestToken" :disabled="busy || needsReload" />
      </template>
    </MetadataLookup>
    <template v-else>
      <h2 :id="headingId" tabindex="-1">{{ t('library', 'Find book details') }}</h2>
      <p v-if="error" role="alert">{{ error }}</p>
      <p v-else role="status">{{ t('library', 'Loading publication details…') }}</p>
      <button v-if="error" type="button" @click="loadContext">{{ t('library', 'Retry') }}</button>
      <button type="button" @click="emit('close')">{{ t('library', 'Close') }}</button>
    </template>
  </div>
</template>

<style scoped>
.library-quick-view-lookup { min-inline-size: 0; overflow-wrap: anywhere; }
</style>
