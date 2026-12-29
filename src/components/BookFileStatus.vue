<script setup>
import { computed, ref, watch } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'
import { syncState } from '../file-sync-labels.js'
import LookupReceipts from './LookupReceipts.vue'
import { fileReason, fileState } from '../provider-runs.js'

const props = defineProps({ itemId: Number, writes: Object, shelf: Object, catalogueUrl: String, requestToken: String, revision: String, disabled: Boolean })
const latest = ref(props.writes)
const shelf = ref(props.shelf)
watch(() => props.shelf, value => { shelf.value = value })
const shelfStates = {
  pending:t('library','Queued for comparison'), synced:t('library','In sync'), attention:t('library','Needs attention'),
  catalogue_only:t('library','Saved to catalogue'), retry:t('library','Waiting to retry'), matching:t('library','Matched at last comparison'),
  missing:t('library','File missing'), mount:t('library','Books on read-only storage'), external:t('library','Changed in the book'), review:t('library','Needs review'),
}
const directions = { catalogue:t('library','Catalogue only'), import:t('library','Import changes from files'), export:t('library','Write catalogue changes to book files'), 'two-way':t('library','Sync supported fields both ways') }
const labels = {
  title:t('library','Title'), publisher:t('library','Publisher'), publicationDate:t('library','Publication date'),
  language:t('library','Language'), description:t('library','Description'), subjects:t('library','Subjects'),
  authors:t('library','Authors'), identifiers:t('library','Identifiers'), classifications:t('library','Classifications'),
  subtitle:t('library','Subtitle'), series:t('library','Series'), seriesNumber:t('library','Part in series'), genres:t('library','Genres'),
}
const refreshing = ref(false)
const failed = ref(false)
const showReceipt = ref(false)
watch(() => props.writes, writes => { latest.value = writes; showReceipt.value = false })
const syncLink = computed(() => {
  const url = new URL(props.catalogueUrl, location.href)
  url.searchParams.set('details', props.itemId)
  url.searchParams.set('fileSyncRun', latest.value.sync.id)
  return url.href
})
function syncStatus(sync) {
  if (sync.reasonText) return sync.reasonText
  if (sync.comicCredits) {
    if (sync.status === 'applied') return t('library', 'Embedded credits verified')
    if (['pending','queued'].includes(sync.status)) return t('library', 'File update pending')
    if (['conflict','unsupported','changed'].includes(sync.status)) return t('library', 'Needs review')
  }
  return syncState(sync.status)
}
async function refresh() {
  refreshing.value = true
  failed.value = false
  try {
    const response = await fetch(generateUrl('/apps/library/items/{id}/details-context', { id: props.itemId }), { cache: 'no-store' })
    if (!response.ok) throw new Error()
    const data = await response.json()
    latest.value = data.fileWrites || {}
    shelf.value = data.shelfSync
  } catch { failed.value = true }
  finally { refreshing.value = false }
}
</script>
<template>
  <section v-if="shelf || latest.sync || latest.provider" class="library-full-details-card">
    <h2>{{ t('library', 'File write status') }}</h2>
    <template v-if="shelf">
      <p><a :href="shelf.url">{{ t('library', 'Shelf sync') }}</a> · {{ directions[shelf.mode] }} · {{ shelfStates[shelf.status] }} · {{ (shelf.format || '').toUpperCase() }}</p>
      <p v-if="shelf.status === 'mount'"><a :href="shelf.url + '#library-shelf-mount-access'">{{ t('library','Recheck storage') }}</a></p>
      <p v-if="shelf.pendingSince">{{ t('library','Waiting since') }} · <time>{{ new Date(shelf.pendingSince * 1000).toLocaleString() }}</time></p>
      <p v-if="shelf.pendingSince && shelf.processedAt">{{ t('library','Last worker activity') }} · <time>{{ new Date(shelf.processedAt * 1000).toLocaleString() }}</time></p>
      <p v-if="shelf.nextAttempt">{{ t('library','Retry after {time}', { time: new Date(shelf.nextAttempt * 1000).toLocaleString() }) }}</p>
      <p v-if="shelf.lastWrite">{{ t('library','Last verified write') }} · {{ shelf.lastWrite.format.toUpperCase() }} · {{ Object.keys(shelf.lastWrite.fields).map(key => labels[key] || key).join(', ') }}
        · <time>{{ new Date(shelf.lastWrite.at * 1000).toLocaleString() }}</time></p>
      <details v-if="Object.keys(shelf.fields || {}).length">
        <summary>{{ t('library','Metadata fields') }}</summary>
        <p v-if="shelf.checkedAt">{{ t('library','Last comparison') }} · <time>{{ new Date(shelf.checkedAt * 1000).toLocaleString() }}</time></p>
        <dl><template v-for="(state, key) in shelf.fields" :key="key"><dt>{{ labels[key] || key }}</dt><dd>{{ shelfStates[state] }}</dd></template></dl>
      </details>
    </template>
    <p v-if="latest.sync">{{ t('library', 'File sync') }} · {{ syncStatus(latest.sync) }}
      · <time>{{ new Date(latest.sync.created * 1000).toLocaleString() }}</time> · <a :href="syncLink">{{ t('library', 'View file sync') }}</a></p>
    <p v-if="latest.provider">{{ latest.provider.provider }} · {{ fileState(latest.provider.status) }}
      · <time>{{ new Date(Number(latest.provider.created_at) / 1000).toLocaleString() }}</time> · <span v-if="latest.provider.reason">{{ fileReason(latest.provider.reason) }}</span>
      <button type="button" @click="showReceipt = !showReceipt">{{ t('library', 'View receipt') }}</button></p>
    <LookupReceipts v-if="latest.provider && showReceipt" :item-id="itemId" :revision="revision" :request-token="requestToken"
      :initial-file="latest.provider.id" :disabled="disabled" @file-retried="refresh" />
    <button type="button" :disabled="refreshing" @click="refresh">{{ t('library', 'Refresh') }}</button>
    <p v-if="failed" role="alert">{{ t('library', 'Could not load file write status.') }}</p>
  </section>
</template>
