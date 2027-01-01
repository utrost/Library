<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import DirectoryPagination from './DirectoryPagination.vue'
import DirectorySearchForm from './DirectorySearchForm.vue'
import SubjectDirectoryRow from './SubjectDirectoryRow.vue'
import DirectoryActions from './DirectoryActions.vue'
import GroupPublications from './GroupPublications.vue'
import SubjectDraft from './SubjectDraft.vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'
import { setSubjectFilters, subjectFilters } from '../subject-filters.js'

const props = defineProps({ requestToken: String, catalogueUrl: String, filters: { type: Object, required: true }, filterChips: { type: Array, default: () => [] } })
const emit = defineEmits(['edit-subject', 'merge-subjects'])
const currentUrl = new URL(window.location.href)
const pageSize = 40
const maxPage = 1001 // The subject endpoint accepts offsets through 40,000.
const pageFrom = (params, key) => Math.max(1, Math.min(maxPage, Math.trunc(Number(params.get(key))) || 1))
const selected = ref([currentUrl.searchParams.get('subject'), ...subjectFilters(currentUrl.searchParams.get('subjectFilters'))].filter(Boolean))
const search = ref(currentUrl.searchParams.get('findSubject') || '')
const activeSearch = ref(search.value)
const readSort = params => params.get('subjectSort') === 'name_desc' ? 'name_desc' : 'name'
const sort = ref(readSort(currentUrl.searchParams))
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
const subjectPage = ref(1)
const branchPage = ref(1)
const loaded = ref(false)
const searchInput = ref(null)
const sharedShelves = ref([])
const child = ref('')
const parent = ref('')
const caption = ref('')
const focusCaption = ref('')
const focusRecorded = ref(false)
const editing = ref(false)
const hasRelationships = ref(null)
const childInput = ref(null)
const draftForm = ref(null)
const offerSetup = computed(() => mayEdit.value && hasRelationships.value === false && !loading.value && !merging.value
  && !editing.value && !topic.value && !activeSearch.value && !selected.value.length && rows.value.length > 0)

async function startSetup(draft) {
  editing.value = true
  await nextTick()
  if (draft) draftForm.value?.openDraft()
  else childInput.value?.focus()
}
const merging = ref(false)
const mergeLabels = ref([])
const saving = ref(false)
const counts = new Map()
const seen = new Set()
const scope = new URLSearchParams(Object.entries(props.filters).filter(([key, value]) => value && !['subject', 'subjectFilters', 'view', 'sort'].includes(key)))
const scopeLabels = computed(() => {
  const chips = props.filterChips.filter(chip => scope.has(chip.key.split(':')[0]))
  const labels = chips.map(chip => chip.title)
  if (scope.has('share')) labels.push(t('library', 'Shared shelves'))
  if (scope.has('sharedFolder')) labels.push(scope.get('sharedFolder'))
  return labels
})
const clearScopeUrl = computed(() => {
  const url = new URL(props.catalogueUrl, location.origin)
  url.search = 'subjects=1'
  if (activeSearch.value) url.searchParams.set('findSubject', activeSearch.value)
  return url.href
})
const legacy = currentUrl.searchParams.get('genres') === '1'
const archivesUrl = generateUrl('/settings/user/library') + '#library-curation-archives'
const directory = generateUrl('/apps/library/catalogue/subjects')
const branch = ref([])
const nextBranch = ref(null)
const nextParents = ref(null)
const indexed = ref(false)
const topicId = ref(currentUrl.searchParams.get('topicId') || '')
const trail = ref(window.history.state?.subjectTrail || [])
const sharedRootLabels = ref(new Set())
const sharedParentLabels = new Set()
const sharedChildLabels = new Set()
const nextRelations = ref(null)
let windowCursor = ''
let countedWindows = 0
const childRows = computed(() => indexed.value ? branch.value : rows.value.filter(row => children.value.includes(row.label)))
let request
let lastRequest
const branchHeading = ref(null)
const publications = ref(null)
let focusBranch = false
let grantScope = ''
let editRequest
onBeforeUnmount(() => { request?.abort(); editRequest?.abort() })

