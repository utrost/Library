<script setup>
import { ref } from 'vue'
import { translate as t } from '@nextcloud/l10n'

const props = defineProps({
  state: { type: Object, required: true },
  baseUrl: { type: String, required: true },
  requestToken: { type: String, required: true },
})
const entries = ref(null)
const version = ref('')
const busy = ref(false)
const message = ref('')

function timestamp(seconds) {
  return seconds ? new Date(seconds * 1000).toLocaleString(document.documentElement.lang || undefined) : ''
}

async function load() {
  const response = await fetch(props.baseUrl + '/read/history', { credentials: 'same-origin', cache: 'no-store' })
  if (!response.ok) throw new Error()
  const data = await response.json()
  entries.value = data.checkpoints
  version.value = data.version
}

async function show() {
  if (busy.value) return
  message.value = ''
  busy.value = true
  try { await load() }
  catch { entries.value = null; message.value = t('library', 'Reading history could not be loaded.') }
  finally { busy.value = false }
}

async function restore(id) {
  if (busy.value) return
  busy.value = true
  message.value = ''
  try {
    const response = await fetch(props.baseUrl + '/read/restore', {
      method: 'POST', credentials: 'same-origin', headers: { requesttoken: props.requestToken },
      body: new URLSearchParams({ version: version.value, checkpoint: id }),
    })
    if (response.status === 409) {
      await load()
      message.value = t('library', 'The saved place changed. Choose a checkpoint again.')
      return
    }
    if (!response.ok) throw new Error()
    await load()
    message.value = t('library', 'Place restored. Choose Resume reading to open it.')
  } catch {
    message.value = t('library', 'The reading position could not be restored.')
  } finally { busy.value = false }
}
</script>

<template>
  <div class="library-reading-activity">
    <p>
      {{ state.reader }} · {{ entries?.[0] ? t('library', 'Section {number}', { number: entries[0].section }) : state.summary }}
      <template v-if="entries?.[0]?.receivedAt || state.receivedAt"> · {{ timestamp(entries?.[0]?.receivedAt || state.receivedAt) }}</template>
      <template v-if="state.device && !entries"> · {{ t('library', 'Device {device}', { device: state.device }) }}</template>
    </p>
    <p v-if="!state.sameRevision">{{ t('library', 'This saved place belongs to an earlier file revision.') }}</p>
    <details @toggle="($event.target.open && !entries) && show()">
      <summary>{{ t('library', 'Reading history') }}</summary>
      <p v-if="busy" role="status">{{ t('library', 'Loading…') }}</p>
      <p v-if="message" role="status">{{ message }}</p>
      <button v-if="!entries && !busy" type="button" @click="show">{{ t('library', 'Retry') }}</button>
      <ol v-if="entries">
        <li v-for="(entry, index) in entries" :key="entry.id">
          {{ t('library', 'Section {number}', { number: entry.section }) }}
          · {{ t('library', 'Block {number}', { number: entry.block + 1 }) }}
          <template v-if="entry.character !== null"> · {{ t('library', 'Character {number}', { number: entry.character + 1 }) }}</template>
          <template v-if="entry.receivedAt"> · {{ timestamp(entry.receivedAt) }}</template>
          <template v-if="entry.device"> · {{ t('library', 'Device {device}', { device: entry.device }) }}</template>
          <span v-if="!entry.sameRevision"> · {{ t('library', 'Earlier file revision') }}</span>
          <span v-else-if="index === 0"> · {{ t('library', 'Current place') }}</span>
          <button v-else type="button" :disabled="busy" @click="restore(entry.id)">{{ t('library', 'Restore this place') }}</button>
        </li>
      </ol>
    </details>
  </div>
</template>
