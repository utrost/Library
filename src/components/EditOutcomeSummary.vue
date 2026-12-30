<script setup>
import { computed, ref, watch } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'
const props = defineProps({ preview:Object, fields:Array, write:Boolean, explicit:Boolean, item:Object, draft:Object, requestToken:String })
const labels = {cover:t('library','Cover'), title:t('library','Title'), subtitle:t('library','Subtitle'), authorLinks:t('library','Authors'), authors:t('library','Authors'), genres:t('library','Genres'), series:t('library','Series'), seriesLink:t('library','Series'), seriesPart:t('library','Part in series'), part:t('library','Part in series'), publication:t('library','Publication / periodical'), publicationDate:t('library','Publication date'), publicationType:t('library','Publication type'), personalRating:t('library','Personal rating'), description:t('library','Description'), subjects:t('library','Subjects'), publisher:t('library','Publisher'), language:t('library','Language'), printedIssue:t('library','Printed issue'), coverDateLabel:t('library','Cover date wording'), coverDateEnd:t('library','Cover date end'), identifiers:t('library','Identifiers'), classifications:t('library','Classifications') }
const fieldMap = {authorLinks:'authors',seriesLink:'series',seriesPart:'seriesNumber',part:'seriesNumber',sourceSubjects:'subjects'}
const tags = {authors:['author','author_sort','author_last_initial','author_given_family','author_surname_initial'],publicationDate:['year'],subjects:['subject'],genres:['genre'],classifications:['dewey','lcc'],seriesNumber:['series_number']}
const fields = computed(() => props.fields.map(key => fieldMap[key] || key))
function affectsLayout(group) {
  return group.convention && fields.value.some(key => (tags[key] || [key]).some(tag => group.tags.includes(tag)))
}
function fileOutcome(group) {
  const write = props.explicit ? props.write : group.mode === 'legacy' ? group.eligibleEdits : ['export','two-way'].includes(group.mode)
  if (!write || ['catalogue','import'].includes(group.mode)) return t('library','Catalogue only')
  const supported = ['export','two-way'].includes(group.mode)
    ? fields.value.some(key => (group.writeFields ?? props.preview.managedFields).includes(key))
    : fields.value.some(key => (group.writeFields ?? props.preview.fields).includes(key))
  if (!supported || !['pdf','epub','cbz','cbr','rar','opf'].includes(group.format) || (group.format === 'opf' && group.mode !== 'two-way')) return t('library','Catalogue only')
  if (!group.writable) return t('library','Read-only or unavailable file')
  return t('library','Eligible file writes pending comparison')
}
function origin(group) {
  if (group.mode === 'export') return t('library','Write catalogue changes to book files')
  if (group.mode === 'catalogue') return t('library','Catalogue only')
  if (group.mode === 'import') return t('library','Import changes from files')
  if (props.explicit) return t('library','This operation')
  return ['export','two-way'].includes(group.mode) ? t('library','Sync supported fields both ways') : t('library','Shelf settings')
}
const path = ref(null)
watch(() => {
  if (!props.item || !props.preview.groups.some(affectsLayout)) return null
  const d = props.draft
  return JSON.stringify({item:props.item.id,draft:{title:d.title,subtitle:d.subtitle,publicationDate:d.publicationDate,publisher:d.publisher,
    language:d.language?.replaceAll('\n','; '),canonicalAuthors:d.authorLinks,canonicalSeries:d.seriesLink?[{...d.seriesLink,part:d.seriesPart}]:[],
    subjects:d.subjects?.split('\n'),classifications:d.classifications?.split('\n'),canonicalGenres:d.genres}})
}, (body, _, cleanup) => {
  path.value = null
  if (!body) return
  const controller = new AbortController()
  const timer = setTimeout(async () => {
    try {
      const response = await fetch(generateUrl('/apps/library/api/filing/expectedPath'), {method:'POST',
        headers:{'Content-Type':'application/json',requesttoken:props.requestToken},body,signal:controller.signal})
      if (!response.ok) return
      const result = await response.json()
      if (!controller.signal.aborted) path.value = result
    } catch { /* The worker comparison remains visible if preview is unavailable. */ }
  },180)
  cleanup(() => { clearTimeout(timer); controller.abort() })
}, {immediate:true})
</script>
<template>
  <div aria-live="polite">
    <strong>{{ t('library','Catalogue changes') }}</strong> · {{ props.fields.map(key => labels[key] || key).join(', ') }}
    <p v-for="group in preview.groups" :key="JSON.stringify(group)">
      <bdi>{{ group.shelf }}</bdi> · {{ group.count }} × {{ group.format.toUpperCase() }} · {{ fileOutcome(group) }} ({{ origin(group) }})
      <template v-if="fileOutcome(group) === t('library','Eligible file writes pending comparison')">
        · {{ group.embedded || group.mode === 'export' ? t('library','Compare embedded metadata in the book file.') : fields.length === 1 && fields[0] === 'subjects' && ['cbz','cbr','rar'].includes(group.format)
          ? t('library','Compare the companion OPF for subject changes.') : t('library','Compare the publication and any eligible companion OPF.') }}
      </template>
      <template v-if="affectsLayout(group)"> · {{ group.convention }} · <bdi v-if="path?.state === 'expected'">{{ path.target }}</bdi>
        <template v-else>{{ path?.state === 'unchanged' ? t('library','File already matches') : t('library','Filing pending comparison') }}</template>
      </template>
    </p>
  </div>
</template>