function urlFor(labels = selected.value, extra = {}) {
  const params = setSubjectFilters(new URLSearchParams(scope), labels)
  for (const [key, value] of Object.entries(extra)) if (value) params.set(key, value)
  const url = new URL(props.catalogueUrl, window.location.origin)
  url.search = params.toString()
  return url.href
}
function subjectResultsUrl(label) {
  if (selected.value.length < 8 || hasSubject(selected.value, label)) return urlFor([...selected.value, label])
  // The legacy subject filter holds eight selections. Intersect the focus as a catalogue rule.
  const url = new URL(urlFor())
  const existing = url.searchParams.get('rules')
  const rows = existing ? [JSON.parse(existing)] : []
  rows.push({ field: 'subject', op: 'topic', values: [label] })
  url.searchParams.set('rules', JSON.stringify({ match: 'all', rows }))
  return url.href
}
const topicResultsUrl = computed(() => subjectResultsUrl(topic.value))
function edit(row, mode) {
  if (mode === 'merge') {
    startMerge(row.label)
    return
  }
  emit('edit-subject', {
    label: row.label,
    mode,
    filters: setSubjectFilters(new URLSearchParams(scope), selected.value).toString(),
    selected: [...selected.value],
  })
}
function hasSubject(labels, label) {
  const key = label.toLowerCase()
  return labels.some(value => value.toLowerCase() === key)
}
function toggleSubject(labels, label) {
  return hasSubject(labels, label)
    ? labels.filter(value => value.toLowerCase() !== label.toLowerCase())
    : labels.length < 8 ? [...labels, label] : labels
}
function toggle(label) {
  selected.value = toggleSubject(selected.value, label)
  refresh()
}
const sharedRoots = computed(() => rows.value.filter(row => sharedRootLabels.value.has(row.label)))
const branchRows = computed(() => shared.value && !topic.value ? sharedRoots.value : childRows.value)
function sharedPage(rows, page) { return rows.slice((page - 1) * pageSize, page * pageSize) }
const visibleRows = computed(() => shared.value ? sharedPage(rows.value, subjectPage.value) : rows.value)
const visibleBranch = computed(() => shared.value ? sharedPage(branchRows.value, branchPage.value) : branchRows.value)
const hasNextSubjects = computed(() => shared.value ? rows.value.length > subjectPage.value * pageSize : nextOffset.value !== null && subjectPage.value < maxPage)
const hasNextBranch = computed(() => shared.value ? branchRows.value.length > branchPage.value * pageSize : nextBranch.value != null && branchPage.value < maxPage)
function toggleTopicEditor() {
  editing.value = !editing.value
  caption.value = focusCaption.value
}
function resetEditor() {
  editRequest?.abort()
  saving.value = editing.value = merging.value = false
  child.value = parent.value = caption.value = editError.value = ''
}
function inspect(label, id = '', back = false) {
  resetEditor()
  if (!label && topic.value && history.state?.subjectDirectoryQuery) {
    const url = new URL(props.catalogueUrl, location.origin)
    url.search = history.state.subjectDirectoryQuery
    window.history.pushState({ ...history.state, subjectTrail: [], subjectDirectoryQuery: null }, '', url)
    restoreLocation()
    nextTick(() => searchInput.value?.focus())
    return
  }
  if (label && !topic.value) {
    window.history.replaceState({ ...history.state, subjectDirectoryQuery: new URL(directoryLocation()).search, subjectDirectoryWindows: countedWindows }, '', location.href)
  }
  focusBranch = true
  const pos = trail.value.indexOf(label)
  trail.value = !label ? [] : back && pos >= 0 ? trail.value.slice(0,pos+1) : [...trail.value.filter(entry => entry !== label),label]
  topic.value = label
  topicId.value = id
  activeSearch.value = search.value = ''
  refresh(true)
}
function restoreLocation() {
  resetEditor()
  const params = new URLSearchParams(location.search)
  sort.value = readSort(params)
  topic.value = params.get('topic') || ''
  topicId.value = params.get('topicId') || ''
  activeSearch.value = search.value = params.get('findSubject') || ''
  selected.value = [params.get('subject'), ...subjectFilters(params.get('subjectFilters'))].filter(Boolean)
  trail.value = history.state?.subjectTrail || []
  void loadLocation(params)
}
onBeforeUnmount(() => window.removeEventListener('popstate',restoreLocation))
function searchTopics() {
  topic.value = topicId.value = ''
  trail.value = []
  activeSearch.value = search.value.trim()
  if (merging.value) void load({ reset: true })
  else refresh()
}
function startMerge(label) {
  topic.value = topicId.value = activeSearch.value = search.value = ''
  editing.value = false
  merging.value = true
  mergeLabels.value = label ? [label] : []
  void load({ reset: true })
}
function toggleMerging() {
  if (merging.value) restoreLocation()
  else startMerge('')
}
function toggleMergeLabel(label) {
  mergeLabels.value = toggleSubject(mergeLabels.value, label)
}
function directoryLocation() {
  const subject = subjectPage.value > 1 ? subjectPage.value : null
  const branch = branchPage.value > 1 ? branchPage.value : null
  return urlFor(selected.value, { subjects: '1', findSubject: activeSearch.value, subjectSort: sort.value === 'name_desc' ? sort.value : '', topic: topic.value, topicId: topicId.value, subjectPage: subject, branchPage: branch })
}

