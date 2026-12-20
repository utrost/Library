<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { n, t } from '@nextcloud/l10n'
import { setSubjectFilters, subjectFilters } from '../subject-filters.js'

const props = defineProps({ requestToken: String, catalogueUrl: String, filters: { type: Object, required: true } })
const emit = defineEmits(['edit-subject', 'merge-subjects'])
const currentUrl = new URL(window.location.href)
const selected = ref([currentUrl.searchParams.get('subject'), ...subjectFilters(currentUrl.searchParams.get('subjectFilters'))].filter(Boolean))
const search = ref(currentUrl.searchParams.get('findSubject') || '')
const activeSearch = ref(search.value)
const topic = ref(currentUrl.searchParams.get('topic') || '')
const loading = ref(false)
const error = ref('')
const editError = ref('')
const rows = ref([])
const parents = ref([])
const children = ref([])
const nextOffset = ref(null)
const nextCursor = ref('')
const mayEdit = ref(false)
const shared = ref(false)
const shownShared = ref(40)
const sharedShelves = ref([])
const child = ref('')
const parent = ref('')
const editing = ref(false)
const merging = ref(false)
const mergeLabels = ref([])
const saving = ref(false)
const counts = new Map()
const seen = new Set()
const scope = new URLSearchParams(Object.entries(props.filters).filter(([key, value]) => value && !['subject', 'subjectFilters', 'view', 'sort'].includes(key)))
const legacy = currentUrl.searchParams.get('genres') === '1'
const archivesUrl = generateUrl('/settings/user/library') + '#library-curation-archives'
const directory = generateUrl('/apps/library/catalogue/subjects')
const childRows = computed(() => rows.value.filter(row => children.value.includes(row.label)))
let request
let editRequest
onBeforeUnmount(() => { request?.abort(); editRequest?.abort() })

function urlFor(labels = selected.value, extra = {}) {
  const params = setSubjectFilters(new URLSearchParams(scope), labels)
  for (const [key, value] of Object.entries(extra)) if (value) params.set(key, value)
  const url = new URL(props.catalogueUrl, window.location.origin)
  url.search = params.toString()
  return url.href
}
function edit(row, mode) {
  emit('edit-subject', {
    label: row.label,
    mode,
    filters: setSubjectFilters(new URLSearchParams(scope), selected.value).toString(),
    selected: [...selected.value],
  })
}
function toggle(label) {
  const lower = label.toLowerCase()
  if (selected.value.some(entry => entry.toLowerCase() === lower)) {
    selected.value = selected.value.filter(entry => entry.toLowerCase() !== lower)
  } else if (selected.value.length < 8) {
    selected.value = [...selected.value, label]
  }
  refresh()
}
function inspect(label) {
  topic.value = label
  refresh()
}
function searchTopics() {
  activeSearch.value = search.value.trim()
  if (merging.value) void load(true)
  else refresh()
}
function toggleMerging() {
  merging.value = !merging.value
  mergeLabels.value = []
  void load(true)
}
function mergeSelected(label) {
  return mergeLabels.value.some(value => value.toLowerCase() === label.toLowerCase())
}
function toggleMergeLabel(label) {
  if (mergeSelected(label)) mergeLabels.value = mergeLabels.value.filter(value => value.toLowerCase() !== label.toLowerCase())
  else if (mergeLabels.value.length < 8) mergeLabels.value = [...mergeLabels.value, label]
}
function refresh() {
  window.history.replaceState(window.history.state, '', urlFor(selected.value, { subjects: '1', findSubject: activeSearch.value, topic: topic.value }))
  void load(true)
}
async function load(reset = false) {
  request?.abort()
  const controller = new AbortController()
  request = controller
  loading.value = true
  error.value = ''
  if (reset) {
    rows.value = []
    parents.value = []
    children.value = []
    counts.clear()
    seen.clear()
    shownShared.value = 40
    nextOffset.value = null
    nextCursor.value = ''
  }
  const params = merging.value
    ? new URLSearchParams({ recordedSubjects: '1' })
    : setSubjectFilters(new URLSearchParams(scope), selected.value)
  if (activeSearch.value) params.set('findSubject', activeSearch.value)
  if (topic.value && !merging.value) params.set('topic', topic.value)
  if (nextOffset.value !== null) params.set('subjectOffset', String(nextOffset.value))
  if (nextCursor.value) params.set('subjectCursor', nextCursor.value)
  try {
    const response = await fetch(directory + '?' + params, { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: controller.signal })
    if (!response.ok) throw new Error('subject_directory')
    const data = await response.json()
    if (controller.signal.aborted) return
    shared.value = data.shared === true
    mayEdit.value = data.mayEdit === true
    parents.value = data.parents || []
    children.value = data.children || []
    if (data.sharedShelves) sharedShelves.value = data.sharedShelves
    nextOffset.value = data.nextOffset ?? null
    nextCursor.value = data.nextCursor || ''
    if (shared.value) {
      for (const book of data.matches) {
        if (seen.has(book.id)) continue
        seen.add(book.id)
        const term = activeSearch.value.toLowerCase()
        for (const label of book.labels) {
          const key = label.toLowerCase()
          if (term && !key.includes(term) && !book.aliases?.[label]?.some(source => source.toLowerCase().includes(term))) continue
          const row = counts.get(key) || { label, count: 0 }
          row.count++
          counts.set(key, row)
        }
      }
      rows.value = [...counts.values()].sort((a, b) => b.count - a.count || a.label.localeCompare(b.label))
    } else {
      rows.value = [...new Map([...rows.value, ...data.subjects].map(row => [row.label.toLowerCase(), row])).values()]
        .sort((a, b) => (data.order === 'name' ? 0 : b.count - a.count) || a.label.localeCompare(b.label))
    }
  } catch {
    if (!controller.signal.aborted) error.value = t('library', 'Could not load subjects. Try again.')
  } finally {
    if (!controller.signal.aborted) loading.value = false
  }
}
async function editRelationship(narrower = child.value, broader = parent.value, remove = false) {
  if (saving.value) return
  const controller = new AbortController()
  editRequest = controller
  saving.value = true
  editError.value = ''
  try {
    const response = await fetch(directory + '/relationship', {
      method: 'POST', credentials: 'same-origin', signal: controller.signal,
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', requesttoken: props.requestToken },
      body: JSON.stringify({ child: narrower, parent: broader, remove }),
    })
    const data = await response.json()
    if (!response.ok) {
      editError.value = data.error === 'subject_cycle'
        ? t('library', 'This broader topic would create a cycle.')
        : t('library', 'Could not save this topic relationship.')
      return
    }
    child.value = ''
    parent.value = ''
    topic.value = narrower
    refresh()
  } catch {
    if (!controller.signal.aborted) editError.value = t('library', 'Could not save this topic relationship.')
  } finally {
    if (!controller.signal.aborted) saving.value = false
  }
}
onMounted(() => load(true))
</script>

