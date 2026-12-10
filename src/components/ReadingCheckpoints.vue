<script setup>
import { nextTick, ref } from 'vue'
import { translate as t } from '@nextcloud/l10n'

const props = defineProps({
  showResumeLink: { type:Boolean, default:false },
  state: { type: Object, required: true },
  baseUrl: { type: String, required: true },
  requestToken: { type: String, required: true },
})
const entries = ref(null)
const version = ref('')
const busy = ref(false)
const message = ref('')
const historyToggle = ref(null)
const status = ref(null)

async function focusAfterKeyboardAction(event, target) {
  if (!event || event.detail !== 0) return
  await nextTick()
  if (document.activeElement === document.body || document.activeElement === event.target) {
    target.value?.focus()
  }
}

function timestamp(seconds) {
  return seconds ? new Date(seconds * 1000).toLocaleString(document.documentElement.lang || undefined) : ''
}

function params() {
  const values = new URLSearchParams()
  if (props.state.adapter) values.set('adapter', props.state.adapter)
  if (props.state.grant) values.set('grant', String(props.state.grant))
  return values
}

function positionSummary(entry) {
  return entry.summary || t('library', 'Section {number}', {number:entry.section})
}

async function load() {
  const response = await fetch(props.baseUrl + '/read/history?' + params().toString(), { credentials: 'same-origin', cache: 'no-store' })
  if (!response.ok) throw new Error()
  const data = await response.json()
  entries.value = data.checkpoints
  version.value = data.version
}

async function show(event) {
  if (busy.value) return
  const openedWithKeyboard = document.activeElement === historyToggle.value && historyToggle.value?.matches(':focus-visible')
  message.value = ''
  busy.value = true
  try { await load() }
  catch { entries.value = null; message.value = t('library', 'Reading history could not be loaded.') }
  finally {
    busy.value = false
    if (!entries.value && openedWithKeyboard) {
      await nextTick()
      if (document.activeElement === historyToggle.value) status.value?.focus()
    } else {
      await focusAfterKeyboardAction(event, entries.value ? historyToggle : status)
    }
  }
}

async function restore(id, event) {
  if (busy.value) return
  busy.value = true
  message.value = ''
  try {
    const response = await fetch(props.baseUrl + '/read/restore', {
      method: 'POST', credentials: 'same-origin', headers: { requesttoken: props.requestToken },
      body: new URLSearchParams([...params(), ['version',version.value], ['checkpoint',id]]),
    })
    if (response.status === 409) {
      await load()
      message.value = t('library', 'The saved place changed. Choose a checkpoint again.')
      return
    }
    if (!response.ok) throw new Error()
    await load()
    message.value = props.state.adapter === 'koreader' ? t('library', 'Place restored. Pull progress in KOReader to use it.') : t('library', 'Place restored. Choose Resume reading to open it.')
  } catch {
    message.value = t('library', 'The reading position could not be restored.')
  } finally {
    busy.value = false
    await focusAfterKeyboardAction(event, status)
  }
}
</script>

<template>
  <div class="library-reading-activity">
    <p>
      {{ state.reader }} · {{ entries?.[0] ? positionSummary(entries[0]) : state.summary }}
      <template v-if="entries?.[0]?.receivedAt || state.receivedAt"> · {{ timestamp(entries?.[0]?.receivedAt || state.receivedAt) }}</template>
      <template v-if="state.device && !entries"> · {{ t('library', 'Device {device}', { device: state.device }) }}</template>
    </p>
    <p v-if="state.adapter === 'koreader' && state.paired">{{ t('library', 'Resume in KOReader by pulling progress for this book.') }}</p>
    <p v-else-if="state.adapter === 'koreader' && state.sameRevision">{{ t('library', 'This saved place has no current device pairing.') }}</p>
    <p v-if="!state.sameRevision">{{ t('library', 'This saved place belongs to an earlier file revision.') }}</p>
    <a v-if="showResumeLink && state.resumeUrl" :href="state.resumeUrl">{{ t('library', 'Resume reading') }}</a>
    <details @toggle="($event.target.open && !entries) && show()">
      <summary ref="historyToggle">{{ t('library', 'Reading history') }}</summary>
      <p ref="status" :aria-label="message || undefined" tabindex="-1" class="library-history-status" role="status" aria-live="polite" aria-atomic="true">{{ busy ? t('library', 'Loading…') : message }}</p>
      <button v-if="!entries && !busy" type="button" @click="show">{{ t('library', 'Retry') }}</button>
      <ol v-if="entries">
        <li v-for="(entry, index) in entries" :key="entry.id">
          {{ positionSummary(entry) }}
          <template v-if="!entry.summary && entry.block !== undefined"> · {{ t('library', 'Block {number}', { number: entry.block + 1 }) }}</template>
          <template v-if="entry.character != null"> · {{ t('library', 'Character {number}', { number: entry.character + 1 }) }}</template>
          <template v-if="entry.receivedAt"> · {{ timestamp(entry.receivedAt) }}</template>
          <template v-if="entry.device"> · {{ t('library', 'Device {device}', { device: entry.device }) }}</template>
          <span v-if="!entry.sameRevision"> · {{ t('library', 'Earlier file revision') }}</span>
          <span v-else-if="entry.paired === false"> · {{ t('library', 'No current pairing') }}</span>
          <span v-else-if="index === 0"> · {{ t('library', 'Current place') }}</span>
          <button v-else type="button" :aria-disabled="busy" @click="restore(entry.id, $event)">{{ t('library', 'Restore this place') }}</button>
        </li>
      </ol>
    </details>
  </div>
</template>

<style scoped>
.library-history-status:empty { margin: 0; }
</style>
