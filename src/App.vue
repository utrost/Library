<script setup>
import { useEditedFileSync } from './edited-file-sync.js'
import { useFolderScan } from './folder-scan.js'
import { fileSaveFeedback } from './file-save-feedback.js'
import { useCatalogueSelection } from './catalogue-selection.js'
import { createCatalogueNavigation, createDrawerFocusRestore, isCatalogueLinkActivation } from './catalogue-navigation.js'
const navigation = createCatalogueNavigation()
const drawerFocusRestore = createDrawerFocusRestore()
const { catalogue: catalogueRequest, sidebar: sidebarRequest } = navigation
import { useBrowsePosition } from './browse-position.js'
const browsePosition = useBrowsePosition()
import { confirmAction } from './confirm-action.js'
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { n, t as translate, getLanguage, getLocale } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { createCachedTranslator } from './cached-translator.js'
import { readCurationContext, withoutCuration } from './curation-context.js'
import { detailsReturnContext, detailsUrlWithReturn } from './details-return.js'
const t = createCachedTranslator(translate, () => `${getLanguage()}:${getLocale()}`)
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigationList from '@nextcloud/vue/components/NcAppNavigationList'
import NcAppSidebar from '@nextcloud/vue/components/NcAppSidebar'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcActionLink from '@nextcloud/vue/components/NcActionLink'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActionCaption from '@nextcloud/vue/components/NcActionCaption'
import NcActionSeparator from '@nextcloud/vue/components/NcActionSeparator'
import MetadataValuePicker from './components/MetadataValuePicker.vue'
import SearchExcerpt from './components/SearchExcerpt.vue'
import CatalogueActionScope from './components/CatalogueActionScope.vue'
import NcContent from '@nextcloud/vue/components/NcContent'
import MetadataBatchLookup from './components/MetadataBatchLookup.vue'
import QuickViewLookup from './components/QuickViewLookup.vue'
import SearchableCopyLink from './components/SearchableCopyLink.vue'
import OcrWorkbench from './components/OcrWorkbench.vue'
import OcrFilters from './components/OcrFilters.vue'
const ocrOpen = ref(false)
const shelfOcr = ref(false)
import FileMetadataSync from './components/FileMetadataSync.vue'
import CatalogueNamingRules from './components/CatalogueNamingRules.vue'
import FilingWorkbench from './components/FilingWorkbench.vue'
import FilingStatusLink from './components/FilingStatusLink.vue'
import { filingIsActive, useCatalogueFilingStatus } from './catalogue-filing-status.js'
import CurationWorkbench from './components/CurationWorkbench.vue'
import HomeDashboard from './components/HomeDashboard.vue'
import LibraryStatistics from './components/LibraryStatistics.vue'
const filingHistory = ref(new URLSearchParams(window.location.search).has('moves'))
const filingOpen = ref(filingHistory.value || new URLSearchParams(window.location.search).has('filing'))
const moveNotice = ref('')
function openMoves(job = '') {
  const url = new URL(location.href)
  url.searchParams.set('moves', '1')
  if (job) url.searchParams.set('filing', job)
  else url.searchParams.delete('filing')
  history.replaceState(history.state, '', url)
  filingHistory.value = true
  filingOpen.value = true
  moveNotice.value = ''
}
function closeOcr() {
  ocrOpen.value = false
  finishCatalogueAction()
  if (!isShelves.value) void submitFiltersAjax(null, { params: navigation.currentParams(), historyMode: 'none' })
}
const reviewedFiling = ref([])
function openReviewedFiling(rows) { reviewedFiling.value = rows; filingOpen.value = true }
function closeFiling(refresh) {
  if (filingHistory.value) {
    const url = new URL(location.href)
    url.searchParams.delete('moves')
    history.replaceState(history.state, '', url)
    filingHistory.value = false
    if (!curationOpen.value && !isShelves.value) refresh = true
    nextTick(() => document.getElementById('library-moves-navigation')?.focus())
  }
  reviewedFiling.value = []
  filingOpen.value = false
  finishCatalogueAction()
  if (refresh) void submitFiltersAjax(null, { params: navigation.currentParams(), historyMode: 'none' })
}
function filingQueued(count, job) {
  closeFiling(false)
  clearSelection()
  filingStatus.accepted(job)
  moveNotice.value = n('library', 'Queued %n book', 'Queued %n books', count)
}
const curationOpen = ref(new URLSearchParams(window.location.search).get('curation') === '1' && new URLSearchParams(window.location.search).get('metadataLookup') !== '1')
const bulkSubjectScope = ref(null)
const bulkSubjectChips = ref([])
function openSubjectCuration() {
  bulkSubjectScope.value = new URLSearchParams(actionScope.value.filters).toString()
  bulkSubjectChips.value = actionScope.value.chips
  curationOpen.value = true
}
function closeCuration() {
  bulkSubjectScope.value = null
  bulkSubjectChips.value = []
  const current = new URL(location.href)
  const destination = withoutCuration(current)
  if (catalogueState.surface === 'workbench' && current.searchParams.get('curation') === '1') {
    window.location.href = destination.href
    return
  }
  if (current.href !== destination.href) window.history.replaceState(window.history.state, '', destination)
  curationOpen.value = false
  finishCatalogueAction()
  if (batchLookupChanged) {
    batchLookupChanged = false
    invalidateCatalogueTotals()
    void submitFiltersAjax(null, { params: navigation.currentParams(), historyMode: 'none' })
  }
}
function returningToIncoming() { return new URLSearchParams(window.location.search).get('curation') === '1' }
function openIncomingLookup(ids) {
  const url = new URL(window.location.href); url.searchParams.set('metadataLookup', '1'); url.searchParams.delete('lookupJob')
  window.history.replaceState(window.history.state, '', url)
  finishCatalogueAction()
  replaceSelection(ids); curationOpen.value = false; batchLookupOpen.value = true
}
let batchLookupChanged = false
function closeBatchLookup() {
  batchLookupOpen.value = false; lookupShelf.value = ''; lookupShelfRoot.value = 0
  finishCatalogueAction()
  if (new URLSearchParams(window.location.search).get('curation') === '1') {
    clearSelection(); curationOpen.value = true
    if (batchLookupChanged) invalidateCatalogueTotals()
    batchLookupChanged = false
    return
  }
  if (catalogueState.surface === 'workbench') { window.location.reload(); return }
  if (!batchLookupChanged) return
  batchLookupChanged = false
  invalidateCatalogueTotals()
  if (isLists.value) return // Remounting the list reloads its books.
  if (isHome.value || isStatistics.value || isShelves.value) { window.location.reload(); return }
  void submitFiltersAjax(null, { params: new URLSearchParams(window.location.search), historyMode: 'none' })
}
function openShelfAction(action, shelf, trigger) {
  actionScope.value = { shelf: shelf.label || shelf.path, shelfRootId: shelf.rootId, ids: [], filters: { ocrRootId: shelf.rootId }, chips: [] }
  actionTrigger = trigger
  if (action === 'lookup') {
    lookupShelf.value = actionScope.value.shelf
    lookupShelfRoot.value = shelf.rootId
    batchLookupOpen.value = true
  } else {
    shelfOcr.value = true
    ocrOpen.value = true
  }
}
const lookupShelfRoot = ref(0)
const lookupShelf = ref(new URLSearchParams(location.search).get('lookupShelf') || '')
const batchLookupOpen = ref(new URLSearchParams(window.location.search).get('metadataLookup') === '1')
import ShelfTreeNode from './components/ShelfTreeNode.vue'
import NavigationIcon from './components/NavigationIcon.vue'
import CatalogueCover from './components/CatalogueCover.vue'
import CoverLightbox from './components/CoverLightbox.vue'
import PersonalLists from './components/PersonalLists.vue'
import Authors from './components/Authors.vue'
import Series from './components/Series.vue'
import Subjects from './components/Subjects.vue'
import { setSubjectFilters, subjectFilters } from './subject-filters.js'
import DuplicateSuggestions from './components/DuplicateSuggestions.vue'
import { useDuplicateSuggestions } from './duplicate-suggestions.js'
import PossibleDuplicates from './components/PossibleDuplicates.vue'
import PathInference from './components/PathInference.vue'
import LabelHelp from './components/LabelHelp.vue'
import AddToList from './components/AddToList.vue'
import FullDetails from './components/FullDetails.vue'
import DeleteBook from './components/DeleteBook.vue'
import DeletionNotice from './components/DeletionNotice.vue'
import { listRequest } from './personal-lists-api.js'

const props = defineProps({
  state: {
    type: Object,
    default: () => ({}),
  },
})

const defaultPublicationTypes = ['book', 'comic', 'magazine', 'journal', 'manual', 'catalogue', 'other']
const pageSizes = [25, 50, 100, 250, 500]
const reviewQueueDefinitions = Object.freeze([
  { key: 'scannerConflicts', value: '1', countKey: 'scanner-conflicts', label: 'Suggested updates' },
  { key: 'needsMetadata', value: '1', countKey: 'needs-metadata', label: 'Needs details' },
  { key: 'status', value: 'metadata_error', countKey: 'metadata-errors', label: 'File problems' },
  { key: 'coverReview', value: 'placeholder', countKey: 'placeholder-covers', label: 'Cover problems' },
  { key: 'unreviewedImports', value: '1', countKey: 'unreviewed-imports', label: 'Imported changes' },
  { key: 'markedForDeletion', value: '1', countKey: 'to-delete', label: 'To delete' },
])
const reviewFilterValues = Object.freeze({
  needsMetadata: '1', scannerConflicts: '1', status: 'metadata_error', coverReview: 'placeholder',
  noCreator: '1', noPublication: '1', noDate: '1', titleFromFilename: '1', weakMetadata: 'filename',
  noDescription: '1', unsupportedContainer: '1', unreviewedImports: '1', markedForDeletion: '1',
})
function isCanonicalReviewFilter(key, value) {
  return Object.prototype.hasOwnProperty.call(reviewFilterValues, key) && String(value ?? '').trim() === reviewFilterValues[key]
}
function normalizedReviewParams(input) {
  const params = new URLSearchParams(input)
  for (const reviewKey of Object.keys(reviewFilterValues)) {
    const matchingKeys = [...new Set([...params.keys()].filter((key) => key === reviewKey || key.startsWith(`${reviewKey}[`)))]
    const occurrences = matchingKeys.reduce((count, key) => count + params.getAll(key).length, 0)
    if (occurrences > 1 || matchingKeys.some((key) => key !== reviewKey)) {
      for (const key of matchingKeys) params.delete(key)
      continue
    }
    if (reviewKey !== 'status' && occurrences === 1 && !isCanonicalReviewFilter(reviewKey, params.get(reviewKey))) {
      params.delete(reviewKey)
    }
  }
  return params
}
function hasCanonicalReviewDestination(params) {
  return Object.keys(reviewFilterValues).some((key) => params.getAll(key).length === 1 && isCanonicalReviewFilter(key, params.get(key)))
}
function canonicalReviewFilters(filters) {
  return Object.fromEntries(Object.entries(filters || {}).filter(([key, value]) => key === 'status' || !Object.prototype.hasOwnProperty.call(reviewFilterValues, key) || isCanonicalReviewFilter(key, value)))
}
const catalogueViewModes = Object.freeze(['compact', 'list'])
function normalizeCatalogueView(value) {
  return catalogueViewModes.includes(value) ? value : 'compact'
}

const catalogueState = reactive({
  ...props.state,
  items: props.state.items || [],
  activeFilters: props.state.activeFilters || {},
  cataloguePagination: props.state.cataloguePagination || {},
})
const catalogueItems = reactive((catalogueState.items || []).map((item) => ({ ...item })))
const items = computed(() => catalogueItems)
const shelves = computed(() => catalogueState.shelves || [])
const formats = computed(() => catalogueState.formats || [])
const publicationTypes = computed(() => catalogueState.publicationTypes?.length ? catalogueState.publicationTypes : defaultPublicationTypes)
const publications = computed(() => catalogueState.publications || [])
const PUBLICATION_SUGGESTION_LIMIT = 20
const publicationSummaries = computed(() => catalogueState.publicationSummaries || [])
const publicationIssueContext = computed(() => catalogueState.publicationIssueContext || null)
const publicationYears = computed(() => catalogueState.publicationYears || [])
const creators = computed(() => catalogueState.creators || [])
const scanStatuses = computed(() => catalogueState.scanStatuses || [])
const workflowStatuses = Object.freeze([
  { value: 'to-read', label: 'To read' },
  { value: 'reading', label: 'Reading' },
  { value: 'paused', label: 'Paused' },
  { value: 'needs-action', label: 'Needs action' },
  { value: 'finished', label: 'Finished' },
  { value: 'reference', label: 'Reference' },
  { value: 'abandoned', label: 'Abandoned' },
  { value: 'not-set', label: 'Not set' },
])
const classifications = computed(() => catalogueState.classifications || [])
const pagination = computed(() => catalogueState.cataloguePagination || {
  page: 1,
  limit: 100,
  total: items.value.length,
  visible: items.value.length,
  from: items.value.length > 0 ? 1 : 0,
  to: items.value.length,
  previousUrl: '',
  nextUrl: '',
})
const activeFilters = reactive({
  q: catalogueState.activeFilters?.q || '',
  statistic: catalogueState.activeFilters?.statistic || '',
  searchScope: catalogueState.activeFilters?.searchScope || '',
  view: normalizeCatalogueView(catalogueState.activeFilters?.view),
  type: catalogueState.activeFilters?.type || '',
  publisher: catalogueState.activeFilters?.publisher || '',
  publication: catalogueState.activeFilters?.publication || '',
  year: catalogueState.activeFilters?.year || '',
  language: catalogueState.activeFilters?.language || '',
  creator: catalogueState.activeFilters?.creator || '',
  authorId: catalogueState.activeFilters?.authorId || '',
  seriesId: catalogueState.activeFilters?.seriesId || '',
  genreId: catalogueState.activeFilters?.genreId || '',
  format: catalogueState.activeFilters?.format || '',
  tag: catalogueState.activeFilters?.tag || '',
  shelf: catalogueState.activeFilters?.shelf || '',
  share: catalogueState.activeFilters?.share || '',
  sharedFolder: catalogueState.activeFilters?.sharedFolder || '',
  folder: catalogueState.activeFilters?.folder || '',
  status: catalogueState.activeFilters?.status || '',
  ocrQuality: catalogueState.activeFilters?.ocrQuality || '',
  ocrDispatch: catalogueState.activeFilters?.ocrDispatch || '',
  workflowStatus: catalogueState.activeFilters?.workflowStatus || '',
  subject: catalogueState.activeFilters?.subject || '',
  subjectFilters: catalogueState.activeFilters?.subjectFilters || '',
  classification: catalogueState.activeFilters?.classification || '',
  manuallyEdited: catalogueState.activeFilters?.manuallyEdited || '',
  scannerConflicts: catalogueState.activeFilters?.scannerConflicts || '',
  starred: catalogueState.activeFilters?.starred || '',
  recentlyOpened: catalogueState.activeFilters?.recentlyOpened || '',
  markedForDeletion: catalogueState.activeFilters?.markedForDeletion || '',
  needsMetadata: catalogueState.activeFilters?.needsMetadata || '',
  coverReview: catalogueState.activeFilters?.coverReview || '',
  noCreator: catalogueState.activeFilters?.noCreator || '',
  noPublication: catalogueState.activeFilters?.noPublication || '',
  noDate: catalogueState.activeFilters?.noDate || '',
  titleFromFilename: catalogueState.activeFilters?.titleFromFilename || '',
  noDescription: catalogueState.activeFilters?.noDescription || '',
  unsupportedContainer: catalogueState.activeFilters?.unsupportedContainer || '',
  weakMetadata: catalogueState.activeFilters?.weakMetadata || '',
  unreviewedImports: catalogueState.activeFilters?.unreviewedImports || '',
  sort: catalogueState.activeFilters?.sort || 'title',
})
for (const key of Object.keys(reviewFilterValues)) {
  if (key === 'status') continue
  if (!isCanonicalReviewFilter(key, activeFilters[key])) activeFilters[key] = ''
}
const suggestionStatus = reactive({publication: { loading: false, error: '' }, publisher: { loading: false, error: '' }, creator: { loading: false, error: '' }, folder: { loading: false, error: '' }, subject: { loading: false, error: '' }, classification: { loading: false, error: '' }, tag: { loading: false, error: '' }, year: { loading: false, error: '' }})
const publicationSearch = ref(activeFilters.publication)
const quickSearch = ref(activeFilters.q)
const quickScope = ref(activeFilters.searchScope)
const titleSuggestions = ref([])
const titleSuggestionIndex = ref(-1)
let titleSuggestionTimer, titleSuggestionRequest
watch(() => activeFilters.searchScope, (scope) => { quickScope.value = scope || '' })

function closeTitleSuggestions() {
  clearTimeout(titleSuggestionTimer)
  titleSuggestionRequest?.abort()
  titleSuggestionIndex.value = -1
  titleSuggestions.value = []
}

function titleSuggestionsUrl(params) {
  const url = new URL(catalogueEndpointUrl.value, window.location.origin)
  url.pathname += '/title-suggestions'
  url.search = params.toString()
  return url
}

function suggestTitles() {
  closeTitleSuggestions()
  const term = quickSearch.value.trim().replace(/^["“]/u, '')
  if (term.length < 2 || quickScope.value === 'author') return
  const request = new AbortController()
  titleSuggestionRequest = request
  titleSuggestionTimer = setTimeout(async () => {
    const params = catalogueTotalParams()
    params.set('titleSearch', term)
    try {
      const response = await fetch(titleSuggestionsUrl(params), { credentials: 'same-origin', signal: request.signal })
      if (response.ok) {
        const { titles } = await response.json()
        if (!request.signal.aborted) titleSuggestions.value = titles || []
      }
    } catch { /* The full catalogue search remains available. */ }
  }, 180)
}

function openTitleSuggestion(book) {
  closeTitleSuggestions()
  const href = detailsLink(book.url)
  if (isHome.value || isStatistics.value || isShelves.value || !openDetailsInCatalogue(href, true)) window.location.assign(href)
}

function titleSuggestionKey(event) {
  const count = titleSuggestions.value.length
  if (count === 0) return
  switch (event.key) {
    case 'Escape':
      event.preventDefault()
      event.stopPropagation()
      closeTitleSuggestions()
      break
    case 'ArrowDown':
    case 'ArrowUp':
      event.preventDefault()
      titleSuggestionIndex.value = titleSuggestionIndex.value < 0
        ? (event.key === 'ArrowDown' ? 0 : count - 1)
        : (titleSuggestionIndex.value + (event.key === 'ArrowDown' ? 1 : -1) + count) % count
      break
    case 'Enter':
      if (titleSuggestionIndex.value < 0) return
      event.preventDefault()
      openTitleSuggestion(titleSuggestions.value[titleSuggestionIndex.value])
      break
  }
}

const genreSelectedName = ref('')
watch(() => activeFilters.genreId, async id => {
  genreSelectedName.value = ''
  if (!id) return
  const params = new URLSearchParams(Object.entries(activeFilters).filter(([, value]) => value))
  params.set('selectedId', id)
  const endpoint = catalogueState.sharedCatalogue ? '/apps/library/catalogue/genre-suggestions' : '/apps/library/api/genres'
  try {
    const response = await fetch(`${generateUrl(endpoint)}?${params}`, { credentials: 'same-origin', cache: 'no-store' })
    if (!response.ok) return
    const data = await response.json()
    if (activeFilters.genreId === id) genreSelectedName.value = data.selectedGenre?.display_name || ''
  } catch { /* The legacy filter is still applied by its identifier. */ }
}, { immediate: true })
const publicationSearchFocused = ref(false)
const remotePublicationSuggestions = ref(null)
const publicationSuggestions = computed(() => {
  const query = publicationSearch.value.trim().toLocaleLowerCase()
  if (query.length < 3 || suggestionStatus.publication.loading || suggestionStatus.publication.error) return []
  const candidates = remotePublicationSuggestions.value || []
  return candidates.filter((publication) => query === '' || publication.toLocaleLowerCase().includes(query)).slice(0, PUBLICATION_SUGGESTION_LIMIT)
})
watch(() => activeFilters.publication, (publication) => { publicationSearch.value = publication || '' })
watch(() => activeFilters.q, (query) => { quickSearch.value = query || '' })
let publicationSuggestionTimer = null
let publicationSuggestionController = null
let publicationSuggestionGeneration = 0
watch(publicationSearch, (value) => {
  window.clearTimeout(publicationSuggestionTimer)
  publicationSuggestionController?.abort()
  publicationSuggestionController = null
  remotePublicationSuggestions.value = null
  const query = String(value || '').trim()
  const generation = ++publicationSuggestionGeneration
  suggestionStatus.publication.error = ''
  suggestionStatus.publication.loading = query.length >= 3
  if (query.length < 3) return
  publicationSuggestionTimer = window.setTimeout(() => { void fetchPublicationSuggestions(query, generation) }, 200)
})
const publisherSearch = ref(activeFilters.publisher)
const publisherSearchFocused = ref(false)
const remotePublisherSuggestions = ref(null)
const publisherSuggestions = computed(() => remotePublisherSuggestions.value || [])
watch(() => activeFilters.publisher, (publisher) => { publisherSearch.value = publisher || '' })
let publisherSuggestionTimer = null
let publisherSuggestionController = null
let publisherSuggestionGeneration = 0
watch(publisherSearch, (value) => {
  window.clearTimeout(publisherSuggestionTimer)
  publisherSuggestionController?.abort()
  publisherSuggestionController = null
  remotePublisherSuggestions.value = null
  const query = String(value || '').trim()
  const generation = ++publisherSuggestionGeneration
  suggestionStatus.publisher.error = ''
  suggestionStatus.publisher.loading = query.length >= 3
  if (query.length < 3) return
  publisherSuggestionTimer = window.setTimeout(() => { void fetchPublisherSuggestions(query, generation) }, 200)
})
const creatorSearch = ref(activeFilters.creator)
const creatorSearchFocused = ref(false)
const remoteCreatorSuggestions = ref(null)
const creatorSuggestions = computed(() => remoteCreatorSuggestions.value || [])
watch(() => activeFilters.creator, (creator) => { creatorSearch.value = creator || '' })
let creatorSuggestionTimer = null
let creatorSuggestionController = null
let creatorSuggestionGeneration = 0
watch(creatorSearch, (value) => {
  window.clearTimeout(creatorSuggestionTimer)
  creatorSuggestionController?.abort()
  creatorSuggestionController = null
  remoteCreatorSuggestions.value = null
  const query = String(value || '').trim()
  const generation = ++creatorSuggestionGeneration
  suggestionStatus.creator.error = ''
  suggestionStatus.creator.loading = query.length >= 3
  if (query.length < 3) return
  creatorSuggestionTimer = window.setTimeout(() => { void fetchCreatorSuggestions(query, generation) }, 200)
})
const folderSearch = ref(activeFilters.folder)
const folderSearchFocused = ref(false)
const remoteFolderSuggestions = ref(null)
const folderSuggestions = computed(() => remoteFolderSuggestions.value || [])
watch(() => activeFilters.folder, (folder) => { folderSearch.value = folder || '' })
let folderSuggestionTimer = null
let folderSuggestionController = null
let folderSuggestionGeneration = 0
watch(folderSearch, (value) => {
  window.clearTimeout(folderSuggestionTimer)
  folderSuggestionController?.abort()
  folderSuggestionController = null
  remoteFolderSuggestions.value = null
  const query = String(value || '').trim()
  const generation = ++folderSuggestionGeneration
  suggestionStatus.folder.error = ''
  suggestionStatus.folder.loading = query.length >= 3
  if (query.length < 3) return
  folderSuggestionTimer = window.setTimeout(() => { void fetchFolderSuggestions(query, generation) }, 200)
})
const subjectSearch = ref(activeFilters.subject)
const subjectSearchFocused = ref(false)
const remoteSubjectSuggestions = ref(null)
const subjectSuggestions = computed(() => remoteSubjectSuggestions.value || [])
watch(() => activeFilters.subject, (subject) => { subjectSearch.value = subject || '' })
let subjectSuggestionTimer = null
let subjectSuggestionController = null
let subjectSuggestionGeneration = 0
watch(subjectSearch, (value) => {
  window.clearTimeout(subjectSuggestionTimer)
  subjectSuggestionController?.abort()
  subjectSuggestionController = null
  remoteSubjectSuggestions.value = null
  const query = String(value || '').trim()
  const generation = ++subjectSuggestionGeneration
  suggestionStatus.subject.error = ''
  suggestionStatus.subject.loading = query.length >= 3
  if (query.length < 3) return
  subjectSuggestionTimer = window.setTimeout(() => { void fetchSubjectSuggestions(query, generation) }, 200)
})
const classificationSearch = ref(activeFilters.classification)
const classificationSearchFocused = ref(false)
const remoteClassificationSuggestions = ref(null)
const classificationSuggestions = computed(() => remoteClassificationSuggestions.value || [])
watch(() => activeFilters.classification, (classification) => { classificationSearch.value = classification || '' })
let classificationSuggestionTimer = null
let classificationSuggestionController = null
let classificationSuggestionGeneration = 0
watch(classificationSearch, (value) => {
  window.clearTimeout(classificationSuggestionTimer)
  classificationSuggestionController?.abort()
  classificationSuggestionController = null
  remoteClassificationSuggestions.value = null
  const query = String(value || '').trim()
  const generation = ++classificationSuggestionGeneration
  suggestionStatus.classification.error = ''
  suggestionStatus.classification.loading = query.length >= 3
  if (query.length < 3) return
  classificationSuggestionTimer = window.setTimeout(() => { void fetchClassificationSuggestions(query, generation) }, 200)
})
const tagSearch = ref(activeFilters.tag)
const tagSearchFocused = ref(false)
const remoteTagSuggestions = ref(null)
const tagSuggestions = computed(() => remoteTagSuggestions.value || [])
watch(() => activeFilters.tag, (tag) => { tagSearch.value = tag || '' })
let tagSuggestionTimer = null
let tagSuggestionController = null
let tagSuggestionGeneration = 0
watch(tagSearch, (value) => {
  window.clearTimeout(tagSuggestionTimer)
  tagSuggestionController?.abort()
  tagSuggestionController = null
  remoteTagSuggestions.value = null
  const query = String(value || '').trim()
  const generation = ++tagSuggestionGeneration
  suggestionStatus.tag.error = ''
  suggestionStatus.tag.loading = query.length >= 2
  if (query.length < 2) return
  tagSuggestionTimer = window.setTimeout(() => { void fetchTagSuggestions(query, generation) }, 200)
})
const yearSearch = ref(activeFilters.year)
const yearSearchFocused = ref(false)
const remoteYearSuggestions = ref(null)
const yearSuggestions = computed(() => remoteYearSuggestions.value || [])
watch(() => activeFilters.year, (year) => { yearSearch.value = year || '' })
let yearSuggestionTimer = null
let yearSuggestionController = null
let yearSuggestionGeneration = 0
watch(yearSearch, (value) => {
  window.clearTimeout(yearSuggestionTimer)
  yearSuggestionController?.abort()
  yearSuggestionController = null
  remoteYearSuggestions.value = null
  const query = String(value || '').trim()
  const generation = ++yearSuggestionGeneration
  suggestionStatus.year.error = ''
  suggestionStatus.year.loading = query.length >= 2
  if (query.length < 2) return
  yearSuggestionTimer = window.setTimeout(() => { void fetchYearSuggestions(query, generation) }, 200)
})
const activeFilterDefaults = Object.fromEntries(Object.keys(activeFilters).map((key) => [key, key === 'sort' ? 'title' : (key === 'view' ? 'compact' : '')]))
const libraryPathMarker = '/apps/library'
const markerIndex = window.location.pathname.indexOf(libraryPathMarker)
const webroot = markerIndex >= 0 ? window.location.pathname.slice(0, markerIndex) : ''
const navigationFallbacks = {
  catalogue: `${webroot}/apps/library/`,
  review: `${webroot}/apps/library/?scannerConflicts=1`,
  settings: `${webroot}/settings/user/library`,
}
function safeNavigationUrl(value, fallback) {
  if (typeof value !== 'string' || value === '') return fallback
  try {
    const requiredPrefix = webroot ? `${webroot}/` : '/'
    let decoded = value
    for (let depth = 0; depth < 5; depth += 1) {
      if (!decoded.startsWith('/') || decoded.startsWith('//') || /[\\\u0000-\u001f\u007f]/.test(decoded)) return fallback
      const parsed = new URL(decoded, window.location.origin)
      if (parsed.origin !== window.location.origin || !parsed.pathname.startsWith(requiredPrefix)) return fallback
      const encodedPath = decoded.split(/[?#]/, 1)[0]
      for (const encodedSegment of encodedPath.split('/')) {
        let segment = encodedSegment
        for (let segmentDepth = 0; segmentDepth < 5; segmentDepth += 1) {
          const nextSegment = decodeURIComponent(segment)
          if (/[\\/\u0000-\u001f\u007f]/.test(nextSegment) || nextSegment === '.' || nextSegment === '..') return fallback
          if (nextSegment === segment) break
          segment = nextSegment
          if (segmentDepth === 4) return fallback
        }
      }
      const next = decodeURI(decoded)
      if (next === decoded) return value
      decoded = next
    }
    return fallback
  } catch {
    return fallback
  }
}
const settingsUrl = computed(() => safeNavigationUrl(catalogueState.settingsUrl, navigationFallbacks.settings))
const catalogueRootUrl = computed(() => safeNavigationUrl(catalogueState.catalogueRootUrl, navigationFallbacks.catalogue))
function detailsLink(url) { return detailsUrlWithReturn(url, catalogueRootUrl.value, window.location.href) }
const homeUrl = computed(() => safeNavigationUrl(catalogueState.homeUrl, `${navigationFallbacks.catalogue}?home=1`))
const shelvesUrl = computed(() => safeNavigationUrl(catalogueState.shelvesUrl, `${navigationFallbacks.catalogue}?shelves=1`))
const reviewUrl = computed(() => safeNavigationUrl(catalogueState.reviewUrl || catalogueState.scannerConflictReviewUrl, navigationFallbacks.review))
const reviewActive = computed(() => Object.entries(reviewFilterValues).some(([key, value]) => activeFilters[key] === value))
const reviewCount = computed(() => reviewQueueDefinitions.reduce((total, queue) => total + Number(smartViewCounts.value[queue.countKey] || 0), 0))
const continueOnly = new URLSearchParams(location.search).get('continue') === '1'
const statisticsUrl = computed(() => `${catalogueRootUrl.value}?statistics=1`)
const isStatistics = computed(() => catalogueState.surface === 'statistics')
const isHome = computed(() => catalogueState.surface === 'home')
const isShelves = computed(() => catalogueState.surface === 'shelves')
const isDuplicates = computed(() => catalogueState.surface === 'duplicates')
const isInference = computed(() => catalogueState.surface === 'inference')
const isAuthors = computed(() => catalogueState.surface === 'authors')
const isSeries = computed(() => catalogueState.surface === 'series')
const isSubjects = computed(() => catalogueState.surface === 'subjects')
const subjectsNavigationUrl = computed(() => {
  const params = catalogueTotalParams()
  params.set('subjects', '1')
  return `${catalogueRootUrl.value}?${params}`
})

const isLists = computed(() => catalogueState.surface === 'lists')
const inlineBook = ref(null)
const fullDetails = ref(null)
let detailsVisit = null
const isDetails = computed(() => catalogueState.surface === 'details' || inlineBook.value !== null)
const detailsItemId = computed(() => inlineBook.value?.id ?? String(catalogueState.detailsId || ''))
const detailsShareGrant = computed(() => inlineBook.value?.grant ?? Number(catalogueState.detailsGrant || 0))
const listsUrl = computed(() => `${catalogueRootUrl.value}?lists=1`)
const addingToListId = Number(new URLSearchParams(window.location.search).get('addToList')) || null
const personalListNavigation = ref([])
const selectedBatchAction = ref('')
async function refreshPersonalListNavigation() {
  try { personalListNavigation.value = (await listRequest()).lists } catch { /* Lists page provides retry and errors. */ }
}
onMounted(refreshPersonalListNavigation)
const allPublicationsActive = computed(() => !isAuthors.value && !isSeries.value && !isSubjects.value && !isDuplicates.value && !isInference.value && !isLists.value && !isDetails.value && !isHome.value && !isStatistics.value && !isShelves.value && !reviewActive.value && !activeFilters.statistic && !activeFilters.starred && !activeFilters.genreId && activeFilters.recentlyOpened !== '1' && !activeFilters.shelf && !activeFilters.share)
const collectionsExpanded = ref(window.location.hash === '#library-collections')
function openCollectionsFromHash() { if (window.location.hash === '#library-collections') collectionsExpanded.value = true }
onMounted(() => window.addEventListener('hashchange', openCollectionsFromHash))
onBeforeUnmount(closeTitleSuggestions)
onBeforeUnmount(() => window.removeEventListener('hashchange', openCollectionsFromHash))
const catalogueNavigation = computed(() => [
  { key: 'home', name: t('library', 'Home'), href: homeUrl.value, active: isHome.value && !continueOnly },
  { key: 'all', name: t('library', 'All publications'), href: catalogueRootUrl.value, active: allPublicationsActive.value },
  { key: 'starred', name: t('library', 'Favorites'), href: `${catalogueRootUrl.value}?starred=1`, active: activeFilters.starred === '1' },
  { key: 'continue', name: t('library', 'Continue reading'), href: catalogueRootUrl.value + '?home=1&continue=1', active: isHome.value && continueOnly },
  { key: 'statistics', name: t('library', 'Statistics'), href: statisticsUrl.value, active: isStatistics.value || Boolean(activeFilters.statistic) },
  { key: 'shelves', name: t('library', 'Shelves'), href: shelvesUrl.value, active: isShelves.value || Boolean(activeFilters.shelf || activeFilters.share) },
  { key: 'collections', name: t('library', 'Collections'), href: `${catalogueRootUrl.value}#library-collections`, active: false },
])
const savedCollectionNavigation = computed(() => savedCollections.value.map((collection) => ({
  key: `collection-${collection.id}`,
  rawName: collection.name,
  id: collection.id,
  name: collection.countPending
    ? collection.name
    : `${collection.name} (${n('library', '%n item', '%n items', Number(collection.count || 0))})`,
  href: savedCollectionUrl(collection.filters),
  active: collectionMatchesActiveFilters(collection.filters),
})))
const requestToken = computed(() => catalogueState.requestToken || '')
const duplicateSuggestionsEnabled = computed(() => Boolean(catalogueState.duplicateSuggestions))
const duplicatePageSignature = computed(() => JSON.stringify(items.value.filter(item => !item.shared).map(item => [item.id, item.title, item.creators, item.publicationDate])))
const duplicatePageIds = computed(() => JSON.parse(duplicatePageSignature.value).map(item => Number(item[0])))
const { results: duplicateHints, status: duplicateHintStatus } = useDuplicateSuggestions(duplicatePageIds, duplicateSuggestionsEnabled, requestToken)

function recordOpenBeforeNavigate(item, event) {
  const recordOpenUrl = String(item?.recordOpenUrl || '')
  if (!recordOpenUrl || !requestToken.value) return
  const body = new URLSearchParams({ requesttoken: requestToken.value })
  try {
    if (navigator.sendBeacon) {
      const payload = new Blob([body.toString()], { type: 'application/x-www-form-urlencoded' })
      navigator.sendBeacon(recordOpenUrl, payload)
      return
    }
  } catch {}
  fetch(recordOpenUrl, {
    method: 'POST',
    headers: { 'Content-Type': 'application/x-www-form-urlencoded', requesttoken: requestToken.value },
    body,
    credentials: 'same-origin',
    keepalive: true,
  }).catch(() => {})
}
const metadataExportUrl = computed(() => catalogueState.metadataExportUrl || '')
const metadataSidecarManifestUrl = computed(() => catalogueState.metadataSidecarManifestUrl || '')
const metadataSidecarBundleUrl = computed(() => catalogueState.metadataSidecarBundleUrl || '')
const catalogueEndpointUrl = computed(() => catalogueState.catalogueEndpointUrl || '/apps/library/catalogue')
const shelfChildrenUrl = computed(() => catalogueState.shelfChildrenUrl || '/apps/library/shelves/children')
const publicationSuggestionsUrl = computed(() => catalogueState.publicationSuggestionsUrl || '/apps/library/catalogue/publication-suggestions')
const creatorSuggestionsUrl = computed(() => catalogueState.creatorSuggestionsUrl || '/apps/library/catalogue/creator-suggestions')
const publisherSuggestionsUrl = computed(() => catalogueState.publisherSuggestionsUrl || '/apps/library/catalogue/publisher-suggestions')
const subjectSuggestionsUrl = computed(() => catalogueState.subjectSuggestionsUrl || '/apps/library/catalogue/subject-suggestions')
const classificationSuggestionsUrl = computed(() => catalogueState.classificationSuggestionsUrl || '/apps/library/catalogue/classification-suggestions')
const tagSuggestionsUrl = computed(() => catalogueState.tagSuggestionsUrl || '/apps/library/catalogue/tag-suggestions')
const folderSuggestionsUrl = computed(() => catalogueState.folderSuggestionsUrl || '/apps/library/catalogue/folder-suggestions')
const yearSuggestionsUrl = computed(() => catalogueState.yearSuggestionsUrl || '/apps/library/catalogue/year-suggestions')
const itemSidebarUrlTemplate = computed(() => catalogueState.itemSidebarUrlTemplate || `${webroot}/apps/library/items/__ITEM_ID__/sidebar`)
const batchTagUrl = computed(() => catalogueState.batchTagUrl || '/apps/library/bulk/tags')
const batchTagRemoveUrl = computed(() => catalogueState.batchTagRemoveUrl || '/apps/library/bulk/tags/remove')
const batchMetadataResetUrl = computed(() => catalogueState.batchMetadataResetUrl || '/apps/library/bulk/items/reset-filtered-fields')
const batchMetadataEditPreviewUrl = computed(() => catalogueState.batchMetadataEditPreviewUrl || '/apps/library/bulk/items/edit-preview')
const batchCoverRefreshUrl = computed(() => catalogueState.batchCoverRefreshUrl || '/apps/library/bulk/covers/refresh')
const scannerConflictReviewUrl = computed(() => catalogueState.scannerConflictReviewUrl || '?scannerConflicts=1')
const metadataErrorsUrl = computed(() => catalogueState.metadataErrorsUrl || '/apps/library/health/metadata-errors')
const metadataErrorsTsvUrl = computed(() => catalogueState.metadataErrorsTsvUrl || '/apps/library/health/metadata-errors.tsv')
const coverProbeUrl = computed(() => catalogueState.coverProbeUrl || '/apps/library/health/covers/probe')
const importHealthSummaryUrl = computed(() => catalogueState.importHealthSummaryUrl || '/apps/library/health/import-summary')
const importHealthState = reactive({
  summary: catalogueState.importHealthSummary || {},
  loaded: Boolean(catalogueState.importHealthSummary && Object.keys(catalogueState.importHealthSummary).length > 0),
  loading: false,
  refreshing: false,
  error: '',
})
const importHealthSummary = computed(() => importHealthState.summary || {})
const importHealthGeneratedAt = computed(() => {
  const generatedAt = Number(importHealthSummary.value.generatedAt || 0)
  return generatedAt > 0 ? new Date(generatedAt * 1000).toLocaleString() : ''
})
const metadataErrorReview = computed(() => importHealthSummary.value.metadataErrorReview || { total: 0, byExtension: [], byError: [], examples: [], reviewUrl: '?status=metadata_error' })
const archiveMagicSummary = computed(() => importHealthSummary.value.archiveMagicSummary || { totalChecked: 0, mismatches: 0, byExtensionAndContainer: [], examples: [] })
const coverHealthSummary = computed(() => importHealthSummary.value.coverHealthSummary || { totalChecked: 0, byFormat: [], examples: [], note: '' })
const coverSupportMatrix = computed(() => importHealthSummary.value.coverSupportMatrix || coverHealthSummary.value.byFormat || [])
const environmentCapabilities = computed(() => importHealthSummary.value.environmentCapabilities || {})
const hasImportHealthFindings = computed(() => Number(metadataErrorReview.value.total || 0) > 0 || Number(archiveMagicSummary.value.mismatches || 0) > 0 || (coverHealthSummary.value.byFormat || []).some((row) => row.nextcloudPreview !== 'expected-ok' || row.libraryCoverRoute !== 'expected-ok'))
const isPublicationDiscoveryPage = computed(() => catalogueState.discoveryPage === 'publication')
function catalogueCoverUrl(url) {
  if (!url || !isPublicationDiscoveryPage.value) return url
  const cover = new URL(url, window.location.href)
  cover.searchParams.set('cachedOnly', '1')
  return cover.toString()
}

const isYearDiscoveryPage = computed(() => catalogueState.discoveryPage === 'year')
const isCreatorDiscoveryPage = computed(() => catalogueState.discoveryPage === 'creator')
const isDiscoveryPage = computed(() => isPublicationDiscoveryPage.value || isYearDiscoveryPage.value || isCreatorDiscoveryPage.value)
const discoveryTitle = computed(() => catalogueState.discoveryTitle || activeFilters.publication || activeFilters.year || activeFilters.creator || '')
const folderTrail = computed(() => catalogueState.folderTrail || [])
const activeShare = computed(() => catalogueState.activeShare || null)
const sharedFolderNode = computed(() => activeShare.value ? {
  ...activeShare.value, path: activeFilters.sharedFolder, label: folderTrail.value.at(-1)?.label || activeShare.value.label,
  url: folderTrail.value.at(-1)?.url || activeShare.value.url,
} : null)
const sharedShelves = computed(() => catalogueState.sharedShelves || [])
const hasSharedShelves = computed(() => Number(catalogueState.sharedShelfCount || 0) > 0)
const catalogueHeading = computed(() => isDiscoveryPage.value ? discoveryTitle.value
  : (activeShare.value ? folderTrail.value.at(-1)?.label || activeShare.value.label
    : folderTrail.value.length ? t('library', 'Folder') : t('library', 'All publications')))
function setShelfScope(event) {
  const value = event.target.value
  activeFilters.share = value.startsWith('share:') ? value.slice(6) : ''
  activeFilters.shelf = activeFilters.share ? '' : value
  activeFilters.sharedFolder = ''
  activeFilters.folder = ''
  const params = buildFilterParams(event.target.form)
  params.delete('folder')
  params.delete('sharedFolder')
  void submitFiltersAjax(null, { params, historyMode: 'push' })
}
const discoveryKindLabel = computed(() => isCreatorDiscoveryPage.value ? t('library', 'Author') : (isYearDiscoveryPage.value ? t('library', 'Publication year') : t('library', 'Publication / periodical')))
const rootCount = computed(() => Number(catalogueState.rootCount || 0))
const enabledRootCount = computed(() => Number(catalogueState.enabledRootCount || 0))
const hasNoConfiguredRoots = computed(() => rootCount.value === 0 && !hasSharedShelves.value)
const hasNoEnabledRoots = computed(() => rootCount.value > 0 && enabledRootCount.value === 0 && !hasSharedShelves.value)
const canManageCatalogue = computed(() => !activeFilters.share && (!hasSharedShelves.value || enabledRootCount.value > 0 || items.value.some(item => !item.shared)))
const hasActiveFilters = computed(() => activeFilterChips.value.length > 0)
const mobileFilterPanelOpen = ref(false)
const catalogueHeadingElement = ref(null)
function isDefaultCatalogueSort(sort, query = activeFilters.q) {
  return sort === (query ? 'relevance' : 'title')
}
const searchMatchLabels = {
  subtitle: t('library', 'Matched in subtitle'),
  author: t('library', 'Matched in author'),
  title_author: t('library', 'Matched in title and author'),
  description: t('library', 'Matched in description'),
  subject: t('library', 'Matched in subject'),
  classification: t('library', 'Matched in classification'),
  publisher: t('library', 'Matched in publisher'),
  series: t('library', 'Matched in series'),
  filename: t('library', 'Matched in filename'),
  folder: t('library', 'Matched in folder'),
  metadata: t('library', 'Matched in catalogue metadata'),
}
const filterLabels = {
  q: 'Search',
  searchScope: 'Search in',
  sort: 'Sort',
  view: 'View mode',
  type: 'Type',
  publisher: 'Publisher',
  publication: 'Publication / periodical',
  year: 'Publication year',
  language: 'Language',
  statistic: 'Statistics selection',
  creator: 'Author',
  authorId: 'Author ID',
  seriesId: 'Series ID',
  genreId: 'Legacy genre',
  format: 'Format',
  tag: 'Nextcloud tag',
  shelf: 'Shelf',
  folder: 'Folder',
  status: 'Scan status',
  ocrQuality: 'OCR status', ocrDispatch: 'FineReader batch',
  workflowStatus: 'Reading status',
  subject: 'Subject',
  classification: 'Classification',
  manuallyEdited: 'Manually edited',
  scannerConflicts: 'Suggested updates',
  starred: 'Favorites',
  recentlyOpened: 'Recently opened',
  needsMetadata: 'Needs details',
  coverReview: 'Cover review',
  noCreator: 'No creator',
  noPublication: 'No publication/series',
  noDate: 'Missing date',
  titleFromFilename: 'Filename-derived title',
  noDescription: 'No description',
  unsupportedContainer: 'Unsupported archive/container',
  weakMetadata: 'Filename-derived metadata',
  unreviewedImports: 'Unreviewed imports',
  markedForDeletion: 'To delete',
}
const chipBooleanValues = {
  manuallyEdited: '1',
  scannerConflicts: '1',
  starred: '1',
  recentlyOpened: '1',
  needsMetadata: '1',
  noCreator: '1',
  noPublication: '1',
  noDate: '1',
  titleFromFilename: '1',
  noDescription: '1',
  unsupportedContainer: '1',
  unreviewedImports: '1',
  markedForDeletion: '1',
  weakMetadata: 'filename',
  coverReview: 'placeholder',
}
const chipValueLabels = {
  searchScope: { title: 'Title', author: 'Author', title_description: 'Title / description' },
  sort: {
    title: 'Title',
    relevance: 'Relevance',
    recent: 'Date added',
    publicationDate: 'Publication date',
    publication: 'Series',
    lastOpened: 'Recently opened',
    format: 'Format',
    workflowStatus: 'Reading status',
  },
  ocrQuality: { unchecked:'Unchecked', needs_ocr:'Needs OCR', needs_review:'Needs review', looks_usable:'Looks usable' },
  ocrDispatch: { sent:'Sent and awaiting review', unsent:'Not awaiting review' },
  view: {
    compact: 'Covers',
    list: 'List',
  },
  status: {
    indexed: 'Indexed',
    metadata_error: 'Metadata error',
    missing: 'Missing',
  },
  workflowStatus: {
    'to-read': 'To read',
    reading: 'Reading',
    finished: 'Finished',
    reference: 'Reference',
    paused: 'Paused',
    abandoned: 'Abandoned',
    'needs-action': 'Needs action',
    'not-set': 'Not set',
  },
}
const batchMetadataApplyMessage = computed(() => {
  if (typeof window === 'undefined') return ''
  const params = new URLSearchParams(window.location.search)
  if (params.get('batchMetadataApplyResult') !== '1') return ''
  const field = params.get('batchMetadataField') || 'field'
  const applied = params.get('batchMetadataApplied') || '0'
  const unchanged = params.get('batchMetadataUnchanged') || '0'
  const skipped = params.get('batchMetadataSkipped') || '0'
  return t('library', 'Batch metadata apply updated {applied} {field} values; {unchanged} already matched, {skipped} skipped.', { applied, field, unchanged, skipped })
})
const batchLimitErrorMessage = computed(() => {
  if (typeof window === 'undefined') return ''
  return new URLSearchParams(window.location.search).get('batchLimitError') === '1'
    ? t('library', 'This batch matches more than 5,000 items. Narrow the selection and try again.')
    : ''
})
const batchSelectionErrorMessage = computed(() => {
  if (typeof window === 'undefined') return ''
  return new URLSearchParams(window.location.search).get('batchSelectionError') === '1'
    ? t('library', 'The selected items were invalid. Select items in the catalogue and try again.')
    : ''
})

const savedCollections = computed(() => catalogueState.savedCollections || [])
const savedCollectionSaveUrl = computed(() => catalogueState.savedCollectionSaveUrl || '/apps/library/collections')
const savedCollectionDeleteBaseUrl = computed(() => catalogueState.savedCollectionDeleteBaseUrl || '/apps/library/collections/__COLLECTION_ID__/delete')
const viewModes = catalogueViewModes
const viewMode = computed(() => viewModes.includes(activeFilters.view) ? activeFilters.view : 'compact')
const coverGalleryClasses = computed(() => ({
  ['library-cover-' + 'gallery--compact']: viewMode.value === 'compact',
}))

function shortenChipPath(value) {
  const path = String(value || '').trim()
  if (path.length <= 32) return path
  const parts = path.split('/').filter(Boolean)
  return parts.length > 0 ? `…/${parts.at(-1)}` : path
}

function chipDisplayValue(key, rawValue) {
  const value = String(rawValue || '').trim()
  if (value === '') return ''
  if (key === 'statistic' || chipBooleanValues[key] === value) return ''
  if (key === 'format') return value.toUpperCase()
  if (key === 'genreId') return genreSelectedName.value || value
  if (key === 'folder') return shortenChipPath(value)
  const mapped = chipValueLabels[key]?.[value]
  return mapped ? t('library', mapped) : value
}

function activeFilterChipFor(key, label) {
  const rawValue = String(activeFilters[key] || '').trim()
  const displayValue = chipDisplayValue(key, rawValue)
  const translatedLabel = t('library', label)
  return {
    key,
    label: translatedLabel,
    value: rawValue,
    displayValue,
    title: displayValue ? `${translatedLabel}: ${rawValue}` : translatedLabel,
  }
}

const activeFilterChips = computed(() => [...Object.entries(filterLabels)
  .map(([key, label]) => activeFilterChipFor(key, label))
  .filter((chip) => chip.value !== ''
    && !(chip.key === 'sort' && isDefaultCatalogueSort(chip.value))
    && !(chip.key === 'view' && chip.value === 'compact')),
  ...subjectFilters(activeFilters.subjectFilters).map(label => ({
    key: 'subjectFilters:' + label, label: t('library', 'Subject'), value: label, displayValue: label, title: label,
  })),
])
const resettableFilterChips = computed(() => activeFilterChips.value
  .filter((chip) => !['sort', 'view'].includes(chip.key)))
const activeFilterCount = computed(() => activeFilterChips.value.length)
const filterGroups = Object.freeze([
  { key: 'content', label: 'Content', keys: ['q', 'searchScope', 'type', 'publisher', 'publication', 'year', 'language', 'creator', 'authorId', 'seriesId', 'genreId', 'format', 'subject', 'subjectFilters', 'classification', 'tag'] },
  { key: 'location', label: 'Location', keys: ['shelf', 'folder'] },
  { key: 'review', label: 'Review', keys: ['manuallyEdited', 'ocrQuality', 'ocrDispatch', 'scannerConflicts', 'needsMetadata', 'coverReview', 'noCreator', 'noPublication', 'noDate', 'titleFromFilename', 'noDescription', 'unsupportedContainer', 'weakMetadata', 'unreviewedImports', 'markedForDeletion', 'status'] },
  { key: 'personal', label: 'Personal / display', keys: ['starred', 'recentlyOpened', 'workflowStatus'] },
])
function activeGroupChips(group) {
  const keys = new Set(group.keys)
  return resettableFilterChips.value.filter((chip) => keys.has(chip.key) || (keys.has('subjectFilters') && chip.key.startsWith('subjectFilters:')))
}
const activeFilterGroups = computed(() => filterGroups.map((group) => ({ ...group, chips: activeGroupChips(group) })))
const activeFilterCalloutUrl = computed(() => {
  const params = new URLSearchParams()
  for (const chip of resettableFilterChips.value) {
    if (!chip.key.startsWith('subjectFilters:')) params.set(chip.key, chip.value)
  }
  if (activeFilters.subjectFilters) params.set('subjectFilters', activeFilters.subjectFilters)
  const query = params.toString()
  return `${catalogueRootUrl.value}${query ? `?${query}` : ''}`
})
const firstResettableFilterChip = computed(() => resettableFilterChips.value[0] || null)
const hasPendingQuickSearch = computed(() => quickSearch.value.trim() !== String(activeFilters.q || '').trim())
const hasClearableSearch = computed(() => String(activeFilters.q || '').trim() !== '' || hasPendingQuickSearch.value)
const broadenedQuery = computed(() => {
  const match = activeFilters.q.trim().match(/^(?:"([^"]+)"|“([^”]+)”)$/u)
  return (match?.[1] ?? match?.[2] ?? (['title', 'author'].includes(activeFilters.searchScope) ? activeFilters.q : '')).trim()
})
function pendingDraftValue(key) {
  const draftMap = {
    q: quickSearch,
    publisher: publisherSearch,
    publication: publicationSearch,
    creator: creatorSearch,
    subject: subjectSearch,
    year: yearSearch,
    folder: folderSearch,
    classification: classificationSearch,
    tag: tagSearch,
  }
  return (draftMap[key]?.value ?? '').trim() !== String(activeFilters[key] || '').trim()
}
function pendingDraftText(key) {
  if (!pendingDraftValue(key)) return ''
  if (key === 'q') return t('library', 'Not applied yet — press Enter or Apply.')
  return t('library', 'Press Enter or Apply to use this value.')
}
function pendingApplyClass(key) {
  return { 'library-filter-apply--pending': pendingDraftValue(key) }
}
const mobileFilterSummaryLabel = computed(() => activeFilterCount.value > 0
  ? t('library', 'Filters ({count})', { count: activeFilterCount.value })
  : t('library', 'Filters'))
const mobileFilterAriaLabel = computed(() => activeFilterCount.value > 0
  ? t('library', 'Open filters panel; {count} active filters', { count: activeFilterCount.value })
  : t('library', 'Open filters panel'))
const mobileFilterResultLabel = computed(() => pagination.value.total === null
  ? t('library', 'Show results')
  : n('library', 'Show %n item', 'Show %n items', Number(pagination.value.total || 0)))

function handleMobileFilterToggle(event) {
  mobileFilterPanelOpen.value = event.currentTarget?.open === true
  if (!mobileFilterPanelOpen.value) return
  nextTick(() => {
    const form = document.querySelector('.library-mobile-filter-form')
    // A fast pointer/keyboard interaction may already have chosen another field.
    if (form && !form.contains(document.activeElement)) form.querySelector('select')?.focus()
  })
}

const sidebarVisibleFilterKeys = new Set([
  'q', 'searchScope', 'sort', 'view', 'type', 'publisher', 'publication', 'year', 'language', 'creator', 'tag', 'format', 'shelf', 'folder',
  'status', 'ocrQuality', 'ocrDispatch', 'workflowStatus', 'subject', 'classification', 'manuallyEdited', 'scannerConflicts',
])
const sidebarHiddenFilters = computed(() => Object.entries(canonicalReviewFilters(activeFilters))
  .filter(([key, value]) => !sidebarVisibleFilterKeys.has(key) && String(value || '').trim() !== '')
  .map(([key, value]) => ({ key, value })))
const quickHiddenFilters = computed(() => Object.entries(activeFilters)
  .filter(([key, value]) => !['q', 'sort', 'starred', 'workflowStatus'].includes(key) && String(value || '').trim() !== '')
  .map(([key, value]) => ({ key, value })))
const batchHiddenFilters = computed(() => Object.entries(canonicalReviewFilters(activeFilters))
  .filter(([_key, value]) => String(value || '').trim() !== '')
  .map(([key, value]) => ({ key, value })))
const reviewHiddenFilters = computed(() => batchHiddenFilters.value.filter(({ key, value }) => key !== 'q' && !(key === 'sort' && isDefaultCatalogueSort(value))))
const savedReading = computed(() => homeRows.value.continueReading.filter(book => book.readingActivity))
const recentReading = computed(() => (homeRows.value.recentlyOpened || homeRows.value.continueReading).filter(book => !savedReading.value.some(saved => saved.id === book.id)).slice(0, 12))
const homeRows = computed(() => catalogueState.homeRows || { continueReading: [], recentlyAdded: [] })
const homeShelves = computed(() => catalogueState.homeShelves || [])
const shelfSummaries = computed(() => catalogueState.shelfSummaries || [])
const shelfTree = computed(() => catalogueState.shelfTree || [])
const needsAttention = computed(() => catalogueState.needsAttention || { count: 0, url: `${catalogueRootUrl.value}?needsMetadata=1` })
const requestedSyncRun = new URLSearchParams(location.search).get('fileSyncRun') || ''
const syncQuery = new URLSearchParams(location.search)
const syncFocusItem = ref(Number(syncQuery.get('fileSyncItem')) || 0)
const syncFocusFormat = ref(syncQuery.get('fileSyncFormat') || '')
const initialSyncRun = ref(/^[0-9a-f]{32}$/.test(requestedSyncRun) ? requestedSyncRun : '')
const syncOpen = ref(Boolean(initialSyncRun.value)), syncNamingRun = ref('')
function closeFileSync() {
  syncOpen.value = false
  if (!namingRulesOpen.value) finishCatalogueAction()
  if (initialSyncRun.value) {
    initialSyncRun.value = ''
    const url = new URL(location.href)
    syncFocusItem.value = 0
    syncFocusFormat.value = ''
    for (const key of ['fileSyncRun','fileSyncItem','fileSyncFormat']) url.searchParams.delete(key)
    window.history.replaceState(window.history.state, '', url)
  }
}
function showSyncRun(id) {
  initialSyncRun.value = id
  syncNamingRun.value = ''
  syncOpen.value = true
}
function openFileSync(id='') { syncNamingRun.value=id; syncOpen.value=true }
const namingRulesOpen = ref(false)
function closeNamingRules() {
  namingRulesOpen.value = false
  if (!syncOpen.value) finishCatalogueAction()
  submitFiltersAjax(null, {
    params: navigation.currentParams(),
    historyMode: 'none',
  })
}
const { selectedItemIds, isSelected, selectedEntries, visibleSelectedCount, toggleItemSelection, removeItemSelection,
  clearSelection, selectVisibleItems, removeDeleted, replaceSelection, appendSelectedItemIds } = useCatalogueSelection(items)
function deletionTarget(id, title) {
  return { id: Number(id), title, url: generateUrl('/apps/library/items/{id}/deletion', { id }) }
}
const filingStatusUrl = computed(() => catalogueState.filingItemStatusUrl || '')
const filingVisibility = computed(() => catalogueState.surface === 'index' && canManageCatalogue.value
  && !filingOpen.value && !curationOpen.value && !batchLookupOpen.value && !syncOpen.value && !namingRulesOpen.value && !ocrOpen.value)
const visibleFilingIds = computed(() => filingVisibility.value ? items.value.filter(item => !item.shared).map(item => Number(item.id)) : [])
const filingStatus = useCatalogueFilingStatus(filingStatusUrl, requestToken, visibleFilingIds, refreshAfterFiling)
const filingStatuses = filingStatus.statuses
const filingSelectionIds = computed(() => selectedItemIds.value.filter(id => !filingIsActive(filingStatuses.value[id])))
async function refreshAfterFiling() {
  if (!filingVisibility.value || catalogueRequestState.loading) return false
  invalidateCatalogueTotals()
  const params = new URLSearchParams(navigation.currentParams())
  const page = Number(pagination.value.page) || 1
  const refreshed = await submitFiltersAjax(null, { params, historyMode: 'none' })
  if (!refreshed || !catalogueRequest.isCurrent(refreshed)) return false
  if (!items.value.length && page > 1) {
    params.set('page', String(page - 1))
    await submitFiltersAjax(null, { params, historyMode: 'replace' })
  }
  return true
}
const canManageSelection = computed(() => canManageCatalogue.value && !selectedEntries.value.some(entry => entry.shared))
const actionsLabel = computed(() => selectedItemIds.value.length
  ? t('library', 'Selection actions') : t('library', 'Result actions'))
const actionScope = ref(null)
const actionIds = computed(() => actionScope.value?.ids ?? selectedItemIds.value)
const actionFilters = computed(() => actionScope.value?.filters ?? catalogueState.activeFilters)
const catalogueActions = ref(null)
const addToListTrigger = ref(null)
const addToListOpen = ref(false)
const deletePreview = ref(null)
let actionTrigger
function menuTrigger() {
  return catalogueActions.value?.$el?.querySelector('button[aria-haspopup]') || catalogueActions.value?.$el?.querySelector('button')
}
function finishCatalogueAction() {
  if (!actionScope.value) return
  const trigger = actionTrigger
  const shelfRoot = actionScope.value.shelfRootId
  actionTrigger = null
  actionScope.value = null
  nextTick(() => {
    const shelfTrigger = shelfRoot && document.querySelector('.library-shelf-tools[data-shelf-root-id="' + shelfRoot + '"] button[aria-haspopup]')
    const target = trigger?.isConnected ? trigger : shelfTrigger || menuTrigger()
    target?.focus()
  })
}
function closeAddToList() {
  addToListOpen.value = false
  addToListTrigger.value?.focus()
}
function clearCatalogueSelection() {
  clearSelection()
  nextTick(() => (menuTrigger() || topPagination.value)?.focus())
}
function keepEditableSelection() {
  for (const entry of selectedEntries.value) if (entry.shared) removeItemSelection(entry.id)
  nextTick(() => (menuTrigger() || addToListTrigger.value)?.focus())
}
const showCatalogueActions = computed(() => canManageSelection.value && !hasNoEnabledRoots.value && !hasNoConfiguredRoots.value
  && Boolean(items.value.length || selectedItemIds.value.length))
function switchBatchAction(action) {
  selectedBatchAction.value = action
  if (action) nextTick(() => document.getElementById('library-selection-action-heading')?.focus())
  else nextTick(() => menuTrigger()?.focus())
}
function startCatalogueAction(action) {
  if (!showCatalogueActions.value || catalogueRequestState.loading) return
  const ids = [...(action === 'filing' ? filingSelectionIds.value : selectedItemIds.value)]
  if (action === 'filing' && selectedItemIds.value.length && !ids.length) return
  if (['tag', 'untag', 'edit', 'covers', 'reset', 'sync-edits'].includes(action)) {
    switchBatchAction(action)
    return
  }
  selectedBatchAction.value = ''
  if (action === 'delete') {
    void deletePreview.value?.preview()
    return
  }
  actionTrigger = menuTrigger()
  const filters = Object.fromEntries(Object.entries(catalogueState.activeFilters || {}).filter(([, value]) => value != null && value !== ''))
  actionScope.value = {
    ids,
    filters: ids.length ? {} : filters,
    chips: [...resettableFilterChips.value],
    count: pagination.value.totalPending ? null : pagination.value.total,
  }
  switch (action) {
    case 'lookup': batchLookupOpen.value = true; break
    case 'organise': curationOpen.value = true; break
    case 'subjects': openSubjectCuration(); break
    case 'sync': openFileSync(); break
    case 'ocr': shelfOcr.value = false; ocrOpen.value = true; break
    case 'naming': namingRulesOpen.value = true; break
    case 'filing': moveNotice.value = ''; filingOpen.value = true; break
  }
}
async function confirmEditedSync() {
  if (!showCatalogueActions.value || catalogueRequestState.loading) return
  const ids = selectedItemIds.value.map(Number)
  const selection = ids.length ? { ids } : { filters: { ...catalogueState.activeFilters } }
  if (await confirmAction(t('library', 'Write previously edited metadata to the supported files in this scope? Library keeps a recovery copy of changed files.'), t('library', 'Sync edited metadata to files'))) {
    switchBatchAction('')
    await startEditedSync(requestToken, selection)
  }
}
watch(() => selectedItemIds.value.join(','), () => {
  selectedBatchAction.value = ''
  if (!selectedItemIds.value.length) addToListOpen.value = false
})
const scanFolderPath = computed(() => {
  const path = catalogueState.activeFilters?.folder
  return canManageCatalogue.value && path && path !== '/' ? path : ''
})
const scanFolderState = useFolderScan(scanFolderPath, requestToken, () => {
  invalidateCatalogueTotals()
  const params = navigation.currentParams()
  params.delete('page')
  params.delete('cursor')
  void submitFiltersAjax(null, { params, historyMode: 'replace' })
})
const { job: folderScanJob, active: folderScanActive, error: folderScanError } = scanFolderState
const missingFolderResults = computed(() => scanFolderPath.value && catalogueState.activeFilters?.status === 'missing' && items.value.length > 0)
const { busy: editedSyncBusy, error: editedSyncError, start: startEditedSync } = useEditedFileSync(showSyncRun)
const folderMissingUrl = computed(() => {
  const url = new URL(catalogueRootUrl.value, window.location.href)
  url.searchParams.set('folder', scanFolderPath.value)
  url.searchParams.set('status', 'missing')
  return url.href
})
const selectedDeletionTargets = computed(() => selectedEntries.value.map(({ id, title }) => deletionTarget(id, title)))
function refreshAfterDeletion(ids) {
  const params = navigation.currentParams()
  const deleted = removeDeleted(ids, pagination.value, params)
  if (deleted.has(Number(selectedDrawerItem.value?.id))) closeDetailsDrawer({ historyMode: 'replace', restoreFocus: false })
  for (let i = catalogueItems.length - 1; i >= 0; i--) {
    if (deleted.has(Number(catalogueItems[i].id))) catalogueItems.splice(i, 1)
  }
  catalogueTotalController?.abort()
  invalidateCatalogueTotals()
  void submitFiltersAjax(null, { params, historyMode: 'replace' })
}
const topPagination = ref(null)

async function pageCatalogue(event) {
  if (!isCatalogueLinkActivation(event)) return
  event.preventDefault()
  const keyboardActivation = event.type === 'keydown' || event.detail === 0
  const committedGeneration = await submitFiltersAjax(null, { params: new URL(event.currentTarget.href).searchParams, historyMode: 'push' })
  await nextTick()
  if (!catalogueRequest.isCurrent(committedGeneration) || !topPagination.value) return
  topPagination.value.scrollIntoView({ block: 'start', behavior: 'instant' })
  if (keyboardActivation) topPagination.value.focus({ preventScroll: true })
}

const selectedDrawerItem = ref(null)
const sidebarRequestedId = ref(null)
const sidebarState = reactive({ loading: false, error: '', missing: false })
const sidebarSection = ref('overview')
const sidebarLookupOpen = ref(false)
const sidebarLookupTrigger = ref(null)
const canLookupSidebarItem = computed(() => {
  const item = selectedDrawerItem.value
  return !sidebarState.loading && !sidebarMetadataState.saving && !item?.shared && Boolean(item?.updateUrl && item.metadataRevision)
})

async function closeSidebarLookup() {
  sidebarLookupOpen.value = false
  await nextTick()
  sidebarLookupTrigger.value?.focus()
}
const sidebarMetadataState = reactive({ saving: false, saved: false, error: '' })
const sidebarMetadataDraft = reactive({ title: '', publicationDate: '', series: '', seriesNumber: '', genre: '', identifiers: [] })
const sidebarHeading = ref(null)
const sidebarComponent = ref(null)
const coverLightbox = ref(null)

function enlargeCover(item, event) {
  const focusTrap = sidebarComponent.value?.focusTrap
  focusTrap?.pause()
  coverLightbox.value.open(item.coverUrl, item.title, event.currentTarget, () => focusTrap?.unpause())
}
const sidebarIsMobile = ref(false)
let sidebarOpener = null
let sidebarMobileQuery = null
let pendingSidebarFocusRestore = null
let sidebarUnmounting = false
const sidebarOpen = computed(() => sidebarRequestedId.value !== null)
const selectedDrawerIndex = computed(() => selectedDrawerItem.value ? items.value.findIndex((item) => item.id === selectedDrawerItem.value.id) : -1)
const drawerPreviousItem = computed(() => selectedDrawerIndex.value > 0 ? items.value[selectedDrawerIndex.value - 1] : null)
const drawerNextItem = computed(() => selectedDrawerIndex.value >= 0 && selectedDrawerIndex.value < items.value.length - 1 ? items.value[selectedDrawerIndex.value + 1] : null)
const selectedDrawerDescription = computed(() => normalizeDescriptionForDisplay(selectedDrawerItem.value?.description || ''))
const selectedDrawerPublicationYear = computed(() => publicationYearFromDate(selectedDrawerItem.value?.publicationDate || ''))
const languageNames = typeof Intl.DisplayNames === 'function'
  ? new Intl.DisplayNames([(catalogueState.language || 'en').replaceAll('_', '-')], { type: 'language' }) : null
function languageLabel(code) {
  try { return languageNames?.of(code) || code } catch { return code }
}
function bookLanguageLabel(value) {
  return splitFacetValues(value).filter(code => code.toLowerCase() !== 'und').map(languageLabel).join(' · ')
}

const languageScope = computed(() => {
  const params = catalogueTotalParams()
  params.delete('language')
  return params.toString()
})
const languageOptionsState = ref({ scope: null, options: null })
const languageOptions = computed(() => languageOptionsState.value.scope === languageScope.value ? languageOptionsState.value.options : null)
let languageRequest
watch(languageScope, () => languageRequest?.controller.abort())
async function loadLanguageOptions() {
  const scope = languageScope.value
  if (languageOptions.value !== null || languageRequest?.scope === scope) return
  languageRequest?.controller.abort()
  const controller = new AbortController()
  languageRequest = { scope, controller }
  const params = new URLSearchParams(scope)
  params.set('hydrate', 'languages')
  try {
    const response = await fetch(catalogueEndpointUrl.value + '?' + params, { credentials: 'same-origin', signal: controller.signal })
    if (!response.ok) return
    const { languages } = await response.json()
    if (!controller.signal.aborted && scope === languageScope.value && Array.isArray(languages)) {
      languageOptionsState.value = { scope, options: languages }
    }
  } catch { /* Users can still enter a known language. */ }
  finally { if (languageRequest?.controller === controller) languageRequest = null }
}

const limitedResultLabel = computed(() => pagination.value.totalLowerBound
  ? t('library', 'More than {count} results', { count: pagination.value.totalLowerBound - 1 }) : '')

function filterLanguage(value) {
  const params = filterChipRemoveParams('language')
  if (value) params.set('language', value)
  void submitFiltersAjax(null, { params })
}

const selectedDrawerLanguages = computed(() => splitFacetValues(selectedDrawerItem.value?.language || ''))
const reviewableMetadataFields = ['publicationType', 'title', 'subtitle', 'creators', 'publication', 'series', 'seriesNumber', 'genre', 'publicationDate', 'language', 'publisher', 'description', 'subjects', 'classifications']
const reviewFieldNames = {
  publicationType: 'Publication type', title: 'Title', subtitle: 'Subtitle', creators: 'Creators',
  publication: 'Publication / periodical', series: 'Series', seriesNumber: 'Part in series', genre: 'Genre',
  publicationDate: 'Publication date', language: 'Language', publisher: 'Publisher',
  description: 'Description', subjects: 'Subjects', classifications: 'Classifications',
}
function reviewFieldLabel(field) { return field === 'publication' ? t('library', 'Publication / periodical') : t('library', reviewFieldNames[field] || field) }
const sidebarSections = computed(() => [
  { key: 'overview', label: 'Overview' },
  { key: 'metadata', label: 'Metadata' },
  { key: 'activity', label: 'Activity' },
].filter(section => section.key !== 'metadata' || !selectedDrawerItem.value?.shared))

function publicationDateForEditor(value) {
  const normalized = String(value ?? '').trim()
  const isoDateTime = normalized.match(/^(\d{4}-\d{2}-\d{2})[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/)
  return isoDateTime ? isoDateTime[1] : normalized
}

function publicationYearFromDate(value) {
  const normalized = publicationDateForEditor(value)
  const match = normalized.match(/^(\d{4})/u)
  return match ? match[1] : ''
}

function splitFacetValues(value) {
  return String(value ?? '').split(/[;,\n]+/u).map((part) => part.trim()).filter(Boolean)
}

function normalizedCatalogueParamsWithFacet(key, value) {
  const params = new URLSearchParams()
  for (const [filterKey, filterValue] of Object.entries(activeFilters)) {
    const normalized = String(filterValue || '').trim()
    if (normalized !== '' && !(filterKey === 'sort' && isDefaultCatalogueSort(normalized)) && !(filterKey === 'view' && normalized === 'compact')) {
      params.set(filterKey, normalized)
    }
  }
  params.set(key, String(value || '').trim())
  params.delete('page')
  return normalizedReviewParams(params)
}

function drawerFacetFilterUrl(key, value) {
  const params = normalizedCatalogueParamsWithFacet(key, value)
  const query = params.toString()
  return `${catalogueRootUrl.value}${query ? `?${query}` : ''}`
}

function applyDrawerFacetFilter(event, key, value) {
  const normalized = String(value || '').trim()
  if (normalized === '') return
  event?.preventDefault?.()
  const params = normalizedCatalogueParamsWithFacet(key, normalized)
  closeDetailsDrawer({ historyMode: 'none' })
  void submitFiltersAjax(null, {
    params,
    generation: catalogueRequest.advance(),
    historyMode: 'push',
  })
}

function decodeHtmlEntitiesForDisplay(value) {
  return String(value ?? '')
    .replace(/&#x([0-9a-f]+);/giu, (_match, hex) => String.fromCodePoint(Number.parseInt(hex, 16)))
    .replace(/&#(\d+);/gu, (_match, decimal) => String.fromCodePoint(Number.parseInt(decimal, 10)))
    .replaceAll('&lt;', '<')
    .replaceAll('&gt;', '>')
    .replaceAll('&quot;', '"')
    .replaceAll('&#039;', "'")
    .replaceAll('&apos;', "'")
    .replaceAll('&nbsp;', ' ')
    .replaceAll('&amp;', '&')
}

function normalizeDescriptionForDisplay(value) {
  let text = String(value ?? '').trim()
  if (text === '') return ''
  for (let i = 0; i < 2; i += 1) {
    const decoded = decodeHtmlEntitiesForDisplay(text)
    if (decoded === text) break
    text = decoded
  }
  text = text
    .replace(/<\s*(script|style)\b[^>]*>[\s\S]*?<\s*\/\s*\1\s*>/giu, '')
    .replace(/<\s*(br|hr)\b[^>]*\/?>/giu, '\n')
    .replace(/<\s*\/\s*(p|div|section|article|blockquote|li|tr|h[1-6])\s*>/giu, '\n\n')
    .replace(/<\s*(p|div|section|article|blockquote|ul|ol|li|table|tbody|thead|tr|td|th|h[1-6])\b[^>]*>/giu, '')
    .replace(/<[^>]+>/gu, '')
    .replace(/\u00a0/gu, ' ')
    .replace(/[^\S\r\n]+/gu, ' ')
    .replace(/[ \t]*\n[ \t]*/gu, '\n')
    .replace(/\n{3,}/gu, '\n\n')
    .trim()
  return text
}

function normalizeSidebarItem(item) {
  return { ...item, publicationDate: publicationDateForEditor(item?.publicationDate) }
}

function sidebarDraftFromItem(item) {
  return {
    title: String(item?.title || ''),
    publicationDate: publicationDateForEditor(item?.publicationDate),
    series: String(item?.series || ''),
    seriesNumber: String(item?.seriesNumber || ''),
    genre: String(item?.genre || ''),
    identifiers: Array.isArray(item?.identifiers) ? item.identifiers.map(identifier => ({
      scheme: String(identifier?.scheme || ''), displayValue: String(identifier?.displayValue || identifier?.value || ''),
    })) : [],
  }
}

function resetSidebarMetadataDraft(item) {
  Object.assign(sidebarMetadataDraft, sidebarDraftFromItem(item))
  Object.assign(sidebarMetadataState, { saving: false, saved: false, error: '' })
}

function updateSidebarLookupItem(before, saved) {
  invalidateCatalogueTotals()
  const catalogueItem = items.value.find(candidate => Number(candidate.id) === saved.id && !candidate.shared)
  if (catalogueItem) {
    for (const field of ['title', 'subtitle', 'creators', 'displayCreators', 'publicationDate', 'publication', 'language', 'coverUrl']) {
      if (Object.hasOwn(saved, field)) catalogueItem[field] = saved[field]
    }
  }
  const current = selectedDrawerItem.value
  if (current?.shared || current?.id !== saved.id || current.metadataRevision !== before.metadataRevision) return
  const previousDraft = sidebarDraftFromItem(before)
  const savedDraft = sidebarDraftFromItem(saved)
  for (const field of Object.keys(savedDraft)) {
    if (JSON.stringify(sidebarMetadataDraft[field]) === JSON.stringify(previousDraft[field])) {
      sidebarMetadataDraft[field] = savedDraft[field]
    }
  }
  selectedDrawerItem.value = normalizeSidebarItem(saved)
}

function addSidebarIdentifier() {
  sidebarMetadataDraft.identifiers.push({ scheme: 'isbn', displayValue: '' })
}

function removeSidebarIdentifier(index) {
  sidebarMetadataDraft.identifiers.splice(index, 1)
}

async function saveSidebarMetadata() {
  const item = selectedDrawerItem.value
  if (!item?.updateUrl || !item?.metadataRevision || sidebarState.loading || sidebarMetadataState.saving) return
  Object.assign(sidebarMetadataState, { saving: true, saved: false, error: '' })
  const body = new FormData()
  body.set('requesttoken', requestToken.value)
  body.set('metadataAutosave', '1')
  body.set('useFileSyncPreference', '1')
  body.set('metadataRevision', item.metadataRevision || '')
  for (const field of ['publicationType', 'subtitle', 'creators', 'publication', 'language', 'publisher', 'description', 'personalRating']) {
    const value = item[field]
    body.set(field, Array.isArray(value) ? value.join(', ') : String(value ?? ''))
  }
  for (const field of ['subjects', 'classifications']) {
    const value = item[field]
    if (!Array.isArray(value) || value.length === 0) body.set(field, Array.isArray(value) ? '' : String(value ?? ''))
    else value.forEach((entry) => body.append(`${field}[]`, String(entry)))
  }
  for (const field of ['series', 'seriesNumber', 'genre']) body.set(field, sidebarMetadataDraft[field])
  body.set('title', sidebarMetadataDraft.title)
  body.set('publicationDate', publicationDateForEditor(sidebarMetadataDraft.publicationDate))
  sidebarMetadataDraft.identifiers.forEach((identifier, index) => {
    body.set(`identifiers[${index}][scheme]`, identifier.scheme)
    body.set(`identifiers[${index}][displayValue]`, identifier.displayValue)
  })
  try {
    const response = await fetch(item.updateUrl, { method: 'POST', body, credentials: 'same-origin', headers: { Accept: 'application/json' } })
    const payload = await response.json().catch(() => ({}))
    if (!response.ok || payload.saved !== true) throw new Error(payload.error || t('library', 'Metadata could not be saved.'))
    item.metadataRevision = payload.metadataRevision || item.metadataRevision
    for (const field of ['series', 'seriesNumber', 'genre']) item[field] = sidebarMetadataDraft[field].trim()
    item.title = sidebarMetadataDraft.title.trim()
    item.publicationDate = publicationDateForEditor(sidebarMetadataDraft.publicationDate)
    item.identifiers = sidebarMetadataDraft.identifiers.filter((identifier) => identifier.displayValue.trim()).map((identifier) => ({ ...identifier }))
    const catalogueItem = items.value.find((candidate) => Number(candidate.id) === Number(item.id))
    if (catalogueItem) {
      catalogueItem.title = item.title
      catalogueItem.publicationDate = item.publicationDate
    }
    sidebarMetadataState.saved = fileSaveFeedback(payload.fileSyncStatus)
  } catch (error) {
    sidebarMetadataState.error = error?.message || t('library', 'Metadata could not be saved.')
  } finally {
    sidebarMetadataState.saving = false
  }
}
const metadataReviewWorkbench = computed(() => {
  const enabled = isCanonicalReviewFilter('scannerConflicts', activeFilters.scannerConflicts) || isCanonicalReviewFilter('weakMetadata', activeFilters.weakMetadata)
  const item = enabled ? items.value.find((candidate) => reviewConflictFieldsFor(candidate).length > 0) : null
  return {
    enabled,
    item,
    fields: item ? reviewConflictFieldsFor(item) : [],
    reviewNextUrl: scannerConflictReviewUrl.value,
    skipUrl: pagination.value.nextUrl || scannerConflictReviewUrl.value,
  }
})
async function applyReviewSuggestion(item, field) {
  if (reviewApplyState.busy || !item?.resetFieldUrl || field.rejected) return
  reviewApplyState.busy = true
  reviewApplyState.message = ''
  reviewApplyState.error = ''
  const body = new FormData()
  body.set('requesttoken', requestToken.value)
  body.set('field', field.field)
  body.set('returnTo', 'review')
  try {
    const response = await fetch(item.resetFieldUrl, {
      method: 'POST', body, credentials: 'same-origin',
      headers: { Accept: 'application/json' },
    })
    const result = await response.json().catch(() => ({}))
    if (!response.ok || result.applied !== true) throw new Error(t('library', 'The suggested value could not be applied. Reload this queue and try again.'))
    invalidateCatalogueTotals()
    const params = normalizedReviewParams(new URLSearchParams(window.location.search))
    params.delete('cursor')
    await submitFiltersAjax(null, { params, generation: catalogueRequest.advance(), historyMode: 'none' })
    if (!catalogueRequestState.completed) throw new Error(t('library', 'The value was applied, but the queue could not be refreshed. Reload this queue.'))
    if (!items.value.length && Number(pagination.value.page || 1) > 1) {
      params.delete('cursor')
      params.set('page', String(Number(pagination.value.page) - 1))
      await submitFiltersAjax(null, { params, generation: catalogueRequest.advance(), historyMode: 'replace' })
      if (!catalogueRequestState.completed) throw new Error(t('library', 'The value was applied, but the queue could not be refreshed. Reload this queue.'))
    }
    reviewApplyState.message = t('library', 'Applied suggested {field} to {title}. Continue with the next item.', { field: reviewFieldLabel(field.field), title: item.title })
  } catch (error) {
    reviewApplyState.error = error?.message || t('library', 'The suggested value could not be applied. Reload this queue and try again.')
  } finally {
    reviewApplyState.busy = false
  }
}
const reviewQueues = computed(() => reviewQueueDefinitions.map((queue) => ({
  ...queue,
  label: t('library', queue.label),
  href: `${catalogueRootUrl.value}?${encodeURIComponent(queue.key)}=${encodeURIComponent(queue.value)}`,
  active: String(activeFilters[queue.key] || '') === queue.value,
})))

function normalizedMetadataValue(value) {
  if (Array.isArray(value)) return JSON.stringify(value)
  return value === null || value === undefined ? '' : String(value)
}

function reviewConflictFieldsFor(item) {
  const scannerValues = item.fieldValues || {}
  let rejectedFields = []
  try { rejectedFields = JSON.parse(scannerValues.rejectedFields || '[]') } catch {}
  if (!Array.isArray(rejectedFields)) rejectedFields = []
  const fieldSources = item.fieldSources || {}
  return reviewableMetadataFields
    .filter((field) => Object.prototype.hasOwnProperty.call(scannerValues, field))
    .map((field) => {
      const currentValue = normalizedMetadataValue(item[field])
      const scannerCandidate = normalizedMetadataValue(scannerValues[field])
      const savedSource = normalizedMetadataValue(fieldSources[field] || item['metadata' + 'Source'] || 'scanner')
      const sourceProvenance = savedSource.startsWith('provider:')
        ? normalizedMetadataValue(scannerValues.authorsSource || 'scanner')
        : savedSource
      const pathTemplateCandidate = sourceProvenance.includes('filename') || sourceProvenance.includes('path') ? scannerCandidate : ''
      const sidecarValue = sourceProvenance.includes('sidecar') ? scannerCandidate : ''
      return { field, currentValue, scannerCandidate, pathTemplateCandidate, sidecarValue, sourceProvenance, rejected: rejectedFields.includes(field), differs: currentValue !== scannerCandidate }
    })
    .filter((field) => field.differs)
}

let sidebarRequestedGrant = 0
async function selectSidebarItem(itemId, { historyMode = 'push', seed = null, grant = Number(seed?.shareGrant || 0) } = {}) {
  sidebarRequestedGrant = grant
  const generation = sidebarRequest.advance()
  const signal = sidebarRequest.start()
  sidebarRequestedId.value = itemId
  sidebarSection.value = 'overview'
  sidebarLookupOpen.value = false
  selectedDrawerItem.value = seed && Number(seed.id) === itemId ? normalizeSidebarItem(seed) : null
  if (selectedDrawerItem.value) resetSidebarMetadataDraft(selectedDrawerItem.value)
  Object.assign(sidebarState, { loading: true, error: '', missing: false })
  if (historyMode !== 'none') navigation.writeItem(itemId, historyMode, grant)
  try {
    const endpoint = grant > 0 ? generateUrl('/apps/library/shares/{grant}/books/{id}/details', { grant, id: itemId })
      : itemSidebarUrlTemplate.value.replace('__ITEM_ID__', encodeURIComponent(String(itemId)))
    const response = await fetch(endpoint, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal })
    if (!sidebarRequest.isCurrent(generation)) return
    if (!response.ok) {
      selectedDrawerItem.value = null
      sidebarState.missing = response.status === 404
      sidebarState.error = response.status === 404 ? t('library', 'This publication is unavailable or you do not have access.') : t('library', 'Could not load publication details. Try again.')
      return
    }
    const payload = await response.json()
    if (!sidebarRequest.isCurrent(generation)) return
    if (typeof payload?.item?.id !== 'number' || !Number.isSafeInteger(payload.item.id) || payload.item.id !== itemId) {
      selectedDrawerItem.value = null
      sidebarState.missing = false
      sidebarState.error = t('library', 'Could not load publication details. Try again.')
      return
    }
    selectedDrawerItem.value = normalizeSidebarItem(payload.item)
    resetSidebarMetadataDraft(selectedDrawerItem.value)
    await nextTick()
  } catch (error) {
    if (sidebarRequest.isCurrent(generation) && error?.name !== 'AbortError') {
      selectedDrawerItem.value = null
      sidebarState.missing = false
      sidebarState.error = t('library', 'Could not load publication details. Try again.')
    }
  } finally {
    if (sidebarRequest.isCurrent(generation)) {
      sidebarState.loading = false
      sidebarRequest.finish(generation)
    }
  }
}

function openDetailsDrawer(item, event) {
  drawerFocusRestore.cancel()
  sidebarOpener = event?.currentTarget instanceof HTMLElement ? event.currentTarget : null
  selectSidebarItem(Number(item.id), { seed: item })
}

function closeDetailsDrawer({ historyMode = 'push', restoreFocus = true } = {}) {
  pendingSidebarFocusRestore = restoreFocus ? sidebarOpener : null
  sidebarOpener = null
  sidebarRequest.advance()
  sidebarRequestedId.value = null
  selectedDrawerItem.value = null
  sidebarSection.value = 'overview'
  sidebarLookupOpen.value = false
  Object.assign(sidebarState, { loading: false, error: '', missing: false })
  if (historyMode !== 'none') navigation.writeItem(null, historyMode)
}

function handleSidebarOpened() {
  // The lookup can open before the sidebar finishes its slide transition.
  if (sidebarLookupOpen.value) return
  // NcAppSidebar owns initial focus on mobile when it activates its trap after
  // the slide transition. On desktop there is no trap, so focus the named
  // application heading once the same transition has settled.
  if (sidebarIsMobile.value) {
    const root = sidebarComponent.value?.$refs?.sidebar || sidebarComponent.value?.$el
    root?.querySelector?.('.app-sidebar__close')?.focus()
  } else {
    sidebarHeading.value?.focus()
  }
}

function handleSidebarClosed() {
  const opener = pendingSidebarFocusRestore
  pendingSidebarFocusRestore = null
  drawerFocusRestore.schedule(opener, () => !sidebarUnmounting && !sidebarOpen.value)
}

function updateSidebarMobileState(event = sidebarMobileQuery) {
  sidebarIsMobile.value = Boolean(event?.matches)
  if (sidebarOpen.value) nextTick(handleSidebarOpened)
}

function showDrawerItem(item) {
  if (item) selectSidebarItem(Number(item.id), { seed: item })
}
const quickSearchInput = ref(null)
let initialAuxiliaryHydrationController = null
let reviewCountHydrationController = null
let reviewCountsLoaded = false
let initialAuxiliaryHydrationFrame = null
const catalogueRequestState = reactive({ loading: false, error: '', completed: false, activity: '' })
const catalogueTotalState = reactive({ loading: false, error: '' })
const landingHydrationState = reactive({ loading: isHome.value || (isShelves.value && catalogueState.shelfCountsPending !== false), error: '' })
let landingHydrationController = null
const catalogueTotalCache = new Map()
let catalogueTotalController = null
let catalogueTotalRequestKey = ''
let catalogueTotalTimer = null
let browseTotalWarmupTimer = null
let browseTotalWarmupController = null
const reviewApplyState = reactive({ busy: false, message: '', error: '' })

function catalogueTotalParams() {
  const params = new URLSearchParams()
  for (const [key, value] of Object.entries(activeFilters)) {
    if (key === 'sort' || key === 'view') continue
    const normalized = String(value ?? '').trim()
    if (normalized) params.set(key, normalized)
  }
  params.sort()
  return params
}

const titleCorrection = ref('')
watch([
  () => catalogueTotalParams().toString(),
  () => pagination.value.total,
  () => pagination.value.page,
  () => pagination.value.totalPending,
  () => catalogueState.shareUnavailable,
  () => catalogueRequestState.loading,
  () => catalogueRequestState.error,
], async ([search, total, page, pending, shareUnavailable, loading, error], _, onCleanup) => {
  titleCorrection.value = ''
  const query = activeFilters.q.trim()
  if (total !== 0 || page !== 1 || pending || shareUnavailable || loading || error || !query
    || activeFilters.searchScope === 'author' || /["“”]/u.test(query)) return
  const controller = new AbortController()
  onCleanup(() => controller.abort())
  const params = new URLSearchParams(search)
  params.set('titleSearch', query)
  params.set('correction', '1')
  try {
    const response = await fetch(titleSuggestionsUrl(params), { credentials: 'same-origin', signal: controller.signal })
    if (!response.ok) return
    const { correction } = await response.json()
    if (!controller.signal.aborted) titleCorrection.value = correction || ''
  } catch {
    // An optional suggestion should not affect the empty search state.
  }
}, { immediate: true })

function rememberSearchLowerBound() {
  const totalLowerBound = pagination.value.totalLowerBound
  if (totalLowerBound) {
    catalogueTotalCache.set(catalogueTotalParams().toString(), { total: null, totalLowerBound, at: Date.now() })
  }
}

function freshCatalogueTotal(key) {
  const cached = catalogueTotalCache.get(key)
  return cached && Date.now() - cached.at < 15000 ? cached : null
}

function cancelBrowseTotalWarmup() {
  window.clearTimeout(browseTotalWarmupTimer)
  browseTotalWarmupController?.abort()
  browseTotalWarmupController = null
}

function invalidateCatalogueTotals() {
  catalogueTotalCache.clear()
  cancelBrowseTotalWarmup()
}

function scheduleBrowseTotalWarmup() {
  if (catalogueState.sharedCatalogue || !pagination.value.totalPending || !catalogueTotalParams().size) return
  // After a sustained filtered view, prepare the reset count within the same
  // short cache window used for other counts. Keep it off the result request.
  browseTotalWarmupTimer = window.setTimeout(async () => {
    if (!pagination.value.totalPending) return
    const cached = freshCatalogueTotal('')
    if (cached && Date.now() - cached.at < 5000) return
    const controller = new AbortController()
    browseTotalWarmupController = controller
    try {
      const total = await fetchCatalogueTotal(new URLSearchParams(), controller.signal)
      if (!controller.signal.aborted) catalogueTotalCache.set('', { ...total, at: Date.now() })
    } catch { /* A reset can fetch its own total when the warmup fails. */ }
    finally { if (browseTotalWarmupController === controller) browseTotalWarmupController = null }
  }, 4000)
}

async function fetchCatalogueTotal(params, signal) {
  const countParams = new URLSearchParams(params)
  countParams.set('hydrate', 'total')
  if (params.has('q')) countParams.set('bounded', '1')
  const response = await fetch(`${catalogueEndpointUrl.value}?${countParams}`, {
    headers: { Accept: 'application/json' }, credentials: 'same-origin', signal,
  })
  if (!response.ok) throw new Error(`Catalogue count failed: ${response.status}`)
  const payload = await response.json()
  if (Number.isSafeInteger(payload.total) && payload.total >= 0) return { total: payload.total, totalLowerBound: null }
  if (payload.total === null && Number.isSafeInteger(payload.totalLowerBound) && payload.totalLowerBound > 0) {
    return { total: null, totalLowerBound: payload.totalLowerBound }
  }
  throw new Error('Invalid catalogue count')
}

function prefetchCommonCatalogueTotal(params, signal) {
  if (catalogueState.sharedCatalogue || params.has('page') || params.has('cursor')) return null
  if (!params.has('shelf') && !params.has('format')) return null
  const scope = new URLSearchParams(params)
  for (const key of ['page', 'limit', 'cursor', 'sort', 'view']) scope.delete(key)
  if ([...scope.keys()].some(key => key !== 'shelf' && key !== 'format')) return null
  scope.sort()
  const key = scope.toString()
  if (freshCatalogueTotal(key) || (catalogueTotalController && catalogueTotalRequestKey === key)) return null
  return fetchCatalogueTotal(scope, signal).then(total => {
    if (!signal.aborted) catalogueTotalCache.set(key, { ...total, at: Date.now() })
  }).catch(() => { /* The regular count request can retry. */ })
}

async function hydrateCatalogueTotal(force = false) {
  if (catalogueState.sharedCatalogue || isHome.value || isStatistics.value || isShelves.value || (pagination.value.total !== null || pagination.value.totalLowerBound) && !force) return
  const params = catalogueTotalParams()
  const key = params.toString()
  const cached = freshCatalogueTotal(key)
  if (!force && cached) {
    catalogueState.cataloguePagination.total = cached.total
    catalogueState.cataloguePagination.totalLowerBound = cached.totalLowerBound || null
    catalogueState.cataloguePagination.totalPending = false
    catalogueTotalState.error = ''
    return
  }
  if (catalogueTotalController && catalogueTotalRequestKey === key) return
  catalogueTotalController?.abort()
  const controller = new AbortController()
  catalogueTotalController = controller
  catalogueTotalRequestKey = key
  catalogueTotalState.loading = true
  catalogueTotalState.error = ''
  try {
    const total = await fetchCatalogueTotal(params, controller.signal)
    if (controller.signal.aborted || key !== catalogueTotalParams().toString()) return
    catalogueTotalCache.set(key, { ...total, at: Date.now() })
    catalogueState.cataloguePagination.total = total.total
    catalogueState.cataloguePagination.totalLowerBound = total.totalLowerBound
    catalogueState.cataloguePagination.totalPending = false
  } catch (error) {
    if (error?.name !== 'AbortError' && key === catalogueTotalParams().toString()) catalogueTotalState.error = t('library', 'Total unavailable.')
  } finally {
    if (catalogueTotalController === controller) {
      catalogueTotalController = null
      catalogueTotalState.loading = false
    }
  }
}

function scheduleCatalogueTotal() {
  window.clearTimeout(catalogueTotalTimer)
  if (pagination.value.totalPending) catalogueTotalTimer = window.setTimeout(() => { void hydrateCatalogueTotal() }, 150)
}

function retryCatalogueRequest() {
  const params = navigation.lastRequest()
  if (params !== null) void submitFiltersAjax(null, { params })
}

async function hydrateLanding() {
  if (!isHome.value && (!isShelves.value || catalogueState.shelfCountsPending === false)) return
  landingHydrationController?.abort()
  const controller = new AbortController()
  landingHydrationController = controller
  landingHydrationState.loading = true
  landingHydrationState.error = ''
  try {
    const target = isHome.value ? 'home' : 'shelves'
    const response = await fetch(`${catalogueEndpointUrl.value}?hydrate=${target}`, {
      headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal,
    })
    if (!response.ok) throw new Error(`Landing data failed: ${response.status}`)
    const payload = await response.json()
    if (controller.signal.aborted) return
    if (target === 'home') {
      catalogueState.homeShelves = Array.isArray(payload.homeShelves) ? payload.homeShelves : []
      catalogueState.needsAttention = { ...catalogueState.needsAttention, count: Number(payload.needsAttentionCount || 0) }
    } else {
      catalogueState.shelfTree = Array.isArray(payload.shelfTree) ? payload.shelfTree : []
      catalogueState.shelfCountsPending = false
    }
  } catch (error) {
    if (error?.name !== 'AbortError') landingHydrationState.error = t('library', 'Could not load summary. Try again.')
  } finally {
    if (landingHydrationController === controller) {
      landingHydrationController = null
      landingHydrationState.loading = false
    }
  }
}

function buildFilterParams(form) {
  const params = normalizedReviewParams(new FormData(form))
  for (const key of ['share', 'sharedFolder', 'shelf', 'statistic']) {
    if (activeFilters[key]) params.set(key, activeFilters[key])
    else params.delete(key)
  }
  params.delete('publicationSearch')
  params.delete('creatorSearch')
  params.delete('subjectSearch')
  params.delete('publisherSearch')
  params.delete('classificationSearch')
  params.delete('tagSearch')
  params.delete('folderSearch')
  params.delete('yearSearch')
  for (const key of Array.from(params.keys())) {
    if (String(params.get(key) || '').trim() === '') {
      params.delete(key)
    }
  }
  params.delete('page')
  if (params.get('view') === 'compact') {
    params.delete('view')
  }
  const appliedQuery = catalogueState.activeFilters?.q || ''
  if (!params.has('sort') && !isDefaultCatalogueSort(activeFilters.sort, appliedQuery)) {
    params.set('sort', activeFilters.sort)
  }
  const sort = params.get('sort')
  if (isDefaultCatalogueSort(sort, params.get('q')) || (sort === 'title' && !appliedQuery) || (sort === 'relevance' && !params.has('q'))) {
    params.delete('sort')
  }
  return params
}

async function fetchFacetSuggestions(facet, query, generation) {
  suggestionStatus[facet].error = ''
  suggestionStatus[facet].loading = true
  const params = new URLSearchParams()
  for (const [key, value] of Object.entries(activeFilters)) {
    const normalized = String(value || '').trim()
    if (key !== facet && normalized !== '' && !(key === 'sort' && isDefaultCatalogueSort(normalized)) && !(key === 'view' && normalized === 'compact')) params.set(key, normalized)
  }
  params.set(`${facet}Search`, query)
  const controller = new AbortController()
  if (facet === 'creator') creatorSuggestionController = controller
  else if (facet === 'publisher') publisherSuggestionController = controller
  else if (facet === 'subject') subjectSuggestionController = controller
  else if (facet === 'classification') classificationSuggestionController = controller
  else if (facet === 'tag') tagSuggestionController = controller
  else if (facet === 'folder') folderSuggestionController = controller
  else yearSuggestionController = controller
  const url = facet === 'creator' ? creatorSuggestionsUrl.value : (facet === 'publisher' ? publisherSuggestionsUrl.value : (facet === 'subject' ? subjectSuggestionsUrl.value : (facet === 'classification' ? classificationSuggestionsUrl.value : (facet === 'tag' ? tagSuggestionsUrl.value : (facet === 'folder' ? folderSuggestionsUrl.value : yearSuggestionsUrl.value)))))
  try {
    const response = await fetch(`${url}?${params}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal })
    if (!response.ok) throw new Error(`${facet} suggestions request failed: ${response.status}`)
    const payload = await response.json()
    const currentGeneration = facet === 'creator' ? creatorSuggestionGeneration : (facet === 'publisher' ? publisherSuggestionGeneration : (facet === 'subject' ? subjectSuggestionGeneration : (facet === 'classification' ? classificationSuggestionGeneration : (facet === 'tag' ? tagSuggestionGeneration : (facet === 'folder' ? folderSuggestionGeneration : yearSuggestionGeneration)))))
    const currentSearch = facet === 'creator' ? creatorSearch.value : (facet === 'publisher' ? publisherSearch.value : (facet === 'subject' ? subjectSearch.value : (facet === 'classification' ? classificationSearch.value : (facet === 'tag' ? tagSearch.value : (facet === 'folder' ? folderSearch.value : yearSearch.value)))))
    if (generation === currentGeneration && currentSearch.trim() === query) {
      if (facet === 'creator') remoteCreatorSuggestions.value = Array.isArray(payload.creators) ? payload.creators : []
      else if (facet === 'publisher') remotePublisherSuggestions.value = Array.isArray(payload.publishers) ? payload.publishers : []
      else if (facet === 'subject') remoteSubjectSuggestions.value = Array.isArray(payload.subjects) ? payload.subjects : []
      else if (facet === 'classification') remoteClassificationSuggestions.value = Array.isArray(payload.classifications) ? payload.classifications : []
      else if (facet === 'tag') remoteTagSuggestions.value = Array.isArray(payload.tags) ? payload.tags : []
      else if (facet === 'folder') remoteFolderSuggestions.value = Array.isArray(payload.folders) ? payload.folders : []
      else remoteYearSuggestions.value = Array.isArray(payload.years) ? payload.years : []
    }
  } catch (error) {
    if (error?.name !== 'AbortError') {
      if (generation === facetGeneration(facet)) suggestionStatus[facet].error = t('library', 'Could not load suggestions. Try again.')
      if (facet === 'creator' && generation === creatorSuggestionGeneration) remoteCreatorSuggestions.value = null
      if (facet === 'publisher' && generation === publisherSuggestionGeneration) remotePublisherSuggestions.value = null
      if (facet === 'subject' && generation === subjectSuggestionGeneration) remoteSubjectSuggestions.value = null
      if (facet === 'classification' && generation === classificationSuggestionGeneration) remoteClassificationSuggestions.value = null
      if (facet === 'tag' && generation === tagSuggestionGeneration) remoteTagSuggestions.value = null
      if (facet === 'folder' && generation === folderSuggestionGeneration) remoteFolderSuggestions.value = null
      if (facet === 'year' && generation === yearSuggestionGeneration) remoteYearSuggestions.value = null
    }
  } finally {
    if (generation === facetGeneration(facet)) suggestionStatus[facet].loading = false
  }
}

function fetchCreatorSuggestions(query, generation) { return fetchFacetSuggestions('creator', query, generation) }
function fetchPublisherSuggestions(query, generation) { return fetchFacetSuggestions('publisher', query, generation) }
function fetchSubjectSuggestions(query, generation) { return fetchFacetSuggestions('subject', query, generation) }
function fetchClassificationSuggestions(query, generation) { return fetchFacetSuggestions('classification', query, generation) }
function fetchTagSuggestions(query, generation) { return fetchFacetSuggestions('tag', query, generation) }
function fetchFolderSuggestions(query, generation) { return fetchFacetSuggestions('folder', query, generation) }
function fetchYearSuggestions(query, generation) { return fetchFacetSuggestions('year', query, generation) }

async function fetchPublicationSuggestions(query, generation) {
  suggestionStatus.publication.error = ''
  suggestionStatus.publication.loading = true
  const params = new URLSearchParams()
  for (const [key, value] of Object.entries(activeFilters)) {
    const normalized = String(value || '').trim()
    if (key !== 'publication' && normalized !== '' && !(key === 'sort' && isDefaultCatalogueSort(normalized)) && !(key === 'view' && normalized === 'compact')) {
      params.set(key, normalized)
    }
  }
  params.set('publicationSearch', query)
  const controller = new AbortController()
  publicationSuggestionController = controller
  try {
    const response = await fetch(`${publicationSuggestionsUrl.value}?${params}`, {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
      signal: controller.signal,
    })
    if (!response.ok) throw new Error(`Publication suggestions request failed: ${response.status}`)
    const payload = await response.json()
    if (generation === publicationSuggestionGeneration && publicationSearch.value.trim() === query) {
      remotePublicationSuggestions.value = Array.isArray(payload.publications) ? payload.publications : []
    }
  } catch (error) {
    if (error?.name !== 'AbortError' && generation === publicationSuggestionGeneration) { remotePublicationSuggestions.value = null; suggestionStatus.publication.error = t('library', 'Could not load suggestions. Try again.') }
  } finally {
    if (generation === publicationSuggestionGeneration) { publicationSuggestionController = null; suggestionStatus.publication.loading = false }
  }
}

function applyCatalogueState(nextState) {
  catalogueItems.splice(0, catalogueItems.length, ...((nextState.items || []).map((item) => ({ ...item }))))
  const deferredKeys = new Set(nextState.facetsDeferred ? [
    'shelves', 'formats', 'publicationTypes', 'publishers', 'publications', 'publicationSummaries', 'publicationIssueContext',
    'publicationYears', 'publicationYearLandingUrls', 'creators', 'creatorLandingUrls', 'scanStatuses', 'workflowStatuses',
    'subjects', 'classifications', 'smartViewCounts', 'smartViewCountsPending', 'savedCollections',
  ] : [])
  for (const key of ['shelves', 'formats', 'publicationTypes', 'publishers', 'publications', 'publicationSummaries', 'publicationIssueContext', 'publicationYears', 'publicationYearLandingUrls', 'creators', 'creatorLandingUrls', 'scanStatuses', 'workflowStatuses', 'subjects', 'classifications', 'cataloguePagination', 'catalogueRootUrl', 'reviewUrl', 'settingsUrl', 'metadataExportUrl', 'metadataSidecarManifestUrl', 'metadataSidecarBundleUrl', 'catalogueEndpointUrl', 'filingItemStatusUrl', 'publicationSuggestionsUrl', 'creatorSuggestionsUrl', 'publisherSuggestionsUrl', 'subjectSuggestionsUrl', 'classificationSuggestionsUrl', 'tagSuggestionsUrl', 'folderSuggestionsUrl', 'yearSuggestionsUrl', 'itemSidebarUrlTemplate', 'batchTagUrl', 'batchTagRemoveUrl', 'batchMetadataResetUrl', 'batchMetadataEditPreviewUrl', 'batchCoverRefreshUrl', 'scannerConflictReviewUrl', 'metadataErrorsUrl', 'metadataErrorsTsvUrl', 'coverProbeUrl', 'importHealthSummaryUrl', 'smartViewCounts', 'smartViewCountsPending', 'savedCollections', 'savedCollectionSaveUrl', 'savedCollectionDeleteBaseUrl']) {
    if (!deferredKeys.has(key) && Object.prototype.hasOwnProperty.call(nextState, key)) {
      catalogueState[key] = nextState[key]
    }
  }
  for (const key of ['sharedCatalogue', 'sharedShelves', 'sharedShelfCount', 'activeShare', 'shareUnavailable', 'permissionWindow']) {
    catalogueState[key] = nextState[key]
  }
  catalogueState.folderTrail = nextState.folderTrail || []
  catalogueState.activeFilters = nextState.activeFilters || {}
  Object.assign(activeFilters, activeFilterDefaults, catalogueState.activeFilters)
  activeFilters.view = normalizeCatalogueView(activeFilters.view)
}

async function hydrateInitialAuxiliaryState() {
  if (catalogueState.surface !== 'index' || catalogueState.catalogueFacetsReady) return
  const generation = catalogueRequest.generation
  const filterSnapshot = JSON.stringify({ ...activeFilters })
  const params = new URLSearchParams()
  params.set('hydrate', '1')
  for (const [key, value] of Object.entries(activeFilters)) {
    const normalized = String(value || '').trim()
    if (normalized !== '' && !(key === 'sort' && isDefaultCatalogueSort(normalized)) && !(key === 'view' && normalized === 'compact')) params.set(key, normalized)
  }
  const controller = new AbortController()
  initialAuxiliaryHydrationController = controller
  try {
    const response = await fetch(`${catalogueEndpointUrl.value}${params.size ? `?${params}` : ''}`, {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
      signal: controller.signal,
    })
    if (!response.ok) return
    const nextState = await response.json()
    if (!catalogueRequest.isCurrent(generation) || filterSnapshot !== JSON.stringify({ ...activeFilters })) return
    for (const key of ['shelves', 'formats', 'publicationTypes', 'publications', 'publicationSummaries', 'publicationIssueContext', 'publicationYears', 'publicationYearLandingUrls', 'scanStatuses', 'workflowStatuses', 'classifications', 'smartViewCounts', 'smartViewCountsPending', 'savedCollections']) {
      if (Object.prototype.hasOwnProperty.call(nextState, key)) catalogueState[key] = nextState[key]
    }
  } catch (error) {
    if (error?.name !== 'AbortError') return
  } finally {
    if (initialAuxiliaryHydrationController === controller) initialAuxiliaryHydrationController = null
    if (!controller.signal.aborted) void hydrateReviewCounts()
  }
}

async function hydrateReviewCounts() {
  if (!reviewActive.value || reviewCountsLoaded || reviewCountHydrationController) return
  const controller = new AbortController()
  reviewCountHydrationController = controller
  try {
    const response = await fetch(`${catalogueEndpointUrl.value}?hydrate=counts`, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal })
    if (!response.ok || controller.signal.aborted) return
    const state = await response.json()
    if (state.smartViewCounts) catalogueState.smartViewCounts = state.smartViewCounts
    if (state.smartViewCountsPending) catalogueState.smartViewCountsPending = state.smartViewCountsPending
    reviewCountsLoaded = true
  } catch { /* Pending counts stay marked as unknown; the queue remains usable. */ }
  finally { if (reviewCountHydrationController === controller) reviewCountHydrationController = null }
}

function abortInitialAuxiliaryHydration() {
  initialAuxiliaryHydrationController?.abort()
  initialAuxiliaryHydrationController = null
}

async function fetchImportHealthSummary(refresh = false) {
  if (importHealthState.loading || importHealthState.refreshing) return
  if (refresh) {
    importHealthState.refreshing = true
  } else {
    importHealthState.loading = true
  }
  importHealthState.error = ''
  try {
    const response = await fetch(importHealthSummaryUrl.value, {
      headers: refresh ? { Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded', requesttoken: requestToken.value } : { Accept: 'application/json' },
      method: refresh ? 'POST' : 'GET',
      body: refresh ? new URLSearchParams({ requesttoken: requestToken.value }) : undefined,
      credentials: 'same-origin',
    })
    if (!response.ok) {
      throw new Error(`Import health request failed: ${response.status}`)
    }
    importHealthState.summary = await response.json()
    importHealthState.loaded = true
  } catch (error) {
    importHealthState.error = error?.message || String(error)
  } finally {
    importHealthState.loading = false
    importHealthState.refreshing = false
  }
}

async function loadImportHealthSummary(event) {
  if (event && event.currentTarget && event.currentTarget.open !== true) return
  if (importHealthState.loaded || importHealthState.loading) return
  await fetchImportHealthSummary(false)
}

async function refreshImportHealthSummary() {
  await fetchImportHealthSummary(true)
}

async function submitFiltersAjax(event, scheduled = null) {
  const form = event?.currentTarget?.tagName === 'FORM' ? event.currentTarget : event?.currentTarget?.form
  if (!form && !scheduled?.params) return
  const params = normalizedReviewParams(scheduled?.params ?? buildFilterParams(form))
  const generation = scheduled?.generation ?? catalogueRequest.advance()
  if (!catalogueRequest.isCurrent(generation)) return
  navigation.remember(params)
  if (isHome.value || isStatistics.value || isShelves.value) {
    submitCapturedFilterFallback(params, catalogueRootUrl.value)
    return
  }
  cancelBrowseTotalWarmup()
  const requestParams = new URLSearchParams(params)
  if (scheduled?.clearingFilters && !catalogueState.sharedCatalogue && !freshCatalogueTotal('')) requestParams.set('includeTotal', '1')
  const query = requestParams.toString()
  const endpointQuery = query ? `?${query}` : ''
  const requestedReviewDestination = hasCanonicalReviewDestination(params)
  const historyMode = scheduled?.historyMode ?? (requestedReviewDestination ? 'push' : 'replace')
  const historyTraversal = scheduled?.historyTraversal === true
  abortInitialAuxiliaryHydration()
  const signal = catalogueRequest.start()
  catalogueRequestState.loading = true
  const searching = params.has('q') && (form?.classList.contains('library-catalogue-search')
    || params.get('q') !== catalogueState.activeFilters.q
    || (params.get('searchScope') || '') !== (catalogueState.activeFilters.searchScope || ''))
  if (searching) catalogueRequestState.activity = t('library', 'Searching…')
  else if (params.has('page') || params.has('cursor') || historyTraversal || event?.currentTarget?.name === 'sort') {
    catalogueRequestState.activity = t('library', 'Loading results…')
  } else catalogueRequestState.activity = t('library', 'Applying filters…')
  catalogueRequestState.error = ''
  catalogueRequestState.completed = false
  try {
    const responsePromise = fetch(catalogueEndpointUrl.value + endpointQuery, {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin',
      signal,
    })
    const prefetchedTotal = prefetchCommonCatalogueTotal(params, signal)
    const response = await responsePromise
    if (!catalogueRequest.isCurrent(generation)) return
    if (!response.ok) {
      if (historyTraversal) {
        submitCapturedFilterFallback(params)
      } else if (requestedReviewDestination) {
        catalogueRequestState.error = t('library', 'Could not load this review queue. Try again.')
      } else {
        catalogueRequestState.error = t('library', 'Could not update the catalogue. Try again.')
      }
      return
    }
    const nextState = await response.json()
    if (!catalogueRequest.isCurrent(generation)) return
    applyCatalogueState(nextState)
    rememberSearchLowerBound()
    if (scheduled?.clearingFilters && !catalogueState.sharedCatalogue) {
      if (pagination.value.total === null) void hydrateCatalogueTotal()
      else catalogueTotalCache.set('', { total: pagination.value.total, at: Date.now() })
    } else if (prefetchedTotal) {
      void prefetchedTotal.then(() => {
        if (catalogueRequest.isCurrent(generation)) void hydrateCatalogueTotal()
      })
    } else {
      scheduleCatalogueTotal()
    }
    if (!requestedReviewDestination) scheduleBrowseTotalWarmup()
    void hydrateReviewCounts()
    catalogueRequestState.completed = true
    if (historyMode !== 'none') {
      navigation.writeCatalogue(params, historyMode)
      if (sidebarOpen.value) closeDetailsDrawer({ historyMode: 'none' })
    }
    return generation
  } catch (error) {
    if (catalogueRequest.isCurrent(generation) && error?.name !== 'AbortError') {
      if (historyTraversal) submitCapturedFilterFallback(params)
      else if (requestedReviewDestination) catalogueRequestState.error = t('library', 'Could not load this review queue. Try again.')
      else catalogueRequestState.error = t('library', 'Could not update the catalogue. Try again.')
    }
  } finally {
    if (catalogueRequest.isCurrent(generation)) {
      catalogueRequest.finish(generation)
      catalogueRequestState.loading = false
    }
  }
}

function detailDestination(href) {
  const target = new URL(href, window.location.href)
  if (target.origin !== window.location.origin || target.pathname !== window.location.pathname) return null
  const id = target.searchParams.get('details')
  if (!id || !/^[1-9][0-9]*$/u.test(id)) return null
  return { id, grant: Number(target.searchParams.get('grant') || 0), href: target.href }
}

function openCatalogueBook(event) {
  if (!isCatalogueLinkActivation(event) || event.currentTarget.target === '_blank') return
  if (openDetailsInCatalogue(event.currentTarget.href)) event.preventDefault()
}

function openDetailsInCatalogue(href, returnToSearch = false) {
  const book = detailDestination(href)
  if (!book) return false
  const source = detailsReturnContext(catalogueRootUrl.value, book.href).url
  // The card belongs to the currently displayed page. Stop a pending refresh
  // from replacing that page underneath the book the user chose.
  if (catalogueRequestState.loading) {
    catalogueRequest.advance()
    catalogueRequestState.loading = false
    Object.assign(activeFilters, catalogueState.activeFilters)
    navigation.remember(navigation.readLocation().params)
  }
  closeDetailsDrawer({ historyMode: 'none', restoreFocus: false })
  history.replaceState(history.state, '', source)
  history.pushState(null, '', book.href)
  detailsVisit = { book, source: new URL(source, window.location.href).href, changed: false, returnToSearch }
  inlineBook.value = book
  void nextTick(() => fullDetails.value?.focusReturnLink())
  return true
}

function openNeighborInPlace(href) {
  const book = detailDestination(href)
  if (!book || !inlineBook.value) return false
  history.replaceState(null, '', book.href)
  detailsVisit.book = book
  inlineBook.value = book
  void nextTick(() => fullDetails.value?.focusReturnLink())
  return true
}

function backToCatalogue(event) {
  if (!inlineBook.value || !isCatalogueLinkActivation(event)) return
  event.preventDefault()
  history.back()
}

function restoreInlineDetails() {
  if (!detailsVisit) return false
  if (window.location.href === detailsVisit.book.href) {
    if (!inlineBook.value) {
      inlineBook.value = detailsVisit.book
      void nextTick(() => fullDetails.value?.focusReturnLink())
    }
    return true
  }
  if (!inlineBook.value) return false
  if (fullDetails.value?.canLeave() === false) {
    history.forward()
    return true
  }
  inlineBook.value = null
  if (window.location.href !== detailsVisit.source) return false
  void nextTick(() => {
    if (detailsVisit.returnToSearch) quickSearchInput.value?.focus()
    else browsePosition.restore()
  })
  if (detailsVisit.changed) {
    detailsVisit.changed = false
    void submitFiltersAjax(null, {
      params: navigation.readLocation().params, historyMode: 'none', historyTraversal: true,
    })
  }
  return true
}

function restoreCatalogueFromHistory() {
  if (restoreInlineDetails()) return
  const { itemId: requestedId, itemGrant = 0, params } = navigation.readLocation()
  if (requestedId === null) closeDetailsDrawer({ historyMode: 'none' })
  else selectSidebarItem(requestedId, { historyMode: 'none', grant: itemGrant, seed: items.value.find((item) => Number(item.id) === requestedId) || null })
  submitFiltersAjax(null, {
    params: normalizedReviewParams(params),
    generation: catalogueRequest.advance(),
    historyMode: 'none',
    historyTraversal: true,
  })
}

function submitCapturedFilterFallback(params, action = window.location.pathname) {
  const fallback = document.createElement('form')
  fallback.method = 'get'
  fallback.action = action
  fallback.hidden = true
  for (const [name, value] of params.entries()) {
    const input = document.createElement('input')
    input.type = 'hidden'
    input.name = name
    input.value = value
    fallback.appendChild(input)
  }
  document.body.appendChild(fallback)
  fallback.submit()
  fallback.remove()
}

function submitFiltersNow(formOrEvent, params = null, generation = null) {
  if (params === null) {
    void submitFiltersAjax(formOrEvent)
    return
  }
  void submitFiltersAjax({ currentTarget: formOrEvent }, { params, generation })
}

async function applyPublicationFilter(form, publication = publicationSearch.value) {
  activeFilters.publication = String(publication || '').trim()
  publicationSearch.value = activeFilters.publication
  publicationSearchFocused.value = false
  await nextTick()
  void submitFiltersAjax({ currentTarget: form })
}

function applyFiltersWithPublication(event) { void applyPublicationFilter(event.currentTarget) }
function selectPublicationSuggestion(publication, event) { void applyPublicationFilter(event.currentTarget.form, publication) }

async function applySearchFilters(form, scope = null) {
  closeTitleSuggestions()
  activeFilters.q = String(quickSearch.value || '').trim()
  activeFilters.publication = String(publicationSearch.value || '').trim()
  activeFilters.publisher = String(publisherSearch.value || '').trim()
  activeFilters.creator = String(creatorSearch.value || '').trim()
  activeFilters.subject = String(subjectSearch.value || '').trim()
  activeFilters.folder = String(folderSearch.value || '').trim()
  activeFilters.year = String(yearSearch.value || '').trim()
  publicationSearchFocused.value = false
  publisherSearchFocused.value = false
  creatorSearchFocused.value = false
  subjectSearchFocused.value = false
  folderSearchFocused.value = false
  yearSearchFocused.value = false
  await nextTick()
  if (scope === null) void submitFiltersAjax({ currentTarget: form })
  else {
    const params = buildFilterParams(form)
    if (params.get('q')) params.set('searchScope', scope)
    void submitFiltersAjax(null, { params })
  }
}
async function applyFacetFilter(form, facet, value) {
  activeFilters[facet] = String(value || '').trim()
  if (facet === 'creator') { creatorSearch.value = activeFilters.creator; creatorSearchFocused.value = false }
  else if (facet === 'publisher') { publisherSearch.value = activeFilters.publisher; publisherSearchFocused.value = false }
  else if (facet === 'subject') { subjectSearch.value = activeFilters.subject; subjectSearchFocused.value = false }
  else if (facet === 'folder') { folderSearch.value = activeFilters.folder; folderSearchFocused.value = false }
  else if (facet === 'classification') { classificationSearch.value = activeFilters.classification; classificationSearchFocused.value = false }
  else if (facet === 'tag') { tagSearch.value = activeFilters.tag; tagSearchFocused.value = false }
  else { yearSearch.value = activeFilters.year; yearSearchFocused.value = false }
  suggestionActiveIndexes[facet] = -1
  await nextTick()
  void submitFiltersAjax({ currentTarget: form })
}
function applyAllSearchFilters(event) { void applySearchFilters(event.currentTarget) }
function selectCreatorSuggestion(creator, event) { void applyFacetFilter(event.currentTarget.form, 'creator', creator) }
function selectPublisherSuggestion(publisher, event) { void applyFacetFilter(event.currentTarget.form, 'publisher', publisher) }
function selectClassificationSuggestion(classification, event) { void applyFacetFilter(event.currentTarget.form, 'classification', classification) }
function selectTagSuggestion(tag, event) { void applyFacetFilter(event.currentTarget.form, 'tag', tag) }
function selectFolderSuggestion(folder, event) { void applyFacetFilter(event.currentTarget.form, 'folder', folder) }
function applySubjectFilter(form, subject = subjectSearch.value) {
  window.clearTimeout(subjectSuggestionTimer)
  subjectSuggestionController?.abort()
  subjectSuggestionController = null
  void applyFacetFilter(form, 'subject', subject)
}
function applySubjectSearch(event) { applySubjectFilter(event.currentTarget.form) }
function selectSubjectSuggestion(subject, event) { applySubjectFilter(event.currentTarget.form, subject) }
function selectYearSuggestion(year, event) { void applyFacetFilter(event.currentTarget.form, 'year', year) }

const suggestionActiveIndexes = reactive({
  publisher: -1,
  publication: -1,
  year: -1,
  creator: -1,
  tag: -1,
  folder: -1,
  subject: -1,
  classification: -1,
})
function suggestionOptions(facet) {
  if (facet === 'publisher') return publisherSuggestions.value
  if (facet === 'publication') return publicationSuggestions.value
  if (facet === 'year') return yearSuggestions.value
  if (facet === 'creator') return creatorSuggestions.value
  if (facet === 'tag') return tagSuggestions.value
  if (facet === 'folder') return folderSuggestions.value
  if (facet === 'subject') return subjectSuggestions.value
  if (facet === 'classification') return classificationSuggestions.value
  return []
}
const facetInputs = { publication: publicationSearch, publisher: publisherSearch, creator: creatorSearch, folder: folderSearch, subject: subjectSearch, classification: classificationSearch, tag: tagSearch, year: yearSearch }
function facetGeneration(facet) {
  if (facet === 'publication') return publicationSuggestionGeneration
  if (facet === 'publisher') return publisherSuggestionGeneration
  if (facet === 'creator') return creatorSuggestionGeneration
  if (facet === 'folder') return folderSuggestionGeneration
  if (facet === 'subject') return subjectSuggestionGeneration
  if (facet === 'classification') return classificationSuggestionGeneration
  if (facet === 'tag') return tagSuggestionGeneration
  if (facet === 'year') return yearSuggestionGeneration
}
function retryFacet(facet) {
  const query = facetInputs[facet].value.trim(), generation = facetGeneration(facet)
  if (facet === 'publication') void fetchPublicationSuggestions(query, generation)
  else void fetchFacetSuggestions(facet, query, generation)
}
for (const facet of Object.keys(facetInputs)) watch(() => suggestionOptions(facet), options => { suggestionActiveIndexes[facet] = options.length ? 0 : -1 })
function suggestionOptionId(scope, facet, index) { return `library-${scope}-${facet}-suggestion-${index}` }
function activeSuggestionId(scope, facet) {
  const index = suggestionActiveIndexes[facet]
  const focused = { publication: publicationSearchFocused, publisher: publisherSearchFocused, year: yearSearchFocused, creator: creatorSearchFocused, tag: tagSearchFocused, folder: folderSearchFocused, subject: subjectSearchFocused, classification: classificationSearchFocused }
  return focused[facet].value && index >= 0 ? suggestionOptionId(scope, facet, index) : undefined
}
function setFacetSuggestionFocus(facet, focused) {
  if (facet === 'publisher') publisherSearchFocused.value = focused
  else if (facet === 'publication') publicationSearchFocused.value = focused
  else if (facet === 'year') yearSearchFocused.value = focused
  else if (facet === 'creator') creatorSearchFocused.value = focused
  else if (facet === 'tag') tagSearchFocused.value = focused
  else if (facet === 'folder') folderSearchFocused.value = focused
  else if (facet === 'subject') subjectSearchFocused.value = focused
  else if (facet === 'classification') classificationSearchFocused.value = focused
  if (!focused) suggestionActiveIndexes[facet] = -1
}
function openSuggestionFacet(facet) {
  suggestionActiveIndexes[facet] = suggestionOptions(facet).length ? 0 : -1
  setFacetSuggestionFocus(facet, true)
}
function selectSuggestionValue(facet, value, form) {
  if (facet === 'publication') void applyPublicationFilter(form, value)
  else if (facet === 'subject') applySubjectFilter(form, value)
  else void applyFacetFilter(form, facet, value)
}
function handleSuggestionKeydown(event, facet) {
  if (event.key === 'Enter' && (suggestionStatus[facet].loading || suggestionStatus[facet].error)) { event.preventDefault(); return }
  const options = suggestionOptions(facet)
  if (event.key === 'Escape') {
    setFacetSuggestionFocus(facet, false)
    return
  }
  if (!['ArrowDown', 'ArrowUp', 'Enter'].includes(event.key) || options.length === 0) return
  if (event.key === 'Enter') {
    const index = suggestionActiveIndexes[facet]
    if (index < 0) return
    event.preventDefault()
    selectSuggestionValue(facet, options[index], event.currentTarget.form)
    return
  }
  event.preventDefault()
  setFacetSuggestionFocus(facet, true)
  const current = suggestionActiveIndexes[facet]
  const delta = event.key === 'ArrowDown' ? 1 : -1
  suggestionActiveIndexes[facet] = current < 0 ? (delta > 0 ? 0 : options.length - 1) : (current + delta + options.length) % options.length
  nextTick(() => document.getElementById(event.target.getAttribute('aria-activedescendant'))?.scrollIntoView({ block: 'nearest' }))
}

function filterChipRemoveParams(key) {
  const params = new URLSearchParams()
  const query = key === 'q' ? '' : activeFilters.q
  for (const [param, value] of Object.entries(activeFilters)) {
    const normalized = String(value || '').trim()
    const defaultSort = param === 'sort' && (isDefaultCatalogueSort(normalized, query) || (!query && normalized === 'relevance'))
    if (normalized !== '' && param !== key && !(param === 'searchScope' && !query) && !defaultSort && !(param === 'view' && normalized === 'compact')) {
      params.set(param, normalized)
    }
  }
  if (key.startsWith('subjectFilters:')) {
    const label = key.slice('subjectFilters:'.length)
    setSubjectFilters(params, [activeFilters.subject, ...subjectFilters(activeFilters.subjectFilters).filter(value => value !== label)])
  }
  return params
}

function acceptTitleCorrection() {
  const params = filterChipRemoveParams('')
  params.set('q', titleCorrection.value)
  void submitFiltersAjax(null, { params })
}

function broadenSearch() {
  const params = filterChipRemoveParams('searchScope')
  params.set('q', broadenedQuery.value)
  void submitFiltersAjax(null, { params })
}

function filterChipRemoveUrl(key) {
  const query = filterChipRemoveParams(key).toString()
  return `${catalogueRootUrl.value}${query ? `?${query}` : ''}`
}

function removeFilterChip(key) {
  const params = filterChipRemoveParams(key)
  if (key.startsWith('subjectFilters:')) {
    activeFilters.subject = params.get('subject') || ''
    activeFilters.subjectFilters = params.get('subjectFilters') || ''
  } else activeFilters[key] = key === 'sort' ? (activeFilters.q ? 'relevance' : 'title') : (key === 'view' ? 'compact' : '')
  void submitFiltersAjax(null, {
    params,
    generation: catalogueRequest.advance(),
  })
}

function clearAllFilterParams() {
  const params = new URLSearchParams()
  if (activeFilters.share) params.set('share', activeFilters.share)
  if (activeFilters.sharedFolder) params.set('sharedFolder', activeFilters.sharedFolder)
  if (activeFilters.sort && !['title', 'relevance'].includes(activeFilters.sort)) params.set('sort', activeFilters.sort)
  if (activeFilters.view && activeFilters.view !== 'compact') params.set('view', activeFilters.view)
  return params
}

function clearAllFiltersUrl() {
  const query = clearAllFilterParams().toString()
  return `${catalogueRootUrl.value}${query ? `?${query}` : ''}`
}

function clearAllFilters() {
  const params = clearAllFilterParams()
  for (const key of Object.keys(activeFilters)) {
    if (!['sort', 'view', 'share', 'sharedFolder'].includes(key)) activeFilters[key] = activeFilterDefaults[key]
  }
  void submitFiltersAjax(null, {
    params,
    generation: catalogueRequest.advance(),
    clearingFilters: true,
  })
  if (!isHome.value && !isShelves.value) {
    nextTick(() => { catalogueHeadingElement.value?.focus?.() })
  }
}

function clearFilterGroupParams(groupKey) {
  const group = filterGroups.find((candidate) => candidate.key === groupKey)
  const groupKeys = new Set(group?.keys || [])
  const params = new URLSearchParams()
  for (const [param, value] of Object.entries(activeFilters)) {
    const normalized = String(value || '').trim()
    if (normalized !== '' && !groupKeys.has(param) && !(param === 'sort' && isDefaultCatalogueSort(normalized)) && !(param === 'view' && normalized === 'compact')) {
      params.set(param, normalized)
    }
  }
  params.delete('page')
  return params
}

function clearFilterGroupUrl(groupKey) {
  const params = clearFilterGroupParams(groupKey)
  const query = params.toString()
  return `${catalogueRootUrl.value}${query ? `?${query}` : ''}`
}

function clearFilterGroup(groupKey) {
  const group = filterGroups.find((candidate) => candidate.key === groupKey)
  if (!group) return
  const params = clearFilterGroupParams(groupKey)
  for (const key of group.keys) activeFilters[key] = activeFilterDefaults[key]
  void submitFiltersAjax(null, {
    params,
    generation: catalogueRequest.advance(),
  })
}

function selectReviewQueue(queue) {
  reviewApplyState.message = ''
  reviewApplyState.error = ''
  const params = new URL(queue.href, window.location.origin).searchParams
  void submitFiltersAjax(null, {
    params,
    generation: catalogueRequest.advance(),
  })
}

function clearSearchUrl() {
  return filterChipRemoveUrl('q')
}

const smartViewCounts = computed(() => catalogueState.smartViewCounts || {})
const smartViewCountsPending = computed(() => new Set(catalogueState.smartViewCountsPending || []))
function reviewQueueCount(countKey) {
  if (smartViewCountsPending.value.has(countKey) || !Object.prototype.hasOwnProperty.call(smartViewCounts.value, countKey)) return '—'
  return Number(smartViewCounts.value[countKey] || 0)
}
const currentSavableFilters = computed(() => {
  const filters = {}
  for (const [key, value] of Object.entries(activeFilters)) {
    const normalized = String(value || '').trim()
    if (normalized !== '' && !(key === 'sort' && isDefaultCatalogueSort(normalized))) {
      filters[key] = normalized
    }
  }
  return filters
})
const currentSavableFiltersJson = computed(() => JSON.stringify(currentSavableFilters.value))
const canSaveCurrentView = computed(() => !activeFilters.statistic && Object.keys(currentSavableFilters.value).some(key => key !== 'view'))
const smartViews = computed(() => [
  { key: 'recently-opened', label: 'Recently opened', description: 'Continue from the publications you opened through Library.', query: 'recentlyOpened=1&sort=lastOpened', filters: { recentlyOpened: '1', sort: 'lastOpened' } },
  { key: 'starred', label: 'Favorites', description: 'Your marked publications and reference items.', query: 'starred=1', filters: { starred: '1' } },
  { key: 'to-read', label: 'To read', description: 'Publications queued for later.', query: 'workflowStatus=to-read', filters: { workflowStatus: 'to-read' } },
  { key: 'reading', label: 'Reading', description: 'Publications currently in progress.', query: 'workflowStatus=reading', filters: { workflowStatus: 'reading' } },
  { key: 'finished', label: 'Finished', description: 'Completed publications.', query: 'workflowStatus=finished', filters: { workflowStatus: 'finished' } },
  { key: 'needs-action', label: 'Needs action', description: 'Items that need a cleanup or follow-up decision.', query: 'workflowStatus=needs-action', filters: { workflowStatus: 'needs-action' } },
  { key: 'needs-metadata', label: 'Needs details', description: 'Items with missing core fields, extraction errors, or filename-only metadata.', query: 'needsMetadata=1', filters: { needsMetadata: '1' } },
  { key: 'scanner-conflicts', label: 'Suggested updates', description: 'Rows where current metadata has a suggested update.', query: 'scannerConflicts=1', filters: { scannerConflicts: '1' } },
  { key: 'metadata-errors', label: 'Metadata errors', description: 'Files whose metadata extraction needs review.', query: 'status=metadata_error', filters: { status: 'metadata_error' } },
  { key: 'placeholder-covers', label: 'Placeholder covers', description: 'Likely placeholder-cover candidates without a manual cover override.', query: 'coverReview=placeholder', filters: { coverReview: 'placeholder' } },
  { key: 'no-creator', label: 'No creator', description: 'Publications without creator metadata.', query: 'noCreator=1', filters: { noCreator: '1' } },
  { key: 'no-publication', label: 'No publication/series', description: 'Items without publication, series, periodical or collection metadata.', query: 'noPublication=1', filters: { noPublication: '1' } },
  { key: 'missing-date', label: 'Missing date', description: 'Items without a publication date or year.', query: 'noDate=1', filters: { noDate: '1' } },
  { key: 'title-from-filename', label: 'Filename-derived title', description: 'Rows whose title still comes from filename/path parsing.', query: 'titleFromFilename=1', filters: { titleFromFilename: '1' } },
  { key: 'weak-filename-metadata', label: 'Needs details', description: 'Items whose metadata still depends on filename/folder parsing.', query: 'weakMetadata=filename', filters: { weakMetadata: 'filename' } },
  { key: 'no-description', label: 'No description', description: 'Rows without summary or description text.', query: 'noDescription=1', filters: { noDescription: '1' } },
  { key: 'unsupported-containers', label: 'Unsupported archive/container', description: 'Archive/container formats that Library cannot inspect deeply yet.', query: 'unsupportedContainer=1', filters: { unsupportedContainer: '1' } },
  { key: 'unreviewed-imports', label: 'Unreviewed imports', description: 'Scanner-created catalogue rows not yet touched by user review.', query: 'unreviewedImports=1', filters: { unreviewedImports: '1' } },
])

const weakMetadataDashboardRows = computed(() => [
  { key: 'no-creator', label: 'Missing creator', description: 'Creator field is empty.', filters: { noCreator: '1' } },
  { key: 'no-publication', label: 'Missing publication/series', description: 'No publication, series, periodical or collection.', filters: { noPublication: '1' } },
  { key: 'missing-date', label: 'Missing date', description: 'No publication year/date is indexed.', filters: { noDate: '1' } },
  { key: 'title-from-filename', label: 'Filename-derived title', description: 'Title was inferred from the source path.', filters: { titleFromFilename: '1' } },
  { key: 'weak-filename-metadata', label: 'Filename/path-derived metadata', description: 'At least one indexed field still depends on filename parsing.', filters: { weakMetadata: 'filename' } },
  { key: 'placeholder-covers', label: 'Placeholder cover', description: 'Likely placeholder-cover candidates.', filters: { coverReview: 'placeholder' } },
  { key: 'scanner-conflicts', label: 'Suggested updates', description: 'Current metadata has a suggested update.', filters: { scannerConflicts: '1' } },
  { key: 'metadata-errors', label: 'Metadata extraction error', description: 'Scanner recorded a metadata extraction error.', filters: { status: 'metadata_error' } },
  { key: 'no-description', label: 'No description', description: 'No summary/description text is indexed.', filters: { noDescription: '1' } },
  { key: 'unsupported-containers', label: 'Unsupported archive/container', description: 'Container type needs manual inspection or future extractor support.', filters: { unsupportedContainer: '1' } },
])

function setViewMode(nextMode) {
  if (!viewModes.includes(nextMode)) return
  activeFilters.view = nextMode
  const params = new URLSearchParams()
  for (const [key, value] of Object.entries(canonicalReviewFilters(activeFilters))) {
    const normalized = String(value || '').trim()
    if (normalized !== '' && !(key === 'sort' && isDefaultCatalogueSort(normalized)) && !(key === 'view' && normalized === 'compact')) {
      params.set(key, normalized)
    }
  }
  params.delete('page')
  void submitFiltersAjax(null, {
    params,
    generation: catalogueRequest.advance(),
  })
}

function smartViewUrl(filters) {
  const params = normalizedReviewParams(window.location.search)
  for (const key of Object.keys(filterLabels)) {
    params.delete(key)
  }
  params.delete('page')
  for (const [key, value] of Object.entries(filters)) {
    const normalized = key === 'view' ? normalizeCatalogueView(value) : String(value || '').trim()
    if (normalized !== '' && !(key === 'view' && normalized === 'compact')) {
      params.set(key, normalized)
    }
  }
  const query = params.toString()
  return query ? `?${query}` : '?'
}

const pinBusy = ref(false)
const pinError = ref('')
async function togglePin(collection) {
  if (pinBusy.value) return
  pinBusy.value = true
  pinError.value = ''
  try {
    const response = await fetch(generateUrl('/apps/library/collections/{id}/pin', { id: collection.id }), {
      method: 'POST', credentials: 'same-origin',
      headers: { requesttoken: requestToken.value, 'Content-Type': 'application/json' },
      body: JSON.stringify({ pinned: !collection.pinned }),
    })
    if (!response.ok) throw new Error()
    const result = await response.json()
    const current = savedCollections.value.find(row => row.id === collection.id)
    if (current) current.pinned = result.pinned
  } catch { pinError.value = t('library', 'Could not update the shortcut. Try again.') }
  finally { pinBusy.value = false }
}
function savedCollectionUrl(filters) {
  return catalogueRootUrl.value + '?' + new URLSearchParams(filters || {}).toString()
}

function collectionMatchesActiveFilters(filters) {
  const collectionFilters = filters && typeof filters === 'object' ? filters : {}
  const entries = Object.entries(collectionFilters).filter(([, value]) => String(value ?? '').trim() !== '')
  if (entries.length === 0) return false
  return entries.every(([key, value]) => String(activeFilters[key] ?? '') === String(value ?? ''))
}

function savedCollectionDeleteUrl(collectionId) {
  return savedCollectionDeleteBaseUrl.value.replace('__COLLECTION_ID__', encodeURIComponent(String(collectionId || '0')))
}

async function submitSavedCollectionDelete(collectionId) {
  if (!await confirmAction(t('library', 'Delete this saved search? Books and files are kept.'), t('library', 'Delete collection'))) return
  if (!requestToken.value) return
  const form = document.createElement('form')
  form.method = 'post'
  form.action = savedCollectionDeleteUrl(collectionId)
  form.className = 'library-navigation-saved-collection-delete-form'
  const token = document.createElement('input')
  token.type = 'hidden'
  token.name = 'requesttoken'
  token.value = requestToken.value
  form.appendChild(token)
  document.body.appendChild(form)
  form.submit()
}

function upper(value) {
  return String(value || '').toUpperCase()
}

function tagsFor(item) {
  return item.nextcloudTags || []
}

function publicationFilterUrl(publication) {
  const params = normalizedReviewParams(window.location.search)
  params.set('publication', publication)
  params.set('sort', 'publication')
  params.delete('page')
  return `?${params.toString()}`
}

function publicationLandingUrl(publication) {
  const summary = publicationSummaries.value.find((entry) => entry.publication === publication)
  return summary?.publicationLandingUrl || `/apps/library/publications/${encodeURIComponent(publication)}`
}

function yearLandingUrl(year) {
  return catalogueState.publicationYearLandingUrls?.[year] || `/apps/library/years/${encodeURIComponent(year)}`
}

function creatorLandingUrl(creator) {
  return catalogueState.creatorLandingUrls?.[creator] || `/apps/library/creators/${encodeURIComponent(creator)}`
}

function navigateToSelected(event) {
  const url = event?.target?.value || ''
  if (url) {
    window.location.href = url
  }
}

function cardContext(item) {
  const publication = String(item?.publication || '').trim()
  const date = String(item?.publicationDate || '').trim()
  if (publication && date) return `${publication} · ${date}`
  return publication || date
}

function isEditableShortcutTarget(target) {
  const tagName = String(target?.tagName || '').toLowerCase()
  return target?.isContentEditable || ['input', 'select', 'textarea', 'button'].includes(tagName)
}

function focusQuickSearchShortcut(event) {
  if (event.key !== '/' || event.metaKey || event.ctrlKey || event.altKey || event.shiftKey || isEditableShortcutTarget(event.target)) {
    return
  }
  event.preventDefault()
  quickSearchInput.value?.focus()
  quickSearchInput.value?.select?.()
}

async function clearQuickSearchShortcut(event) {
  if (event.key !== 'Escape' || document.activeElement !== quickSearchInput.value || activeFilters.q === '') {
    return
  }
  event.preventDefault()
  quickSearch.value = ''
  activeFilters.q = ''
  await nextTick()
  submitFiltersNow({ currentTarget: quickSearchInput.value })
}

function handleDrawerKeyboardShortcuts(event) {
  if (!sidebarOpen.value || event.metaKey || event.ctrlKey || event.altKey) {
    return false
  }
  if (event.key === 'Escape') {
    event.preventDefault()
    closeDetailsDrawer()
    return true
  }
  if (event.key === 'Tab' && sidebarIsMobile.value) {
    // NcAppSidebar already traps focus on its small-mobile breakpoint. The
    // boundary fallback below only covers its wider mobile sidebar layout.
    if (sidebarComponent.value?.focusTrap) return false
    const root = sidebarComponent.value?.$refs?.sidebar || sidebarComponent.value?.$el || sidebarComponent.value
    const focusable = [...(root?.querySelectorAll?.('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])') || [])]
      .filter((element) => !element.hidden && element.getAttribute('aria-hidden') !== 'true')
    if (focusable.length === 0) return false
    const first = focusable[0]
    const last = focusable[focusable.length - 1]
    if (event.shiftKey && (document.activeElement === first || !root.contains(document.activeElement))) {
      event.preventDefault()
      last.focus()
      return true
    }
    if (!event.shiftKey && (document.activeElement === last || !root.contains(document.activeElement))) {
      event.preventDefault()
      first.focus()
      return true
    }
  }
  if (isEditableShortcutTarget(event.target)) return false
  if (event.key === 'ArrowLeft' && drawerPreviousItem.value) {
    event.preventDefault()
    showDrawerItem(drawerPreviousItem.value)
    return true
  }
  if (event.key === 'ArrowRight' && drawerNextItem.value) {
    event.preventDefault()
    showDrawerItem(drawerNextItem.value)
    return true
  }
  return false
}

function handleCatalogueKeyboardShortcuts(event) {
  if (document.querySelector('dialog[open]')) return
  if (handleDrawerKeyboardShortcuts(event)) return
  focusQuickSearchShortcut(event)
  clearQuickSearchShortcut(event)
}

onMounted(() => {
  if (curationOpen.value || batchLookupOpen.value || isAuthors.value || isSeries.value || isSubjects.value || isLists.value || isInference.value || isDuplicates.value || isDetails.value) return
  void hydrateLanding()
  window.addEventListener('keydown', handleCatalogueKeyboardShortcuts)
  window.addEventListener('popstate', restoreCatalogueFromHistory)
  sidebarMobileQuery = window.matchMedia?.('(max-width: 1023px)') || null
  updateSidebarMobileState()
  if (sidebarMobileQuery?.addEventListener) sidebarMobileQuery.addEventListener('change', updateSidebarMobileState)
  else sidebarMobileQuery?.addListener?.(updateSidebarMobileState)
  const { itemId: initialItemId, itemGrant = 0 } = navigation.readLocation()
  if (initialItemId !== null) {
    selectSidebarItem(initialItemId, { historyMode: 'none', grant: itemGrant, seed: items.value.find((item) => Number(item.id) === initialItemId) || null })
  }
  initialAuxiliaryHydrationFrame = window.requestAnimationFrame(() => {
    initialAuxiliaryHydrationFrame = null
    void hydrateInitialAuxiliaryState()
    rememberSearchLowerBound()
    scheduleCatalogueTotal()
  })
})

onBeforeUnmount(() => {
  sidebarUnmounting = true
  drawerFocusRestore.cancel()
  window.removeEventListener('keydown', handleCatalogueKeyboardShortcuts)
  window.removeEventListener('popstate', restoreCatalogueFromHistory)
  window.clearTimeout(publicationSuggestionTimer)
  window.clearTimeout(creatorSuggestionTimer)
  window.clearTimeout(subjectSuggestionTimer)
  window.clearTimeout(yearSuggestionTimer)
  publicationSuggestionController?.abort()
  creatorSuggestionController?.abort()
  subjectSuggestionController?.abort()
  yearSuggestionController?.abort()
  catalogueRequest.advance()
  cancelBrowseTotalWarmup()
  if (initialAuxiliaryHydrationFrame !== null) window.cancelAnimationFrame(initialAuxiliaryHydrationFrame)
  initialAuxiliaryHydrationFrame = null
  initialAuxiliaryHydrationController?.abort()
  reviewCountHydrationController?.abort()
  window.clearTimeout(catalogueTotalTimer)
  catalogueTotalController?.abort()
  catalogueTotalController = null
  languageRequest?.controller.abort()
  landingHydrationController?.abort()
  landingHydrationController = null
  sidebarRequest.advance()
  if (sidebarMobileQuery?.removeEventListener) sidebarMobileQuery.removeEventListener('change', updateSidebarMobileState)
  else sidebarMobileQuery?.removeListener?.(updateSidebarMobileState)
  sidebarMobileQuery = null
  pendingSidebarFocusRestore = null
})

const starPending = reactive({})
const starErrors = reactive({})

async function toggleStar(item, event) {
  const form = event?.currentTarget?.closest?.('form') || event?.currentTarget
  if (!form || !item?.starUrl || starPending[item.id]) return
  const previous = Boolean(item.starred)
  starPending[item.id] = true
  starErrors[item.id] = ''
  item.starred = !previous
  try {
    const response = await fetch(item.starUrl, {
      method: 'POST',
      body: new FormData(form),
      credentials: 'same-origin',
    })
    if (!response.ok) {
      item.starred = previous
      starErrors[item.id] = t('library', 'Could not update star. Try again.')
    }
  } catch (_error) {
    item.starred = previous
    starErrors[item.id] = t('library', 'Could not update star. Try again.')
  } finally {
    starPending[item.id] = false
  }
}

</script>

<template>
  <NcContent app-name="library">
    <NcAppNavigation :aria-label="t('library', 'Library navigation')">
      <template #list>
        <NcAppNavigationList>
          <li class="library-navigation-group-label library-navigation-group-label--first"><h2>{{ t('library', 'Library') }}</h2></li>
          <NcAppNavigationItem v-for="destination in catalogueNavigation.slice(0, 5)" :key="destination.key" :active="!curationOpen && !batchLookupOpen && destination.active" :href="destination.href" :name="destination.name">
            <template #icon><NavigationIcon :name="destination.key" /></template>
          </NcAppNavigationItem>
          <NcAppNavigationItem v-if="canManageCatalogue" id="library-moves-navigation" :active="filingHistory" :href="catalogueRootUrl + '?moves=1'" :name="t('library', 'Moves')" @click.prevent="openMoves()">
            <template #icon><NavigationIcon name="review" /></template>
          </NcAppNavigationItem>
          <li class="library-navigation-group-label"><h2>{{ t('library', 'Discover') }}</h2></li>
          <NcAppNavigationItem v-for="destination in catalogueNavigation.slice(5)" :key="destination.key" :active="!curationOpen && !batchLookupOpen && destination.active" :href="destination.href" :name="destination.name">
            <template #icon><NavigationIcon :name="destination.key" /></template>
          </NcAppNavigationItem>
          <div v-for="collection in savedCollectionNavigation" :key="collection.key" class="library-navigation-saved-collection-row">
            <NcAppNavigationItem class="library-navigation-saved-collection" :active="collection.active" :href="collection.href" :name="collection.name">
              <template #icon><NavigationIcon name="collections" /></template>
            </NcAppNavigationItem>
            <button type="button" class="library-navigation-saved-collection-delete-action" :aria-label="`${t('library', 'Delete collection')}: ${collection.rawName}`" :title="`${t('library', 'Delete collection')}: ${collection.rawName}`" @click.stop.prevent="submitSavedCollectionDelete(collection.id)">✕</button>
          </div>
          <NcAppNavigationItem :active="isAuthors" :href="`${catalogueRootUrl}?authors=1`" :name="t('library', 'Authors')"><template #icon><NavigationIcon name="authors" /></template></NcAppNavigationItem>
          <NcAppNavigationItem :active="isSeries" :href="`${catalogueRootUrl}?series=1`" :name="t('library', 'Series')"><template #icon><NavigationIcon name="series" /></template></NcAppNavigationItem>
          <NcAppNavigationItem :active="isSubjects" :href="subjectsNavigationUrl" :name="t('library', 'Subjects')"><template #icon><NavigationIcon name="genres" /></template></NcAppNavigationItem>
          <NcAppNavigationItem :href="generateUrl('/apps/library/shares')" :name="t('library', 'Shared libraries')"><template #icon><NavigationIcon name="shelves" /></template></NcAppNavigationItem>
          <li class="library-navigation-group-label"><h2>{{ t('library', 'Your lists') }}</h2></li>
          <NcAppNavigationItem :active="isLists" :href="listsUrl" :name="t('library', 'Lists')"><template #icon><NavigationIcon name="lists" /></template></NcAppNavigationItem>
          <NcAppNavigationItem v-for="list in personalListNavigation" :key="`personal-list-${list.id}`" class="library-navigation-personal-list" :href="`${listsUrl}&listId=${list.id}`" :name="list.name"><template #icon><NavigationIcon name="lists" /></template></NcAppNavigationItem>
          <li v-if="canManageCatalogue" class="library-navigation-tools">
            <details :open="curationOpen || batchLookupOpen || isInference || reviewActive || isDuplicates">
              <summary><NavigationIcon name="chevron" class="library-navigation-disclosure-icon" /><span>{{ t('library', 'Review and cleanup') }}</span><span v-if="reviewCount > 0" class="library-navigation-tools-count">{{ reviewCount }}</span></summary>
              <nav :aria-label="t('library', 'Review and cleanup')">
                <a :href="`${catalogueRootUrl}?curation=1`" :aria-current="curationOpen ? 'page' : undefined"><NavigationIcon name="review" /><span>{{ t('library', 'Review and organise') }}</span></a>
                <a :href="`${catalogueRootUrl}?metadataLookup=1`" :aria-current="batchLookupOpen ? 'page' : undefined"><NavigationIcon name="review" /><span>{{ t('library', 'Book detail lookups') }}</span></a>
                <a :href="reviewUrl" :aria-current="reviewActive ? 'page' : undefined"><NavigationIcon name="review" /><span>{{ t('library', 'Review') }}</span></a>
                <a :href="`${catalogueRootUrl}?infer=1`" :aria-current="isInference ? 'page' : undefined"><NavigationIcon name="infer" /><span>{{ t('library', 'Extract metadata') }}</span></a>
                <a :href="`${catalogueRootUrl}?duplicates=1`" :aria-current="isDuplicates ? 'page' : undefined"><NavigationIcon name="duplicates" /><span>{{ t('library', 'Possible duplicates') }}</span></a>
                <a :href="generateUrl('/apps/library/languages')"><NavigationIcon name="languages" /><span>{{ t('library', 'Review languages') }}</span></a>
                <a :href="generateUrl('/apps/library/value-mappings')"><NavigationIcon name="mappings" /><span>{{ t('library', 'Publisher and subject names') }}</span></a>
              </nav>
            </details>
          </li>
        </NcAppNavigationList>
      </template>
      <template #footer>
        <section v-if="!curationOpen && !batchLookupOpen && !isAuthors && !isSeries && !isSubjects && !isLists && !isInference && !isDuplicates && !isDetails && !isHome && !isStatistics && !isShelves && !reviewActive" class="library-sidebar-filter-section" aria-labelledby="library-sidebar-filters-heading">
          <h2 id="library-sidebar-filters-heading">{{ t('library', 'Filters') }}</h2>
          <form method="get" class="library-filter-bar library-sidebar-filters" :aria-label="t('library', 'Catalogue search and filters')" @submit.prevent="applyAllSearchFilters">
            <input type="hidden" name="searchScope" :value="quickScope">
            <input type="hidden" name="folder" :value="activeFilters.folder">
            <input type="hidden" name="shelf" :value="activeFilters.shelf">
            <input v-for="filter in sidebarHiddenFilters" :key="`sidebar-${filter.key}`" type="hidden" :name="filter.key" :value="filter.value">
            <input v-if="activeFilters.sort && !isDefaultCatalogueSort(activeFilters.sort, catalogueState.activeFilters?.q || '')" type="hidden" name="sort" :value="activeFilters.sort">
            <input v-if="activeFilters.view && activeFilters.view !== 'compact'" type="hidden" name="view" :value="activeFilters.view">
            <fieldset class="library-filter-group" data-library-filter-group="content"><legend>{{ t('library', 'Content') }}</legend>
            <input v-if="activeFilters.language" type="hidden" name="language" :value="activeFilters.language">
            <MetadataValuePicker :model-value="activeFilters.language" kind="language" :field-label="t('library', 'Language')" :language-options="languageOptions" single @focus="loadLanguageOptions" @update:model-value="filterLanguage" />
            <label>{{ t('library', 'Title / description') }}<input v-model="quickSearch" type="search" name="q" @keydown.enter.prevent="applySearchFilters($event.currentTarget.form, 'title_description')" :placeholder="t('library', 'Search titles and descriptions')" :title="t('library', 'Search titles and descriptions')"></label>
            <div class="library-creator-filter"><label for="library-creator-search">{{ t('library', 'Author') }}</label><input id="library-creator-search" v-model="creatorSearch" type="search" name="creatorSearch" autocomplete="off" :placeholder="t('library', 'Search authors')" :title="t('library', 'Search by author name or surname (at least 3 characters), or choose a suggested author.')" role="combobox" aria-autocomplete="list" :aria-activedescendant="activeSuggestionId('desktop', 'creator')" aria-controls="library-creator-suggestions" :aria-expanded="creatorSearchFocused && creatorSuggestions.length > 0 ? 'true' : 'false'" @focus="openSuggestionFacet('creator')" @input="openSuggestionFacet('creator')" @blur="setFacetSuggestionFocus('creator', false)"  @keydown="handleSuggestionKeydown($event, 'creator')"><input type="hidden" name="creator" :value="activeFilters.creator"><small v-if="pendingDraftValue('creator')" class="library-filter-draft-state" data-library-pending-draft="creator">{{ pendingDraftText('creator') }}</small><ul v-if="creatorSearchFocused && creatorSuggestions.length > 0" id="library-creator-suggestions" class="library-creator-suggestions" role="listbox"><li v-for="(creator, index) in creatorSuggestions" :id="suggestionOptionId('desktop', 'creator', index)" :key="creator" role="option" :aria-selected="suggestionActiveIndexes.creator === index"><button type="button" class="library-creator-suggestion" @mousedown.prevent @click="selectCreatorSuggestion(creator, $event)">{{ creator }}</button></li></ul><small v-if="creatorSearchFocused && creatorSearch.trim() && creatorSearch.trim().length < 3" role="status">{{ t('library', 'Type at least {count} characters.', { count: 3 }) }}</small><small v-else-if="suggestionStatus.creator.loading" role="status">{{ t('library', 'Searching…') }}</small><p v-else-if="suggestionStatus.creator.error" role="alert">{{ suggestionStatus.creator.error }} <button type="button" @click="retryFacet('creator')">{{ t('library', 'Retry') }}</button></p><small v-else-if="creatorSearchFocused && creatorSearch.trim().length >= 3 && !creatorSuggestions.length" role="status">{{ t('library', 'No matches found.') }}</small><button type="submit" class="button secondary library-creator-apply" :class="pendingApplyClass('creator')">{{ t('library', 'Apply author') }}</button></div>
            <div class="library-subject-filter"><label for="library-subject-search">{{ t('library', 'Subject') }}</label><input id="library-subject-search" v-model="subjectSearch" type="search" name="subjectSearch" autocomplete="off" :placeholder="t('library', 'Search subjects')" :title="t('library', 'Exact subject matches only')" role="combobox" aria-autocomplete="list" :aria-activedescendant="activeSuggestionId('desktop', 'subject')" aria-controls="library-subject-suggestions" :aria-expanded="subjectSearchFocused && subjectSuggestions.length > 0 ? 'true' : 'false'" @focus="openSuggestionFacet('subject')" @input="openSuggestionFacet('subject')" @blur="setFacetSuggestionFocus('subject', false)" @keydown="handleSuggestionKeydown($event, 'subject')"><input type="hidden" name="subject" :value="activeFilters.subject"><small v-if="pendingDraftValue('subject')" class="library-filter-draft-state" data-library-pending-draft="subject">{{ pendingDraftText('subject') }}</small><ul v-if="subjectSearchFocused && subjectSuggestions.length > 0" id="library-subject-suggestions" class="library-subject-suggestions" role="listbox"><li v-for="(subject, index) in subjectSuggestions" :id="suggestionOptionId('desktop', 'subject', index)" :key="subject" role="option" :aria-selected="suggestionActiveIndexes.subject === index"><button type="button" class="library-subject-suggestion" @mousedown.prevent @click="selectSubjectSuggestion(subject, $event)">{{ subject }}</button></li></ul><small v-if="subjectSearchFocused && subjectSearch.trim() && subjectSearch.trim().length < 3" role="status">{{ t('library', 'Type at least {count} characters.', { count: 3 }) }}</small><small v-else-if="suggestionStatus.subject.loading" role="status">{{ t('library', 'Searching…') }}</small><p v-else-if="suggestionStatus.subject.error" role="alert">{{ suggestionStatus.subject.error }} <button type="button" @click="retryFacet('subject')">{{ t('library', 'Retry') }}</button></p><small v-else-if="subjectSearchFocused && subjectSearch.trim().length >= 3 && !subjectSuggestions.length" role="status">{{ t('library', 'No matches found.') }}</small><button type="button" class="button secondary library-subject-apply" :class="pendingApplyClass('subject')" @click="applySubjectSearch">{{ t('library', 'Apply subject') }}</button></div>
            <div class="library-classification-filter"><label for="library-classification-search">{{ t('library', 'Classification') }}</label><input id="library-classification-search" v-model="classificationSearch" type="search" name="classificationSearch" autocomplete="off" :placeholder="t('library', 'Search classifications')" :title="t('library', 'Exact classification matches only')" role="combobox" aria-autocomplete="list" :aria-activedescendant="activeSuggestionId('desktop', 'classification')" aria-controls="library-classification-suggestions" :aria-expanded="classificationSearchFocused && classificationSuggestions.length > 0 ? 'true' : 'false'" @focus="openSuggestionFacet('classification')" @input="openSuggestionFacet('classification')" @blur="setFacetSuggestionFocus('classification', false)" @keydown="handleSuggestionKeydown($event, 'classification')"><input type="hidden" name="classification" :value="activeFilters.classification"><ul v-if="classificationSearchFocused && classificationSuggestions.length > 0" id="library-classification-suggestions" class="library-classification-suggestions" role="listbox"><li v-for="(classification, index) in classificationSuggestions" :id="suggestionOptionId('desktop', 'classification', index)" :key="classification" role="option" :aria-selected="suggestionActiveIndexes.classification === index"><button type="button" class="library-classification-suggestion" @mousedown.prevent @click="selectClassificationSuggestion(classification, $event)">{{ classification }}</button></li></ul><small v-if="classificationSearchFocused && classificationSearch.trim() && classificationSearch.trim().length < 3" role="status">{{ t('library', 'Type at least {count} characters.', { count: 3 }) }}</small><small v-else-if="suggestionStatus.classification.loading" role="status">{{ t('library', 'Searching…') }}</small><p v-else-if="suggestionStatus.classification.error" role="alert">{{ suggestionStatus.classification.error }} <button type="button" @click="retryFacet('classification')">{{ t('library', 'Retry') }}</button></p><small v-else-if="classificationSearchFocused && classificationSearch.trim().length >= 3 && !classificationSuggestions.length" role="status">{{ t('library', 'No matches found.') }}</small><button type="submit" class="button secondary library-classification-apply" :class="pendingApplyClass('classification')">{{ t('library', 'Apply classification') }}</button></div>
            <div class="library-publisher-filter"><label for="library-publisher-search">{{ t('library', 'Publisher') }}</label><input id="library-publisher-search" v-model="publisherSearch" type="search" name="publisherSearch" autocomplete="off" :placeholder="t('library', 'Search publishers')" :title="t('library', 'Exact publisher matches only')" role="combobox" aria-autocomplete="list" aria-controls="library-publisher-suggestions" :aria-activedescendant="activeSuggestionId('desktop', 'publisher')" :aria-expanded="publisherSearchFocused && publisherSuggestions.length > 0 ? 'true' : 'false'" @focus="openSuggestionFacet('publisher')" @input="openSuggestionFacet('publisher')" @blur="setFacetSuggestionFocus('publisher', false)" @keydown="handleSuggestionKeydown($event, 'publisher')"><input type="hidden" name="publisher" :value="activeFilters.publisher"><small v-if="pendingDraftValue('publisher')" class="library-filter-draft-state" data-library-pending-draft="publisher">{{ pendingDraftText('publisher') }}</small><ul v-if="publisherSearchFocused && publisherSuggestions.length > 0" id="library-publisher-suggestions" class="library-publisher-suggestions" role="listbox"><li v-for="(publisher, index) in publisherSuggestions" :id="suggestionOptionId('desktop', 'publisher', index)" :key="publisher" role="option" :aria-selected="suggestionActiveIndexes.publisher === index ? 'true' : 'false'"><button type="button" class="library-publisher-suggestion" @mousedown.prevent @click="selectPublisherSuggestion(publisher, $event)">{{ publisher }}</button></li></ul><small v-if="publisherSearchFocused && publisherSearch.trim() && publisherSearch.trim().length < 3" role="status">{{ t('library', 'Type at least {count} characters.', { count: 3 }) }}</small><small v-else-if="suggestionStatus.publisher.loading" role="status">{{ t('library', 'Searching…') }}</small><p v-else-if="suggestionStatus.publisher.error" role="alert">{{ suggestionStatus.publisher.error }} <button type="button" @click="retryFacet('publisher')">{{ t('library', 'Retry') }}</button></p><small v-else-if="publisherSearchFocused && publisherSearch.trim().length >= 3 && !publisherSuggestions.length" role="status">{{ t('library', 'No matches found.') }}</small><button type="submit" class="button secondary library-publisher-apply" :class="pendingApplyClass('publisher')">{{ t('library', 'Apply publisher') }}</button></div>
            <div class="library-publication-filter"><label for="library-publication-search">{{ t('library', 'Publication / periodical') }}</label><input id="library-publication-search" v-model="publicationSearch" type="search" name="publicationSearch" autocomplete="off" :placeholder="t('library', 'Search publications and periodicals')" role="combobox" aria-autocomplete="list" :aria-activedescendant="activeSuggestionId('desktop', 'publication')" aria-controls="library-publication-suggestions" :aria-expanded="publicationSearchFocused && publicationSuggestions.length > 0 ? 'true' : 'false'" @focus="openSuggestionFacet('publication')" @input="openSuggestionFacet('publication')" @blur="setFacetSuggestionFocus('publication', false)" @keydown="handleSuggestionKeydown($event, 'publication')"><input type="hidden" name="publication" :value="activeFilters.publication"><small v-if="pendingDraftValue('publication')" class="library-filter-draft-state" data-library-pending-draft="publication">{{ pendingDraftText('publication') }}</small><ul v-if="publicationSearchFocused && publicationSuggestions.length > 0" id="library-publication-suggestions" class="library-publication-suggestions" role="listbox"><li v-for="(publication, index) in publicationSuggestions" :id="suggestionOptionId('desktop', 'publication', index)" :key="publication" role="option" :aria-selected="suggestionActiveIndexes.publication === index"><button type="button" class="library-publication-suggestion" @mousedown.prevent @click="selectPublicationSuggestion(publication, $event)">{{ publication }}</button></li></ul><small v-if="publicationSearchFocused && publicationSearch.trim() && publicationSearch.trim().length < 3" role="status">{{ t('library', 'Type at least {count} characters.', { count: 3 }) }}</small><small v-else-if="suggestionStatus.publication.loading" role="status">{{ t('library', 'Searching…') }}</small><p v-else-if="suggestionStatus.publication.error" role="alert">{{ suggestionStatus.publication.error }} <button type="button" @click="retryFacet('publication')">{{ t('library', 'Retry') }}</button></p><small v-else-if="publicationSearchFocused && publicationSearch.trim().length >= 3 && !publicationSuggestions.length" role="status">{{ t('library', 'No matches found.') }}</small><button type="submit" class="button secondary library-publication-apply" :class="pendingApplyClass('publication')">{{ t('library', 'Apply publication') }}</button></div>
            <div class="library-year-filter"><label for="library-year-search">{{ t('library', 'Publication year') }}</label><input id="library-year-search" v-model="yearSearch" type="search" name="yearSearch" autocomplete="off" :placeholder="t('library', 'Search publication years')" role="combobox" aria-autocomplete="list" :aria-activedescendant="activeSuggestionId('desktop', 'year')" aria-controls="library-year-suggestions" :aria-expanded="yearSearchFocused && yearSuggestions.length > 0 ? 'true' : 'false'" @focus="openSuggestionFacet('year')" @input="openSuggestionFacet('year')" @blur="setFacetSuggestionFocus('year', false)" @keydown="handleSuggestionKeydown($event, 'year')"><input type="hidden" name="year" :value="activeFilters.year"><small v-if="pendingDraftValue('year')" class="library-filter-draft-state" data-library-pending-draft="year">{{ pendingDraftText('year') }}</small><ul v-if="yearSearchFocused && yearSuggestions.length > 0" id="library-year-suggestions" class="library-year-suggestions" role="listbox"><li v-for="(year, index) in yearSuggestions" :id="suggestionOptionId('desktop', 'year', index)" :key="year" role="option" :aria-selected="suggestionActiveIndexes.year === index"><button type="button" class="library-year-suggestion" @mousedown.prevent @click="selectYearSuggestion(year, $event)">{{ year }}</button></li></ul><small v-if="yearSearchFocused && yearSearch.trim() && yearSearch.trim().length < 2" role="status">{{ t('library', 'Type at least {count} characters.', { count: 2 }) }}</small><small v-else-if="suggestionStatus.year.loading" role="status">{{ t('library', 'Searching…') }}</small><p v-else-if="suggestionStatus.year.error" role="alert">{{ suggestionStatus.year.error }} <button type="button" @click="retryFacet('year')">{{ t('library', 'Retry') }}</button></p><small v-else-if="yearSearchFocused && yearSearch.trim().length >= 2 && !yearSuggestions.length" role="status">{{ t('library', 'No matches found.') }}</small><button type="submit" class="button secondary library-year-apply" :class="pendingApplyClass('year')">{{ t('library', 'Apply year') }}</button></div>
            <label>{{ t('library', 'Type') }}<select v-model="activeFilters.type" name="type" @change="submitFiltersNow($event)"><option value="">{{ t('library', 'All types') }}</option><option v-for="type in publicationTypes" :key="type" :value="type">{{ type }}</option></select></label>
            <div class="library-tag-filter"><label for="library-tag-search">{{ t('library', 'Nextcloud tag') }}</label><input id="library-tag-search" v-model="tagSearch" type="search" name="tagSearch" autocomplete="off" :placeholder="t('library', 'Search tags')" role="combobox" aria-autocomplete="list" :aria-activedescendant="activeSuggestionId('desktop', 'tag')" aria-controls="library-tag-suggestions" :aria-expanded="tagSearchFocused && tagSuggestions.length > 0 ? 'true' : 'false'" @focus="openSuggestionFacet('tag')" @input="openSuggestionFacet('tag')" @blur="setFacetSuggestionFocus('tag', false)" @keydown="handleSuggestionKeydown($event, 'tag')"><input type="hidden" name="tag" :value="activeFilters.tag"><ul v-if="tagSearchFocused && tagSuggestions.length > 0" id="library-tag-suggestions" class="library-tag-suggestions" role="listbox"><li v-for="(tag, index) in tagSuggestions" :id="suggestionOptionId('desktop', 'tag', index)" :key="tag" role="option" :aria-selected="suggestionActiveIndexes.tag === index"><button type="button" class="library-tag-suggestion" @mousedown.prevent @click="selectTagSuggestion(tag, $event)">{{ tag }}</button></li></ul><small v-if="tagSearchFocused && tagSearch.trim() && tagSearch.trim().length < 2" role="status">{{ t('library', 'Type at least {count} characters.', { count: 2 }) }}</small><small v-else-if="suggestionStatus.tag.loading" role="status">{{ t('library', 'Searching…') }}</small><p v-else-if="suggestionStatus.tag.error" role="alert">{{ suggestionStatus.tag.error }} <button type="button" @click="retryFacet('tag')">{{ t('library', 'Retry') }}</button></p><small v-else-if="tagSearchFocused && tagSearch.trim().length >= 2 && !tagSuggestions.length" role="status">{{ t('library', 'No matches found.') }}</small><button type="submit" class="button secondary library-tag-apply" :class="pendingApplyClass('tag')">{{ t('library', 'Apply tag') }}</button></div>
            <label v-if="!activeFilters.share"><input v-model="activeFilters.manuallyEdited" type="checkbox" name="manuallyEdited" true-value="1" false-value="" value="1" @change="submitFiltersNow($event)"> {{ t('library', 'Manually edited') }}</label>
            <label>{{ t('library', 'Format') }}<select v-model="activeFilters.format" name="format" @change="submitFiltersNow($event)"><option value="">{{ t('library', 'All formats') }}</option><option v-for="format in formats" :key="format" :value="format">{{ upper(format) }}</option></select></label>
            </fieldset><fieldset class="library-filter-group" data-library-filter-group="location"><legend>{{ t('library', 'Location') }}</legend><label>{{ t('library', 'Shelf') }}<select :value="activeFilters.share ? `share:${activeFilters.share}` : activeFilters.shelf" @change="setShelfScope"><option value="">{{ t('library', 'All shelves') }}</option><option v-for="shelf in shelves" :key="shelf" :value="shelf">{{ shelf }}</option><option v-for="shelf in sharedShelves" :key="shelf.id" :value="`share:${shelf.grant}`">{{ shelf.label }} · {{ shelf.owner }}</option></select></label>
            <div class="library-folder-filter"><label for="library-folder-search">{{ t('library', 'Folder') }}</label><input id="library-folder-search" v-model="folderSearch" type="search" name="folderSearch" autocomplete="off" :placeholder="t('library', 'Type at least 3 path characters')" :title="t('library', 'Select an exact folder path')" role="combobox" aria-autocomplete="list" :aria-activedescendant="activeSuggestionId('desktop', 'folder')" aria-controls="library-folder-suggestions" :aria-expanded="folderSearchFocused && folderSuggestions.length > 0 ? 'true' : 'false'" @focus="openSuggestionFacet('folder')" @input="openSuggestionFacet('folder')" @blur="setFacetSuggestionFocus('folder', false)" @keydown="handleSuggestionKeydown($event, 'folder')"><ul v-if="folderSearchFocused && folderSuggestions.length > 0" id="library-folder-suggestions" class="library-folder-suggestions" role="listbox"><li v-for="(folder, index) in folderSuggestions" :id="suggestionOptionId('desktop', 'folder', index)" :key="folder" role="option" :aria-selected="suggestionActiveIndexes.folder === index"><button type="button" class="library-folder-suggestion" @mousedown.prevent @click="selectFolderSuggestion(folder, $event)">{{ folder }}</button></li></ul><small v-if="folderSearchFocused && folderSearch.trim() && folderSearch.trim().length < 3" role="status">{{ t('library', 'Type at least {count} characters.', { count: 3 }) }}</small><small v-else-if="suggestionStatus.folder.loading" role="status">{{ t('library', 'Searching…') }}</small><p v-else-if="suggestionStatus.folder.error" role="alert">{{ suggestionStatus.folder.error }} <button type="button" @click="retryFacet('folder')">{{ t('library', 'Retry') }}</button></p><small v-else-if="folderSearchFocused && folderSearch.trim().length >= 3 && !folderSuggestions.length" role="status">{{ t('library', 'No matches found.') }}</small><button type="submit" class="button secondary library-folder-apply" :class="pendingApplyClass('folder')">{{ t('library', 'Apply folder') }}</button></div>
            </fieldset><fieldset class="library-filter-group" data-library-filter-group="review"><legend>{{ t('library', 'Review') }}</legend><label>{{ t('library', 'Scan status') }}<select v-model="activeFilters.status" name="status" @change="submitFiltersNow($event)"><option value="">{{ t('library', 'All scan statuses') }}</option><option v-for="status in scanStatuses" :key="status" :value="status">{{ status }}</option></select></label>
            <OcrFilters v-model:quality="activeFilters.ocrQuality" v-model:dispatch="activeFilters.ocrDispatch" @change="submitFiltersNow($event)" />
            <label>{{ t('library', 'Reading status') }}<select v-model="activeFilters.workflowStatus" name="workflowStatus" @change="submitFiltersNow($event)"><option value="">{{ t('library', 'All reading statuses') }}</option><option v-for="status in workflowStatuses" :key="status.value" :value="status.value">{{ t('library', status.label) }}</option></select></label>
            <label>{{ t('library', 'Suggested updates') }}<select v-model="activeFilters.scannerConflicts" name="scannerConflicts" @change="submitFiltersNow($event)"><option value="">{{ t('library', 'All metadata') }}</option><option value="1">{{ t('library', 'Suggested updates') }}</option></select></label>
            </fieldset><fieldset class="library-filter-group" data-library-filter-group="personal"><legend>{{ t('library', 'Personal / display') }}</legend></fieldset><button type="submit" class="button primary">{{ t('library', 'Apply filters') }}</button>
          </form>
        </section>
        <a class="library-navigation-settings-link" :href="settingsUrl">
          <NavigationIcon name="settings" />
          <span>{{ t('library', 'Settings') }}</span>
        </a>
      </template>
    </NcAppNavigation>
    <NcAppContent>
      <DeletionNotice />
  <div id="library-app" class="library-vue-catalogue library-app" :lang="catalogueState.language || 'en'" :dir="catalogueState.direction || 'ltr'" tabindex="-1">
  <CoverLightbox ref="coverLightbox" />
  <div v-if="moveNotice" class="library-muted">
    <span role="status">{{ moveNotice }}</span>
    <button type="button" @click="openMoves()">{{ t('library', 'View moves') }}</button>
  </div>
  <FileMetadataSync v-if="syncOpen" :filters="actionFilters" :ids="actionIds" :locked-scope="!!actionScope" :naming-run="syncNamingRun" :initial-run="initialSyncRun" :initial-item="syncFocusItem" :initial-format="syncFocusFormat" :request-token="requestToken" @close="closeFileSync">
    <template v-if="actionScope" #scope><CatalogueActionScope :scope="actionScope" /></template>
  </FileMetadataSync>
  <CatalogueNamingRules v-else-if="namingRulesOpen" @sync="openFileSync" :filters="actionFilters" :ids="actionIds" :locked-scope="!!actionScope" :request-token="requestToken" @close="closeNamingRules">
    <template v-if="actionScope" #scope><CatalogueActionScope :scope="actionScope" /></template>
  </CatalogueNamingRules>
  <OcrWorkbench v-else-if="ocrOpen" :item-ids="actionIds" :filters="actionFilters" :locked-scope="!!actionScope" :shelf-dispatch="shelfOcr" :request-token="requestToken" @close="closeOcr">
    <template v-if="actionScope" #scope><CatalogueActionScope :scope="actionScope" /></template>
  </OcrWorkbench>
  <FilingWorkbench v-else-if="filingOpen" :key="filingHistory" :item-ids="actionIds" :filters="actionFilters" :locked-scope="!!actionScope" :reviewed="reviewedFiling" :history-only="filingHistory" :request-token="requestToken" @close="closeFiling" @queued="filingQueued">
    <template v-if="actionScope && !filingHistory" #scope><CatalogueActionScope :scope="actionScope" /></template>
  </FilingWorkbench>
  <CurationWorkbench v-else-if="curationOpen" :request-token="requestToken" :item-ids="actionIds" :subject-scope="bulkSubjectScope" :locked-scope="!!actionScope" :scope-summary="bulkSubjectChips" :matched-count="pagination.total" @close="closeCuration()" @lookup="openIncomingLookup" @file="openReviewedFiling" @changed="batchLookupChanged = true">
    <template v-if="actionScope" #scope><CatalogueActionScope :scope="actionScope" /></template>
  </CurationWorkbench>
  <MetadataBatchLookup v-else-if="batchLookupOpen" :shelf="lookupShelf" :shelf-root-id="lookupShelfRoot" :item-ids="actionScope ? actionIds : (selectedItemIds.length ? selectedItemIds : readCurationContext().selected)" :return-to-incoming="returningToIncoming()" :request-token="requestToken" @changed="batchLookupChanged = true" @close="closeBatchLookup" />
  <PossibleDuplicates v-else-if="isDuplicates" :request-token="requestToken" :review-url="reviewUrl" />
  <PathInference v-else-if="isInference" :request-token="requestToken" />
  <Authors v-else-if="isAuthors" :settings-url="settingsUrl" :request-token="requestToken" :catalogue-url="catalogueRootUrl" />
  <Series v-else-if="isSeries" :request-token="requestToken" :catalogue-url="catalogueRootUrl" />
  <Subjects v-else-if="isSubjects" :request-token="requestToken" :catalogue-url="catalogueRootUrl" :filters="activeFilters" />
  <PersonalLists @organise="ids => { replaceSelection(ids); curationOpen = true }" @lookup="ids => { replaceSelection(ids); batchLookupOpen = true }" @changed="refreshPersonalListNavigation" v-else-if="isLists" :request-token="requestToken" :catalogue-url="catalogueRootUrl" :lists-url="listsUrl" />
  <FullDetails v-else-if="isDetails" ref="fullDetails" :key="detailsItemId + ':' + detailsShareGrant"
    :item-id="detailsItemId" :share-grant="detailsShareGrant" :request-token="requestToken" :catalogue-url="catalogueRootUrl"
    :open-neighbor="openNeighborInPlace" @return-to-catalogue="backToCatalogue"
    @catalogue-changed="inlineBook && (detailsVisit.changed = true)" @enlarge-cover="enlargeCover" />
  <template v-else>
  <nav v-if="activeFilterChips.length > 0" class="library-active-filter-chips" :aria-label="t('library', 'Active filters')">
    <span>{{ t('library', 'Active filters') }}</span>
    <a v-for="chip in activeFilterChips" :key="chip.key" :href="filterChipRemoveUrl(chip.key)" class="library-filter-chip" :aria-label="`${t('library', 'Remove filter')}: ${chip.key.startsWith('subjectFilters:') ? chip.value : chip.label}`" :title="chip.title" @click.prevent="removeFilterChip(chip.key)">
      <strong>{{ chip.label }}<template v-if="chip.displayValue">:</template></strong><template v-if="chip.displayValue"> {{ ' ' }}<span class="library-filter-chip-value" :title="chip.value">{{ chip.displayValue }}</span></template> <span aria-hidden="true">×</span>
    </a>
    <a v-if="resettableFilterChips.length > 0" :href="clearAllFiltersUrl()" class="library-active-filter-clear-all" @click.prevent="clearAllFilters">{{ t('library', 'Clear all') }}</a>
  </nav>
  <section v-if="reviewActive" class="library-panel library-review-destination" aria-labelledby="library-review-heading">
    <header class="library-review-header">
      <p class="library-muted library-catalogue-eyebrow">{{ t('library', 'Review and cleanup') }}</p>
      <h2 id="library-review-heading">{{ activeFilters.markedForDeletion === '1' ? t('library', 'To delete') : t('library', 'Review') }}</h2>
      <LabelHelp :text="activeFilters.markedForDeletion === '1' ? t('library', 'These books are hidden from ordinary browsing. Their files remain in Nextcloud Files. Open a book to undo the mark or delete its file if permitted.') : t('library', 'Work through catalogue items that need a metadata decision. Source files remain in Nextcloud Files.')">{{ t('library', 'About this queue') }}</LabelHelp>
    </header>
    <nav class="library-review-queues" :aria-label="t('library', 'Review queues')">
      <a v-for="queue in reviewQueues" :key="queue.key" class="library-review-queue-link" :class="{ active: queue.active }" :href="queue.href" :aria-current="queue.active ? 'page' : undefined" @click.prevent="selectReviewQueue(queue)">
        <span>{{ queue.label }}</span>
        <b>{{ reviewQueueCount(queue.countKey) }}</b>
      </a>
    </nav>
    <form method="get" class="library-review-filter-form" :aria-label="t('library', 'Filter current review queue')" @submit.prevent="submitFiltersAjax">
      <input v-for="filter in reviewHiddenFilters" :key="`review-${filter.key}`" type="hidden" :name="filter.key" :value="filter.value">
      <label>{{ t('library', 'Search within this queue') }}<input v-model="activeFilters.q" type="search" name="q"></label>
      <button type="submit" class="button secondary">{{ t('library', 'Apply') }}</button>
    </form>
    <div class="library-review-request-status" role="status" aria-live="polite" :aria-busy="catalogueRequestState.loading ? 'true' : 'false'">
      <span v-if="catalogueRequestState.loading">{{ t('library', 'Loading review queue…') }}</span>
    </div>
    <p v-if="catalogueRequestState.error" class="library-notice library-review-request-error" role="alert">{{ catalogueRequestState.error }}</p>
    <p v-if="reviewApplyState.message" class="library-notice library-review-apply-success" role="status">{{ reviewApplyState.message }}</p>
    <p v-if="reviewApplyState.error" class="library-notice library-review-request-error" role="alert">{{ reviewApplyState.error }}</p>
    <section v-if="metadataReviewWorkbench.enabled" class="library-metadata-review-workbench" aria-labelledby="library-metadata-review-workbench-heading">
      <header class="library-metadata-review-heading">
        <div><p class="library-muted library-catalogue-eyebrow">{{ t('library', 'Metadata review workbench') }}</p><h3 id="library-metadata-review-workbench-heading" :title="t('library', 'Shows current and suggested values with source provenance. No source files are changed; user-edited values are never silently overwritten.')">{{ t('library', 'Review next suggestion') }}</h3></div>
        <a v-if="metadataReviewWorkbench.item" class="button secondary" :href="metadataReviewWorkbench.skipUrl">{{ t('library', 'Skip to next suggestion') }}</a>
      </header>
      <article v-if="metadataReviewWorkbench.item" class="library-metadata-review-card">
        <header class="library-metadata-review-item-heading"><button type="button" class="library-review-cover-link library-cover-enlarge" aria-haspopup="dialog" :aria-label="t('library', 'Enlarge cover for {title}', { title: metadataReviewWorkbench.item.title })" @click="enlargeCover(metadataReviewWorkbench.item, $event)"><CatalogueCover :src="metadataReviewWorkbench.item.coverUrl" /></button><div><strong><bdi class="library-bidi-human" dir="auto">{{ metadataReviewWorkbench.item.title }}</bdi></strong><details><summary>{{ t('library', 'Location') }}</summary><bdi class="library-bidi-machine" dir="ltr">{{ metadataReviewWorkbench.item.cachedPath }}</bdi></details></div></header>
        <div class="library-metadata-review-fields">
          <article v-for="field in metadataReviewWorkbench.fields" :key="field.field" class="library-metadata-review-field">
            <h4><LabelHelp v-if="field.field === 'publication' || field.field === 'series'" :text="field.field === 'publication' ? t('library', 'The containing publication or periodical. This changes only Publication; a Series suggestion must be reviewed separately, even when the names match.') : t('library', 'The sequence this book belongs to. This changes only the series field; it does not apply a separate Publication suggestion.')">{{ reviewFieldLabel(field.field) }}</LabelHelp><bdi v-else class="library-bidi-human" dir="auto">{{ reviewFieldLabel(field.field) }}</bdi></h4>
            <dl class="library-metadata-review-comparison"><div><dt>{{ t('library', 'Current value') }}</dt><dd><bdi class="library-bidi-human" dir="auto">{{ field.currentValue || '—' }}</bdi></dd></div><div><dt>{{ t('library', 'Suggested value') }}</dt><dd><bdi class="library-bidi-human" dir="auto">{{ field.scannerCandidate || '—' }}</bdi></dd></div></dl>
            <div class="library-metadata-review-field-actions">
              <button type="button" class="button primary" :disabled="field.rejected || reviewApplyState.busy" :title="field.rejected ? t('library', 'This source value exceeds field limits. Edit the field instead.') : undefined" @click="applyReviewSuggestion(metadataReviewWorkbench.item, field)">{{ reviewApplyState.busy ? t('library', 'Applying…') : field.field === 'publication' ? t('library', 'Use publication value') : field.field === 'series' ? t('library', 'Use series value') : t('library', 'Use suggested value') }}</button>
              <details class="library-metadata-review-provenance"><summary>{{ t('library', 'Metadata provenance') }}</summary><dl><div><dt>{{ t('library', 'Path-based suggestion') }}</dt><dd><bdi class="library-bidi-machine" dir="ltr">{{ field.pathTemplateCandidate || '—' }}</bdi></dd></div><div><dt>{{ t('library', 'Sidecar value') }}</dt><dd><bdi class="library-bidi-human" dir="auto">{{ field.sidecarValue || '—' }}</bdi></dd></div><div><dt>{{ t('library', 'Source') }}</dt><dd><bdi class="library-bidi-human" dir="auto">{{ field.sourceProvenance || '—' }}</bdi></dd></div></dl></details>
            </div>
          </article>
        </div>
        <footer class="library-metadata-review-actions"><a class="button secondary" :href="detailsLink(metadataReviewWorkbench.item.detailsUrl)">{{ t('library', 'Full details') }}</a></footer>
      </article>
    </section>
    <div v-if="items.length === 0 && !catalogueRequestState.loading && !catalogueRequestState.error" class="library-review-empty" role="status">
      <h3>{{ t('library', 'This review queue is clear') }}</h3>
      <p>{{ t('library', 'Choose another queue or return to the catalogue.') }}</p>
      <a class="button primary" :href="catalogueRootUrl">{{ t('library', 'Back to Library') }}</a>
    </div>
    <div v-else class="library-review-results" role="region" :aria-label="t('library', 'Review results')">
      <article v-for="item in items" :key="item.id" class="library-review-result-card">
        <div class="library-review-result-main"><button type="button" class="library-review-cover-link library-cover-enlarge" aria-haspopup="dialog" :aria-label="t('library', 'Enlarge cover for {title}', { title: item.title })" @click="enlargeCover(item, $event)"><CatalogueCover :src="catalogueCoverUrl(item.coverUrl)" /></button><div><h3><a class="library-cover-title-button" :href="detailsLink(item.detailsUrl)" @click="openCatalogueBook"><bdi class="library-bidi-human" dir="auto">{{ item.title }}</bdi></a></h3><p v-if="item.creators" class="library-muted"><bdi class="library-bidi-human" dir="auto">{{ item.displayCreators ?? item.creators }}</bdi></p><p v-if="item.scanError" class="library-scan-error"><bdi class="library-bidi-human" dir="auto">{{ item.scanError }}</bdi></p></div></div>
        <p><button type="button" class="button secondary" @click="openDetailsDrawer(item, $event)">{{ t('library', 'Quick view') }}</button><a class="button primary" :href="item.openUrl" target="_blank" rel="noopener" @click="recordOpenBeforeNavigate(item, $event)">{{ t('library', 'Open') }}</a></p>
      </article>
    </div>
    <nav v-if="items.length > 0" class="library-pagination" :aria-label="t('library', 'Review pagination')"><a v-if="pagination.previousUrl" :href="pagination.previousUrl">{{ t('library', 'Previous') }}</a><span v-else class="library-muted">{{ t('library', 'Previous') }}</span><span>{{ t('library', 'Page') }} {{ pagination.page }}<span v-if="pagination.visible > 0"> · {{ pagination.from }}–{{ pagination.to }}</span></span><a v-if="pagination.nextUrl" :href="pagination.nextUrl">{{ t('library', 'Next') }}</a><span v-else class="library-muted">{{ t('library', 'Next') }}</span></nav>
  </section>
  <LibraryStatistics v-else-if="isStatistics" :catalogue-url="catalogueRootUrl" :home-url="homeUrl" />
  <main v-else-if="isHome" id="library-home" class="library-panel library-home" aria-labelledby="library-home-heading">
    <header class="library-home-header">
      <p class="library-muted library-catalogue-eyebrow">{{ t('library', 'Your library') }}</p>
      <h2 id="library-home-heading">{{ continueOnly ? t('library','Continue reading') : t('library', 'Home') }}</h2>
      <a v-if="!continueOnly" :href="statisticsUrl">{{ t('library', 'View library statistics') }}</a>
    </header>
    <section v-if="!continueOnly && savedCollections.some(row => row.pinned)">
      <h2>{{ t('library', 'Pinned collections') }}</h2>
      <ul><li v-for="collection in savedCollections.filter(row => row.pinned)" :key="collection.id">
        <a :href="savedCollectionUrl(collection.filters)">{{ collection.name }}</a>
        <button type="button" :disabled="pinBusy" @click="togglePin(collection)">{{ t('library', 'Unpin') }}</button>
      </li></ul>
      <p v-if="pinError" role="alert">{{ pinError }}</p>
    </section>



    <aside v-if="resettableFilterChips.length > 0" class="library-active-filter-callout" :aria-label="t('library', 'Active catalogue filters')">
      <h3>{{ t('library', 'Active catalogue filters') }}</h3>
      <nav class="library-active-filter-callout-chips" :aria-label="t('library', 'Active catalogue filters')">
        <a v-for="chip in resettableFilterChips" :key="`callout-${chip.key}`" :href="filterChipRemoveUrl(chip.key)" class="library-filter-chip" :aria-label="`${t('library', 'Remove filter')}: ${chip.key.startsWith('subjectFilters:') ? chip.value : chip.label}`" @click.prevent="removeFilterChip(chip.key)"><strong>{{ chip.label }}<template v-if="chip.displayValue">:</template></strong><template v-if="chip.displayValue"> {{ ' ' }}<span class="library-filter-chip-value" :title="chip.value">{{ chip.displayValue }}</span></template> <span aria-hidden="true">×</span></a>
      </nav>
      <p class="library-empty-actions"><a class="button primary library-filter-callout-view" :href="activeFilterCalloutUrl">{{ t('library', 'View filtered catalogue') }}</a><a class="button secondary" :href="clearAllFiltersUrl()" @click.prevent="clearAllFilters">{{ t('library', 'Clear all') }}</a></p>
    </aside>
    <section class="library-home-row" aria-labelledby="library-continue-heading">
      <header><div><h3 id="library-continue-heading"><LabelHelp :text="t('library', 'Your saved reading places will appear here.')">{{ t('library', 'Continue reading') }}</LabelHelp></h3></div></header>
      <div v-if="savedReading.length" class="library-home-card-row">
        <article v-for="item in savedReading" :key="`continue-${item.id}`" class="library-cover-card library-home-card">
          <button type="button" class="library-cover-link library-cover-enlarge" aria-haspopup="dialog" :aria-label="t('library', 'Enlarge cover for {title}', { title: item.title })" @click="enlargeCover(item, $event)"><CatalogueCover :src="catalogueCoverUrl(item.coverUrl)" /></button>
          <div class="library-cover-summary"><h4><a class="library-cover-title-button" :href="detailsLink(item.detailsUrl)" @click="openCatalogueBook"><bdi dir="auto">{{ item.title }}</bdi></a></h4><p v-if="item.creators" class="library-cover-creator"><bdi dir="auto">{{ item.displayCreators ?? item.creators }}</bdi></p><p v-if="item.readingActivity" class="library-muted">{{ item.readingActivity.reader }} · {{ item.readingActivity.summary }}<template v-if="item.readingActivity.paired"> · {{ t('library', 'Resume in KOReader') }}</template><template v-if="item.readingActivity.receivedAt"> · {{ new Date(item.readingActivity.receivedAt * 1000).toLocaleString() }}</template><template v-if="item.readingActivity.device"> · {{ t('library', 'Device {device}', { device: item.readingActivity.device }) }}</template><template v-if="!item.readingActivity.sameRevision"> · {{ t('library', 'Earlier file revision') }}</template></p><p v-else class="library-muted">{{ t('library', 'Recently opened') }}</p><a class="library-cover-read" :href="item.readingActivity.resumeUrl || detailsLink(item.detailsUrl)" target="_blank" rel="noopener">{{ item.readingActivity.resumeUrl ? t('library','Resume in Library') : item.readingActivity.reader === 'KOReader' ? t('library','KOReader progress sync') : t('library','Reading history') }}</a></div>
        </article>
      </div>
      <p v-else class="library-muted library-home-row-empty">{{ t('library','Your saved reading places will appear here.') }}</p>
    </section>

    <section class="library-home-row" v-if="recentReading.length">
      <header><h3>{{ t('library','Recently opened') }}</h3><a :href="`${catalogueRootUrl}?recentlyOpened=1&sort=lastOpened`">{{ t('library', 'View all') }}</a></header>
      <div class="library-home-card-row">
        <article class="library-home-card library-cover-card" v-for="book in recentReading" :key="book.id">
          <button type="button" class="library-cover-link library-cover-enlarge" aria-haspopup="dialog" :aria-label="t('library', 'Enlarge cover for {title}', { title: book.title })" @click="enlargeCover(book, $event)"><CatalogueCover :src="catalogueCoverUrl(book.coverUrl)" /></button>
          <a :href="detailsLink(book.detailsUrl)">{{ book.title }}</a>
          <a v-if="book.downloadUrl && !['epub','pdf','cbz','cbr','cb7'].includes(book.extension?.toLowerCase())" :href="book.downloadUrl" download>{{ t('library','Download for reader') }}</a>
        </article>
      </div>
    </section>
    <HomeDashboard v-if="!continueOnly" :request-token="requestToken" :settings-url="settingsUrl" @enlarge-cover="enlargeCover" />
    <section v-if="!continueOnly" class="library-home-row" aria-labelledby="library-home-shelves-heading">
      <header><div><h3 id="library-home-shelves-heading"><LabelHelp :text="t('library', 'Browse the folders that organize your publications.')">{{ t('library', 'Shelves') }}</LabelHelp></h3></div><a :href="shelvesUrl">{{ t('library', 'View all') }}</a></header>
      <nav v-if="homeShelves.length" class="library-home-shelves" :aria-label="t('library', 'Shelves')"><a v-for="shelf in homeShelves" :key="shelf.id || shelf.shelf" :href="shelf.url"><strong><bdi dir="auto">{{ shelf.shelf }}</bdi></strong><span v-if="shelf.grant">{{ t('library', 'Shared read-only by {owner}', { owner: shelf.owner }) }}</span><span v-else>{{ n('library', '%n item', '%n items', Number(shelf.itemCount || 0)) }}</span></a></nav>
      <p v-else-if="landingHydrationState.loading" class="library-operation-loading" role="status"><span class="library-inline-spinner" aria-hidden="true"></span>{{ t('library', 'Loading shelves…') }}</p>
      <p v-else-if="landingHydrationState.error" role="alert">{{ landingHydrationState.error }} <button type="button" @click="hydrateLanding">{{ t('library', 'Retry') }}</button></p>
      <p v-else class="library-muted library-home-row-empty">{{ t('library', 'Enabled shelves appear here.') }}</p>
    </section>

    <aside v-if="needsAttention.count === null || Number(needsAttention.count || 0) > 0" class="library-home-attention" aria-labelledby="library-home-attention-heading">
      <div><h3 id="library-home-attention-heading">{{ t('library', 'Needs attention') }}</h3><p class="library-muted">{{ needsAttention.count === null ? t('library', 'Counting results…') : n('library', '%n publication needs better details.', '%n publications need better details.', Number(needsAttention.count || 0)) }}</p></div>
      <a class="button tertiary" :href="needsAttention.url">{{ t('library', 'Review') }}</a>
    </aside>
  </main>
  <main v-else-if="isShelves" id="library-shelves-landing" class="library-panel library-shelves-landing" aria-labelledby="library-shelves-landing-heading">
    <header class="library-home-header">
      <p class="library-muted library-catalogue-eyebrow">{{ t('library', 'Your library') }}</p>
      <h2 id="library-shelves-landing-heading"><LabelHelp :text="t('library', 'Browse the folders that organize your publications.')">{{ t('library', 'Shelves') }}</LabelHelp></h2>

    </header>

    <aside v-if="resettableFilterChips.length > 0" class="library-active-filter-callout" :aria-label="t('library', 'Active catalogue filters')">
      <h3>{{ t('library', 'Active catalogue filters') }}</h3>
      <nav class="library-active-filter-callout-chips" :aria-label="t('library', 'Active catalogue filters')">
        <a v-for="chip in resettableFilterChips" :key="`callout-${chip.key}`" :href="filterChipRemoveUrl(chip.key)" class="library-filter-chip" :aria-label="`${t('library', 'Remove filter')}: ${chip.key.startsWith('subjectFilters:') ? chip.value : chip.label}`" @click.prevent="removeFilterChip(chip.key)"><strong>{{ chip.label }}<template v-if="chip.displayValue">:</template></strong><template v-if="chip.displayValue"> {{ ' ' }}<span class="library-filter-chip-value" :title="chip.value">{{ chip.displayValue }}</span></template> <span aria-hidden="true">×</span></a>
      </nav>
      <p class="library-empty-actions"><a class="button primary library-filter-callout-view" :href="activeFilterCalloutUrl">{{ t('library', 'View filtered catalogue') }}</a><a class="button secondary" :href="clearAllFiltersUrl()" @click.prevent="clearAllFilters">{{ t('library', 'Clear all') }}</a></p>
    </aside>
    <p v-if="landingHydrationState.loading" class="library-operation-loading" role="status"><span class="library-inline-spinner" aria-hidden="true"></span>{{ t('library', 'Loading shelves…') }}</p>
    <p v-else-if="landingHydrationState.error" role="alert">{{ landingHydrationState.error }} <button type="button" @click="hydrateLanding">{{ t('library', 'Retry') }}</button></p>
    <nav v-if="shelfTree.length" :aria-label="t('library', 'Shelves')">
      <ul class="library-shelf-tree">
        <ShelfTreeNode v-for="node in shelfTree" :key="node.id" :node="node" :children-url="shelfChildrenUrl" :show-shelf-actions="!node.grant" @shelf-action="openShelfAction" />
      </ul>
    </nav>
    <section v-else-if="!landingHydrationState.loading && !landingHydrationState.error" class="library-shelves-empty" role="status">
      <h3><LabelHelp :text="t('library', 'Browse the folders that organize your publications.')">{{ t('library', 'Shelves') }}</LabelHelp></h3>
      <p class="library-muted">{{ t('library', 'Enabled shelves appear here.') }}</p>
      <p class="library-empty-actions">
        <a class="button primary" :href="settingsUrl">{{ t('library', 'Add a shelf') }}</a>
        <a class="button secondary" :href="catalogueRootUrl">{{ t('library', 'All publications') }}</a>
      </p>
    </section>
  </main>
  <section v-else id="library-catalogue" class="library-panel library-mobile-compact-chrome" :class="{ 'library-catalogue--loading': catalogueRequestState.loading, 'library-wide-covers': viewMode === 'compact' }" aria-labelledby="library-catalogue-heading" :aria-busy="catalogueRequestState.loading ? 'true' : 'false'">
    <header class="library-catalogue-header">
      <p v-if="isDiscoveryPage" class="library-muted library-catalogue-eyebrow">{{ discoveryKindLabel }}</p>
      <h2 id="library-catalogue-heading" ref="catalogueHeadingElement" tabindex="-1">{{ catalogueHeading }}</h2>
      <p v-if="activeShare" class="library-muted">{{ t('library', 'Shared read-only by {owner}', { owner: activeShare.owner }) }}</p>
      <p v-if="catalogueState.shareUnavailable" role="status">{{ t('library', 'This shared shelf is unavailable.') }} <a :href="shelvesUrl">{{ t('library', 'Shelves') }}</a></p>
      <nav v-if="folderTrail.length" class="library-folder-trail" :aria-label="t('library', 'Folder path')">
        <ol>
          <li><a :href="shelvesUrl">{{ t('library', 'Shelves') }}</a></li>
          <li v-for="(folder, index) in folderTrail" :key="folder.url">
            <span aria-hidden="true">/</span>
            <strong v-if="index === folderTrail.length - 1" aria-current="location"><bdi dir="auto">{{ folder.label }}</bdi></strong>
            <a v-else :href="folder.url"><bdi dir="auto">{{ folder.label }}</bdi></a>
          </li>
        </ol>
        <small class="library-muted">{{ t('library', 'Includes subfolders') }}</small>
      </nav>
      <ul v-if="sharedFolderNode?.hasChildren" class="library-shelf-tree">
        <ShelfTreeNode :key="sharedFolderNode.url" :node="sharedFolderNode" :children-url="shelfChildrenUrl" />
      </ul>
    </header>
    <button v-if="scanFolderPath" type="button" class="button secondary library-folder-rescan"
      :disabled="folderScanActive || catalogueRequestState.loading" @click="scanFolderState.start">
      {{ t('library', 'Rescan this folder') }}
    </button>
    <p v-if="editedSyncError" role="alert">{{ editedSyncError }}</p>
    <div v-if="folderScanActive || folderScanJob || folderScanError || missingFolderResults" class="library-folder-scan" role="status" aria-live="polite">
      <template v-if="folderScanError === 'progress'">
        {{ t('library', 'Could not check scan progress.') }}
        <button type="button" class="button secondary" @click="scanFolderState.retry">{{ t('library', 'Retry') }}</button>
      </template>
      <template v-else-if="folderScanError === 'start'">{{ t('library', 'Could not start the folder scan. Check that the folder is available.') }}</template>
      <template v-else-if="folderScanJob?.status === 'completed'">
        {{ t('library', 'Folder scan complete. Checked {checked}, added {added}, moved or restored {moved}, refreshed metadata for {refreshed}, missing {missing}, metadata errors {errors}.', { checked: folderScanJob.filesIndexed, added: folderScanJob.filesAdded, moved: folderScanJob.pathsUpdated, refreshed: folderScanJob.itemRefreshes, missing: folderScanJob.filesMissing, errors: folderScanJob.metadataErrors }) }}
        <a v-if="folderScanJob.filesMissing" :href="folderMissingUrl">{{ t('library', 'Review files missing from disk') }}</a>
      </template>
      <template v-else-if="folderScanJob?.status === 'failed'">{{ t('library', 'Scan failed') }}. {{ folderScanJob.summary }}</template>
      <template v-else-if="folderScanJob?.status === 'cancelled'">{{ t('library', 'Scan cancelled') }}</template>
      <template v-else-if="folderScanJob?.status === 'running'">
        {{ t('library', 'Scanning folder. Files checked: {count}', { count: folderScanJob.filesIndexed }) }}
      </template>
      <template v-else-if="missingFolderResults && !folderScanActive">{{ t('library', 'Review files missing from disk') }}</template>
      <template v-else>{{ t('library', 'Queued — waiting for the Nextcloud background worker.') }}</template>
    </div>
    <form class="library-catalogue-search" role="search" @submit.prevent="applyAllSearchFilters">
      <input v-for="filter in batchHiddenFilters.filter(entry => !['q', 'searchScope'].includes(entry.key) && (entry.key !== 'sort' || !isDefaultCatalogueSort(entry.value, catalogueState.activeFilters?.q || '')))" :key="filter.key" type="hidden" :name="filter.key" :value="filter.value">
      <label for="library-main-search" :title="t('library', 'Search also checks descriptions. Descriptions, filename and folder names are searchable.')">{{ t('library', 'Search books') }}</label>
      <select v-model="quickScope" name="searchScope" :aria-label="t('library', 'Search in')" @change="closeTitleSuggestions">
        <option value="">{{ t('library', 'Everywhere') }}</option><option value="title">{{ t('library', 'Title') }}</option><option value="author">{{ t('library', 'Author') }}</option>
        <option v-if="quickScope === 'title_description'" value="title_description">{{ t('library', 'Title / description') }}</option>
      </select>
      <span class="library-search-input-wrap">
        <input id="library-main-search" ref="quickSearchInput" v-model="quickSearch" data-library-quick-search type="search" name="q" role="combobox" autocomplete="off"
          aria-autocomplete="list" aria-controls="library-title-suggestions" :aria-expanded="titleSuggestions.length > 0"
          :aria-activedescendant="titleSuggestionIndex >= 0 ? 'library-title-suggestion-' + titleSuggestionIndex : undefined"
          :placeholder="t('library', 'Title, author, description, filename or folder')" @input="suggestTitles" @blur="closeTitleSuggestions" @keydown="titleSuggestionKey">
        <span v-if="catalogueRequestState.loading" class="library-search-spinner" aria-hidden="true"></span>
        <ul v-if="titleSuggestions.length" id="library-title-suggestions" class="library-title-suggestions" role="listbox" :aria-label="t('library', 'Book suggestions')">
          <li v-for="(book, index) in titleSuggestions" :id="'library-title-suggestion-' + index" :key="book.id"
            role="option" :aria-selected="index === titleSuggestionIndex" @mousedown.prevent @click="openTitleSuggestion(book)">
            <bdi>{{ book.title }}</bdi><small>{{ [book.author, book.year, book.format].filter(Boolean).join(' · ') }}</small>
          </li>
        </ul>
      </span>
      <button type="submit" class="button secondary">{{ t('library', 'Search') }}</button>
      <small v-if="pendingDraftValue('q')" class="library-filter-draft-state" data-library-pending-draft="q">{{ pendingDraftText('q') }}</small>
    </form>

    <nav v-if="items.length || canSaveCurrentView || collectionsExpanded" class="library-catalogue-workspace library-workspace-menubar" :aria-label="t('library', 'One catalogue workspace')">
      <div class="library-catalogue-control-band">
    <details class="library-mobile-filter-panel" data-library-control="filter" @toggle="handleMobileFilterToggle">
      <summary class="library-mobile-filter-trigger" :aria-label="mobileFilterAriaLabel">
        <span class="library-mobile-filter-count">{{ limitedResultLabel || (pagination.totalPending ? t('library', 'Counting…') : n('library', '%n item', '%n items', Number(pagination.total ?? pagination.visible ?? 0))) }}</span>
        <strong>{{ mobileFilterSummaryLabel }}</strong>
      </summary>
      <form method="get" class="library-mobile-filter-form" :aria-label="t('library', 'Mobile catalogue filters')" @submit.prevent="applyAllSearchFilters">
        <input v-if="activeFilters.searchScope" type="hidden" name="searchScope" :value="activeFilters.searchScope">
        <input v-if="activeFilters.genreId" type="hidden" name="genreId" :value="activeFilters.genreId">
        <input type="hidden" name="folder" :value="activeFilters.folder">
            <input type="hidden" name="shelf" :value="activeFilters.shelf">
        <input v-for="filter in sidebarHiddenFilters" :key="`mobile-hidden-${filter.key}`" type="hidden" :name="filter.key" :value="filter.value">
        <fieldset class="library-mobile-filter-group">
          <legend>{{ t('library', 'Content') }}</legend><input type="hidden" name="q" :value="quickSearch">
          <input v-if="activeFilters.language" type="hidden" name="language" :value="activeFilters.language">
          <MetadataValuePicker :model-value="activeFilters.language" kind="language" :field-label="t('library', 'Language')" :language-options="languageOptions" single @focus="loadLanguageOptions" @update:model-value="filterLanguage" />
          <label>{{ t('library', 'Type') }}<select v-model="activeFilters.type" name="type" @change="submitFiltersNow($event)"><option value="">{{ t('library', 'All types') }}</option><option v-for="type in publicationTypes" :key="`mobile-type-${type}`" :value="type">{{ type }}</option></select></label>
          <div class="library-publisher-filter"><label for="library-mobile-publisher-search">{{ t('library', 'Publisher') }}</label><input id="library-mobile-publisher-search" v-model="publisherSearch" type="search" name="publisherSearch" autocomplete="off" :placeholder="t('library', 'Search publishers')" :title="t('library', 'Exact publisher matches only')" role="combobox" aria-autocomplete="list" aria-controls="library-mobile-publisher-suggestions" :aria-activedescendant="activeSuggestionId('mobile', 'publisher')" :aria-expanded="publisherSearchFocused && publisherSuggestions.length > 0 ? 'true' : 'false'" @focus="openSuggestionFacet('publisher')" @input="openSuggestionFacet('publisher')" @blur="setFacetSuggestionFocus('publisher', false)" @keydown="handleSuggestionKeydown($event, 'publisher')"><input type="hidden" name="publisher" :value="activeFilters.publisher"><small v-if="pendingDraftValue('publisher')" class="library-filter-draft-state" data-library-pending-draft="publisher">{{ pendingDraftText('publisher') }}</small><ul v-if="mobileFilterPanelOpen && publisherSearchFocused && publisherSuggestions.length > 0" id="library-mobile-publisher-suggestions" class="library-publisher-suggestions" role="listbox"><li v-for="(publisher, index) in publisherSuggestions" :id="suggestionOptionId('mobile', 'publisher', index)" :key="`mobile-publisher-${publisher}`" role="option" :aria-selected="suggestionActiveIndexes.publisher === index ? 'true' : 'false'"><button type="button" class="library-publisher-suggestion" @mousedown.prevent @click="selectPublisherSuggestion(publisher, $event)">{{ publisher }}</button></li></ul><small v-if="publisherSearchFocused && publisherSearch.trim() && publisherSearch.trim().length < 3" role="status">{{ t('library', 'Type at least {count} characters.', { count: 3 }) }}</small><small v-else-if="suggestionStatus.publisher.loading" role="status">{{ t('library', 'Searching…') }}</small><p v-else-if="suggestionStatus.publisher.error" role="alert">{{ suggestionStatus.publisher.error }} <button type="button" @click="retryFacet('publisher')">{{ t('library', 'Retry') }}</button></p><small v-else-if="publisherSearchFocused && publisherSearch.trim().length >= 3 && !publisherSuggestions.length" role="status">{{ t('library', 'No matches found.') }}</small></div>
          <div class="library-publication-filter"><label for="library-mobile-publication-search">{{ t('library', 'Publication / periodical') }}</label><input id="library-mobile-publication-search" v-model="publicationSearch" type="search" name="publicationSearch" autocomplete="off" :placeholder="t('library', 'Search publications and periodicals')" role="combobox" aria-autocomplete="list" :aria-activedescendant="activeSuggestionId('mobile', 'publication')" aria-controls="library-mobile-publication-suggestions" :aria-expanded="publicationSearchFocused && publicationSuggestions.length > 0 ? 'true' : 'false'" @focus="openSuggestionFacet('publication')" @input="openSuggestionFacet('publication')" @blur="setFacetSuggestionFocus('publication', false)" @keydown="handleSuggestionKeydown($event, 'publication')"><input type="hidden" name="publication" :value="activeFilters.publication"><small v-if="pendingDraftValue('publication')" class="library-filter-draft-state" data-library-pending-draft="publication">{{ pendingDraftText('publication') }}</small><ul v-if="mobileFilterPanelOpen && publicationSearchFocused && publicationSuggestions.length > 0" id="library-mobile-publication-suggestions" class="library-publication-suggestions" role="listbox"><li v-for="(publication, index) in publicationSuggestions" :id="suggestionOptionId('mobile', 'publication', index)" :key="`mobile-publication-${publication}`" role="option" :aria-selected="suggestionActiveIndexes.publication === index"><button type="button" class="library-publication-suggestion" @mousedown.prevent @click="selectPublicationSuggestion(publication, $event)">{{ publication }}</button></li></ul><small v-if="publicationSearchFocused && publicationSearch.trim() && publicationSearch.trim().length < 3" role="status">{{ t('library', 'Type at least {count} characters.', { count: 3 }) }}</small><small v-else-if="suggestionStatus.publication.loading" role="status">{{ t('library', 'Searching…') }}</small><p v-else-if="suggestionStatus.publication.error" role="alert">{{ suggestionStatus.publication.error }} <button type="button" @click="retryFacet('publication')">{{ t('library', 'Retry') }}</button></p><small v-else-if="publicationSearchFocused && publicationSearch.trim().length >= 3 && !publicationSuggestions.length" role="status">{{ t('library', 'No matches found.') }}</small></div>
          <div class="library-year-filter"><label for="library-mobile-year-search">{{ t('library', 'Publication year') }}</label><input id="library-mobile-year-search" v-model="yearSearch" type="search" name="yearSearch" autocomplete="off" :placeholder="t('library', 'Search publication years')" role="combobox" aria-autocomplete="list" :aria-activedescendant="activeSuggestionId('mobile', 'year')" aria-controls="library-mobile-year-suggestions" :aria-expanded="yearSearchFocused && yearSuggestions.length > 0 ? 'true' : 'false'" @focus="openSuggestionFacet('year')" @input="openSuggestionFacet('year')" @blur="setFacetSuggestionFocus('year', false)" @keydown="handleSuggestionKeydown($event, 'year')"><input type="hidden" name="year" :value="activeFilters.year"><small v-if="pendingDraftValue('year')" class="library-filter-draft-state" data-library-pending-draft="year">{{ pendingDraftText('year') }}</small><ul v-if="mobileFilterPanelOpen && yearSearchFocused && yearSuggestions.length > 0" id="library-mobile-year-suggestions" class="library-year-suggestions" role="listbox"><li v-for="(year, index) in yearSuggestions" :id="suggestionOptionId('mobile', 'year', index)" :key="`mobile-year-${year}`" role="option" :aria-selected="suggestionActiveIndexes.year === index"><button type="button" class="library-year-suggestion" @mousedown.prevent @click="selectYearSuggestion(year, $event)">{{ year }}</button></li></ul><small v-if="yearSearchFocused && yearSearch.trim() && yearSearch.trim().length < 2" role="status">{{ t('library', 'Type at least {count} characters.', { count: 2 }) }}</small><small v-else-if="suggestionStatus.year.loading" role="status">{{ t('library', 'Searching…') }}</small><p v-else-if="suggestionStatus.year.error" role="alert">{{ suggestionStatus.year.error }} <button type="button" @click="retryFacet('year')">{{ t('library', 'Retry') }}</button></p><small v-else-if="yearSearchFocused && yearSearch.trim().length >= 2 && !yearSuggestions.length" role="status">{{ t('library', 'No matches found.') }}</small></div>
          <div class="library-creator-filter"><label for="library-mobile-creator-search">{{ t('library', 'Author') }}</label><input id="library-mobile-creator-search" v-model="creatorSearch" type="search" name="creatorSearch" autocomplete="off" :placeholder="t('library', 'Search authors')" :title="t('library', 'Search by author name or surname (at least 3 characters), or choose a suggested author.')" role="combobox" aria-autocomplete="list" :aria-activedescendant="activeSuggestionId('mobile', 'creator')" aria-controls="library-mobile-creator-suggestions" :aria-expanded="creatorSearchFocused && creatorSuggestions.length > 0 ? 'true' : 'false'" @focus="openSuggestionFacet('creator')" @input="openSuggestionFacet('creator')" @blur="setFacetSuggestionFocus('creator', false)"  @keydown="handleSuggestionKeydown($event, 'creator')"><input type="hidden" name="creator" :value="activeFilters.creator"><small v-if="pendingDraftValue('creator')" class="library-filter-draft-state" data-library-pending-draft="creator">{{ pendingDraftText('creator') }}</small><ul v-if="mobileFilterPanelOpen && creatorSearchFocused && creatorSuggestions.length > 0" id="library-mobile-creator-suggestions" class="library-creator-suggestions" role="listbox"><li v-for="(creator, index) in creatorSuggestions" :id="suggestionOptionId('mobile', 'creator', index)" :key="`mobile-creator-${creator}`" role="option" :aria-selected="suggestionActiveIndexes.creator === index"><button type="button" class="library-creator-suggestion" @mousedown.prevent @click="selectCreatorSuggestion(creator, $event)">{{ creator }}</button></li></ul><small v-if="creatorSearchFocused && creatorSearch.trim() && creatorSearch.trim().length < 3" role="status">{{ t('library', 'Type at least {count} characters.', { count: 3 }) }}</small><small v-else-if="suggestionStatus.creator.loading" role="status">{{ t('library', 'Searching…') }}</small><p v-else-if="suggestionStatus.creator.error" role="alert">{{ suggestionStatus.creator.error }} <button type="button" @click="retryFacet('creator')">{{ t('library', 'Retry') }}</button></p><small v-else-if="creatorSearchFocused && creatorSearch.trim().length >= 3 && !creatorSuggestions.length" role="status">{{ t('library', 'No matches found.') }}</small></div>
          <label v-if="!activeFilters.share"><input v-model="activeFilters.manuallyEdited" type="checkbox" name="manuallyEdited" true-value="1" false-value="" value="1" @change="submitFiltersNow($event)"> {{ t('library', 'Manually edited') }}</label>
          <label>{{ t('library', 'Format') }}<select v-model="activeFilters.format" name="format" @change="submitFiltersNow($event)"><option value="">{{ t('library', 'All formats') }}</option><option v-for="format in formats" :key="`mobile-format-${format}`" :value="format">{{ upper(format) }}</option></select></label>
        </fieldset>
        <fieldset class="library-mobile-filter-group">
          <legend>{{ t('library', 'Location') }}</legend>
          <label>{{ t('library', 'Shelf') }}<select :value="activeFilters.share ? `share:${activeFilters.share}` : activeFilters.shelf" @change="setShelfScope"><option value="">{{ t('library', 'All shelves') }}</option><option v-for="shelf in shelves" :key="`mobile-shelf-${shelf}`" :value="shelf">{{ shelf }}</option><option v-for="shelf in sharedShelves" :key="shelf.id" :value="`share:${shelf.grant}`">{{ shelf.label }} · {{ shelf.owner }}</option></select></label>
          <div class="library-folder-filter"><label for="library-mobile-folder-search">{{ t('library', 'Folder') }}</label><input id="library-mobile-folder-search" v-model="folderSearch" type="search" name="folderSearch" autocomplete="off" :placeholder="t('library', 'Type at least 3 path characters')" :title="t('library', 'Select an exact folder path')" role="combobox" aria-autocomplete="list" :aria-activedescendant="activeSuggestionId('mobile', 'folder')" aria-controls="library-mobile-folder-suggestions" :aria-expanded="folderSearchFocused && folderSuggestions.length > 0 ? 'true' : 'false'" @focus="openSuggestionFacet('folder')" @input="openSuggestionFacet('folder')" @blur="setFacetSuggestionFocus('folder', false)" @keydown="handleSuggestionKeydown($event, 'folder')"><ul v-if="mobileFilterPanelOpen && folderSearchFocused && folderSuggestions.length > 0" id="library-mobile-folder-suggestions" class="library-folder-suggestions" role="listbox"><li v-for="(folder, index) in folderSuggestions" :id="suggestionOptionId('mobile', 'folder', index)" :key="`mobile-folder-${folder}`" role="option" :aria-selected="suggestionActiveIndexes.folder === index"><button type="button" class="library-folder-suggestion" @mousedown.prevent @click="selectFolderSuggestion(folder, $event)">{{ folder }}</button></li></ul><small v-if="folderSearchFocused && folderSearch.trim() && folderSearch.trim().length < 3" role="status">{{ t('library', 'Type at least {count} characters.', { count: 3 }) }}</small><small v-else-if="suggestionStatus.folder.loading" role="status">{{ t('library', 'Searching…') }}</small><p v-else-if="suggestionStatus.folder.error" role="alert">{{ suggestionStatus.folder.error }} <button type="button" @click="retryFacet('folder')">{{ t('library', 'Retry') }}</button></p><small v-else-if="folderSearchFocused && folderSearch.trim().length >= 3 && !folderSuggestions.length" role="status">{{ t('library', 'No matches found.') }}</small></div>
        </fieldset>
        <fieldset class="library-mobile-filter-group">
          <legend>{{ t('library', 'Review') }}</legend>
          <label>{{ t('library', 'Scan status') }}<select v-model="activeFilters.status" name="status" @change="submitFiltersNow($event)"><option value="">{{ t('library', 'All scan statuses') }}</option><option v-for="status in scanStatuses" :key="`mobile-scan-${status}`" :value="status">{{ status }}</option></select></label>
          <OcrFilters v-model:quality="activeFilters.ocrQuality" v-model:dispatch="activeFilters.ocrDispatch" @change="submitFiltersNow($event)" />
            <label>{{ t('library', 'Reading status') }}<select v-model="activeFilters.workflowStatus" name="workflowStatus" @change="submitFiltersNow($event)"><option value="">{{ t('library', 'All reading statuses') }}</option><option v-for="status in workflowStatuses" :key="`mobile-workflow-${status.value}`" :value="status.value">{{ t('library', status.label) }}</option></select></label>
          <label>{{ t('library', 'Suggested updates') }}<select v-model="activeFilters.scannerConflicts" name="scannerConflicts" @change="submitFiltersNow($event)"><option value="">{{ t('library', 'All metadata') }}</option><option value="1">{{ t('library', 'Suggested updates') }}</option></select></label>
        </fieldset>
        <fieldset class="library-mobile-filter-group">
          <legend>{{ t('library', 'Personal / display') }}</legend>
          <div class="library-tag-filter"><label for="library-mobile-tag-search">{{ t('library', 'Nextcloud tag') }}</label><input id="library-mobile-tag-search" v-model="tagSearch" type="search" name="tagSearch" autocomplete="off" :placeholder="t('library', 'Search tags')" role="combobox" aria-autocomplete="list" :aria-activedescendant="activeSuggestionId('mobile', 'tag')" aria-controls="library-mobile-tag-suggestions" :aria-expanded="tagSearchFocused && tagSuggestions.length > 0 ? 'true' : 'false'" @focus="openSuggestionFacet('tag')" @input="openSuggestionFacet('tag')" @blur="setFacetSuggestionFocus('tag', false)" @keydown="handleSuggestionKeydown($event, 'tag')"><input type="hidden" name="tag" :value="activeFilters.tag"><ul v-if="tagSearchFocused && tagSuggestions.length > 0" id="library-mobile-tag-suggestions" class="library-mobile-tag-suggestions" role="listbox"><li v-for="(tag, index) in tagSuggestions" :id="suggestionOptionId('mobile', 'tag', index)" :key="tag" role="option" :aria-selected="suggestionActiveIndexes.tag === index"><button type="button" class="library-tag-suggestion" @mousedown.prevent @click="selectTagSuggestion(tag, $event)">{{ tag }}</button></li></ul><small v-if="tagSearchFocused && tagSearch.trim() && tagSearch.trim().length < 2" role="status">{{ t('library', 'Type at least {count} characters.', { count: 2 }) }}</small><small v-else-if="suggestionStatus.tag.loading" role="status">{{ t('library', 'Searching…') }}</small><p v-else-if="suggestionStatus.tag.error" role="alert">{{ suggestionStatus.tag.error }} <button type="button" @click="retryFacet('tag')">{{ t('library', 'Retry') }}</button></p><small v-else-if="tagSearchFocused && tagSearch.trim().length >= 2 && !tagSuggestions.length" role="status">{{ t('library', 'No matches found.') }}</small><button type="submit" class="button secondary library-tag-apply" :class="pendingApplyClass('tag')">{{ t('library', 'Apply tag') }}</button></div>
          <label>{{ t('library', 'Sort') }}<select v-model="activeFilters.sort" name="sort" @change="submitFiltersAjax"><option v-if="activeFilters.q" value="relevance">{{ t('library', 'Relevance') }}</option><option value="title">{{ t('library', 'Title') }}</option><option value="recent">{{ t('library', 'Date added') }}</option><option value="publicationDate">{{ t('library', 'Publication date') }}</option><option value="publication">{{ t('library', 'Series') }}</option><option value="lastOpened">{{ t('library', 'Recently opened') }}</option><option value="format">{{ t('library', 'Format') }}</option><option value="workflowStatus">{{ t('library', 'Reading status (to read first)') }}</option></select><span v-if="catalogueRequestState.loading" class="library-inline-spinner" aria-hidden="true"></span></label>
          <label>{{ t('library', 'View') }}<select v-model="activeFilters.view" name="view" @change="submitFiltersAjax"><option value="compact">{{ t('library', 'Covers') }}</option><option value="list">{{ t('library', 'List') }}</option></select></label>
        </fieldset>
        <div class="library-mobile-filter-actions">
          <a v-if="resettableFilterChips.length > 0" :href="clearAllFiltersUrl()" class="button secondary library-mobile-filter-clear" @click.prevent="clearAllFilters">{{ t('library', 'Clear all') }}</a>
          <button type="submit" class="button primary library-mobile-filter-primary">{{ mobileFilterResultLabel }}</button>
        </div>
      </form>
    </details>
        <details v-if="canSaveCurrentView || savedCollections.length || collectionsExpanded" :open="collectionsExpanded" @toggle="collectionsExpanded = $event.target.open" id="library-collections" class="library-saved-collections library-save-search">
          <summary>{{ canSaveCurrentView ? t('library', 'Save this search') : t('library', 'Collections') }}</summary>
          <ul v-if="savedCollections.length"><li v-for="collection in savedCollections" :key="collection.id"><a :href="savedCollectionUrl(collection.filters)">{{ collection.name }}</a> <button type="button" :disabled="pinBusy" :aria-pressed="!!collection.pinned" @click="togglePin(collection)">{{ collection.pinned ? t('library', 'Unpin') : t('library', 'Pin to Home') }}</button></li></ul>
          <p v-if="savedCollections.length">{{ t('library', 'Collections show the books that match their filters now.') }}</p>
          <p v-if="pinError" role="alert">{{ pinError }}</p>
          <p v-if="!canSaveCurrentView">{{ t('library', 'Choose search terms or filters first, then save them as a custom collection.') }}</p>
          <form v-if="canSaveCurrentView" method="post" :action="savedCollectionSaveUrl" class="library-saved-collection-save-form" :title="!canSaveCurrentView ? t('library', 'Choose search terms or filters first, then save them as a custom collection.') : ''">
            <input type="hidden" name="requesttoken" :value="requestToken">
            <input type="hidden" name="savedCollectionFilters" :value="currentSavableFiltersJson">
            <label>
              <span class="library-control-label">{{ t('library', 'Collection name') }}</span>
              <input type="text" name="savedCollectionName" :placeholder="t('library', 'e.g. Bremen photo books')" :disabled="!canSaveCurrentView" autocomplete="off">
            </label>
            <button type="submit" class="button secondary" :disabled="!canSaveCurrentView" :title="t('library', 'Save current view')">{{ t('library', 'Save') }}</button>
          </form>
        </details>
        <form method="get" class="library-quick-filter-bar library-catalogue-toolbar" :aria-label="t('library', 'Catalogue toolbar')" @submit.prevent="submitFiltersAjax">
          <input type="hidden" name="q" :value="activeFilters.q"><input type="hidden" name="starred" :value="activeFilters.starred">
          <input v-for="hidden in quickHiddenFilters" :key="hidden.key" type="hidden" :name="hidden.key" :value="hidden.value">
          <label class="library-reading-status-control" data-library-control="reading-status">{{ t('library', 'Reading status') }}<select v-model="activeFilters.workflowStatus" name="workflowStatus" @change="submitFiltersAjax"><option value="">{{ t('library', 'All statuses') }}</option><option v-for="status in workflowStatuses" :key="`toolbar-workflow-${status.value}`" :value="status.value">{{ t('library', status.label) }}</option></select></label>
          <label class="library-sort-control" data-library-control="sort">{{ t('library', 'Sort') }}<select v-model="activeFilters.sort" name="sort" @change="submitFiltersAjax"><option v-if="activeFilters.q" value="relevance">{{ t('library', 'Relevance') }}</option><option value="title">{{ t('library', 'Title') }}</option><option value="recent">{{ t('library', 'Date added') }}</option><option value="publicationDate">{{ t('library', 'Publication date') }}</option><option value="publication">{{ t('library', 'Series') }}</option><option value="lastOpened">{{ t('library', 'Recently opened') }}</option><option value="format">{{ t('library', 'Format') }}</option><option value="workflowStatus">{{ t('library', 'Reading status (to read first)') }}</option></select><span v-if="catalogueRequestState.loading" class="library-inline-spinner" aria-hidden="true"></span></label>
          <small v-if="activeFilters.sort === 'workflowStatus'" class="library-status-sort-help">{{ t('library', 'Order: To read → Reading → Paused → Needs action → Finished → Reference → Abandoned → Not set.') }}</small>
          <nav class="library-view-mode-toggle" data-library-control="view" :aria-label="t('library', 'View')"><button type="button" data-library-view-mode="compact" :class="{ active: viewMode === 'compact' }" :aria-pressed="viewMode === 'compact' ? 'true' : 'false'" @click="setViewMode('compact')">{{ t('library', 'Covers') }}</button><button type="button" data-library-view-mode="list" :class="{ active: viewMode === 'list' }" :aria-pressed="viewMode === 'list' ? 'true' : 'false'" @click="setViewMode('list')">{{ t('library', 'List') }}</button></nav>
        </form>
      </div>



    </nav>

    <p v-if="batchLimitErrorMessage" class="library-warning library-batch-limit-error">{{ batchLimitErrorMessage }}</p>
    <p v-if="batchSelectionErrorMessage" class="library-warning library-batch-selection-error">{{ batchSelectionErrorMessage }}</p>
    <p v-if="batchMetadataApplyMessage" class="library-notice library-batch-metadata-apply-result">{{ batchMetadataApplyMessage }}</p>
    <div class="library-catalogue-request-status" role="status" aria-live="polite">
      <span v-if="catalogueRequestState.loading"><span class="library-inline-spinner" aria-hidden="true"></span>{{ catalogueRequestState.activity }}</span>
      <span v-else-if="catalogueRequestState.error">{{ catalogueRequestState.error }} <button type="button" @click="retryCatalogueRequest">{{ t('library', 'Retry') }}</button></span>
      <span v-else-if="pagination.totalPending && catalogueTotalState.loading">{{ t('library', 'Counting results…') }}</span>
      <span v-else-if="pagination.totalPending && catalogueTotalState.error">{{ catalogueTotalState.error }} <button type="button" @click="hydrateCatalogueTotal(true)">{{ t('library', 'Retry') }}</button></span>
      <span v-else-if="catalogueRequestState.completed">{{ limitedResultLabel || (pagination.total === null ? t('library', 'Results updated.') : n('library', 'Results updated. %n item.', 'Results updated. %n items.', pagination.total)) }}</span>
    </div>


    <section v-if="isDiscoveryPage" class="library-discovery-hero" aria-labelledby="library-discovery-heading">
      <p class="library-muted library-catalogue-eyebrow">{{ discoveryKindLabel }}</p>
      <h3 id="library-discovery-heading" :title="isCreatorDiscoveryPage ? t('library', 'Items by this creator, sorted by publication context when available.') : (isYearDiscoveryPage ? t('library', 'Items from this publication year, sorted by publication date when available.') : t('library', 'Items in this publication, sorted by issue/date context when available.'))">{{ discoveryTitle }}</h3>
      <div class="library-discovery-hero-metrics" :aria-label="t('library', 'Discovery summary')">
        <span>{{ limitedResultLabel || (pagination.total === null ? t('library', 'Counting results…') : n('library', '%n item', '%n items', pagination.total)) }}</span>
        <span v-if="publicationIssueContext?.earliestYear && publicationIssueContext?.latestYear">{{ publicationIssueContext.earliestYear }}–{{ publicationIssueContext.latestYear }}</span>
        <span v-if="publicationIssueContext?.datedCount">{{ publicationIssueContext.datedCount }} {{ t('library', 'dated') }}</span>
        <span v-if="publicationIssueContext?.undatedCount > 0">{{ publicationIssueContext.undatedCount }} {{ t('library', 'undated') }}</span>
      </div>
      <aside v-if="isPublicationDiscoveryPage && publicationIssueContext" class="library-publication-issue-context" :aria-label="t('library', 'Publication issue/date context')">
        <strong>{{ t('library', 'Publication contents') }}</strong>
        <span>{{ n('library', '%n item', '%n items', publicationIssueContext.itemCount) }}</span>
        <span v-if="publicationIssueContext.earliestYear && publicationIssueContext.latestYear">{{ publicationIssueContext.earliestYear }}–{{ publicationIssueContext.latestYear }}</span>
        <span>{{ publicationIssueContext.datedCount }} {{ t('library', 'with issue/date coverage') }}</span>
        <span v-if="publicationIssueContext.undatedCount > 0">{{ publicationIssueContext.undatedCount }} {{ t('library', 'without dates yet') }}</span>
        <span>{{ t('library', 'read-only grouping') }}</span>
      </aside>
      <section v-if="isPublicationDiscoveryPage && publicationIssueContext?.issueGroups?.length" class="library-publication-issue-groups" aria-labelledby="library-publication-issue-groups-heading">
        <div>
          <p class="library-muted library-catalogue-eyebrow">{{ t('library', 'Issue order') }}</p>
          <h4 id="library-publication-issue-groups-heading" :title="t('library', 'Comics, magazines and periodicals stay visible here even when Library only has dates or filename/path issue candidates. Use item details before editing metadata.')">{{ t('library', 'Read-only issue/date grouping') }}</h4>
        </div>
        <div class="library-publication-issue-strip" :aria-label="t('library', 'Visual issue strip')">
          <a v-for="group in publicationIssueContext.issueGroups" :key="`strip-${group.label}`" class="library-issue-strip-card" :href="detailsLink(group.items?.[0]?.detailsUrl || '#')">
            <span>{{ group.label }}</span>
            <strong>{{ group.items?.[0]?.issueLabel || t('library', 'Issue') }}</strong>
            <small>{{ n('library', '%n item', '%n items', group.items?.length || 0) }}</small>
          </a>
        </div>
        <p v-if="publicationIssueContext.gapRanges?.length" class="library-notice">{{ t('library', 'Gap') }}: {{ publicationIssueContext.gapRanges.join(', ') }}</p>
        <div v-for="group in publicationIssueContext.issueGroups" :key="group.label" class="library-publication-issue-group">
          <h5>{{ group.label }}</h5>
          <ol>
            <li v-for="(issue, index) in group.items" :key="issue.itemId">
              <span class="library-publication-issue-label">{{ issue.issueLabel }}</span>
              <a :href="detailsLink(issue.detailsUrl || '#')">{{ issue.title }}</a>
              <small>{{ issue.publicationType }}<template v-if="issue.publicationDate && issue.issueLabel !== (issue.coverDateLabel || issue.publicationDate)"> · {{ issue.coverDateLabel || issue.publicationDate }}</template></small>
              <small class="library-muted"><template v-if="index > 0">{{ t('library', 'Previous issue') }}</template><template v-if="index > 0 && index < group.items.length - 1"> · </template><template v-if="index < group.items.length - 1">{{ t('library', 'Next issue') }}</template></small>
            </li>
          </ol>
        </div>
        <details v-if="publicationIssueContext.unknownIssueItems?.length" class="library-publication-unknown-issues">
          <summary :title="t('library', 'Unknown issue/date rows remain visible instead of disappearing from the publication page.')">{{ t('library', 'Unknown issue/date') }} · {{ publicationIssueContext.unknownIssueItems.length }}</summary>
        </details>
      </section>
      <p><a :href="catalogueRootUrl" class="button secondary library-discovery-back-link">{{ t('library', 'Back to full catalogue') }}</a></p>
    </section>

    <div class="library-catalogue-status-row" :class="{ 'library-list-selection library-list-selection--active': selectedItemIds.length }" role="region" :aria-label="selectedItemIds.length ? t('library', 'Selection') : t('library', 'Results')">
      <div v-if="items.length" class="library-result-selection"><label class="library-select-visible"><input type="checkbox" :checked="visibleSelectedCount === items.length" :indeterminate="visibleSelectedCount > 0 && visibleSelectedCount < items.length" @change="selectVisibleItems"><span :title="t('library', 'Select all publications on this page')">{{ t('library', 'Select this page') }}</span></label></div>
      <p class="library-muted library-filter-result-summary"><span class="hidden-visually">{{ t('library', 'Showing') }}{{ ' ' }}</span>{{ pagination.from }}–{{ pagination.to }}<template v-if="pagination.total !== null">{{ ' ' }}{{ t('library', 'of') }}{{ ' ' }}{{ pagination.total }}</template><template v-else-if="limitedResultLabel">{{ ' · ' }}{{ limitedResultLabel }}</template>{{ ' ' }}<span class="hidden-visually">{{ t('library', 'catalogue items') }}</span></p>
      <nav ref="topPagination" tabindex="-1" class="library-pagination library-pagination--top" :aria-label="t('library', 'Catalogue pagination')">
        <span class="library-pagination-range">{{ t('library', 'Page') }} {{ pagination.page }}</span>
        <a v-if="pagination.previousUrl" :href="pagination.previousUrl" @click="pageCatalogue" @keydown.enter="pageCatalogue">{{ t('library', 'Previous') }}</a>
        <span v-else class="library-muted">{{ t('library', 'Previous') }}</span>
        <a v-if="pagination.nextUrl" :href="pagination.nextUrl" @click="pageCatalogue" @keydown.enter="pageCatalogue">{{ t('library', 'Next') }}</a>
        <span v-else class="library-muted">{{ t('library', 'Next') }}</span>
      </nav>
      <div v-if="selectedItemIds.length" class="library-selection-tools">
        <details>
          <summary><span aria-live="polite">{{ n('library', '%n publication selected', '%n publications selected', selectedItemIds.length) }}</span></summary>
          <ul><li v-for="{ id, title } in selectedEntries" :key="id"><bdi>{{ title || id }}</bdi>
            <button type="button" :aria-label="t('library', 'Remove {book} from selection', { book: title || id })" @click="removeItemSelection(id)">×</button>
          </li></ul>
        </details>
        <button type="button" @click="clearCatalogueSelection">{{ t('library', 'Clear selection') }}</button>
        <button ref="addToListTrigger" type="button" class="button secondary" :aria-expanded="addToListOpen" aria-controls="library-selection-list-picker"
          @click="addToListOpen ? closeAddToList() : addToListOpen = true">{{ t('library', 'Add to list…') }}</button>
      </div>
      <NcActions v-if="showCatalogueActions" ref="catalogueActions" class="library-catalogue-actions" :menu-name="actionsLabel" :disabled="catalogueRequestState.loading" force-menu force-name>
        <NcActionCaption :name="t('library', 'Metadata')" />
        <NcActionButton v-if="selectedItemIds.length" @click="startCatalogueAction('lookup')">{{ t('library', 'Find book details') }}</NcActionButton>
        <NcActionButton @click="startCatalogueAction('subjects')">{{ t('library', 'Edit subjects…') }}</NcActionButton>
        <template v-if="selectedItemIds.length">
          <NcActionButton @click="startCatalogueAction('edit')">{{ t('library', 'Edit metadata…') }}</NcActionButton>
          <NcActionButton @click="startCatalogueAction('tag')">{{ t('library', 'Add tag') }}</NcActionButton>
          <NcActionButton @click="startCatalogueAction('untag')">{{ t('library', 'Remove tag') }}</NcActionButton>
          <NcActionButton @click="startCatalogueAction('covers')">{{ t('library', 'Fresh covers') }}</NcActionButton>
        </template>
        <NcActionSeparator />
        <NcActionCaption :name="t('library', 'Organisation')" />
        <NcActionButton v-if="selectedItemIds.length" @click="startCatalogueAction('organise')">{{ t('library', 'Organise selected books') }}</NcActionButton>
        <NcActionButton :disabled="selectedItemIds.length > 0 && !filingSelectionIds.length" @click="startCatalogueAction('filing')">{{ t('library', 'Move to shelf or folder…') }}</NcActionButton>
        <NcActionButton @click="startCatalogueAction('naming')">{{ t('library', 'Magazine naming rules') }}</NcActionButton>
        <NcActionSeparator />
        <NcActionCaption :name="t('library', 'Files')" />
        <NcActionButton @click="startCatalogueAction('sync')">{{ t('library', 'Sync metadata to files') }}</NcActionButton>
        <NcActionButton v-if="selectedItemIds.length || catalogueState.activeFilters?.manuallyEdited === '1'"
          :disabled="editedSyncBusy" @click="startCatalogueAction('sync-edits')">{{ t('library', 'Sync edited metadata to files…') }}</NcActionButton>
        <NcActionButton @click="startCatalogueAction('ocr')">{{ t('library', 'PDF OCR') }}</NcActionButton>
        <template v-if="selectedItemIds.length">
          <NcActionSeparator />
          <NcActionButton @click="startCatalogueAction('reset')">{{ t('library', 'Reset metadata…') }}</NcActionButton>
          <NcActionButton @click="startCatalogueAction('delete')">{{ t('library', 'Delete source files…') }}</NcActionButton>
        </template>
      </NcActions>
      <p v-if="selectedEntries.some(entry => entry.shared) && selectedEntries.some(entry => !entry.shared)" class="library-selection-permissions">
        {{ t('library', 'Remove shared books from the selection to edit your own publications.') }}
        <button type="button" @click="keepEditableSelection">{{ t('library', 'Keep only my publications selected') }}</button>
      </p>
    </div>
    <div v-if="addToListOpen" id="library-selection-list-picker" class="library-selection-action" @keydown.esc.stop="closeAddToList">
      <AddToList selection-picker :item-ids="selectedItemIds" :request-token="requestToken" :lists-url="listsUrl" :preferred-list-id="addingToListId"
        @added="refreshPersonalListNavigation" />
      <button type="button" @click="closeAddToList">{{ t('library', 'Close') }}</button>
    </div>
    <DeleteBook v-if="canManageSelection && selectedItemIds.length" ref="deletePreview" external-trigger
      :books="selectedDeletionTargets" :request-token="requestToken" @selection-deleted="refreshAfterDeletion" @dismissed="nextTick(() => menuTrigger()?.focus())" />

    <div v-if="items.length === 0" class="library-empty-content" :class="{ 'library-first-run-guidance': hasNoConfiguredRoots || hasNoEnabledRoots, 'library-filter-empty-state': hasActiveFilters && !hasNoConfiguredRoots && !hasNoEnabledRoots }" role="status">
      <template v-if="catalogueState.shareUnavailable"></template>
      <template v-else-if="catalogueState.permissionWindow && pagination.nextUrl">
        <h3>{{ t('library', 'No readable books on this page') }}</h3>
        <a :href="pagination.nextUrl" @click="pageCatalogue">{{ t('library', 'Next') }}</a>
      </template>
      <template v-else-if="hasNoConfiguredRoots">
        <h3 :title="t('library', 'Add one folder path that already exists in Nextcloud Files, then run a scan to build the catalogue.')">{{ t('library', 'Add your first shelf') }}</h3>
        <p class="library-empty-actions"><a :href="settingsUrl" class="button primary">{{ t('library', 'Add a shelf') }}</a><span class="library-muted">{{ t('library', 'Choose a folder, save the shelf, then scan to browse its books.') }}</span></p>
      </template>
      <template v-else-if="hasNoEnabledRoots">
        <h3 :title="t('library', 'Enable a shelf in settings, then scan it to refresh the catalogue.')">{{ t('library', 'No enabled shelves') }}</h3>
        <p class="library-empty-actions"><a :href="settingsUrl" class="button primary">{{ t('library', 'Open Library settings') }}</a></p>
      </template>
      <template v-else-if="hasActiveFilters || activeShare || hasSharedShelves">
        <h3 :title="t('library', 'Try a broader search, remove one active chip, or clear every catalogue filter.')">{{ t('library', 'No items match these filters') }}</h3>
        <nav v-if="resettableFilterChips.length > 0" class="library-empty-filter-chips" :aria-label="t('library', 'Remove active filters')"><a v-for="chip in resettableFilterChips" :key="`empty-${chip.key}`" :href="filterChipRemoveUrl(chip.key)" class="library-filter-chip" :aria-label="`${t('library', 'Remove filter')}: ${chip.key.startsWith('subjectFilters:') ? chip.value : chip.label}`" @click.prevent="removeFilterChip(chip.key)"><strong>{{ chip.label }}<template v-if="chip.displayValue">:</template></strong><template v-if="chip.displayValue"> {{ ' ' }}<span class="library-filter-chip-value" :title="chip.value">{{ chip.displayValue }}</span></template> <span aria-hidden="true">×</span></a></nav>
        <p v-if="firstResettableFilterChip" class="library-muted">{{ t('library', 'Try removing {filter}.', { filter: firstResettableFilterChip.displayValue ? `${firstResettableFilterChip.label}: ${firstResettableFilterChip.displayValue}` : firstResettableFilterChip.label }) }}</p>
        <p class="library-empty-actions"><button v-if="titleCorrection" type="button" class="button secondary" @click="acceptTitleCorrection">{{ t('library', 'Did you mean {title}?').replace('{title}', () => titleCorrection) }}</button><button v-if="broadenedQuery && !catalogueRequestState.loading && !catalogueRequestState.error" type="button" class="button secondary" @click="broadenSearch">{{ t('library', 'Broaden search') }}</button><a v-if="hasClearableSearch" :href="clearSearchUrl()" class="button secondary library-empty-clear-search" @click.prevent="removeFilterChip('q')">{{ t('library', 'Clear search') }}</a></p>
      </template>
      <template v-else>
        <h3 :title="t('library', 'Run a scan from settings to index enabled roots. Source files stay in Nextcloud Files.')">{{ t('library', 'No catalogue items yet') }}</h3>
        <p class="library-empty-actions"><a :href="settingsUrl" class="button primary">{{ t('library', 'Run a scan from settings') }}</a></p>
      </template>
    </div>

    <section v-if="showCatalogueActions && selectedBatchAction && (selectedItemIds.length || selectedBatchAction === 'sync-edits')" class="library-selection-action library-list-selection" aria-labelledby="library-selection-action-heading" @submit.capture="appendSelectedItemIds" @keydown.esc.stop="switchBatchAction('')">
        <h3 id="library-selection-action-heading" tabindex="-1">{{ selectedItemIds.length
          ? n('library', '%n publication selected', '%n publications selected', selectedItemIds.length)
          : pagination.total === null ? t('library', 'All matching publications') : t('library', 'All matching publications ({count})', { count: pagination.total }) }}</h3>
        <button v-if="selectedBatchAction === 'sync-edits'" type="button" :disabled="editedSyncBusy" @click="confirmEditedSync">{{ t('library', 'Review edited metadata sync') }}</button>
          <form v-if="selectedBatchAction === 'tag'" method="post" :action="batchTagUrl" class="library-batch-action-card library-batch-tag-form"><input type="hidden" name="requesttoken" :value="requestToken"><label><span>{{ t('library', 'Add tag') }}</span><input type="text" name="nextcloudTagName" list="library-nextcloud-tag-suggestions" :placeholder="t('library', 'e.g. Review')" autocomplete="off"></label><button type="submit" class="button primary" :title="t('library', 'Applies only to the selected publications.')">{{ t('library', 'Apply') }}</button></form>
          <form v-if="selectedBatchAction === 'untag'" method="post" :action="batchTagRemoveUrl" class="library-batch-action-card library-batch-tag-remove-form"><input type="hidden" name="requesttoken" :value="requestToken"><label><span>{{ t('library', 'Remove tag') }}</span><input type="text" name="nextcloudTagName" list="library-nextcloud-tag-suggestions" :placeholder="t('library', 'e.g. Review')" autocomplete="off"></label><button type="submit" class="button secondary" :title="t('library', 'Removes the tag only from the selected publications.')">{{ t('library', 'Remove') }}</button></form>
          <form v-if="selectedBatchAction === 'reset'" method="post" :action="batchMetadataResetUrl" class="library-batch-action-card library-batch-metadata-reset-form"><input type="hidden" name="requesttoken" :value="requestToken"><input v-for="filter in batchHiddenFilters" :key="`reset-${filter.key}`" type="hidden" :name="filter.key" :value="filter.value"><input type="hidden" name="scannerConflicts" value="1"><p>{{ t('library', 'Reset conflicting fields in the selected publications to the last scanned values. This updates the catalogue record.') }}</p><button type="submit" class="button secondary">{{ t('library', 'Reset metadata') }}</button></form>
          <form v-if="selectedBatchAction === 'edit'" method="post" :action="batchMetadataEditPreviewUrl" class="library-batch-action-card library-batch-action-card--wide library-batch-metadata-edit-preview-form" target="_blank"><input type="hidden" name="requesttoken" :value="requestToken"><input v-for="filter in batchHiddenFilters" :key="`edit-preview-${filter.key}`" type="hidden" :name="filter.key" :value="filter.value"><label><span>{{ t('library', 'Metadata field') }}</span><select name="bulkEditField"><option value="publicationType">{{ t('library', 'Publication type') }}</option><option value="subtitle">{{ t('library', 'Subtitle') }}</option><option value="creators">{{ t('library', 'Source author credits') }}</option><option value="publication">{{ t('library', 'Publication / periodical') }}</option><option value="series">{{ t('library', 'Source series name') }}</option><option value="seriesNumber">{{ t('library', 'Source part in series') }}</option><option value="genre">{{ t('library', 'Source genre') }}</option><option value="publicationDate">{{ t('library', 'Publication date') }}</option><option value="language">{{ t('library', 'Language') }}</option><option value="publisher">{{ t('library', 'Publisher') }}</option><option value="subjects">{{ t('library', 'Subjects') }}</option><option value="classifications">{{ t('library', 'Classifications') }}</option></select></label><label><span>{{ t('library', 'Value') }}</span><input type="text" name="bulkEditValue" :placeholder="t('library', 'magazine, de, photography…')" autocomplete="off"></label><button type="submit" class="button secondary" :title="t('library', 'Preview first, then apply from the review page.')">{{ t('library', 'Preview edit') }}</button></form>
          <form v-if="selectedBatchAction === 'covers'" method="post" :action="batchCoverRefreshUrl" class="library-batch-action-card library-batch-cover-refresh-form"><input type="hidden" name="requesttoken" :value="requestToken"><input v-for="filter in batchHiddenFilters" :key="`cover-${filter.key}`" type="hidden" :name="filter.key" :value="filter.value"><button type="submit" class="button secondary" :title="t('library', 'Batch actions for selected publications')">{{ t('library', 'Fresh covers') }}</button></form>
        <button type="button" class="button secondary" @click="switchBatchAction('')">{{ t('library', 'Cancel') }}</button>
    </section>


    <div v-if="items.length > 0 && viewMode === 'list'" class="library-catalogue-list-scroll" data-library-catalogue-list-scroll>
      <table class="library-catalogue-list" data-library-catalogue-list>
        <caption class="hidden-visually">{{ t('library', 'Catalogue list') }}</caption>
        <thead>
          <tr>
            <th class="library-catalogue-list-selection"><span class="hidden-visually">{{ t('library', 'Selection') }}</span></th>
            <th class="library-catalogue-list-cover-heading"><span class="hidden-visually">{{ t('library', 'Cover') }}</span></th>
            <th scope="col">{{ t('library', 'Title') }}</th>
            <th scope="col">{{ t('library', 'Authors') }}</th>
            <th scope="col">{{ t('library', 'Publication date') }}</th>
            <th scope="col">{{ t('library', 'Series') }}</th>
            <th scope="col">{{ t('library', 'Format') }}</th>
            <th scope="col">{{ t('library', 'Shelf') }}</th>
            <th scope="col">{{ t('library', 'Actions') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in items" :key="item.id" class="library-catalogue-list-row" :class="{ 'library-catalogue-list-row--selected': isSelected(item.id), 'library-catalogue-list-row--open': sidebarOpen && Number(sidebarRequestedId) === Number(item.id) }">
            <td class="library-catalogue-list-selection"><label class="library-item-selection"><input type="checkbox" :checked="isSelected(item.id)" :aria-label="`${t('library', 'Select publication')}: ${item.title}`" @change="toggleItemSelection(item, $event.currentTarget.checked)"></label></td>
            <td class="library-catalogue-list-cover-cell"><button type="button" class="library-catalogue-list-cover library-cover-enlarge" aria-haspopup="dialog" :aria-label="t('library', 'Enlarge cover for {title}', { title: item.title })" @click="enlargeCover(item, $event)"><img :src="catalogueCoverUrl(item.coverUrl)" alt="" loading="lazy" decoding="async"></button></td>
            <th scope="row" class="library-catalogue-list-title-cell"><a class="library-cover-title-button library-catalogue-list-title" :href="detailsLink(item.detailsUrl)" @click="openCatalogueBook"><bdi class="library-bidi-human" dir="auto">{{ item.title }}</bdi></a><FilingStatusLink :status="item.shared ? undefined : filingStatuses[item.id]" :root="catalogueRootUrl" @open="openMoves" /><a v-if="duplicateHints[item.id]?.count" class="library-duplicate-badge" :href="`${catalogueRootUrl}?duplicates=1&bookId=${item.id}`">{{ t('library', 'Possible duplicates') }} · {{ duplicateHints[item.id].count }}{{ duplicateHints[item.id].status === 'partial' ? '+' : '' }}</a><small v-if="searchMatchLabels[item.searchMatch]" class="library-muted library-cover-context">{{ searchMatchLabels[item.searchMatch] }}</small><SearchExcerpt v-if="item.searchExcerpt?.length" :parts="item.searchExcerpt" /><small v-if="bookLanguageLabel(item.language)" class="library-result-language"><bdi dir="auto">{{ bookLanguageLabel(item.language) }}</bdi></small></th>
            <td class="library-catalogue-list-creators"><bdi v-if="item.creators" class="library-bidi-human" dir="auto">{{ item.displayCreators ?? item.creators }}</bdi><span v-else :aria-label="t('library', 'Unknown')">—</span></td>
            <td><time v-if="item.publicationDate" :datetime="item.publicationDate">{{ item.publicationDate }}</time><span v-else :aria-label="t('library', 'Unknown')">—</span></td>
            <td><bdi v-if="item.publication" class="library-bidi-human" dir="auto">{{ item.publication }}</bdi><span v-else :aria-label="t('library', 'Unknown')">—</span></td>
            <td><bdi v-if="item.extension || item.publicationType" :class="item.extension ? 'library-bidi-machine' : 'library-bidi-human'" :dir="item.extension ? 'ltr' : 'auto'">{{ item.extension ? upper(item.extension) : item.publicationType }}</bdi><span v-else :aria-label="t('library', 'Unknown')">—</span></td>
            <td><a v-if="item.shared" :href="item.shelfUrl">{{ item.shelf }} · {{ item.shareOwner }}</a><bdi v-else-if="item.shelf" class="library-bidi-human" dir="auto">{{ item.shelf }}</bdi><span v-else :aria-label="t('library', 'Unknown')">—</span></td>
            <td class="library-catalogue-list-actions"><a class="button primary" :href="item.openUrl" target="_blank" rel="noopener" @click="recordOpenBeforeNavigate(item, $event)">{{ t('library', 'Open') }}</a><button type="button" class="button secondary" @click="openDetailsDrawer(item, $event)">{{ t('library', 'Quick view') }}</button></td>
          </tr>
        </tbody>
      </table>
    </div>
    <div v-else-if="items.length > 0" class="library-cover-gallery" :class="coverGalleryClasses">
      <article v-for="item in items" :key="item.id" class="library-cover-card" :class="{ 'library-cover-card--selected': isSelected(item.id), 'library-cover-card--open': sidebarOpen && Number(sidebarRequestedId) === Number(item.id) }">
        <label class="library-item-selection"><input type="checkbox" :checked="isSelected(item.id)" :aria-label="`${t('library', 'Select publication')}: ${item.title}`" @change="toggleItemSelection(item, $event.currentTarget.checked)"></label>
        <button type="button" class="library-cover-link library-cover-enlarge" aria-haspopup="dialog" :aria-label="t('library', 'Enlarge cover for {title}', { title: item.title })" @click="enlargeCover(item, $event)">
          <CatalogueCover :src="catalogueCoverUrl(item.coverUrl)" />
        </button>
        <form method="post" :action="item.starUrl" class="library-cover-star-form" @submit.prevent="toggleStar(item, $event)">
          <input type="hidden" name="requesttoken" :value="requestToken">
          <input type="hidden" name="returnTo" value="catalogue">
          <input type="hidden" name="starred" :value="item.starred ? '0' : '1'">
          <button
            type="submit"
            class="library-cover-star-button"
            :class="{ 'library-cover-star-button--starred': item.starred }"
            :aria-pressed="item.starred ? 'true' : 'false'"
            :title="item.starred ? t('library', 'Remove from favorites') : t('library', 'Add to favorites')"
            :aria-label="item.starred ? t('library', 'Remove from favorites') : t('library', 'Add to favorites')"
            :aria-busy="starPending[item.id] ? 'true' : undefined"
            :disabled="starPending[item.id]"
            @click.prevent="toggleStar(item, $event)">
            {{ item.starred ? '★' : '☆' }}
          </button>
          <span v-if="starErrors[item.id]" :data-library-star-error="item.id" class="library-star-feedback" role="alert">{{ starErrors[item.id] }}</span>
        </form>
        <FilingStatusLink :status="item.shared ? undefined : filingStatuses[item.id]" :root="catalogueRootUrl" @open="openMoves" />
        <div class="library-cover-summary">
          <div class="library-cover-primary">
            <a v-if="duplicateHints[item.id]?.count" class="library-duplicate-badge" :href="`${catalogueRootUrl}?duplicates=1&bookId=${item.id}`">{{ t('library', 'Possible duplicates') }} · {{ duplicateHints[item.id].count }}{{ duplicateHints[item.id].status === 'partial' ? '+' : '' }}</a>
            <h3 :id="`library-card-title-${item.id}`"><a class="library-cover-title-button" :href="detailsLink(item.detailsUrl)" @click="openCatalogueBook"><bdi class="library-bidi-human" dir="auto">{{ item.title }}</bdi></a></h3>
            <p v-if="item.creators" class="library-cover-creator"><bdi class="library-bidi-human" dir="auto">{{ item.displayCreators ?? item.creators }}</bdi></p>
            <p v-if="item.shared" class="library-muted">{{ t('library', 'Shared read-only by {owner}', { owner: item.shareOwner }) }}</p>
            <p v-if="searchMatchLabels[item.searchMatch]" class="library-muted library-cover-context">{{ searchMatchLabels[item.searchMatch] }}</p>
            <SearchExcerpt v-if="item.searchExcerpt?.length" :parts="item.searchExcerpt" />
            <p v-if="cardContext(item)" class="library-cover-context"><bdi class="library-bidi-human" dir="auto">{{ cardContext(item) }}</bdi></p>
            <p v-if="bookLanguageLabel(item.language)" class="library-result-language"><bdi dir="auto">{{ bookLanguageLabel(item.language) }}</bdi></p>
            <button type="button" class="library-quick-view" :aria-expanded="sidebarOpen && Number(sidebarRequestedId) === Number(item.id)" :aria-label="`${t('library', 'Quick view')}: ${item.title}`" @click="openDetailsDrawer(item, $event)">{{ t('library', 'Quick view') }}</button>
          </div>
        </div>
      </article>
    </div>

    <p v-if="duplicateSuggestionsEnabled && (duplicateHintStatus === 'building' || Object.values(duplicateHints).some(entry => entry.status === 'partial'))" class="library-duplicate-page-status" role="status"><LabelHelp :text="t('library', 'Suggestions are incomplete while indexing or when candidate limits are reached.')">{{ t('library', 'Duplicate suggestions updating') }}</LabelHelp></p>
    <nav v-if="items.length > 0" class="library-pagination library-pagination--bottom" :aria-label="t('library', 'Catalogue pagination')">
      <span class="library-pagination-range">{{ t('library', 'Page') }} {{ pagination.page }}<span v-if="pagination.visible > 0"> · {{ pagination.from }}–{{ pagination.to }}</span></span>
      <a v-if="pagination.previousUrl" :href="pagination.previousUrl" @click="pageCatalogue" @keydown.enter="pageCatalogue">{{ t('library', 'Previous') }}</a>
      <span v-else class="library-muted">{{ t('library', 'Previous') }}</span>
      <a v-if="pagination.nextUrl" :href="pagination.nextUrl" @click="pageCatalogue" @keydown.enter="pageCatalogue">{{ t('library', 'Next') }}</a>
      <span v-else class="library-muted">{{ t('library', 'Next') }}</span>
    </nav>

  </section>

  </template>
  </div>
    </NcAppContent>
    <NcAppSidebar
      ref="sidebarComponent"
      class="library-native-item-sidebar"
      :open="sidebarOpen"
      no-toggle
      :loading="sidebarState.loading"
      :name="selectedDrawerItem?.title || t('library', 'Publication details')"
      :subname="selectedDrawerItem?.displayCreators ?? selectedDrawerItem?.creators ?? ''"
      :role="sidebarIsMobile ? 'dialog' : undefined"
      :aria-modal="sidebarIsMobile ? 'true' : undefined"
      :aria-labelledby="sidebarIsMobile ? 'library-detail-drawer-heading' : undefined"
      :aria-describedby="sidebarIsMobile && selectedDrawerItem ? 'library-detail-drawer-keyboard-hint' : undefined"
      @opened="handleSidebarOpened"
      @closed="handleSidebarClosed"
      @close="closeDetailsDrawer">
      <div class="library-sidebar-content">
        <h2 id="library-detail-drawer-heading" ref="sidebarHeading" class="hidden-visually" tabindex="-1">{{ selectedDrawerItem?.title || t('library', 'Publication details') }}</h2>
        <p v-if="sidebarState.loading && !selectedDrawerItem" class="library-muted" role="status" aria-live="polite">{{ t('library', 'Loading publication details…') }}</p>
        <div v-else-if="sidebarState.error" class="library-sidebar-state" :role="sidebarState.missing ? 'status' : 'alert'">
          <p>{{ sidebarState.error }}</p>
          <button v-if="!sidebarState.missing" type="button" class="button secondary" @click="selectSidebarItem(sidebarRequestedId, { historyMode: 'none', grant: sidebarRequestedGrant })">{{ t('library', 'Try again') }}</button>
        </div>
        <template v-else-if="selectedDrawerItem">
          <p id="library-detail-drawer-keyboard-hint" class="hidden-visually">{{ t('library', 'Escape closes; arrow keys browse neighbouring visible items.') }}</p>
          <div class="library-sidebar-publication-header">
            <button type="button" class="library-detail-drawer-cover-button library-cover-enlarge" aria-haspopup="dialog" :aria-label="t('library', 'Enlarge cover for {title}', { title: selectedDrawerItem.title })" @click="enlargeCover(selectedDrawerItem, $event)"><img class="library-detail-drawer-cover" :src="selectedDrawerItem.coverUrl" alt="" loading="lazy" decoding="async"></button>
            <div class="library-sidebar-publication-summary">
              <p class="library-muted library-catalogue-eyebrow"><bdi class="library-bidi-human" dir="auto">{{ selectedDrawerItem.publicationType || t('library', 'Publication') }}</bdi><span v-if="selectedDrawerItem.extension"> · <bdi class="library-bidi-machine" dir="ltr">{{ upper(selectedDrawerItem.extension) }}</bdi></span></p>
              <div class="library-detail-drawer-actions"><a class="button primary" :href="selectedDrawerItem.openUrl" target="_blank" rel="noopener" @click="recordOpenBeforeNavigate(selectedDrawerItem, $event)">{{ t('library', 'Open') }}</a><SearchableCopyLink :item="selectedDrawerItem" :request-token="requestToken" /><a class="button secondary" :href="detailsLink(selectedDrawerItem.detailsUrl)" @click="openCatalogueBook">{{ t('library', 'Full details') }}</a><NcActions :aria-label="t('library', 'File actions')"><NcActionLink v-if="selectedDrawerItem.filesUrl" :href="selectedDrawerItem.filesUrl">{{ t('library', 'Show in Files') }}</NcActionLink><NcActionLink :href="selectedDrawerItem.downloadUrl">{{ t('library', 'Download') }}</NcActionLink></NcActions></div>
            </div>
          </div>
          <button v-if="canLookupSidebarItem" ref="sidebarLookupTrigger" type="button" class="button secondary"
            aria-controls="library-quick-view-lookup" :aria-expanded="sidebarLookupOpen"
            @click="sidebarLookupOpen ? closeSidebarLookup() : sidebarLookupOpen = true">{{ t('library', 'Find book details') }}</button>
          <QuickViewLookup v-if="sidebarLookupOpen && canLookupSidebarItem" :key="selectedDrawerItem.id"
            :item="selectedDrawerItem" :request-token="requestToken" :on-saved="updateSidebarLookupItem" @close="closeSidebarLookup" />
          <template v-else>
            <DeleteBook v-if="selectedDrawerItem.scanStatus !== 'missing'" :books="[deletionTarget(selectedDrawerItem.id, selectedDrawerItem.title)]" :request-token="requestToken" @selection-deleted="refreshAfterDeletion" />
            <AddToList :key="selectedDrawerItem.id" :item-ids="[Number(selectedDrawerItem.id)]" :request-token="requestToken" :lists-url="listsUrl" />
            <nav class="library-sidebar-sections" :aria-label="t('library', 'Publication detail sections')">
              <button v-for="section in sidebarSections" :key="section.key" type="button" :class="{ active: sidebarSection === section.key }" :aria-current="sidebarSection === section.key ? 'page' : undefined" @click="sidebarSection = section.key">{{ t('library', section.label) }}</button>
            </nav>
            <section v-if="sidebarSection === 'overview'" class="library-sidebar-section" aria-labelledby="library-sidebar-overview-heading">
              <h3 id="library-sidebar-overview-heading">{{ t('library', 'Overview') }}</h3>
              <dl v-if="selectedDrawerItem.fileLocation || (!selectedDrawerItem.shared && selectedDrawerItem.cachedPath)" class="library-drawer-location">
                <div><dt>{{ t('library', 'Location') }}</dt><dd>
                  <a v-if="selectedDrawerItem.filesUrl && selectedDrawerItem.scanStatus !== 'missing'" :href="selectedDrawerItem.filesUrl" :title="t('library', 'Show in Files')"><bdi dir="ltr">{{ selectedDrawerItem.fileLocation || selectedDrawerItem.cachedPath }}</bdi></a>
                  <bdi v-else dir="ltr">{{ selectedDrawerItem.fileLocation || selectedDrawerItem.cachedPath }}</bdi>
                </dd></div>
              </dl>
              <p v-if="selectedDrawerDescription" class="library-sidebar-description"><bdi class="library-bidi-human" dir="auto">{{ selectedDrawerDescription }}</bdi></p>
              <dl class="library-detail-drawer-facts"><div v-if="selectedDrawerItem.publication"><dt>{{ t('library', 'Publication / periodical') }}</dt><dd><a class="library-detail-facet-link" :href="drawerFacetFilterUrl('publication', selectedDrawerItem.publication)" :title="t('library', 'Filter catalogue by this publication or periodical')" @click="applyDrawerFacetFilter($event, 'publication', selectedDrawerItem.publication)"><bdi class="library-bidi-human" dir="auto">{{ selectedDrawerItem.publication }}</bdi></a></dd></div><div v-if="selectedDrawerItem.publicationDate"><dt>{{ t('library', 'Date') }}</dt><dd><a v-if="selectedDrawerPublicationYear" class="library-detail-facet-link" :href="drawerFacetFilterUrl('year', selectedDrawerPublicationYear)" :title="t('library', 'Filter catalogue by this publication year')" @click="applyDrawerFacetFilter($event, 'year', selectedDrawerPublicationYear)">{{ selectedDrawerPublicationYear }}</a><span v-if="selectedDrawerPublicationYear && selectedDrawerItem.publicationDate !== selectedDrawerPublicationYear"> · </span><span v-if="selectedDrawerItem.publicationDate !== selectedDrawerPublicationYear">{{ selectedDrawerItem.publicationDate }}</span></dd></div><div v-if="selectedDrawerItem.publisher"><dt>{{ t('library', 'Publisher') }}</dt><dd><a class="library-detail-facet-link" :href="drawerFacetFilterUrl('publisher', selectedDrawerItem.publisher)" :title="t('library', 'Filter catalogue by this publisher')" @click="applyDrawerFacetFilter($event, 'publisher', selectedDrawerItem.publisher)"><bdi class="library-bidi-human" dir="auto">{{ selectedDrawerItem.publisher }}</bdi></a></dd></div><div v-if="selectedDrawerLanguages.length"><dt>{{ t('library', 'Language') }}</dt><dd class="library-detail-facet-list"><a v-for="language in selectedDrawerLanguages" :key="language" class="library-detail-facet-link" :href="drawerFacetFilterUrl('language', language)" :title="t('library', 'Filter catalogue by this language')" @click="applyDrawerFacetFilter($event, 'language', language)"><bdi class="library-bidi-machine" dir="ltr">{{ language }}</bdi></a></dd></div><div v-if="selectedDrawerItem.shelf"><dt>{{ t('library', 'Shelf') }}</dt><dd>{{ selectedDrawerItem.shelf }}</dd></div></dl>
            </section>
            <section v-else-if="sidebarSection === 'metadata'" class="library-sidebar-section" aria-labelledby="library-sidebar-metadata-heading">
              <DuplicateSuggestions v-if="duplicateSuggestionsEnabled" :key="`${selectedDrawerItem.id}:${selectedDrawerItem.title}:${selectedDrawerItem.creators}`" :item-id="Number(selectedDrawerItem.id)" :request-token="requestToken" />
              <h3 id="library-sidebar-metadata-heading">{{ t('library', 'Metadata') }}</h3>
              <form class="library-sidebar-metadata-form" @submit.prevent="saveSidebarMetadata">
                <label>{{ t('library', 'Title') }}<input v-model="sidebarMetadataDraft.title" name="title" required></label>
                <label><LabelHelp :text="t('library', 'Book series name, stored separately from the existing Publication field.')">{{ t('library', 'Series') }}</LabelHelp><input v-model="sidebarMetadataDraft.series" name="series" maxlength="255"></label>
                <label><LabelHelp :text="t('library', 'Text such as 01, 2.5 or Volume II. Leading zeros and labels are preserved.')">{{ t('library', 'Part in series') }}</LabelHelp><input v-model="sidebarMetadataDraft.seriesNumber" name="seriesNumber" maxlength="64"></label>
                <label><LabelHelp :text="t('library', 'Genre metadata imported from the publication file.')">{{ t('library', 'Source genre') }}</LabelHelp><input v-model="sidebarMetadataDraft.genre" name="genre" maxlength="255"></label>
                <label>{{ t('library', 'Publication date') }}<input v-model="sidebarMetadataDraft.publicationDate" name="publicationDate" inputmode="numeric" :placeholder="t('library', 'e.g. 2026')"></label>
                <fieldset><legend>{{ t('library', 'Identifiers') }}</legend><div v-for="(identifier, index) in sidebarMetadataDraft.identifiers" :key="index" class="library-sidebar-identifier"><select v-model="identifier.scheme" :aria-label="t('library', 'Identifier type')"><option value="isbn">{{ t('library', 'ISBN') }}</option><option value="issn">{{ t('library', 'ISSN') }}</option><option value="asin">{{ t('library', 'ASIN') }}</option><option value="ggkey">{{ t('library', 'GGKEY') }}</option></select><input v-model="identifier.displayValue" :aria-label="t('library', 'Identifier value')"><button type="button" class="button secondary" @click="removeSidebarIdentifier(index)">{{ t('library', 'Remove') }}</button></div><button type="button" class="button secondary" @click="addSidebarIdentifier">{{ t('library', 'Add identifier') }}</button></fieldset>
                <p v-if="sidebarMetadataState.error" role="alert">{{ sidebarMetadataState.error }}</p><p v-else-if="sidebarMetadataState.saved" role="status">{{ sidebarMetadataState.saved }}</p>
                <button type="submit" class="button primary" :disabled="sidebarState.loading || !selectedDrawerItem.metadataRevision || sidebarMetadataState.saving">{{ sidebarMetadataState.saving ? t('library', 'Saving…') : t('library', 'Save metadata') }}</button>
              </form>
              <section v-if="reviewConflictFieldsFor(selectedDrawerItem).length" class="library-sidebar-review" aria-labelledby="library-sidebar-suggestions-heading"><h4 id="library-sidebar-suggestions-heading"><LabelHelp :text="t('library', 'Suggestions are optional and never replace your edits automatically.')">{{ t('library', 'Scanner suggestions') }}</LabelHelp></h4><dl><div v-for="field in reviewConflictFieldsFor(selectedDrawerItem)" :key="field.field"><dt>{{ field.field }} · {{ field.sourceProvenance }}</dt><dd>{{ t('library', 'Current') }}: {{ field.currentValue || '—' }}<br>{{ t('library', 'Suggestion') }}: {{ field.scannerCandidate || '—' }}</dd></div></dl></section>
            </section>
            <section v-else class="library-sidebar-section" aria-labelledby="library-sidebar-activity-heading"><h3 id="library-sidebar-activity-heading">{{ t('library', 'Activity') }}</h3><dl class="library-detail-drawer-facts"><div><dt>{{ t('library', 'Scan status') }}</dt><dd>{{ selectedDrawerItem.scanStatus || '—' }}</dd></div><div v-if="selectedDrawerItem.workflowStatus"><dt>{{ t('library', 'Reading status') }}</dt><dd>{{ selectedDrawerItem.workflowStatus }}</dd></div><div v-if="selectedDrawerItem.metadataSource"><dt>{{ t('library', 'Metadata source') }}</dt><dd><bdi class="library-bidi-machine" dir="ltr">{{ selectedDrawerItem.metadataSource }}</bdi></dd></div><div v-if="selectedDrawerItem.cachedPath"><dt>{{ t('library', 'File') }}</dt><dd class="library-detail-drawer-file"><a v-if="selectedDrawerItem.openUrl" :href="selectedDrawerItem.openUrl" target="_blank" rel="noopener" @click="recordOpenBeforeNavigate(selectedDrawerItem, $event)"><bdi dir="ltr">{{ selectedDrawerItem.cachedPath }}</bdi></a><bdi v-else dir="ltr">{{ selectedDrawerItem.cachedPath }}</bdi></dd></div></dl></section>
            <nav v-if="selectedDrawerItem.canonicalAuthors?.length" class="library-author-links" :aria-label="t('library', 'Authors')"><a v-for="author in selectedDrawerItem.canonicalAuthors" :key="author.id" class="button secondary" :href="`${catalogueRootUrl}?authors=1&authorId=${author.id}`"><bdi dir="auto">{{ author.name }}</bdi></a></nav>
            <nav v-else-if="selectedDrawerItem.authors?.length" class="library-author-links" :aria-label="t('library', 'Authors')"><a v-for="author in selectedDrawerItem.authors" :key="author" class="button secondary" :href="creatorLandingUrl(author)"><bdi dir="auto">{{ author }}</bdi></a></nav>
            <nav v-if="selectedDrawerItem.canonicalSeries?.length" class="library-author-links" :aria-label="t('library', 'Series')"><a v-for="series in selectedDrawerItem.canonicalSeries" :key="series.id" class="button secondary" :href="`${catalogueRootUrl}?series=1&seriesId=${series.id}`"><bdi dir="auto">{{ series.name }}<template v-if="series.part"> · {{ series.part }}</template></bdi></a></nav>
            <nav class="library-detail-drawer-stepper" :aria-label="t('library', 'Browse neighbouring items')"><button type="button" class="button secondary" :disabled="!drawerPreviousItem" @click="showDrawerItem(drawerPreviousItem)">{{ t('library', 'Previous item') }}</button><button type="button" class="button secondary" :disabled="!drawerNextItem" @click="showDrawerItem(drawerNextItem)">{{ t('library', 'Next item') }}</button></nav>
          </template>
        </template>
      </div>
    </NcAppSidebar>
  </NcContent>
</template>

<style>
.library-duplicate-badge { display:inline-block; padding:3px 6px; border-radius:6px; background:var(--color-primary-element-light); font-size:12px; white-space:normal; overflow-wrap:anywhere; }
/* Both the app wrapper and the Home panel otherwise inherit a desktop width cap. */
@media (min-width: 1200px) {
  #library-app.library-app:has(> #library-home),
  #library-app.library-app > #library-home {
    max-width: 100%;
  }
}

.library-home {
  container-type: inline-size;
  grid-template-columns: minmax(0, 1fr);
  display: grid;
  gap: 28px;
}

.library-home-header,
.library-home-row > header,
.library-home-attention {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
}

.library-home-header h2,
.library-home-row h3,
.library-home-row p,
.library-home-attention h3,
.library-home-attention p {
  margin-block: 0;
}

.library-home-card-row {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(140px, 1fr));
  gap: 12px;
  margin-top: 12px;
}

@container (max-width: 72rem) {
  .library-home-card-row > article:nth-child(n + 9) { display: none; }
}

.library-home-card-row .library-home-card {
  min-width: 0;
}

.library-home-card .library-cover-summary {
  padding: 10px;
}

.library-home-card h4 {
  margin: 0 0 4px;
}

.library-home-shelves {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 190px), 1fr));
  gap: 10px;
  margin-top: 12px;
}

.library-home-shelves a {
  display: grid;
  gap: 4px;
  padding: 12px;
  border: 1px solid var(--color-border, #ddd);
  border-radius: var(--border-radius-large, 12px);
  background: var(--color-main-background, #fff);
}

.library-shelf-summary-grid {
  display: grid;
  gap: 12px;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 270px), 1fr));
  margin-top: 16px;
}

.library-shelf-tree {
  display: grid;
  gap: 10px;
  list-style: none;
  margin: 16px 0 0;
  padding: 0;
}

.library-shelf-tree .library-shelf-tree {
  border-inline-start: 2px solid var(--color-border, #ddd);
  margin: 10px 0 0 18px;
  padding-inline-start: 14px;
}

.library-shelf-tree-node {
  position: relative;
}

.library-shelf-tree-toggle {
  inset-inline-start: 8px;
  min-height: 32px;
  min-width: 32px;
  position: absolute;
  top: 8px;
  z-index: 1;
}

.library-shelf-tree-node:has(> .library-shelf-tree-toggle) > .library-shelf-summary-card {
  padding-inline-start: 48px;
}

.library-shelf-summary-card {
  background: var(--color-main-background, #fff);
  border: 1px solid var(--color-border, #ddd);
  border-radius: var(--border-radius-large, 12px);
  color: inherit;
  display: grid;
  gap: 8px;
  min-height: 80px;
  padding: 16px;
  text-decoration: none;
}

.library-shelf-summary-card:hover,
.library-shelf-summary-card:focus {
  border-color: var(--color-primary-element);
  text-decoration: none;
}

.library-shelf-summary-title {
  align-items: baseline;
  display: flex;
  gap: 12px;
  justify-content: space-between;
}

.library-shelves-empty {
  background: var(--color-background-hover, #f6f6f6);
  border-radius: var(--border-radius-large, 12px);
  margin-top: 16px;
  padding: 16px;
}

.library-home-attention {
  padding: 12px 14px;
  border-top: 1px solid var(--color-border, #ddd);
  background: var(--color-background-hover, #f6f6f6);
}

.library-home-row-empty {
  margin-top: 10px !important;
}

@media (max-width: 512px) {
  .library-native-item-sidebar.app-sidebar {
    box-sizing: border-box;
    max-width: 100%;
  }
}

.library-sidebar-content {
  display: grid;
  gap: 16px;
  padding: 16px;
  overflow-wrap: anywhere;
}

.library-sidebar-publication-header {
  align-items: end;
  display: grid;
  gap: 12px;
  grid-template-columns: 88px minmax(0, 1fr);
}

.library-sidebar-publication-summary {
  display: grid;
  gap: 10px;
  min-width: 0;
}

.library-sidebar-publication-summary p {
  margin: 0;
}

.library-bidi-human,
.library-bidi-machine {
  unicode-bidi: isolate;
}

.library-layout-stress-probe {
  box-sizing: border-box;
  max-width: 100%;
  min-width: 0;
  overflow-wrap: anywhere;
  white-space: normal;
}

.library-sidebar-state,
.library-sidebar-provenance,
.library-sidebar-review,
.library-sidebar-section {
  display: grid;
  gap: 8px;
}

.library-sidebar-sections {
  border-block-end: 1px solid var(--color-border);
  display: flex;
  gap: 4px;
}

.library-sidebar-sections button {
  background: transparent;
  border: 0;
  border-block-end: 3px solid transparent;
  min-height: var(--default-clickable-area, 44px);
  padding-inline: 10px;
}

.library-sidebar-sections button.active {
  border-block-end-color: var(--color-primary-element);
  color: var(--color-primary-element);
  font-weight: 700;
}

.library-sidebar-metadata-form,
.library-sidebar-metadata-form label,
.library-sidebar-metadata-form fieldset {
  display: grid;
  gap: 8px;
}

.library-sidebar-metadata-form input {
  box-sizing: border-box;
  width: 100%;
  min-width: 0;
}

.library-sidebar-metadata-form fieldset {
  border: 0;
  margin: 0;
  padding: 0;
}

.library-sidebar-identifier {
  align-items: center;
  display: grid;
  gap: 6px;
  grid-template-columns: minmax(70px, 0.6fr) minmax(110px, 1.4fr) auto;
}

.library-sidebar-provenance dl,
.library-sidebar-review dl {
  display: grid;
  gap: 8px;
  margin: 0;
}

.library-sidebar-provenance dl div,
.library-sidebar-review dl div {
  border-inline-start: 3px solid var(--color-border-maxcontrast);
  padding-inline-start: 10px;
}

.library-drawer-location dd { min-width: 0; overflow-wrap: anywhere; user-select: text; }
.library-result-language {
  color: var(--color-text-maxcontrast);
  display: block;
  font-size: 0.72rem;
  line-height: 1.15;
  margin: 0;
  overflow-wrap: anywhere;
}
.library-cover-gallery .library-result-language { color: inherit; }

.library-sidebar-description {
  white-space: pre-wrap;
}

.library-review-destination {
  display: grid;
  gap: 18px;
  margin: 0 auto;
  max-width: 1120px;
  padding: 20px;
}

.library-review-header h2,
.library-review-result-card h3 {
  margin: 0;
}

.library-review-queues {
  display: grid;
  gap: 8px;
  grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
}

.library-review-queue-link,
.library-review-result-card {
  background: var(--color-main-background);
  border: 1px solid var(--color-border);
  border-radius: var(--border-radius-large);
}

.library-review-queue-link {
  align-items: center;
  color: var(--color-main-text);
  display: flex;
  justify-content: space-between;
  min-height: 44px;
  padding: 8px 12px;
  text-decoration: none;
}

.library-review-queue-link.active,
.library-review-queue-link:focus-visible,
.library-review-queue-link:hover {
  border-color: var(--color-primary-element);
  background: var(--color-background-hover);
}

.library-review-filter-form,
.library-review-result-card,
.library-review-result-card > p {
  align-items: center;
  display: flex;
  gap: 10px;
}

.library-review-filter-form label {
  flex: 1;
}

.library-review-filter-form input {
  width: 100%;
}

.library-review-results {
  display: grid;
  gap: 10px;
}

.library-review-result-card {
  justify-content: space-between;
  padding: 14px;
}

.library-review-result-main,
.library-metadata-review-item-heading {
  align-items: flex-start;
  display: flex;
  gap: 0.8rem;
  min-width: 0;
}

.library-review-result-main > div,
.library-metadata-review-item-heading > div { min-width: 0; overflow-wrap: anywhere; }

.library-review-cover-link { display: block; flex: 0 0 64px; width: 64px; }
.library-review-cover-link:focus-visible { border-radius: 8px; outline: 2px solid var(--color-primary-element); outline-offset: 2px; }
.library-review-cover-link .library-cover-frame { width: 64px; }
.library-review-cover-link .library-cover-fallback { border-radius: 4px; font-size: 0.62rem; padding: 0.15rem; }

.library-review-apply-success {
  background: color-mix(in srgb, var(--color-success, #2e7d32) 12%, var(--color-main-background));
  border: 1px solid color-mix(in srgb, var(--color-success, #2e7d32) 45%, var(--color-border));
  border-radius: 10px;
  margin: 0;
  padding: 0.6rem 0.8rem;
}

.library-review-request-status:empty {
  display: none;
}

@media (max-width: 600px) {
  .library-review-destination {
    padding: 10px;
  }

  .library-review-filter-form,
  .library-review-result-card {
    align-items: stretch;
    flex-direction: column;
  }

  .library-review-cover-link,
  .library-review-cover-link .library-cover-frame { width: 54px; }

  .library-review-cover-link { flex-basis: 54px; }
}

@media (max-width: 1024px) {
  /* A solid panel stays legible above catalogue text in Firefox and dark themes. */
  #app-navigation-vue { background-color: var(--color-main-background); }
}

.library-navigation-group-label {
  border-block-start: 1px solid var(--color-border, #ddd);
  list-style: none;
  margin: 12px 12px 4px;
  padding-block-start: 10px;
}
.library-navigation-group-label--first { border: 0; margin-block-start: 4px; padding-block-start: 0; }
.library-navigation-group-label h2 {
  color: var(--color-text-maxcontrast);
  font-size: 0.8rem;
  font-weight: 700;
  line-height: 1.5;
  margin: 0;
}
.library-navigation-tools { border-block-start: 1px solid var(--color-border, #ddd); list-style: none; margin: 12px 12px 4px; padding-block-start: 4px; }
.library-navigation-tools > details > summary {
  align-items: center;
  border-radius: var(--border-radius-element, 8px);
  color: var(--color-text-maxcontrast);
  cursor: pointer;
  display: flex;
  font-size: 0.8rem;
  font-weight: 700;
  gap: 6px;
  min-height: 44px;
  padding: 4px 0;
}
.library-navigation-tools > details > summary::-webkit-details-marker { display: none; }
.library-navigation-tools > details > summary:hover,
.library-navigation-tools > details > summary:focus-visible { background: var(--color-background-hover); }
.library-navigation-tools > details[open] .library-navigation-disclosure-icon { transform: rotate(90deg); }
.library-navigation-tools nav { display: grid; gap: 2px; margin-inline: -12px; }
.library-navigation-tools nav a {
  align-items: center;
  border-radius: var(--border-radius-element, 8px);
  color: var(--color-main-text);
  display: flex;
  gap: 12px;
  min-height: 44px;
  padding: 6px 2px;
  text-decoration: none;
}
.library-navigation-tools nav a span { overflow-wrap: anywhere; min-width: 0; }
.library-navigation-tools nav a:hover,
.library-navigation-tools nav a:focus-visible { background: var(--color-background-hover); }
.library-navigation-tools nav a[aria-current="page"] {
  background: var(--color-primary-element-light);
  border-inline-start: 3px solid var(--color-primary-element);
  font-weight: 700;
}
.library-navigation-tools-count { background: var(--color-background-hover); border-radius: 12px; font-size: 0.75rem; margin-inline-start: auto; padding: 2px 6px; }
.library-navigation-settings-link {
  align-items: center;
  border-radius: var(--border-radius-large);
  color: var(--color-main-text);
  display: flex;
  gap: 12px;
  margin: 4px;
  min-height: 44px;
  padding: 0 12px;
  text-decoration: none;
}

.library-navigation-settings-link:hover,
.library-navigation-settings-link:focus-visible {
  background-color: var(--color-background-hover);
}

.library-sidebar-filter-section {
  border-top: 1px solid var(--color-border, #ddd);
  margin: 4px 8px 0;
  max-height: min(32vh, 560px);
  overflow: auto;
  padding: 8px 4px;
}

.library-sidebar-filter-section h2 {
  font-size: 13px;
  font-weight: 700;
  margin: 0 4px 8px;
}

.library-sidebar-filters {
  align-items: stretch;
  display: grid;
  gap: 6px;
  grid-template-columns: minmax(0, 1fr);
  margin: 0;
}

.library-sidebar-filters label,
.library-sidebar-filters .library-publication-filter,
.library-sidebar-filters .library-year-filter,
.library-sidebar-filters .library-creator-filter,
.library-sidebar-filters .library-folder-filter,
.library-sidebar-filters .library-subject-filter {
  font-size: 12px;
  gap: 2px;
  min-width: 0;
}

.library-sidebar-filters input,
.library-sidebar-filters select {
  min-width: 0;
  width: 100%;
}

.library-sidebar-filters .library-publication-apply,
.library-sidebar-filters .library-year-apply,
.library-sidebar-filters .library-creator-apply,
.library-sidebar-filters .library-subject-apply {
  justify-self: stretch;
}

.library-vue-catalogue .library-panel {
  margin-top: 8px;
  padding: 12px;
}

.library-cover-gallery {
  gap: 12px;
  grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
}

.library-cover-card--selected,
.library-cover-card--open {
  background: var(--color-primary-element-light, var(--color-background-hover));
  border-color: var(--color-primary-element);
  box-shadow: inset 0 0 0 1px var(--color-primary-element);
}

.library-cover-card--open {
  grid-column: span 2;
}

.library-cover-badges {
  align-items: center;
  display: flex;
  gap: 6px;
  min-width: 0;
}

.library-cover-badge {
  background: var(--color-background-hover);
  border-radius: var(--border-radius-pill, 999px);
  color: var(--color-text-maxcontrast);
  flex: 0 0 auto;
  font-size: .72rem;
  font-weight: 600;
  line-height: 1.4;
  padding: 1px 6px;
}

.library-view-mode-toggle {
  align-items: center;
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
  margin: 0.5rem 0;
}

.library-view-mode-toggle button {
  background: var(--color-main-background);
  border: 1px solid var(--color-border);
  border-radius: 999px;
  cursor: pointer;
  font-weight: 700;
  padding: 0.35rem 0.75rem;
  transition: transform 160ms ease, border-color 160ms ease, background 160ms ease;
}

.library-view-mode-toggle button:hover,
.library-view-mode-toggle button:focus,
.library-view-mode-toggle button.active {
  background: color-mix(in srgb, var(--color-primary-element, #0082c9) 12%, var(--color-main-background));
  border-color: var(--color-primary-element, #0082c9);
  transform: translateY(-2px);
}

.library-list-selection { margin-block: 12px; padding: 8px 0; }
.library-list-selection--active { padding: 12px; border: 1px solid var(--color-border); border-radius: var(--border-radius-large); background: var(--color-background-hover); }
.library-selection-action { display: flex; flex-wrap: wrap; align-items: end; gap: 12px; border-top: 1px solid var(--color-border); padding-top: 12px; margin-top: 12px; }
.library-selection-action .library-batch-action-card { display: flex; flex-wrap: wrap; align-items: end; gap: 12px; margin: 0; padding: 0; border: 0; border-radius: 0; background: transparent; box-shadow: none; min-width: 0; }
.library-selection-action .library-batch-action-card label { min-width: 0; }
.library-navigation-personal-list { padding-inline-start: 12px; }
.library-list-selection-actions > .library-add-to-list { flex: 1 1 auto; }

.library-list-selection p { margin-bottom: 8px; }
.library-list-selection-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; }
.library-list-selection-actions .library-select-visible { margin: 0; }
.library-select-visible {
  align-items: center;
  display: inline-flex;
  gap: 0.45rem;
  margin: 0.6rem 0 0.7rem;
}

.library-select-visible input {
  flex: 0 0 auto;
  margin: 0;
}

.library-select-visible span {
  line-height: 1.35;
}

.library-catalogue-list-scroll {
  border-block-start: 1px solid var(--color-border);
  max-width: 100%;
  overflow-x: auto;
  overscroll-behavior-inline: contain;
}

.library-catalogue-list {
  border-collapse: collapse;
  font-size: 0.9rem;
  inline-size: 100%;
  min-inline-size: 68rem;
  table-layout: fixed;
}

.library-catalogue-list th,
.library-catalogue-list td {
  border-block-end: 1px solid var(--color-border);
  padding: 0.45rem 0.55rem;
  text-align: start;
  vertical-align: middle;
}

.library-catalogue-list thead th {
  background: var(--color-main-background);
  color: var(--color-text-maxcontrast);
  font-size: 0.82rem;
  font-weight: 700;
  white-space: nowrap;
}

.library-catalogue-list-selection {
  inline-size: 2.5rem;
  padding-inline: 0.35rem !important;
}

.library-catalogue-list-cover-heading,
.library-catalogue-list-cover-cell {
  inline-size: 7.5rem;
  min-inline-size: 7.5rem;
}

.library-catalogue-list-title-cell {
  inline-size: 12rem;
  text-align: start !important;
}

.library-author-links { display: flex; flex-wrap: wrap; gap: 8px; margin-block: 12px; }
.library-author-links a { max-width: 100%; white-space: normal; overflow-wrap: anywhere; }
.library-catalogue-list-creators {
  inline-size: 12.5rem;
}

.library-catalogue-list-creators > bdi,
.library-catalogue-list-row > td > bdi {
  display: block;
  max-inline-size: 100%;
  overflow-wrap: anywhere;
  white-space: normal;
}

.library-catalogue-list thead th:nth-child(3) {
  inline-size: 12rem;
}

.library-catalogue-list thead th:nth-child(4) {
  inline-size: 12.5rem;
}

.library-catalogue-list thead th:nth-child(5) {
  inline-size: 8rem;
}

.library-catalogue-list thead th:nth-child(6) {
  inline-size: 7.5rem;
}

.library-catalogue-list thead th:nth-child(7) {
  inline-size: 4rem;
}

.library-catalogue-list thead th:nth-child(8) {
  inline-size: 4rem;
}

.library-catalogue-list thead th:nth-child(9) {
  inline-size: 10rem;
}

.library-catalogue-list-row > td,
.library-catalogue-list-row > th {
  overflow-wrap: anywhere;
}

.library-catalogue-list-row--selected,
.library-catalogue-list-row--open {
  background: var(--color-primary-element-light, var(--color-background-hover));
}

.library-catalogue-list-cover {
  align-items: center;
  block-size: 96px;
  background: var(--color-background-hover);
  border: 0;
  border-radius: var(--border-radius, 3px);
  box-shadow: none;
  display: flex;
  inline-size: max-content;
  justify-content: center;
  max-inline-size: 100%;
  min-inline-size: 2.5rem;
  min-block-size: 0;
  overflow: hidden;
  padding: 0;
}

.library-catalogue-list .library-catalogue-list-cover img {
  block-size: 96px;
  display: block;
  inline-size: auto;
  max-block-size: none;
  max-inline-size: 100%;
  max-height: none;
  object-fit: contain;
}

.library-catalogue-list .library-catalogue-list-title {
  display: block;
  font-weight: 700;
  inline-size: 100%;
  overflow: visible;
  overflow-wrap: anywhere;
  text-align: start;
  white-space: normal;
  -webkit-line-clamp: unset;
}

.library-catalogue-list-actions {
  white-space: nowrap;
  overflow-wrap: normal !important;
}

.library-catalogue-list-actions .button {
  margin-inline-end: 0.25rem;
  min-inline-size: 4.25rem;
}

@media (max-width: 800px) {
  .library-catalogue-list {
    min-inline-size: 68rem;
  }
}

.library-publication-issue-context {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
  margin: 0.75rem 0;
}

.library-publication-issue-context span,
.library-publication-issue-context strong {
  border-radius: 999px;
  background: var(--color-background-hover);
  padding: 0.25rem 0.6rem;
}

.library-publication-issue-groups {
  display: grid;
  gap: 12px;
  border: 1px solid var(--color-border);
  border-radius: 14px;
  padding: 14px;
  background: var(--color-main-background);
}

.library-publication-issue-group {
  border-top: 1px solid var(--color-border);
  padding-top: 10px;
}

.library-publication-issue-group h5 {
  margin: 0 0 8px;
}

.library-publication-issue-group ol {
  display: grid;
  gap: 6px;
  margin: 0;
  padding-inline-start: 22px;
}

.library-publication-issue-group li {
  display: grid;
  gap: 2px;
}

.library-publication-issue-label {
  font-weight: 700;
}

.library-publication-unknown-issues {
  border-top: 1px solid var(--color-border);
  padding-top: 8px;
}

.library-catalogue-workspace {
  align-items: stretch;
  background: color-mix(in srgb, var(--color-main-background) 88%, var(--color-primary-element, #0082c9) 12%);
  border: 1px solid var(--color-border);
  border-radius: 18px;
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin: 0 0 1rem;
  padding: 0.45rem;
}

.library-workspace-panel {
  --library-workspace-accent: var(--color-primary-element, #00679e);
  --library-workspace-tint: color-mix(in srgb, var(--library-workspace-accent) 10%, var(--color-main-background) 90%);
  background: linear-gradient(135deg, var(--library-workspace-tint), var(--color-main-background) 48%);
  border: 1px solid color-mix(in srgb, var(--library-workspace-accent) 24%, var(--color-border) 76%);
  border-radius: 14px;
  flex: 1 1 180px;
  min-width: 170px;
  overflow: clip;
  padding: 0;
}

.library-workspace-panel--refine { --library-workspace-accent: #2f80ed; }
.library-workspace-panel--browse { --library-workspace-accent: #27ae60; }
.library-workspace-panel--batch { --library-workspace-accent: #9b51e0; }
.library-workspace-panel--review { --library-workspace-accent: #f2994a; }
.library-workspace-panel--admin { --library-workspace-accent: #4f5d75; }

.library-workspace-panel[open] {
  align-items: start;
  box-shadow: 0 12px 36px color-mix(in srgb, var(--library-workspace-accent) 18%, transparent 82%);
  display: grid;
  flex-basis: 100%;
  gap: 0.65rem;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 260px), 1fr));
  order: 10;
  padding-bottom: 0.75rem;
}

.library-workspace-panel-summary {
  align-items: center;
  cursor: pointer;
  display: grid;
  gap: 0.15rem 0.55rem;
  grid-template-columns: auto minmax(0, 1fr) auto;
  min-height: 5.7rem;
  list-style: none;
  box-sizing: border-box;
  padding: 0.7rem 0.8rem;
  width: 100%;
}

.library-workspace-panel[open] > .library-workspace-panel-summary {
  grid-column: 1 / -1;
  min-height: 4.2rem;
}

.library-workspace-panel-summary::-webkit-details-marker {
  display: none;
}

.library-workspace-panel-summary::after {
  color: var(--color-text-maxcontrast);
  content: '▾';
  font-size: 0.95rem;
  grid-column: 3;
  grid-row: 1;
  transition: transform 160ms ease;
}

.library-workspace-panel[open] .library-workspace-panel-summary::after {
  transform: rotate(180deg);
}

.library-workspace-panel-icon {
  align-items: center;
  align-self: start;
  background: var(--library-workspace-accent);
  border-radius: 999px;
  color: #fff;
  display: inline-flex;
  font-size: 0.82rem;
  font-weight: 800;
  grid-row: 1 / 4;
  height: 1.75rem;
  justify-content: center;
  line-height: 1;
  width: 1.75rem;
}

.library-workspace-panel-title {
  font-weight: 750;
  min-width: 0;
  overflow-wrap: anywhere;
  white-space: normal;
}

.library-workspace-panel-purpose {
  color: var(--color-text-maxcontrast);
  font-size: 0.78rem;
  grid-column: 2 / 4;
  min-width: 0;
  overflow-wrap: anywhere;
  white-space: normal;
}

.library-workspace-scope-badge {
  background: color-mix(in srgb, var(--library-workspace-accent) 13%, var(--color-main-background) 87%);
  border: 1px solid color-mix(in srgb, var(--library-workspace-accent) 32%, transparent 68%);
  border-radius: 999px;
  color: var(--color-main-text);
  font-size: 0.72rem;
  font-weight: 650;
  grid-column: 2 / 4;
  justify-self: start;
  max-width: 100%;
  overflow: hidden;
  padding: 0.18rem 0.48rem;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.library-workspace-panel > form,
.library-workspace-panel > nav,
.library-workspace-panel > section,
.library-workspace-panel > article,
.library-workspace-panel > div {
  margin-inline-start: 1rem;
  margin-inline-end: 1rem;
}

.library-workspace-panel[open] > form,
.library-workspace-panel[open] > nav,
.library-workspace-panel[open] > section,
.library-workspace-panel[open] > article,
.library-workspace-panel[open] > div {
  margin-inline-start: 0.85rem;
  margin-inline-end: 0.85rem;
}

.library-workspace-panel > :last-child {
  margin-bottom: 1rem;
}

.library-workspace-panel[open] > :last-child {
  margin-bottom: 0;
}

.library-batch-action-card,
.library-review-queue-actions article,
.library-actions-health-overview,
.library-home-hero-card,
.library-home-rediscover,
.library-saved-collection-card,
.library-shortcut-select-card {
  box-shadow: inset 0 1px 0 color-mix(in srgb, #fff 54%, transparent 46%);
}

.library-filter-panel {
  margin: 0;
}

.library-actions-health-overview {
  background: var(--color-background-hover, #f6f6f6);
  border: 1px solid var(--color-border, #ddd);
  border-radius: var(--border-radius-large, 12px);
  display: grid;
  flex-basis: 100%;
  gap: 0.65rem;
  margin-top: 0.75rem;
  max-width: none;
  padding: 0.75rem;
}

.library-actions-health-links,
.library-review-queue-actions {
  display: grid;
  gap: 0.45rem;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr));
}

.library-review-queue-actions article {
  background: var(--color-main-background, #fff);
  border: 1px solid var(--color-border, #ddd);
  border-radius: var(--border-radius, 8px);
  display: grid;
  gap: 0.45rem;
  padding: 0.65rem;
}

.library-review-queue-tag-form {
  margin: 0;
}

.library-actions-health-grid {
  display: grid;
  gap: 0.65rem;
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.library-actions-health-grid article {
  background: var(--color-main-background, #fff);
  border: 1px solid var(--color-border, #ddd);
  border-radius: var(--border-radius, 8px);
  padding: 0.7rem;
}

.library-import-health-number {
  font-size: 1.45rem;
  font-weight: 700;
  margin: 0.2rem 0;
}

.library-actions-health-grid ul,
.library-import-health-examples ul {
  margin-bottom: 0;
  padding-inline-start: 1.1rem;
}

.library-import-health-examples li {
  display: grid;
  gap: 0.25rem;
  margin: 0.5rem 0;
}

.library-import-health-examples code {
  white-space: normal;
  word-break: break-word;
}

.library-import-health-examples strong {
  font-weight: 600;
}

.library-quick-filter-bar {
  display: grid;
  gap: 6px;
  margin: 0.35rem 0;
}

.library-secondary-tools {
  align-items: start;
  display: grid;
  gap: 0.45rem;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
  margin: 0.45rem 0;
}

.library-secondary-tool {
  background: color-mix(in srgb, var(--color-background-hover, #f6f6f6) 70%, var(--color-main-background, #fff));
  border: 1px solid var(--color-border);
  border-radius: 12px;
  min-width: 0;
  padding: 0.35rem 0.55rem;
}

.library-secondary-tool > summary {
  align-items: center;
  cursor: pointer;
  display: flex;
  gap: 0.45rem;
  justify-content: space-between;
  line-height: 1.2;
}

.library-secondary-tool > summary span {
  font-size: 0.92rem;
  font-weight: 700;
}

.library-secondary-tool > summary small {
  color: var(--color-text-maxcontrast, #6b6b6b);
  font-size: 0.75rem;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.library-secondary-tool[open] {
  padding: 0.75rem;
}

.library-secondary-tool[open] > summary {
  border-bottom: 1px solid var(--color-border, #d0d0d0);
  margin-bottom: 0.75rem;
  padding-bottom: 0.5rem;
}

.library-useful-views:not(.library-secondary-tool),
.library-weak-metadata-dashboard:not(.library-secondary-tool),
.library-saved-collections:not(.library-secondary-tool) {
  border: 1px solid var(--color-border);
  border-radius: 18px;
  padding: 1rem;
}

.library-metadata-review-workbench {
  background: linear-gradient(135deg, color-mix(in srgb, var(--color-warning, #eca700) 10%, var(--color-main-background)), var(--color-main-background));
  border: 1px solid color-mix(in srgb, var(--color-warning, #eca700) 35%, var(--color-border));
  border-radius: 20px;
  display: grid;
  gap: 1rem;
  margin: 1rem 0;
  padding: 1rem;
}
.library-metadata-review-heading,
.library-metadata-review-field-actions {
  align-items: center;
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem;
  justify-content: space-between;
}
.library-metadata-review-heading h3 { margin: 0; }
.library-metadata-review-card > header details { color: var(--color-text-maxcontrast); font-size: 0.82rem; }
.library-metadata-review-card > header details bdi { display: block; margin-top: 0.4rem; overflow-wrap: anywhere; }
.library-metadata-review-field h4 { margin: 0; }
.library-metadata-review-field .library-metadata-review-comparison {
  display: grid;
  gap: 0.5rem;
  grid-template-columns: repeat(2, minmax(0, 1fr));
}
.library-metadata-review-field .library-metadata-review-comparison > div { display: block; }
.library-metadata-review-comparison dd { font-size: 1rem; font-weight: 600; margin-top: 0.3rem; }
.library-metadata-review-provenance { min-width: 13rem; }
.library-metadata-review-provenance > summary { cursor: pointer; }
.library-metadata-review-provenance dl { margin-top: 0.75rem; }
@media (max-width: 650px) {
  .library-metadata-review-field .library-metadata-review-comparison { grid-template-columns: 1fr; }
}

.library-metadata-review-card,
.library-metadata-review-field {
  background: var(--color-main-background);
  border: 1px solid var(--color-border);
  border-radius: 16px;
  display: grid;
  gap: 0.75rem;
  padding: 0.85rem;
}

.library-metadata-review-fields {
  display: grid;
  gap: 0.75rem;
}

.library-metadata-review-field dl {
  display: grid;
  gap: 0.4rem;
  margin: 0;
}

.library-metadata-review-field dl > div {
  display: grid;
  gap: 0.2rem;
  grid-template-columns: minmax(9rem, 0.35fr) 1fr;
}

.library-metadata-review-field dt {
  color: var(--color-text-maxcontrast);
  font-size: 0.82rem;
}

.library-metadata-review-field dd {
  margin: 0;
  overflow-wrap: anywhere;
}

.library-metadata-review-actions,
.library-metadata-review-accept-form {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.library-saved-collections:not(.library-secondary-tool) {
  align-items: end;
  background: color-mix(in srgb, var(--color-background-hover, #f6f6f6) 64%, transparent);
  border: 1px solid color-mix(in srgb, var(--color-border, #d0d0d0) 76%, transparent);
  border-radius: var(--border-radius-large, 10px);
  display: flex;
  flex-wrap: wrap;
  gap: 0.35rem 0.6rem;
  margin: 0;
  padding: 0.45rem 0.55rem;
}

.library-saved-collections:not(.library-secondary-tool) h3 {
  align-self: center;
  flex: 0 0 auto;
}

.library-useful-views h3,
.library-useful-views p,
.library-weak-metadata-dashboard h3,
.library-weak-metadata-dashboard p,
.library-saved-collections h3,
.library-saved-collections p {
  margin: 0;
}

.library-useful-views-copy,
.library-weak-metadata-dashboard-copy,
.library-saved-collections-copy {
  display: grid;
  gap: 0.25rem;
}

.library-useful-view-links {
  display: grid;
  gap: 0.45rem;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 12rem), 1fr));
}

.library-workspace-panel--browse[open] .library-useful-view-links {
  grid-column: 1 / -1;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 11rem), 1fr));
}

.library-useful-view-chip {
  background: var(--color-main-background, #fff);
  border: 1px solid var(--color-border, #d0d0d0);
  border-radius: 12px;
  color: var(--color-main-text, #222);
  display: grid;
  gap: 0.08rem 0.35rem;
  grid-template-columns: minmax(0, 1fr) auto;
  min-width: 0;
  padding: 0.45rem 0.55rem;
  text-decoration: none;
}

.library-useful-view-chip:hover,
.library-useful-view-chip:focus {
  border-color: var(--color-primary-element, #00679e);
  text-decoration: none;
}

.library-useful-view-chip strong {
  font-size: 0.9rem;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.library-useful-view-chip span {
  color: var(--color-text-maxcontrast, #6b6b6b);
  font-size: 0.76rem;
  grid-column: 1 / -1;
  line-height: 1.2;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.library-useful-view-count {
  align-self: start;
  background: var(--color-primary-element-light, #eaf6ff);
  border-radius: 999px;
  color: var(--color-main-text, #222);
  font-size: 0.72rem;
  font-weight: 700;
  min-width: 1.5rem;
  padding: 0.1rem 0.35rem;
  text-align: center;
}

.library-shortcut-selectors {
  align-items: end;
  display: grid;
  gap: 0.45rem;
  grid-column: 1 / -1;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 13rem), 1fr));
}

.library-shortcut-select-card {
  background: var(--color-main-background, #fff);
  border: 1px solid var(--color-border, #d0d0d0);
  border-radius: 12px;
  display: grid;
  gap: 0.25rem;
  min-width: 0;
  padding: 0.5rem 0.6rem;
}

.library-shortcut-select-card span {
  font-size: 0.78rem;
  font-weight: 700;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.library-shortcut-select-card select {
  min-width: 0;
  width: 100%;
}

.library-weak-metadata-links {
  display: grid;
  gap: 0.4rem;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
}

.library-weak-metadata-card {
  align-items: center;
  background: var(--color-main-background, #fff);
  border: 1px solid var(--color-border, #d0d0d0);
  border-radius: var(--border-radius, 6px);
  color: var(--color-main-text, #222);
  display: flex;
  gap: 0.55rem;
  justify-content: space-between;
  min-height: 3.4rem;
  padding: 0.5rem 0.6rem;
  text-decoration: none;
}

.library-weak-metadata-card:hover,
.library-weak-metadata-card:focus {
  border-color: var(--color-primary-element, #00679e);
  text-decoration: none;
}

.library-weak-metadata-card span {
  display: grid;
  gap: 0.12rem;
  min-width: 0;
}

.library-weak-metadata-card small {
  color: var(--color-text-maxcontrast, #6b6b6b);
  font-size: 0.78rem;
  line-height: 1.2;
}

.library-weak-metadata-card b {
  background: var(--color-primary-element-light, #eaf6ff);
  border-radius: 999px;
  flex: 0 0 auto;
  min-width: 2rem;
  padding: 0.15rem 0.45rem;
  text-align: center;
}

.library-saved-collection-save-form,
.library-saved-collection-card,
.library-saved-collection-link {
  align-items: end;
  display: flex;
  flex-wrap: wrap;
  gap: 0.45rem;
}

.library-saved-collection-save-form label {
  display: grid;
  flex: 1 1 14rem;
  gap: 0.2rem;
}

.library-saved-collection-links {
  display: grid;
  gap: 0.35rem;
}

.library-saved-collection-card {
  align-items: center;
  background: var(--color-main-background, #fff);
  border: 1px solid var(--color-border, #d0d0d0);
  border-radius: var(--border-radius, 6px);
  justify-content: space-between;
  padding: 0.45rem 0.55rem;
}

.library-saved-collection-link {
  color: var(--color-main-text, #222);
  text-decoration: none;
}

.library-saved-collection-link span {
  color: var(--color-text-maxcontrast, #6b6b6b);
}

.library-navigation-saved-collection-row {
  align-items: center;
  display: flex;
  gap: 0.15rem;
  min-height: 30px;
  padding-inline-start: 0.75rem;
}

.library-navigation-saved-collection {
  --icon-size: 0px;
  flex: 1 1 auto;
  margin: 0;
  min-width: 0;
}

.library-navigation-saved-collection :is(a, button) {
  font-size: 0.92em;
  min-height: 30px;
  padding-block: 0;
}

.library-navigation-saved-collection :is(a, button)::before {
  content: none;
}

.library-navigation-saved-collection-delete-form {
  margin: 0;
}

.library-navigation-saved-collection-delete-action {
  align-items: center;
  appearance: none;
  background: color-mix(in srgb, #fff 22%, transparent);
  border: 1px solid color-mix(in srgb, #fff 36%, transparent);
  border-radius: 999px;
  color: #fff;
  cursor: pointer;
  display: inline-flex;
  flex: 0 0 28px;
  font-family: Arial, Helvetica, sans-serif;
  font-size: 15px;
  font-weight: 700;
  height: 28px;
  justify-content: center;
  line-height: 28px;
  min-height: 28px;
  overflow: visible;
  padding: 0;
  text-align: center;
  width: 28px;
}

.library-navigation-saved-collection-delete-action:hover,
.library-navigation-saved-collection-delete-action:focus-visible {
  background: color-mix(in srgb, #fff 34%, transparent);
  border-color: color-mix(in srgb, #fff 54%, transparent);
  color: #fff;
}

.library-navigation-saved-collection-delete-action::before {
  content: none;
}

.library-quick-search-row {
  align-items: end;
  display: grid;
  gap: 6px;
  grid-template-columns: minmax(180px, 1fr) auto;
}

.library-quick-filter-option-grid {
  align-items: end;
  display: grid;
  gap: 6px;
  grid-template-columns: repeat(3, minmax(96px, auto)) auto auto;
  margin-top: 0.5rem;
}

.library-quick-filter-options {
  border: 1px solid var(--color-border, #d0d0d0);
  border-radius: var(--border-radius, 6px);
  padding: 0.35rem 0.55rem;
}

.library-quick-filter-options > summary {
  cursor: pointer;
  font-size: 13px;
  font-weight: 600;
}

.library-quick-filter-bar label {
  display: grid;
  font-size: 12px;
  gap: 2px;
  margin: 0;
}

.library-quick-filter-search input {
  min-width: 0;
}

.library-search-input-wrap {
  display: block;
  min-width: 0;
  position: relative;
}

.library-search-input-wrap input {
  box-sizing: border-box;
  padding-inline-end: 3rem;
  width: 100%;
}

.library-search-spinner {
  animation: library-search-spin 0.75s linear infinite;
  border: 2px solid var(--color-main-text, currentColor);
  border-inline-end-color: transparent;
  border-radius: 50%;
  box-sizing: border-box;
  height: 1rem;
  inset-block-start: 50%;
  inset-inline-end: 2.1rem;
  margin-block-start: -0.5rem;
  pointer-events: none;
  position: absolute;
  width: 1rem;
}

.library-inline-spinner {
  animation: library-search-spin 0.75s linear infinite;
  border: 2px solid var(--color-main-text, currentColor);
  border-inline-end-color: transparent;
  border-radius: 50%;
  display: inline-block;
  flex: none;
  height: 0.85rem;
  margin-inline: 0.3rem;
  vertical-align: -0.1rem;
  width: 0.85rem;
}

@keyframes library-search-spin {
  to { transform: rotate(360deg); }
}

.library-keyboard-hint {
  border: 1px solid var(--color-border, #d0d0d0);
  border-radius: 4px;
  color: var(--color-text-maxcontrast, #6b6b6b);
  display: inline-block;
  font-size: 0.8em;
  line-height: 1;
  padding: 2px 5px;
}

.library-batch-actions,
.library-discovery-shortcuts,
.library-catalogue-actions-menu {
  border: 1px solid var(--color-border, #d0d0d0);
  border-radius: var(--border-radius, 6px);
  margin: 0;
  padding: 0.35rem 0.55rem;
}

.library-batch-actions > summary,
.library-discovery-shortcuts > summary,
.library-catalogue-actions-menu > summary {
  cursor: pointer;
  font-size: 13px;
  font-weight: 600;
  line-height: 1.2;
}

.library-batch-action-grid {
  display: grid;
  gap: 0.5rem;
  grid-column: 1 / -1;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 17rem), 1fr));
}

.library-batch-action-card {
  align-items: end;
  background: var(--color-main-background, #fff);
  border: 1px solid var(--color-border, #d0d0d0);
  border-radius: 12px;
  display: grid;
  gap: 0.45rem;
  grid-template-columns: minmax(0, 1fr) auto;
  margin: 0;
  min-width: 0;
  padding: 0.55rem 0.6rem;
}

.library-batch-action-card--wide {
  grid-template-columns: minmax(7rem, 0.8fr) minmax(7rem, 1fr) auto;
}

.library-batch-action-card label {
  display: grid;
  gap: 0.18rem;
  margin: 0;
  min-width: 0;
}

.library-batch-action-card label span {
  font-size: 0.78rem;
  font-weight: 700;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.library-batch-action-card input,
.library-batch-action-card select {
  min-width: 0;
  width: 100%;
}

.library-batch-action-card button {
  min-height: 38px;
  white-space: nowrap;
}

.library-batch-metadata-reset-form,
.library-batch-cover-refresh-form {
  grid-template-columns: minmax(0, 1fr);
}

.library-filter-panel[open] {
  margin-top: 0.5rem;
}

.library-discovery-hero,
.library-discovery-header {
    border: 1px solid var(--color-border, #d0d0d0);
    border-radius: var(--border-radius-large, 10px);
    margin: 0.75rem 0;
    padding: 1rem;
}

.library-discovery-hero {
    background: linear-gradient(135deg, var(--color-background-hover), var(--color-main-background));
}

.library-catalogue-eyebrow {
    font-size: 12px;
    font-weight: 700;
    letter-spacing: 0.04em;
    text-transform: uppercase;
}

.library-discovery-hero-metrics {
    display: flex;
    flex-wrap: wrap;
    gap: 0.5rem;
    margin: 0.75rem 0;
}

.library-discovery-hero-metrics span {
    background: var(--color-main-background);
    border: 1px solid var(--color-border);
    border-radius: 999px;
    font-weight: 700;
    padding: 0.25rem 0.65rem;
}

.library-discovery-header h3 {
  margin: 0.1rem 0 0.25rem;
}

.library-discovery-header p {
  margin: 0.25rem 0;
}

.library-filter-panel-summary {
  cursor: pointer;
  font-size: 13px;
  font-weight: 600;
}

.library-catalogue-header {
  gap: 0.25rem 0.75rem;
  margin-bottom: 0.35rem;
}

.library-folder-trail,
.library-folder-trail ol,
.library-folder-trail li {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0.4rem;
  overflow-wrap: anywhere;
}

.library-folder-trail ol {
  list-style: none;
  margin: 0;
  padding: 0;
}

.library-folder-scan {
  margin-block: 0.5rem;
  overflow-wrap: anywhere;
}
.library-folder-scan a {
  margin-inline-start: 0.4rem;
  text-decoration: underline;
}

.library-catalogue-header h2,
.library-catalogue-header p {
  margin: 0;
}

.library-catalogue-actions-list {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
  margin-top: 0.45rem;
}

.library-catalogue-actions-list .button {
  block-size: auto;
  min-block-size: var(--default-clickable-area, 44px);
  overflow-wrap: anywhere;
  text-align: start;
  white-space: normal;
}

.library-catalogue-status-row {
  align-items: center;
  display: flex;
  flex-wrap: wrap;
  gap: 0.35rem 0.75rem;
  justify-content: space-between;
  margin: 0.35rem 0;
}

.library-selection-tools { display: flex; align-items: center; flex-wrap: wrap; gap: 0.5rem; }
.library-selection-tools summary { cursor: pointer; }
.library-selection-permissions { flex-basis: 100%; margin: 0; }
.library-folder-rescan { margin-block: 0.35rem; }
.library-catalogue-status-row .library-filter-result-summary,
.library-catalogue-status-row .library-pagination {
  margin: 0;
}

.library-mobile-filter-panel {
  display: none;
  margin: 0.35rem 0 0.6rem;
}

.library-mobile-filter-trigger {
  align-items: center;
  background: var(--color-main-background);
  border: 1px solid var(--color-border);
  border-radius: 999px;
  cursor: pointer;
  display: flex;
  gap: 0.75rem;
  justify-content: space-between;
  min-height: var(--default-clickable-area, 44px);
  padding: 0.35rem 0.8rem;
}

.library-mobile-filter-trigger strong {
  background: color-mix(in srgb, var(--color-primary-element, #0082c9) 12%, var(--color-main-background));
  border: 1px solid var(--color-primary-element, #0082c9);
  border-radius: 999px;
  padding: 0.25rem 0.65rem;
}

.library-mobile-filter-count {
  color: var(--color-text-maxcontrast);
  font-weight: 700;
}

.library-mobile-filter-form {
  background: var(--color-main-background);
  border: 1px solid var(--color-border);
  border-radius: 18px;
  box-shadow: 0 18px 44px color-mix(in srgb, #000 14%, transparent);
  display: grid;
  gap: 0.75rem;
  margin-top: 0.45rem;
  max-height: min(78vh, 720px);
  overflow: auto;
  padding: 0.75rem;
}

.library-mobile-filter-group {
  border: 1px solid var(--color-border);
  border-radius: 14px;
  display: grid;
  gap: 0.5rem;
  margin: 0;
  min-width: 0;
  padding: 0.7rem;
}

.library-mobile-filter-group legend {
  font-weight: 800;
  padding: 0 0.3rem;
}

.library-mobile-filter-group label,
.library-mobile-filter-group .library-publication-filter,
.library-mobile-filter-group .library-publisher-filter,
.library-mobile-filter-group .library-year-filter,
.library-mobile-filter-group .library-creator-filter,
.library-mobile-filter-group .library-folder-filter,
.library-mobile-filter-group .library-subject-filter {
  display: grid;
  gap: 0.25rem;
  min-width: 0;
}

.library-mobile-filter-group input,
.library-mobile-filter-group select {
  min-height: var(--default-clickable-area, 44px);
  min-width: 0;
  width: 100%;
}

.library-mobile-filter-actions {
  background: var(--color-main-background);
  bottom: 0;
  display: grid;
  gap: 0.5rem;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1.4fr);
  padding-top: 0.25rem;
  position: sticky;
}

.library-mobile-filter-actions .button {
  justify-content: center;
  min-height: var(--default-clickable-area, 44px);
  text-align: center;
}

.library-catalogue-utility-row {
  display: grid;
  gap: 0.35rem;
  grid-template-columns: minmax(180px, auto) minmax(180px, 1fr);
  margin: 0.35rem 0;
}

.library-discovery-shortcut-grid {
  display: grid;
  gap: 0.75rem;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  margin-top: 0.6rem;
}

.library-discovery-shortcut-grid h3 {
  font-size: 14px;
  margin: 0 0 0.25rem;
}

.library-discovery-shortcut-grid ul,
.library-discovery-shortcut-grid p {
  margin-bottom: 0;
}

.library-cover-card {
  background: var(--color-main-background);
  gap: 0;
  overflow-wrap: normal;
  padding: 4px;
  position: relative;
}

button.library-cover-enlarge {
  background: transparent;
  border: 0;
  cursor: zoom-in;
  display: block;
  min-height: 0;
  padding: 0;
}
button.library-cover-enlarge:focus-visible {
  outline: 2px solid var(--color-primary-element);
  outline-offset: 3px;
}
.library-cover-enlarge .library-detail-drawer-cover { display: block; }
.library-cover-gallery .library-cover-link,
.library-home-card .library-cover-link {
  color: inherit;
  display: block;
  inline-size: 100%;
  text-decoration: none;
}

.library-cover-frame {
  aspect-ratio: 2 / 3;
  background: var(--color-background-hover);
  border-radius: var(--border-radius-large, 10px);
  display: grid;
  min-height: 0;
  overflow: hidden;
  position: relative;
}

.library-cover-frame > * {
  grid-area: 1 / 1;
}

.library-cover-loading-shimmer {
  animation: library-cover-shimmer 1.4s ease-in-out infinite;
  background: linear-gradient(100deg, transparent 15%, color-mix(in srgb, #fff 42%, transparent) 45%, transparent 75%);
  inset: 0;
  opacity: 0.8;
  position: absolute;
  transform: translateX(-100%);
}

.library-cover-image {
  min-height: 0;
  opacity: 0;
  transition: opacity 180ms ease, filter 180ms ease;
}

.library-cover-image--loaded {
  opacity: 1;
}

.library-cover-frame--error .library-cover-image {
  filter: grayscale(1) opacity(0.18);
  opacity: 1;
}

.library-cover-fallback {
  align-self: center;
  background: color-mix(in srgb, var(--color-main-background) 90%, transparent);
  border: 1px solid var(--color-border);
  border-radius: 999px;
  color: var(--color-text-lighter, #666);
  font-size: 12px;
  font-weight: 700;
  justify-self: center;
  padding: 0.25rem 0.55rem;
  text-align: center;
  z-index: 1;
}

@keyframes library-cover-shimmer {
  to {
    transform: translateX(100%);
  }
}

.library-cover-primary {
  gap: 4px;
}

.library-cover-gallery .library-cover-summary {
  background: linear-gradient(180deg, transparent 0%, color-mix(in srgb, #000 30%, transparent) 32%, color-mix(in srgb, #000 62%, transparent) 100%);
  border-radius: 0 0 var(--border-radius-large, 10px) var(--border-radius-large, 10px);
  bottom: 4px;
  color: #fff;
  left: 4px;
  min-block-size: calc((0.66rem * 1.08 * 2) + 23px);
  opacity: 0.86;
  padding: 18px 5px 5px;
  pointer-events: none;
  position: absolute;
  right: 4px;
  text-shadow: 0 1px 2px color-mix(in srgb, #000 70%, transparent);
  transition: background 160ms ease, opacity 160ms ease, padding 160ms ease;
}

.library-cover-gallery .library-cover-summary .library-cover-title-button,
.library-cover-gallery .library-cover-summary .library-duplicate-badge {
  pointer-events: auto;
}

.library-cover-gallery .library-cover-primary {
  min-width: 0;
}

.library-cover-summary h3 {
  font-size: 0.66rem;
  font-weight: 700;
  line-height: 1.08;
  margin: 0;
}

.library-cover-title-button {
  --library-cover-title-lines: 2;
  background: transparent;
  border: 0;
  box-shadow: none;
  color: inherit;
  font: inherit;
  max-inline-size: 100%;
  min-block-size: 0;
  min-inline-size: 0;
  overflow: hidden;
  overflow-wrap: anywhere;
  padding: 0;
  text-align: start;
}

.library-cover-title-button > bdi {
  -webkit-box-orient: vertical;
  -webkit-line-clamp: var(--library-cover-title-lines);
  display: -webkit-box;
  line-height: inherit;
  overflow: hidden;
}

.library-catalogue-list .library-catalogue-list-title > bdi {
  -webkit-box-orient: initial;
  -webkit-line-clamp: unset;
  display: block;
  overflow: visible;
}

.library-cover-gallery .library-cover-title-button {
  --library-cover-title-lines: 2;
  color: inherit;
  line-height: 1.08;
}

.library-cover-gallery .library-cover-creator,
.library-cover-gallery .library-cover-context {
  max-height: 0;
  opacity: 0;
  overflow: hidden;
  transform: translateY(2px);
  transition: max-height 160ms ease, opacity 160ms ease, transform 160ms ease;
}

.library-cover-gallery .library-cover-card:hover .library-cover-summary,
.library-cover-gallery .library-cover-card:focus-within .library-cover-summary,
.library-cover-gallery .library-cover-card--open .library-cover-summary {
  background: linear-gradient(180deg, color-mix(in srgb, #000 12%, transparent) 0%, color-mix(in srgb, #000 48%, transparent) 38%, color-mix(in srgb, #000 76%, transparent) 100%);
  max-height: calc(100% - 8px);
  opacity: 0.94;
  overflow-y: auto;
  padding-top: 26px;
}

.library-cover-gallery .library-cover-card:hover .library-cover-title-button > bdi,
.library-cover-gallery .library-cover-card:focus-within .library-cover-title-button > bdi,
.library-cover-gallery .library-cover-card--open .library-cover-title-button > bdi {
  -webkit-line-clamp: unset;
  display: block;
}

.library-cover-gallery .library-cover-card:hover .library-cover-title-button,
.library-cover-gallery .library-cover-card:focus-within .library-cover-title-button,
.library-cover-gallery .library-cover-card--open .library-cover-title-button {
  max-block-size: none;
  max-height: none;
}

.library-cover-gallery .library-cover-card:hover .library-cover-creator,
.library-cover-gallery .library-cover-card:hover .library-cover-context,
.library-cover-gallery .library-cover-card:focus-within .library-cover-creator,
.library-cover-gallery .library-cover-card:focus-within .library-cover-context,
.library-cover-gallery .library-cover-card--open .library-cover-creator,
.library-cover-gallery .library-cover-card--open .library-cover-context {
  max-height: 1.2rem;
  opacity: 1;
  transform: translateY(0);
}

.library-cover-details {
  margin-top: 4px;
  padding-top: 4px;
}

.library-star-marker {
  color: var(--color-warning, #f0ad00);
  margin-inline-end: 4px;
}

.library-cover-details-summary,
.library-cover-actions,
.library-cover-meta {
  font-size: 13px;
}

.library-cover-meta {
  gap: 6px;
  padding-top: 6px;
}

.library-workspace-panel--browse[open] .library-shortcut-selectors {
  align-self: stretch;
  margin-top: 0;
}

.library-workspace-panel--browse[open] .library-discovery-shortcut-grid {
  grid-column: 1 / -1;
}

.library-detail-drawer,
.library-issue-strip-card {
  box-shadow: 0 18px 46px color-mix(in srgb, #000 12%, transparent);
}

.library-detail-drawer-actions,
.library-detail-drawer-stepper {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.library-cover-card:hover { border-color: var(--color-border-maxcontrast); }

.library-cover-creator,
.library-cover-context {
  margin: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.library-cover-creator { color: var(--color-text-maxcontrast); font-size: 0.6rem; line-height: 1.08; }
.library-cover-context { color: var(--color-text-maxcontrast); font-size: 0.58rem; line-height: 1.08; }
.library-cover-gallery .library-cover-creator,
.library-cover-gallery .library-cover-context { color: color-mix(in srgb, #fff 88%, transparent); }

.library-navigation-section {
  border-block-start: 1px solid var(--color-border);
  margin-block-start: 0.5rem;
  padding-block-start: 0.75rem;
}

.library-navigation-section > h3 { margin-block: 0 0.5rem; }


.library-publication-issue-strip {
  display: flex;
  gap: 0.6rem;
  overflow-x: auto;
  padding: 0.3rem 0 0.7rem;
  scroll-snap-type: x mandatory;
}

.library-issue-strip-card {
  background: linear-gradient(160deg, var(--color-main-background), var(--color-background-hover));
  border: 1px solid var(--color-border);
  border-radius: 14px;
  color: inherit;
  display: grid;
  flex: 0 0 9rem;
  gap: 0.25rem;
  padding: 0.7rem;
  scroll-snap-align: start;
  text-decoration: none;
  transition: transform 160ms ease, border-color 160ms ease;
}

.library-issue-strip-card:hover,
.library-issue-strip-card:focus {
  border-color: var(--color-primary-element, #0082c9);
  transform: translateY(-2px);
}

.library-link-button {
  background: transparent;
  border: 0;
  color: var(--color-primary-element, #0082c9);
  cursor: pointer;
  padding: 0;
  text-decoration: underline;
}

.library-detail-drawer-backdrop {
  backdrop-filter: blur(5px);
  background: color-mix(in srgb, #000 22%, transparent);
  inset: 0;
  position: fixed;
  z-index: 50;
}

.library-detail-drawer {
  background: var(--color-main-background);
  border-inline-start: 1px solid var(--color-border);
  display: grid;
  gap: 0.7rem;
  inset: 0 0 0 auto;
  max-width: min(92vw, 420px);
  overflow: auto;
  padding: 1rem;
  position: fixed;
  transform: translateX(0);
  transition: transform 180ms ease;
  width: 420px;
  z-index: 51;
}

.library-detail-drawer-close {
  justify-self: end;
}

.library-detail-drawer-keyboard-hint {
  background: var(--color-background-hover);
  border-radius: 999px;
  font-size: 12px;
  margin: -0.2rem 0 0;
  padding: 0.25rem 0.6rem;
}

.library-detail-drawer-cover {
  aspect-ratio: 2 / 3;
  border-radius: var(--border-radius-large, 10px);
  max-height: 132px;
  object-fit: cover;
  width: 88px;
}

.library-detail-drawer-facts,
.library-drawer-location {
  display: grid;
  margin: 0;
}

.library-detail-drawer-facts div,
.library-drawer-location div {
  border-block-end: 1px solid var(--color-border);
  display: grid;
  gap: 4px;
  grid-template-columns: minmax(0, 1fr);
  padding-block: 8px;
}

.library-detail-drawer-facts dt,
.library-drawer-location dt {
  color: var(--color-text-maxcontrast);
  font-size: 0.9em;
}

.library-detail-drawer-facts dd,
.library-drawer-location dd {
  margin: 0;
  overflow-wrap: anywhere;
}

.library-detail-facet-list {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
}

.library-detail-facet-link {
  background: var(--color-background-hover, rgba(0, 0, 0, 0.05));
  border: 1px solid var(--color-border, #ddd);
  border-radius: 999px;
  color: var(--color-main-text);
  display: inline-flex;
  max-width: 100%;
  padding: 2px 9px;
  text-decoration: none;
}

.library-detail-facet-link:hover,
.library-detail-facet-link:focus-visible {
  background: var(--color-primary-element-light, rgba(0, 130, 201, 0.12));
  border-color: var(--color-primary-element, #0082c9);
  color: var(--color-primary-element, #0082c9);
}

@media (min-width: 900px) {
  .library-detail-drawer-facts div,
  .library-drawer-location div {
    column-gap: 18px;
    grid-template-columns: minmax(7rem, max-content) minmax(0, 1fr);
  }
}

@media (prefers-reduced-motion: reduce) {
  .library-issue-strip-card,
  .library-detail-drawer,
  .library-cover-card,
  .library-cover-image,
  .library-cover-loading-shimmer,
  .library-search-spinner,
  .library-inline-spinner,
  .library-view-mode-toggle button {
    animation: none;
    transition: none;
  }
}

@media (max-width: 720px) {
  .library-mobile-filter-panel {
    display: block;
  }

  .library-sidebar-filter-section {
    display: none;
  }

  .library-catalogue-workspace {
    gap: 0.35rem;
  }

  .library-detail-drawer {
    border-inline-start: 0;
    border-radius: 18px 18px 0 0;
    inset: auto 0 0;
    max-height: 86vh;
    max-width: none;
    width: auto;
  }
}

@media (max-width: 520px) {
  .library-quick-search-row,
  .library-quick-filter-option-grid,
  .library-catalogue-utility-row,
  .library-discovery-shortcut-grid,
  .library-import-health-grid {
    grid-template-columns: 1fr;
  }

  .library-import-health-header {
    display: grid;
  }

  .library-cover-gallery {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
.library-publication-filter,
.library-publisher-filter,
.library-year-filter,
.library-creator-filter,
.library-folder-filter,
.library-classification-filter,
.library-tag-filter,
.library-subject-filter { display: grid; gap: 6px; position: relative; }
.library-title-suggestions,
.library-publication-suggestions,
.library-publisher-suggestions,
.library-year-suggestions,
.library-creator-suggestions,
.library-folder-suggestions,
.library-classification-suggestions,
.library-tag-suggestions,
.library-subject-suggestions { background: var(--color-main-background); border: 1px solid var(--color-border); border-radius: var(--border-radius); box-shadow: 0 4px 12px var(--color-box-shadow); left: 0; list-style: none; margin: 0; max-height: min(18rem, 50vh); overflow-y: auto; padding: 4px; position: absolute; right: 0; top: 4.2rem; z-index: 20; }
.library-title-suggestions { top: 100%; }
.library-title-suggestions li { cursor: pointer; display: grid; padding: 6px; overflow-wrap: anywhere; }
.library-title-suggestions li:hover, .library-title-suggestions li[aria-selected="true"] { background: var(--color-background-hover); }
.library-title-suggestions small { color: var(--color-text-maxcontrast); }
.library-publication-suggestion,
.library-publisher-suggestion,
.library-year-suggestion,
.library-creator-suggestion,
.library-folder-suggestion,
.library-subject-suggestion,
.library-classification-suggestion,
.library-tag-suggestion { justify-content: flex-start; overflow-wrap: anywhere; text-align: start; width: 100%; }

/* Keep the catalogue controls on one shared row, wrapping whole groups. */
.library-catalogue-workspace.library-workspace-menubar {
  background: transparent;
  border: 0;
  border-radius: 0;
  margin-block: 0 0.35rem;
  padding: 0;
}

.library-catalogue-control-band {
  align-items: center;
  background: var(--color-main-background);
  border-block-end: 1px solid var(--color-border);
  display: flex;
  flex: 1 1 100%;
  flex-wrap: wrap;
  gap: 0.4rem 1rem;
  min-inline-size: 0;
  padding-block: 0.35rem;
}

.library-catalogue-control-band .library-saved-collections {
  align-items: center;
  background: transparent;
  border: 0;
  border-radius: 0;
  flex: 1 1 22rem;
  min-inline-size: 0;
  padding: 0;
}

.library-catalogue-control-band .library-saved-collection-save-form {
  align-items: center;
  background: transparent;
  border: 0;
  box-shadow: none;
  flex: 1 1 15rem;
  flex-wrap: nowrap;
  margin: 0;
  min-inline-size: 0;
  padding: 0;
}

.library-catalogue-control-band .library-saved-collection-save-form label {
  flex: 1 1 10rem;
  min-inline-size: 0;
}

.library-catalogue-control-band input[type="text"] {
  inline-size: 100%;
  min-inline-size: 0;
}

.library-control-label {
  clip-path: inset(50%);
  block-size: 1px;
  inline-size: 1px;
  overflow: hidden;
  position: absolute;
  white-space: nowrap;
}

.library-catalogue-control-band .library-catalogue-toolbar {
  align-items: center;
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem 0.75rem;
  justify-content: flex-start;
  margin: 0;
  min-inline-size: 0;
}

.library-catalogue-control-band .library-sort-control,
.library-catalogue-control-band .library-reading-status-control {
  align-items: center;
  display: flex;
  gap: 0.4rem;
  min-inline-size: 0;
}

.library-status-sort-help { color: var(--color-text-maxcontrast); flex-basis: 100%; font-size: 0.75rem; }

.library-catalogue-control-band select {
  inline-size: auto;
  min-inline-size: 0;
  max-inline-size: 12rem;
}

.library-catalogue-control-band :is(input[type="text"], select, button) {
  box-sizing: border-box;
  margin: 0;
  min-block-size: var(--default-clickable-area, 44px);
}

.library-catalogue-control-band .library-view-mode-toggle {
  flex-wrap: nowrap;
  gap: 0;
  margin: 0;
}

.library-catalogue-control-band .library-view-mode-toggle button {
  border-radius: 0;
  position: relative;
  transform: none;
}

.library-catalogue-control-band .library-view-mode-toggle button:first-child {
  border-start-start-radius: var(--border-radius, 8px);
  border-end-start-radius: var(--border-radius, 8px);
}

.library-catalogue-control-band .library-view-mode-toggle button:last-child {
  border-start-end-radius: var(--border-radius, 8px);
  border-end-end-radius: var(--border-radius, 8px);
  margin-inline-start: -1px;
}

.library-catalogue-control-band .library-view-mode-toggle button:is(.active, :focus-visible) {
  z-index: 1;
}

.library-navigation-create-list {
  background: var(--color-primary-element-light);
  border-radius: var(--border-radius-element, 8px);
  margin-block: 4px;
}
.library-navigation-create-list:hover,
.library-navigation-create-list:focus-within { background: var(--color-background-hover); }
.library-navigation-create-list .library-navigation-icon { color: var(--color-primary-element); }

</style>
