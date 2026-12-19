<script setup>
import { onBeforeUnmount, ref } from 'vue'
import { t } from '@nextcloud/l10n'

const dialog = ref(null)
const viewport = ref(null)
const title = ref('')
const image = ref('')
const status = ref('loading')
const actualSize = ref(false)
let source
let trigger
let request
let onClose
let backdropPressed = false

function discardImage() {
  request?.abort()
  request = null
  if (image.value) URL.revokeObjectURL(image.value)
  image.value = ''
}

async function loadPreview() {
  discardImage()
  status.value = 'loading'
  const controller = new AbortController()
  request = controller
  try {
    const url = new URL(source, window.location.href)
    if (!source || url.origin !== window.location.origin) throw new Error()
    for (const key of ['cachedOnly', 'portable', 'refresh']) url.searchParams.delete(key)
    url.searchParams.set('large', '1')
    const response = await fetch(url, { signal: controller.signal, redirect: 'error' })
    if (!response.ok || !/^image\/(jpeg|png|webp)$/i.test(response.headers.get('Content-Type') || '')) throw new Error()
    const blob = await response.blob()
    if (!controller.signal.aborted) image.value = URL.createObjectURL(blob)
  } catch {
    if (!controller.signal.aborted) status.value = 'unavailable'
  }
}

function open(coverUrl, bookTitle, button, afterClose) {
  if (dialog.value.open) return
  source = coverUrl
  title.value = bookTitle
  trigger = button
  onClose = afterClose
  actualSize.value = false
  backdropPressed = false
  dialog.value.showModal()
  loadPreview()
}

function close() {
  dialog.value.close()
  discardImage()
  onClose?.()
  onClose = null
  if (trigger?.isConnected) trigger.focus({ preventScroll: true })
  trigger = null
}

function toggleSize() {
  actualSize.value = !actualSize.value
  viewport.value.scrollTo(0, 0)
}

onBeforeUnmount(() => {
  if (dialog.value?.open) close()
})
defineExpose({ open })
</script>

<template>
  <Teleport to="body">
    <dialog
      ref="dialog"
      class="library-cover-dialog"
      aria-labelledby="library-cover-dialog-title"
      @cancel.prevent="close"
      @keydown.stop
      @pointerdown="backdropPressed = $event.target === dialog"
      @click.self="backdropPressed && close()"
    >
      <div class="library-cover-dialog-panel">
        <header class="library-cover-dialog-header">
          <h2 id="library-cover-dialog-title"><bdi dir="auto">{{ title }}</bdi></h2>
          <div class="library-cover-dialog-actions">
            <button type="button" :disabled="status !== 'ready'" @click="toggleSize">{{ actualSize ? t('library', 'Fit to screen') : t('library', 'Actual size') }}</button>
            <button type="button" autofocus :aria-label="t('library', 'Close')" @click="close">×</button>
          </div>
        </header>
        <div
          ref="viewport"
          class="library-cover-dialog-viewport"
          :class="{ 'library-cover-dialog-actual': actualSize }"
          :tabindex="actualSize ? 0 : undefined"
          :aria-label="t('library', 'Cover')"
          role="region"
        >
          <img
            v-if="image && status !== 'unavailable'"
            v-show="status === 'ready'"
            :src="image"
            :alt="t('library', 'Cover for {title}', { title })"
            @load="status = 'ready'"
            @error="status = 'unavailable'"
          >
          <p v-if="status === 'loading'" role="status">{{ t('library', 'Loading cover…') }}</p>
          <div v-if="status === 'unavailable'" class="library-cover-dialog-feedback">
            <p role="status">{{ t('library', 'Cover preview unavailable') }}</p>
            <button type="button" @click="loadPreview">{{ t('library', 'Retry') }}</button>
          </div>
        </div>
      </div>
    </dialog>
  </Teleport>
</template>

<style scoped>
:global(html:has(.library-cover-dialog[open])) { overflow: hidden; }

.library-cover-dialog {
  background: transparent;
  border: 0;
  box-sizing: border-box;
  height: 100dvh;
  inset: 0;
  margin: 0;
  max-height: none;
  max-width: none;
  padding: clamp(8px, 2vw, 24px);
  position: fixed;
  width: 100%;
}
.library-cover-dialog:not([open]) { display: none; }
.library-cover-dialog[open] { display: grid; place-items: center; }
.library-cover-dialog::backdrop { background: rgb(0 0 0 / 80%); }
.library-cover-dialog-panel {
  background: var(--color-main-background, #fff);
  border-radius: var(--border-radius-large, 12px);
  color: var(--color-main-text, #222);
  display: grid;
  grid-template-rows: auto minmax(0, 1fr);
  height: 100%;
  overflow: hidden;
  width: min(100%, 1100px);
}
.library-cover-dialog-header {
  align-items: center;
  display: flex;
  gap: 8px;
  justify-content: space-between;
  padding: 6px 12px;
}
.library-cover-dialog-header h2 {
  font-size: 1.1rem;
  margin: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.library-cover-dialog-actions { display: flex; flex: none; gap: 4px; }
.library-cover-dialog-actions button:last-child { font-size: 1.5rem; min-width: 44px; }
.library-cover-dialog-viewport {
  align-items: center;
  display: flex;
  justify-content: center;
  overflow: hidden;
  overscroll-behavior: contain;
}
.library-cover-dialog-viewport img { height: 100%; object-fit: contain; width: 100%; }
.library-cover-dialog-viewport.library-cover-dialog-actual {
  align-items: initial;
  justify-content: initial;
  overflow: auto;
  touch-action: pan-x pan-y pinch-zoom;
}
.library-cover-dialog-actual img {
  flex: none;
  height: auto;
  margin: auto;
  max-height: none;
  max-width: none;
  width: auto;
}
.library-cover-dialog-feedback { padding: 16px; text-align: center; }
</style>
