<script setup>
import { computed, ref, watch } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'
import { syncState } from '../file-sync-labels.js'
import LookupReceipts from './LookupReceipts.vue'
import { fileReason, fileState } from '../provider-runs.js'

const props = defineProps({ itemId: Number, writes: Object, catalogueUrl: String, requestToken: String, revision: String, disabled: Boolean })
const latest = ref(props.writes)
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
    latest.value = (await response.json()).fileWrites || {}
  } catch { failed.value = true }
  finally { refreshing.value = false }
}
</script>
<template>
  <section v-if="latest.sync || latest.provider" class="library-full-details-card">
    <h2>{{ t('library', 'File write status') }}</h2>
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
