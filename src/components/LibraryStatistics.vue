<script setup>
import { computed, onMounted, onBeforeUnmount, ref } from 'vue'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

const props = defineProps({ catalogueUrl: { type: String, required: true }, homeUrl: { type: String, required: true } })
const data = ref(null)
const error = ref(false)
const period = ref(12)
const pending = ref(false)
const updatedAt = ref(0)
let request, timer, polls = 0
const format = new Intl.NumberFormat()
const percentage = new Intl.NumberFormat(undefined, { style: 'percent', maximumFractionDigits: 1 })
const monthLong = new Intl.DateTimeFormat(undefined, { month: 'long', year: 'numeric', timeZone: 'UTC' })
const monthShort = new Intl.DateTimeFormat(undefined, { month: 'short', timeZone: 'UTC' })
const languageNames = typeof Intl.DisplayNames === 'function' ? new Intl.DisplayNames(undefined, { type: 'language' }) : null
const colors = ['#297db1', '#258676', '#7756ae', '#b26b1b', '#a94b65', '#68843f', '#65748a']

function date(month, short = false) {
  return (short ? monthShort : monthLong).format(new Date(month + '-01T00:00:00Z'))
}
function catalogue(filter, extra = {}) {
  const params = new URLSearchParams({ statistic: JSON.stringify(filter), ...extra })
  return props.catalogueUrl + '?' + params
}
function label(group, row) {
  if (group === 'shelves') return row.key === '@other' ? t('library', 'Other shelves') : row.label
  if (group === 'formats') {
    if (row.key === 'comics') return t('library', 'Comics')
    if (row.key === 'other') return t('library', 'Other formats')
    return row.key.toUpperCase()
  }
  if (row.key === '@other') return t('library', 'Other languages')
  if (row.key === '@unknown') return t('library', 'Unknown language')
  if (row.key === '@multiple') return t('library', 'Multilingual')
  try { return languageNames?.of(row.key) || row.key } catch { return row.key }
}
function chart(rows) {
  const total = rows.reduce((sum, row) => sum + row.count, 0)
  let end = 0
  return rows.map((row, index) => {
    const start = end
    const share = row.count / total
    end += share * 100
    const color = colors[index]
    return { ...row, color, share, slice: `${color} ${start}% ${end}%` }
  })
}
const composition = computed(() => data.value ? [
  { key: 'formats', title: t('library', 'Formats'), rows: chart(data.value.formats) },
  { key: 'shelves', title: t('library', 'Shelves'), rows: chart(data.value.shelves) },
  { key: 'languages', title: t('library', 'Languages'), rows: chart(data.value.languages) },
] : [])
const months = computed(() => data.value?.additions.slice(-period.value) || [])
const maxAdded = computed(() => Math.max(1, ...months.value.map(row => row.count)))
const cards = computed(() => {
  if (!data.value) return []
  const current = data.value.additions.at(-1)
  return [
    { label: t('library', 'Books in library'), count: data.value.counts.total, filter: ['all', null] },
    { label: t('library', 'Opened books'), count: data.value.counts.opened, filter: ['opened', null], sort: 'lastOpened' },
    { label: t('library', 'Marked finished'), count: data.value.counts.finished, filter: ['finished', null] },
    { label: t('library', 'Added this month'), count: current.count, filter: ['month', current.month] },
  ]
})
const fictionRows = computed(() => {
  const fiction = data.value?.fiction
  if (!fiction) return []
  const rows = fiction.genres.map(row => ({
    ...row, href: catalogue(['all', null], { genreId: String(row.id) }),
  }))
  if (fiction.unclassified) rows.push({
    id: 'unclassified', label: t('library', 'Fiction without a subgenre'),
    count: fiction.unclassified, href: catalogue(['fictionOnly', fiction.root]),
  })
  return rows
})
const maxGenre = computed(() => Math.max(1, ...fictionRows.value.map(row => row.count)))

async function load(reset = false) {
  clearTimeout(timer)
  request?.abort()
  const controller = new AbortController()
  request = controller
  if (reset) polls = 0
  error.value = false
  try {
    const response = await fetch(generateUrl('/apps/library/api/statistics'), {
      credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
    })
    if (!response.ok) throw new Error()
    const result = await response.json()
    if (controller.signal.aborted) return
    data.value = result.data
    updatedAt.value = result.updatedAt
    pending.value = result.pending
    error.value = result.failed
    if (pending.value && ++polls <= 24) timer = setTimeout(load, 5000)
  } catch {
    if (!controller.signal.aborted) error.value = true
  }
}
onMounted(() => load(true))
onBeforeUnmount(() => { request?.abort(); clearTimeout(timer) })
</script>