const mappingsUrl = computed(() => {
  const params = new URLSearchParams({ field: 'subject', directoryQuery: new URL(directoryLocation()).search })
  return generateUrl('/apps/library/value-mappings') + '?' + params
})
function rememberLocation(push = false) {
  const url = directoryLocation()
  window.history[push ? 'pushState' : 'replaceState']({ ...window.history.state, subjectTrail: [...trail.value] }, '', url)
}
function refresh(push = false) {
  subjectPage.value = branchPage.value = 1
  rememberLocation(push)
  void load({ reset: true })
}
function loadLocation(params) {
  const subjects = pageFrom(params, 'subjectPage'), branches = pageFrom(params, 'branchPage')
  const restoreWindows = !topic.value && (subjects > 1 || branches > 1) ? history.state?.subjectDirectoryWindows : 0
  return load({ reset: true, subjects, branches, restoreWindows })
}
async function turn(section, target) {
  if (shared.value) {
    if (section === 'subjects') subjectPage.value = target
    else branchPage.value = target
    rememberLocation()
  } else {
    await load({ [section]: target, remember: true })
  }
  await nextTick()
  const currentPage = section === 'subjects' ? subjectPage.value : branchPage.value
  if (!loading.value && !error.value && currentPage === target) {
    (section === 'subjects' ? searchInput.value : publications.value ?? branchHeading.value)?.focus()
  }
}
function countMore() {
  void load({ more: nextRelations.value !== null ? 'relations' : 'shared' })
}
async function load(options) {
  const { reset = false, subjects = reset ? 1 : subjectPage.value, branches = reset ? 1 : branchPage.value, more = '', remember = false } = options
  lastRequest = options
  request?.abort()
  const controller = new AbortController()
  request = controller
  loading.value = true
  error.value = ''
  if (reset) {
    focusCaption.value = ''
    focusRecorded.value = mayEdit.value = false
    branch.value = []; indexed.value = false; nextBranch.value = nextParents.value = null
    sharedRootLabels.value.clear()
    sharedParentLabels.clear()
    sharedChildLabels.clear()
    nextRelations.value = null
    windowCursor = ''
    countedWindows = 0
    rows.value = []
    parents.value = []
    children.value = []
    counts.clear()
    seen.clear()
    loaded.value = false
    subjectPage.value = branchPage.value = 1
    nextOffset.value = null
    nextCursor.value = ''
  }
  const params = merging.value
    ? new URLSearchParams({ recordedSubjects: '1' })
    : setSubjectFilters(new URLSearchParams(scope), selected.value)
  params.set('subjectSort', sort.value)
  if (activeSearch.value && !topic.value) params.set('findSubject', activeSearch.value)
  if (topic.value && !merging.value) params.set('topic', topic.value)
  if (topicId.value && !merging.value) params.set('topicId',topicId.value)
  if (branches > 1) params.set('branchOffset', String((branches - 1) * pageSize))
  if (subjects > 1) params.set('subjectOffset', String((subjects - 1) * pageSize))
  if (more === 'parents') params.set('parentOffset', String(nextParents.value))
  const cursor = more === 'relations' ? windowCursor : more === 'shared' ? nextCursor.value : ''
  if (cursor) params.set('subjectCursor',cursor)
  if (more === 'relations') params.set('relationOffset',String(nextRelations.value))
  try {
    const response = await fetch(directory + '?' + params, { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: controller.signal })
    if (!response.ok) throw new Error('subject_directory')
    const data = await response.json()
    if (controller.signal.aborted) return
    if (!data.shared && branches > 1 && Array.isArray(data.branch) && !data.branch.length && data.nextBranch == null && more === '') {
      return load({ ...options, branches: 1, remember: true })
    }
    if (!data.shared && subjects > 1 && !data.subjects.length && data.nextOffset == null
      && more !== 'parents' && (!topic.value || activeSearch.value || merging.value)) {
      return load({ ...options, subjects: 1, remember: true })
    }
    shared.value = data.shared === true
    mayEdit.value = data.mayEdit === true
    hasRelationships.value = data.hasRelationships ?? null
    if (reset) {
      focusCaption.value = data.caption || ''
      focusRecorded.value = data.focusRecorded === true
    }
    const resolvedTopic = data.focus && (String(data.topicId ?? '') !== String(topicId.value) || data.focus !== topic.value)
    if (resolvedTopic) {
      topicId.value = data.topicId ?? ''
      topic.value = data.focus
    }
    if (data.branch && more !== 'parents') {
      indexed.value = true
      branch.value = data.branch
      nextBranch.value = data.nextBranch
    }
    if (more === 'parents') parents.value.push(...data.parents)
    else if (reset) parents.value = data.parents || []
    if (reset || more === 'parents') nextParents.value = data.nextParents
    children.value = data.children || []
    if (data.sharedShelves) sharedShelves.value = data.sharedShelves
    nextOffset.value = data.nextOffset ?? null
    if (more !== 'relations') nextCursor.value = data.nextCursor || ''
    if (shared.value) {
      if (!reset && grantScope !== data.grantScope) { void load({ reset: true }); return }
      grantScope = data.grantScope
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
      rows.value = [...counts.values()].sort((a, b) => sort.value === 'name_desc' ? b.label.localeCompare(a.label) : a.label.localeCompare(b.label))
      windowCursor = cursor || ''
      nextRelations.value = data.nextRelations ?? null
      for (const relation of data.relations || []) {
        if (relation.kind === 'root') sharedRootLabels.value.add(relation.label)
        if (relation.kind === 'parent') sharedParentLabels.add(relation.label)
        if (relation.kind === 'child') sharedChildLabels.add(relation.label)
      }
      parents.value = [...sharedParentLabels]
      children.value = [...sharedChildLabels]
      countedWindows++
      const missingPage = (subjects > 1 && rows.value.length <= (subjects - 1) * pageSize)
        || (branches > 1 && branchRows.value.length <= (branches - 1) * pageSize)
      if (missingPage && countedWindows < options.restoreWindows && (nextRelations.value !== null || nextCursor.value)) {
        return load({ ...options, reset: false, more: nextRelations.value !== null ? 'relations' : 'shared' })
      }
      if (reset || options.restoreWindows) {
        subjectPage.value = Math.min(subjects, Math.max(1, Math.ceil(rows.value.length / pageSize)))
        branchPage.value = Math.min(branches, Math.max(1, Math.ceil(branchRows.value.length / pageSize)))
      }
    } else if (more !== 'parents') {
      rows.value = data.subjects
      subjectPage.value = subjects
      branchPage.value = branches
    }
    loaded.value = true
    if (!merging.value && (remember || resolvedTopic || (shared.value && (subjects !== subjectPage.value || branches !== branchPage.value)))) rememberLocation()
  } catch {
    if (!controller.signal.aborted) error.value = t('library', 'Could not load subjects. Try again.')
  } finally {
    if (!controller.signal.aborted) {
      loading.value = false
      if (focusBranch) {
        focusBranch = false
        await nextTick()
        const heading = publications.value ?? branchHeading.value
        heading?.focus()
      }
    }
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
      body: JSON.stringify({ child: narrower.trim(), parent: broader.trim(), remove, topicOnly: !broader && !remove, caption: caption.value.trim() }),
    })
    const data = await response.json()
    if (controller.signal.aborted) return
    if (!response.ok) {
      editError.value = data.error === 'subject_cycle'
        ? t('library', 'This broader topic would create a cycle.')
        : t('library', 'Could not save this topic relationship.')
      return
    }
    child.value = ''
    parent.value = caption.value = ''
    if (!topic.value) inspect(narrower)
    else refresh()
  } catch {
    if (!controller.signal.aborted) editError.value = t('library', 'Could not save this topic relationship.')
  } finally {
    if (!controller.signal.aborted) saving.value = false
  }
}
onMounted(() => { window.addEventListener('popstate',restoreLocation); void loadLocation(currentUrl.searchParams) })
</script>

