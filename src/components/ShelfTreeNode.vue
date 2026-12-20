<script setup>
import { ref } from 'vue'
import { n, t } from '@nextcloud/l10n'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionLink from '@nextcloud/vue/components/NcActionLink'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'

const props = defineProps({ node: { type: Object, required: true }, childrenUrl: { type: String, required: true }, showShelfActions: Boolean, settingsUrl: String })
const emit = defineEmits(['shelf-action'])
const shelfActions = ref(null)
function invoke(action) { emit('shelf-action', action, props.node, shelfActions.value?.$el?.querySelector('button')) }
const expanded = ref(false)
const loaded = ref(false)
const loading = ref(false)
const loadFailed = ref(false)
const children = ref([])
const hasMore = ref(false)
const nextOffset = ref(0)

async function toggle() {
  expanded.value = !expanded.value
  if (!expanded.value || loaded.value || loading.value) return
  await loadChildren()
}

async function loadChildren() {
  if (loading.value) return
  loading.value = true
  loadFailed.value = false
  try {
    const params = new URLSearchParams({ rootId: String(props.node.rootId), parent: props.node.path, limit: '100', offset: String(nextOffset.value) })
    if (props.node.grant) {
      params.delete('rootId')
      params.set('grant', String(props.node.grant))
    }
    const response = await fetch(`${props.childrenUrl}?${params}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
    if (!response.ok) throw new Error('Shelf children request failed')
    const payload = await response.json()
    if (!Array.isArray(payload?.nodes)) throw new Error('Invalid shelf children response')
    children.value.push(...payload.nodes)
    hasMore.value = payload?.hasMore === true
    nextOffset.value = Number.isInteger(payload?.nextOffset) ? payload.nextOffset : children.value.length
    loaded.value = true
  } catch {
    loadFailed.value = true
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <li class="library-shelf-tree-node">
    <button v-if="expanded || children.length || (!loaded && node.hasChildren !== false)" type="button" class="library-shelf-tree-toggle" :aria-expanded="String(expanded)" :aria-label="expanded ? t('library', 'Collapse {folder}', { folder: node.label }) : t('library', 'Expand {folder}', { folder: node.label })" @click="toggle">{{ expanded ? '−' : '+' }}</button>
    <a class="library-shelf-summary-card" :href="node.url">
      <span class="library-shelf-summary-title"><strong><bdi dir="auto">{{ node.label }}</bdi></strong><span v-if="!node.grant">{{ node.itemCount === null ? t('library', 'Counting…') : n('library', '%n item', '%n items', Number(node.itemCount || 0)) }}</span></span>
      <small v-if="node.owner" class="library-muted">{{ t('library', 'Shared read-only by {owner}', { owner: node.owner }) }}</small>
      <small v-else-if="node.path" class="library-muted"><bdi dir="auto">{{ node.path }}</bdi></small>
    </a>
    <NcActions v-if="showShelfActions && node.rootId && !node.grant" ref="shelfActions" class="library-shelf-tools" :data-shelf-root-id="node.rootId"
      :menu-name="t('library', 'Shelf actions for {shelf}', { shelf: node.label })" force-menu>
      <NcActionLink :href="settingsUrl + '#library-root-' + node.rootId" target="_self">{{ t('library', 'Shelf settings') }}</NcActionLink>
      <NcActionButton @click="invoke('lookup')">{{ t('library', 'Find book details for this shelf') }}</NcActionButton>
      <NcActionButton @click="invoke('ocr')">{{ t('library', 'Send shelf PDFs needing OCR') }}</NcActionButton>
    </NcActions>
    <small v-if="loading" role="status" class="library-muted">{{ t('library', 'Loading folders…') }}</small>
    <p v-else-if="expanded && loadFailed" class="library-muted">
      <small role="status">{{ t('library', 'Could not load folders.') }}</small>
      <button type="button" class="library-shelf-tree-load-more" @click="loadChildren">{{ t('library', 'Retry') }}</button>
    </p>
    <small v-else-if="expanded && loaded && !children.length" role="status" class="library-muted">{{ t('library', 'No subfolders') }}</small>
    <ul v-if="expanded && children.length" class="library-shelf-tree">
      <ShelfTreeNode v-for="child in children" :key="child.id" :node="child" :children-url="childrenUrl" />
    </ul>
    <button v-if="expanded && hasMore && !loadFailed" type="button" class="library-shelf-tree-load-more" :disabled="loading" @click="loadChildren">{{ t('library', 'Load more folders') }}</button>
  </li>
</template>

<style scoped>
.library-shelf-tools { margin-block: 0.25rem 0.5rem; }
</style>