<template>
  <main class="library-panel statistics" aria-labelledby="statistics-heading">
    <header class="statistics-heading">
      <h2 id="statistics-heading">{{ t('library', 'Statistics') }}</h2>
      <a :href="homeUrl">{{ t('library', 'Back to Home') }}</a>
    </header>
    <p v-if="error" role="alert">
      {{ t('library', 'Could not load library statistics.') }}
      <button type="button" @click="load(true)">{{ t('library', 'Retry') }}</button>
    </p>
    <p v-else-if="pending" role="status">
      {{ t('library', 'Statistics refresh queued.') }}
      <button type="button" @click="load(true)">{{ t('library', 'Check again') }}</button>
    </p>
    <p v-else-if="!data" role="status">{{ t('library', 'Loading…') }}</p>
    <template v-if="data">
      <p class="library-muted">
        {{ t('library', 'Books currently in your own catalogue') }} ·
        {{ t('library', 'Snapshot from') }} {{ new Date(updatedAt * 1000).toLocaleString() }}
      </p>
      <ul class="statistics-totals">
        <li v-for="card in cards" :key="card.label">
          <a :href="catalogue(card.filter, card.sort ? { sort: card.sort } : {})">
            <span>{{ card.label }}</span><strong>{{ format.format(card.count) }}</strong>
          </a>
        </li>
      </ul>
      <p v-if="!data.counts.total">{{ t('library', 'Add books to see statistics about your catalogue.') }}</p>
      <template v-else>
        <div class="statistics-pies">
          <section v-for="group in composition" :key="group.key" class="statistics-panel">
            <h3>{{ group.title }}</h3>
            <div class="statistics-pie" aria-hidden="true"
              :style="{ backgroundImage: 'conic-gradient(' + group.rows.map(row => row.slice).join(',') + ')' }" />
            <ul class="statistics-legend">
              <li v-for="row in group.rows" :key="row.key">
                <a :href="catalogue(row.filter)" :style="{ '--slice': row.color }">
                  <bdi>{{ label(group.key, row) }}</bdi>
                  <span>{{ format.format(row.count) }} · {{ percentage.format(row.share) }}</span>
                </a>
              </li>
            </ul>
          </section>
        </div>
        <div class="statistics-detail">
          <section class="statistics-panel" aria-labelledby="statistics-additions">
            <header class="statistics-heading">
              <h3 id="statistics-additions">{{ t('library', 'Books added over time') }}</h3>
              <select v-model.number="period" :aria-label="t('library', 'Months shown')">
                <option :value="6">{{ t('library', 'Last 6 months') }}</option>
                <option :value="12">{{ t('library', 'Last 12 months') }}</option>
              </select>
            </header>
            <p class="library-muted">{{ t('library', 'First indexed by Library · UTC months') }}</p>
            <ul class="statistics-months" :style="{ '--months': months.length }">
              <li v-for="month in months" :key="month.month">
                <a :href="catalogue(['month', month.month])"
                  :aria-label="t('library', '{month} · {count} added', { month: date(month.month), count: format.format(month.count) })"
                  :class="{ 'first-index': month.firstIndex }"
                  :style="{ '--height': (100 * month.count / maxAdded) + '%' }">
                  <span class="statistics-volume">{{ format.format(month.count) }}</span>
                  <span class="statistics-bar" aria-hidden="true"><i /></span>
                  <span class="statistics-month-name">{{ date(month.month, true) }}</span>
                </a>
              </li>
            </ul>
            <p v-if="months.some(row => row.firstIndex)" class="library-muted">
              <span class="statistics-first-index" aria-hidden="true" />
              {{ t('library', 'First indexing month') }}
            </p>
          </section>
          <section class="statistics-panel" aria-labelledby="statistics-fiction">
            <header class="statistics-heading">
              <h3 id="statistics-fiction">{{ t('library', 'Fiction by genre') }}</h3>
              <a v-if="data.fiction.root" :href="catalogue(['all', null], { genreId: String(data.fiction.root) })">
                {{ t('library', 'View all fiction') }}
              </a>
            </header>
            <ul v-if="fictionRows.length" class="statistics-genres">
              <li v-for="row in fictionRows" :key="row.id">
                <a :href="row.href" :style="{ '--width': (100 * row.count / maxGenre) + '%' }">
                  <bdi>{{ row.label }}</bdi><strong>{{ format.format(row.count) }}</strong>
                </a>
              </li>
            </ul>
            <p v-if="fictionRows.length" class="library-muted">{{ t('library', 'A book can appear in more than one genre.') }}</p>
            <p v-else>{{ t('library', 'Assign books to Fiction or one of its subgenres to see this breakdown.') }}</p>
          </section>
        </div>
      </template>
    </template>
  </main>