<template>
  <section class="library-panel library-subject-directory">
    <header>
      <h1>{{ t('library', 'Subjects') }}</h1>
      <a class="button primary" :href="urlFor()">{{ t('library', 'Show publications') }}</a>
    </header>
    <p v-if="legacy">{{ t('library', 'Subjects now appear under Discover. Use the curation archive to export your former genre assignments.') }}
      <a :href="archivesUrl">{{ t('library', 'Open curation archives') }}</a>
    </p>
    <form class="subject-tools" @submit.prevent="searchTopics">
      <label>{{ t('library', 'Find a subject') }} <input v-model="search" type="search" maxlength="255"></label>
      <button type="submit">{{ t('library', 'Search') }}</button>
      <button v-if="mayEdit && !merging" type="button" :aria-expanded="editing" @click="editing = !editing">{{ t('library', 'Manage broader topics') }}</button>
      <a v-if="mayEdit && !merging" class="button secondary" :href="generateUrl('/apps/library/value-mappings') + '?field=subject'">{{ t('library', 'Group spellings and translations') }}</a>
      <button v-if="mayEdit" type="button" :aria-pressed="merging" @click="toggleMerging">{{ merging ? t('library', 'Cancel subject selection') : t('library', 'Select subjects to merge') }}</button>
    </form>
    <form v-if="editing && mayEdit && !merging" class="subject-tools" @submit.prevent="editRelationship()">
      <label>{{ t('library', 'Narrower subject') }} <input v-model="child" required maxlength="255"></label>
      <label>{{ t('library', 'Broader subject') }} <input v-model="parent" required maxlength="255"></label>
      <button type="submit" :disabled="saving">{{ t('library', 'Add relationship') }}</button>
    </form>
    <p v-if="editError" role="alert">{{ editError }}</p>
    <div v-if="merging" class="subject-tools" :aria-label="t('library', 'Subjects selected for merge')">
      <p>{{ t('library', 'Select two to eight recorded subjects. The merge covers all your shelves.') }}</p>
      <button v-for="label in mergeLabels" :key="label" type="button" :aria-label="t('library', 'Deselect subject {subject}', { subject: label })" @click="toggleMergeLabel(label)">{{ label }} <span aria-hidden="true">×</span></button>
      <button v-if="mergeLabels.length >= 2" type="button" class="primary" @click="emit('merge-subjects', [...mergeLabels])">{{ t('library', 'Merge subjects') }}</button>
    </div>
    <div v-if="!merging && selected.length" class="subject-tools" :aria-label="t('library', 'Selected subjects')">
      <button v-for="label in selected" :key="label" type="button" :aria-label="t('library', 'Remove subject {subject}', { subject: label })" @click="toggle(label)">{{ label }} <span aria-hidden="true">×</span></button>
    </div>
    <section v-if="topic && !shared && !merging" class="subject-branch">
      <header><h2>{{ topic }}</h2><button type="button" @click="inspect('')">{{ t('library', 'All subjects') }}</button></header>
      <div v-if="parents.length" class="subject-tools">
        <strong>{{ t('library', 'Broader subjects') }}</strong>
        <span v-for="label in parents" :key="label" class="subject-tools">
          <button type="button" @click="inspect(label)">{{ label }}</button>
          <button v-if="editing && mayEdit" type="button" :disabled="saving" :aria-label="t('library', 'Remove broader subject {subject}', { subject: label })" @click="editRelationship(topic, label, true)">×</button>
        </span>
      </div>
      <ul v-if="childRows.length" class="subject-list" :aria-label="t('library', 'Narrower subjects')">
        <li v-for="row in childRows" :key="row.label">
          <button class="subject-name" type="button" @click="inspect(row.label)">{{ row.label }}</button>
          <span>{{ n('library', '%n publication', '%n publications', row.count) }}</span>
          <a :href="urlFor([...selected, row.label])">{{ t('library', 'Show publications') }}</a>
          <template v-if="mayEdit && row.recorded && !merging">
            <button type="button" :aria-label="t('library', 'Rename subject {subject}', { subject: row.label }, { escape: false })" @click="edit(row, 'replace')">{{ t('library', 'Rename subject') }}</button>
            <button type="button" :aria-label="t('library', 'Remove recorded subject {subject}', { subject: row.label }, { escape: false })" @click="edit(row, 'remove')">{{ t('library', 'Remove subject') }}</button>
          </template>
        </li>
      </ul>
    </section>
    <h2 v-if="!merging && selected.length">{{ t('library', 'Subjects in these results') }}</h2>
    <p v-if="loading" role="status">{{ t('library', 'Loading subjects…') }}</p>
    <p v-if="error" role="alert">{{ error }} <button type="button" @click="load()">{{ t('library', 'Retry') }}</button></p>
    <p v-if="shared && nextCursor" class="library-muted">{{ t('library', 'Counts include the publications checked so far. Continue to count more of this shared catalogue.') }}</p>
    <p v-if="!rows.length && !loading && !error">{{ t('library', 'No matching subjects.') }}</p>
    <ul class="subject-list">
      <li v-for="row in rows.slice(0, shared ? shownShared : rows.length)" :key="row.label">
        <label v-if="merging" class="subject-name merge-choice">
          <input type="checkbox" :checked="mergeSelected(row.label)" :disabled="mergeLabels.length >= 8 && !mergeSelected(row.label)" @change="toggleMergeLabel(row.label)">
          <bdi>{{ row.label }}</bdi>
        </label>
        <a v-else class="subject-name" :href="urlFor([...selected, row.label])">{{ row.label }}</a>
        <span>{{ n('library', '%n publication', '%n publications', row.count) }}</span>
        <button v-if="!merging" type="button" :aria-pressed="selected.some(label => label.toLowerCase() === row.label.toLowerCase())"
          :aria-label="t('library', 'Toggle subject filter {subject}', { subject: row.label })"
          :disabled="selected.length >= 8 && !selected.some(label => label.toLowerCase() === row.label.toLowerCase())"
          @click="toggle(row.label)">{{ t('library', 'Filter') }}</button>
        <button v-if="!shared && !merging" type="button" :aria-label="t('library', 'Browse topic {subject}', { subject: row.label })" @click="inspect(row.label)">{{ t('library', 'Browse topic') }}</button>
        <template v-if="mayEdit && row.recorded && !merging">
          <button type="button" :aria-label="t('library', 'Rename subject {subject}', { subject: row.label }, { escape: false })" @click="edit(row, 'replace')">{{ t('library', 'Rename subject') }}</button>
          <button type="button" :aria-label="t('library', 'Remove recorded subject {subject}', { subject: row.label }, { escape: false })" @click="edit(row, 'remove')">{{ t('library', 'Remove subject') }}</button>
        </template>
      </li>
    </ul>
    <button v-if="shared && shownShared < rows.length" type="button" @click="shownShared += 40">{{ t('library', 'More subjects') }}</button>
    <button v-if="nextOffset !== null || nextCursor" type="button" :disabled="loading" @click="load()">{{ shared ? t('library', 'Continue counting') : t('library', 'More subjects') }}</button>
    <nav v-if="!merging && sharedShelves.length && !scope.has('folder') && !scope.has('shelf')" class="subject-tools" :aria-label="t('library', 'Shared shelves')">
      <a v-for="shelf in sharedShelves" :key="shelf.grant" :href="urlFor([], { subjects: '1', share: shelf.grant })">{{ shelf.label }}</a>
    </nav>
  </section>
</template>

<style scoped>
.library-subject-directory { padding: clamp(1rem, 3vw, 1.5rem); }
header,.subject-tools { display: flex; align-items: end; gap: .75rem; flex-wrap: wrap; margin-block: .75rem; }
header { justify-content: space-between; align-items: baseline; }
label { display: grid; gap: .25rem; }
.subject-list { list-style: none; padding: 0; margin-block: .75rem; }
.subject-list li { display: flex; align-items: center; gap: .5rem; flex-wrap: wrap; padding: .5rem 0; border-top: 1px solid var(--color-border); }
.merge-choice { display: flex; align-items: center; gap: .5rem; }
.subject-name { margin-inline-end: auto; overflow-wrap: anywhere; }
a { text-decoration: underline; }
.subject-branch { margin-block: 1rem; padding: .75rem; border: 1px solid var(--color-border); border-radius: var(--border-radius-large); }
</style>