<template>
  <section class="library-panel library-subject-directory">
    <GroupPublications :back-label="t('library', 'All subjects')" v-if="topic && !merging" ref="publications" :key="topicResultsUrl"
      :label="focusCaption || topic" :results-url="topicResultsUrl" :catalogue-url="catalogueUrl" @back="inspect('')">
      <DirectoryActions v-if="mayEdit && focusRecorded" :name="focusCaption || topic">
        <button type="button" @click="edit({ label: topic }, 'replace')">{{ t('library', 'Edit') }}</button>
        <button type="button" @click="startMerge(topic)">{{ t('library', 'Merge') }}</button>
        <button type="button" @click="edit({ label: topic }, 'remove')">{{ t('library', 'Remove subject') }}</button>
      </DirectoryActions>
    </GroupPublications>
    <header v-else class="directory-heading">
      <h1>{{ t('library', 'Subjects') }}</h1>
      <a class="button primary" :href="urlFor()">{{ t('library', 'Show publications') }}</a>
    </header>
    <p v-if="legacy && !topic">{{ t('library', 'Subjects now appear under Discover. Use the curation archive to export your former genre assignments.') }}
      <a :href="archivesUrl">{{ t('library', 'Open curation archives') }}</a>
    </p>
    <div v-if="!topic && !merging && (scopeLabels.length || selected.length)" class="subject-tools">
      <strong>{{ t('library', 'Active filters') }}</strong>
      <span v-for="label in scopeLabels" :key="label">{{ label }}</span>
      <a :href="clearScopeUrl">{{ t('library', 'Clear filters') }}</a>
    </div>
    <DirectorySearchForm v-if="!topic" ref="searchInput" kind="subject" :label="t('library', 'Find a subject')" v-model:query="search" v-model:sort="sort" @search="searchTopics" />
    <p v-if="!topic && activeSearch" role="status">{{ t('library', 'Showing results for “{query}”.', { query: activeSearch }) }}</p>
    <button v-if="topic && mayEdit" type="button" :aria-expanded="editing" @click="toggleTopicEditor">
      {{ t('library', 'Manage {subject}', { subject: focusCaption || topic }, { escape: false }) }}
    </button>
    <div v-if="mayEdit && !topic" role="group" :aria-label="t('library', 'Manage broader topics')" class="subject-tools subject-management">
      <button v-if="!merging" type="button" :aria-expanded="editing" @click="editing = !editing">{{ t('library', 'Manage broader topics') }}</button>
      <a v-if="mayEdit && !merging" class="button secondary" :href="mappingsUrl">{{ t('library', 'Group spellings and translations') }}</a>
      <a v-if="mayEdit && !merging" class="button secondary" :href="catalogueUrl + '?curation=1&curationTab=jobs'">{{ t('library', 'Recent changes') }}</a>
      <button v-if="mayEdit" type="button" :aria-pressed="merging" @click="toggleMerging">{{ merging ? t('library', 'Cancel') : t('library', 'Select subjects to merge') }}</button>
    </div>
    <section v-if="offerSetup" class="subject-branch">
      <h2>{{ t('library', 'Your subjects are currently a flat list') }}</h2>
      <p>{{ t('library', 'Link a subject to a broader topic to start browsing by branch.') }}</p>
      <div class="subject-tools">
        <button type="button" @click="startSetup(false)">{{ t('library', 'Add a broader topic') }}</button>
        <button type="button" @click="startSetup(true)">{{ t('library', 'Review a subject draft') }}</button>
      </div>
    </section>
    <form v-if="editing && mayEdit && !merging" class="subject-tools" @submit.prevent="editRelationship(topic || child)">
      <label v-if="!topic">{{ t('library', 'Narrower subject') }} <input ref="childInput" v-model="child" required maxlength="255"></label>
      <label>{{ t('library', 'Broader subject') }} <input v-model="parent" maxlength="255"></label>
      <label v-if="!parent">{{ t('library','Display name (optional)') }} <input v-model="caption" maxlength="255"></label>
      <button type="submit" :disabled="saving">{{ parent ? t('library', 'Add relationship') : t('library','Save topic') }}</button>
    </form>
    <SubjectDraft ref="draftForm" v-if="!topic && mayEdit && editing && !merging" :request-token="requestToken" @changed="refresh()" />
    <p v-if="editError" role="alert">{{ editError }}</p>
    <div v-if="merging" class="subject-tools" :aria-label="t('library', 'Selected subjects')">
      <p>{{ t('library', 'Select two to eight recorded subjects. The merge covers all your shelves.') }}</p>
      <button v-for="label in mergeLabels" :key="label" type="button" :aria-label="t('library', 'Remove subject {subject}', { subject: label })" @click="toggleMergeLabel(label)">{{ label }} <span aria-hidden="true">×</span></button>
      <button v-if="mergeLabels.length >= 2" type="button" class="primary" @click="emit('merge-subjects', [...mergeLabels])">{{ t('library', 'Merge subjects') }}</button>
    </div>
    <div v-if="!topic && !merging && selected.length" class="subject-tools" :aria-label="t('library', 'Selected subjects')">
      <button v-for="label in selected" :key="label" type="button" :aria-label="t('library', 'Remove subject {subject}', { subject: label })" @click="toggle(label)">{{ label }} <span aria-hidden="true">×</span></button>
    </div>
    <section v-if="!merging && (parents.length || visibleBranch.length || trail.length > 1 || branchPage > 1 || nextBranch)" class="subject-branch">
      <header v-if="!topic"><h2 ref="branchHeading" tabindex="-1">{{ t('library', 'Top-level subjects') }}</h2></header>
      <nav v-if="trail.length > 1" :aria-label="t('library','Subject path')">
        <button v-for="label in trail.slice(0,-1)" :key="label" type="button" @click="inspect(label,'',true)">{{ label }}</button>
      </nav>
      <div v-if="parents.length" class="subject-tools">
        <strong>{{ t('library', 'Broader subjects') }}</strong>
        <span v-for="label in parents" :key="label" class="subject-tools">
          <button type="button" @click="inspect(label)">{{ label }}</button>
          <button v-if="editing && mayEdit" type="button" :disabled="saving" :aria-label="t('library', 'Remove broader subject {subject}', { subject: label })" @click="editRelationship(topic, label, true)">×</button>
        </span>
      </div>
      <button v-if="nextParents" type="button" :disabled="loading" @click="load({ more: 'parents' })">{{ t('library','More broader subjects') }}</button>
      <ul v-if="visibleBranch.length" class="subject-list directory-rows" :aria-label="topic ? t('library', 'Narrower subjects') : t('library', 'Top-level subjects')">
        <SubjectDirectoryRow v-for="row in visibleBranch" :key="row.label" branch :row="row" :group-href="urlFor(selected, { subjects: '1', topic: row.label, topicId: row.id })" :href="subjectResultsUrl(row.label)"
          :checked="hasSubject(selected, row.label)" :selection-full="selected.length >= 8" :may-edit="mayEdit && !topic"
          :show-filter="!topic && !visibleRows.some(entry => entry.label === row.label)" @inspect="inspect(row.label, row.id)"
          @toggle="toggle(row.label)" @edit="edit(row, $event)" />
      </ul>
      <DirectoryPagination v-if="hasNextBranch || branchPage > 1" :page="branchPage" :has-next="hasNextBranch" :disabled="loading"
        :label="topic ? t('library', 'Narrower subjects') : t('library', 'Top-level subjects')" @change="turn('branches', $event)" />
    </section>
    <h2 v-if="!topic && !merging && selected.length">{{ t('library', 'Subjects in these results') }}</h2>
    <p v-if="loading" role="status">{{ t('library', 'Loading subjects…') }}</p>
    <p v-if="error" role="alert">{{ error }} <button type="button" @click="load(lastRequest)">{{ t('library', 'Retry') }}</button></p>
    <p v-if="shared && (nextCursor || nextRelations !== null)" class="library-muted">{{ t('library', 'Counts include the publications checked so far. Continue to count more of this shared catalogue.') }}</p>
    <p v-if="!topic && !rows.length && !branch.length && !loading && !error">{{ t('library', 'No matching subjects.') }}</p>
    <ul v-if="!topic" class="subject-list directory-rows">
      <SubjectDirectoryRow v-for="row in visibleRows" :key="row.label" :row="row" :group-href="urlFor(selected, { subjects: '1', topic: row.label, topicId: row.id })" :href="subjectResultsUrl(row.label)"
        :merging="merging" :checked="hasSubject(merging ? mergeLabels : selected, row.label)"
        :selection-full="(merging ? mergeLabels : selected).length >= 8" :may-edit="mayEdit" show-filter
        @inspect="inspect(row.label)" @toggle="merging ? toggleMergeLabel(row.label) : toggle(row.label)" @edit="edit(row, $event)" />
    </ul>
    <DirectoryPagination v-if="loaded && !topic" :page="subjectPage" :has-next="hasNextSubjects"
      :disabled="loading" @change="turn('subjects', $event)" />
    <button v-if="shared && (nextCursor || nextRelations !== null)" type="button" :disabled="loading" @click="countMore">{{ t('library', 'Continue counting') }}</button>
    <nav v-if="!topic && !merging && sharedShelves.length && !scope.has('folder') && !scope.has('shelf')" class="subject-tools" :aria-label="t('library', 'Shared shelves')">
      <a v-for="shelf in sharedShelves" :key="shelf.grant" :href="urlFor([], { subjects: '1', share: shelf.grant })">{{ shelf.label }}</a>
    </nav>
  </section>
</template>

<style scoped>
header,.subject-tools { display: flex; align-items: end; gap: .75rem; flex-wrap: wrap; margin-block: .75rem; }
.subject-management { padding-block-start: .5rem; border-top: 1px solid var(--color-border); }
header { justify-content: space-between; align-items: baseline; }
label { display: grid; gap: .25rem; }
a { text-decoration: underline; }
.subject-branch { margin-block: 1rem; padding: .75rem; border: 1px solid var(--color-border); border-radius: var(--border-radius-large); }
</style>