</template>

<style scoped>
.statistics { padding: clamp(12px, 2.5vw, 28px); min-width: 0; }
.statistics * { box-sizing: border-box; }
.statistics ul { list-style: none; padding: 0; margin: 0; }
.statistics :is(a, select) { overflow-wrap: anywhere; }
.statistics a:focus-visible { outline: 2px solid var(--color-primary-element); outline-offset: 2px; }
.statistics h3 { margin: 0; }
.statistics-heading { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; }
.statistics-heading a { text-decoration: underline; }
.statistics :is(.statistics-totals,.statistics-pies,.statistics-detail) { display: grid; gap: 12px; margin-block: 12px; }
.statistics .statistics-totals { grid-template-columns: repeat(4, minmax(0, 1fr)); }
.statistics .statistics-pies { grid-template-columns: repeat(3, minmax(0, 1fr)); }
.statistics .statistics-detail { grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr); align-items: start; }
.statistics-panel, .statistics-totals a { min-width: 0; padding: 12px; border: 1px solid var(--color-border); border-radius: var(--border-radius-large); }
.statistics-totals a { display: grid; height: 100%; }
.statistics-totals strong { font-size: clamp(20px, 3vw, 30px); }
.statistics-pie { width: 90px; aspect-ratio: 1; border-radius: 50%; margin: 12px auto; }
.statistics-legend a { display: grid; grid-template-columns: 8px minmax(0, 1fr) auto; align-items: baseline; gap: 6px; padding: 3px 0; font-size: .9em; }
.statistics-legend a::before { content: ''; width: 8px; height: 8px; border-radius: 50%; background: var(--slice); }
.statistics :is(.statistics-legend span,.statistics-totals strong,.statistics-volume,.statistics-genres strong) { font-variant-numeric: tabular-nums; }
.statistics a:hover bdi, .statistics a:hover .statistics-month-name, .statistics-totals a:hover span { text-decoration: underline; }
.statistics-months { display: grid; grid-template-columns: repeat(var(--months), minmax(0, 1fr)); gap: 3px; }
.statistics-months a { display: grid; grid-template-rows: auto 98px auto; gap: 3px; text-align: center; font-size: .83em; padding-block: 4px; }
.statistics-bar { display: flex; align-items: end; justify-content: center; min-width: 0; }
.statistics-bar i { width: min(100%, 28px); height: var(--height); border-radius: 3px 3px 0 0; background: var(--color-primary-element); }
.statistics-first-index, .first-index i { background: #7756ae; }
.statistics-first-index { display: inline-block; vertical-align: middle; width: 8px; height: 8px; border-radius: 50%; }
.statistics-genres a { display: grid; grid-template-columns: 1fr auto; gap: 4px 8px; margin-top: 7px; }
.statistics-genres a::after { content: ''; grid-column: 1 / -1; height: 5px; border-radius: 3px; background: linear-gradient(to right, #258676 var(--width), var(--color-background-hover) var(--width)); }
@media (max-width: 1000px) { .statistics .statistics-detail { grid-template-columns: minmax(0, 1fr); } }
@media (max-width: 900px) { .statistics .statistics-pies { grid-template-columns: minmax(0, 1fr); } }
@media (max-width: 550px) {
  .statistics .statistics-totals { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .statistics-months { grid-template-columns: minmax(0, 1fr); }
  .statistics-months a { grid-template-columns: 3em minmax(0, 1fr) 4em; grid-template-rows: auto; align-items: center; min-height: 36px; }
  .statistics-month-name { grid-column: 1; grid-row: 1; }
  .statistics-bar { justify-content: start; grid-column: 2; grid-row: 1; }
  .statistics-bar i { height: 8px; width: var(--height); border-radius: 3px; }
  .statistics-volume { grid-column: 3; grid-row: 1; }
}
</style>
