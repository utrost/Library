<script setup>
import { computed, onMounted, onBeforeUnmount, ref } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'
import { bookDetailsUrl } from '../details-return.js'
import InferenceApply from './InferenceApply.vue'
import InlineFileChange from './InlineFileChange.vue'

const props = defineProps({ catalogueUrl: String, requestToken: String })
const emit = defineEmits(['action'])
const names = {
  author: t('library','Missing author'), subject: t('library','Missing subjects'), date: t('library','Missing publication date'),
  updates: t('library','Suggested updates'), refile: t('library','Needs re-filing'), language: t('library','Missing language'),
  outside: t('library','Outside preferred languages'), early: t('library','Early publication date'),
  series: t('library','Possible missing series'), ocr: t('library','PDFs needing OCR'), unassessed: t('library','Unassessed PDFs'),
  title: t('library','Filename-derived title'), cover: t('library','Possible placeholder cover'),
}
const optional = ['language','outside','early','series','ocr','unassessed','title','cover']
const types = { book:t('library','Book'), comic:t('library','Comic'), magazine:t('library','Magazine'), journal:t('library','Journal'), manual:t('library','Manual'), catalogue:t('library','Catalogue'), other:t('library','Other') }
const params = new URLSearchParams(location.search)
const scope = ref(Object.fromEntries(['root','folder','formats','formatMode','type'].map(k => [k, params.get('q_'+k) || ({root:'0', formatMode:'any'}[k] ?? '')])))
const draft = ref({...scope.value})
const queue = ref(Object.hasOwn(names, params.get('q_queue')) ? params.get('q_queue') : '')
const page = ref(Math.max(1, Number(params.get('q_page')) || 1))
const overview = ref(null), rows = ref([]), more = ref(false), selected = ref([]), skipped = ref([])
const settings = ref({pins:[], languages:'', cutoff:1700}), expanded = ref(false), seriesPreview = ref(false), openMove = ref(0)
const busy = ref(false), problem = ref(''), saving = ref(false), actionError = ref(''), audit = ref(false), audited = ref(null)
let reader, auditController, mutation, auditAfter=0
function saveUrl() {
  const url = new URL(location.href)
  for (const [k,v] of Object.entries({...scope.value, queue:queue.value,page:String(page.value)})) {
    if (v && !(k==='root' && v==='0') && !(k==='page' && v==='1')) url.searchParams.set('q_'+k,v)
    else url.searchParams.delete('q_'+k)
  }
  history.replaceState(history.state,'',url)
}
function clearSelection() { selected.value=[]; skipped.value=[]; seriesPreview.value=false; openMove.value=0 }
async function api(path, data, signal) {
  const url = generateUrl('/apps/library/api/metadata-quality') + path
  const options = {signal, credentials:'same-origin', cache:'no-store', headers:{requesttoken:props.requestToken}}
  if (data) Object.assign(options,{method:'POST',body:JSON.stringify(data),headers:{...options.headers,'Content-Type':'application/json'}})
  const response = await fetch(url,options)
  if (!response.ok) throw Error(response.status === 409 ? t('library','The finding changed. Refresh and review it again.') :
    response.status === 422 ? t('library','Check the selected values and try again.') : t('library','Could not load metadata quality.'))
  return response.json()
}
async function refresh(summary=true) {
  reader?.abort()
  const controller = new AbortController()
  reader=controller; busy.value=true; problem.value=''; actionError.value=''; clearSelection()
  rows.value=[]; more.value=false
  if (summary) overview.value=null
  try {
    const query=new URLSearchParams(scope.value)
    if (summary || !overview.value) {
      const result=await api('?'+query,null,controller.signal)
      if (controller.signal.aborted) return
      overview.value=result
      settings.value={...result.profile,pins:[...result.profile.pins]}
      if (!Object.hasOwn(result.counts,queue.value)) queue.value=''
    }
    if (queue.value) {
      query.set('queue',queue.value)
      // A correction can empty the last page while the editor is open.
      page.value=Math.max(1,Math.min(page.value,Math.ceil(overview.value.counts[queue.value]/25)))
      query.set('page',String(page.value))
      const list=await api('?'+query,null,controller.signal)
      if (controller.signal.aborted) return
      rows.value=list.items; more.value=list.more
    }
    saveUrl()
  } catch (e) { if (!controller.signal.aborted) problem.value=e.message }
  finally { if (!controller.signal.aborted) busy.value=false }
}
function choose(key) { queue.value=key; page.value=1; saveUrl(); refresh(false) }
function chooseShelf(id) { draft.value.root=String(id); applyScope() }
function applyScope() { scope.value={...draft.value}; page.value=1; audited.value=null; auditAfter=0; saveUrl(); refresh() }
function changePage(delta) { page.value+=delta; saveUrl(); refresh(false) }
async function write(path,data,done) {
  if (saving.value) return
  const controller=new AbortController(); mutation=controller
  saving.value=true; actionError.value=''
  try { await api(path,data,controller.signal); if (!controller.signal.aborted) { done?.(); await refresh() } }
  catch(e) { if (!controller.signal.aborted) actionError.value=e.message }
  finally { if (!controller.signal.aborted) saving.value=false }
}
function saveSettings() { write('/preferences',{root:Number(scope.value.root),...settings.value},()=>{ expanded.value=false }) }
function keep(item) { write('/keep',{scope:scope.value,queue:queue.value,id:item.id,token:item.evidence}) }
function skip(item) {
  skipped.value.push(item.id); selected.value=selected.value.filter(id=>id!==item.id)
  if (skipped.value.length===rows.value.length && more.value) changePage(1)
}
const visible = computed(()=>rows.value.filter(row=>!skipped.value.includes(row.id)))
const groups = computed(()=>{
  const byGroup=new Map()
  for (const item of visible.value) {
    const key=item.series?.group ?? ''
    if (!byGroup.has(key)) byGroup.set(key,{key,name:item.series?.series,rows:[]})
    byGroup.get(key).rows.push(item)
  }
  return [...byGroup.values()]
})
const proposals = computed(()=>visible.value.filter(r=>selected.value.includes(r.id) && r.revision).map(row=>({
  id:row.id, path:row.path, revision:row.revision, status:'ready', changes:[
    {field:'series',status:'ready',before:'',value:row.series.series},
    ...(!row.existingNumber ? [{field:'seriesNumber',status:'ready',before:'',value:row.series.number}] : []),
  ],
})))
function editor(item,lookup=false) {
  const url=new URL(bookDetailsUrl(props.catalogueUrl,item.id),location.origin)
  url.searchParams.set('edit','1')
  if (lookup) url.searchParams.set('findBook','1')
  if (queue.value==='updates') { url.searchParams.set('scanSuggestions','1'); url.hash='library-scan-suggestions' }
  return url.pathname+url.search+url.hash
}
function extract(item) {
  const folder=item.path.slice(0,item.path.lastIndexOf('/'))
  const url=new URL(props.catalogueUrl,location.origin)
  url.search=new URLSearchParams({infer:'1',rootId:item.root,qualityFolder:folder.slice(item.rootPath.replace(/\/$/,'').length).replace(/^\//,''),returnTo:location.pathname+location.search})
  return url.pathname+url.search
}
function action(kind,ids=selected.value) { if (ids.length) emit('action',kind,[...ids]) }
async function checkPaths() {
  if (audit.value) { auditController?.abort(); audit.value=false; await refresh(); return }
  const controller=new AbortController(); auditController=controller
  audit.value=true; actionError.value=''; if (!auditAfter) audited.value=0
  try {
    let next=true
    while (next && !controller.signal.aborted) {
      const result=await api('/filing',{scope:scope.value,after:auditAfter},controller.signal)
      if (controller.signal.aborted) return
      auditAfter=result.more ? result.after : 0; audited.value+=result.checked; next=result.more
    }
  } catch(e) { if (!controller.signal.aborted) { audit.value=false; actionError.value=e.message }; return }
  if (!controller.signal.aborted) {audit.value=false; await refresh()}
}
function onShow(e) { if(e.persisted) refresh() }
onMounted(()=>{ refresh(); window.addEventListener('pageshow',onShow) })
onBeforeUnmount(()=>{ reader?.abort(); mutation?.abort(); auditController?.abort(); window.removeEventListener('pageshow',onShow) })
</script>
<template>
<main class="quality-dashboard">
  <h2>{{ t('library','Metadata quality') }}</h2>
  <a :href="catalogueUrl+'?quality=1&authorReview=1'">{{ t('library','Suspicious author names') }}</a>
  <form class="quality-scope" @submit.prevent="applyScope">
    <fieldset :disabled="saving || audit"><legend>{{ t('library','Scope') }}</legend>
      <label>{{ t('library','Shelf') }}<select v-model="draft.root"><option value="0">{{ t('library','All shelves') }}</option><option v-for="r in overview?.roots || []" :key="r.id" :value="String(r.id)">{{ r.label }}</option></select></label>
      <label>{{ t('library','In folder') }}<input v-model.trim="draft.folder" :placeholder="t('library','Example: /Comics/DC')"></label>
      <label>{{ t('library','Publication type') }}<select v-model="draft.type"><option value="">{{ t('library','All') }}</option><option v-for="(label,key) in types" :key="key" :value="key">{{ label }}</option></select></label>
      <label>{{ t('library','Format') }}<select v-model="draft.formatMode"><option value="any">{{ t('library','Includes any of') }}</option><option value="none">{{ t('library','Includes none of') }}</option></select></label>
      <label>{{ t('library','File extensions') }}<input v-model.trim="draft.formats" :placeholder="t('library','Example: pdf, epub')"></label>
      <button class="button secondary">{{ t('library','Apply filters') }}</button>
    </fieldset>
  </form>
  <p v-if="busy" role="status">{{ t('library','Loading…') }}</p>
  <p v-if="problem" role="alert">{{ problem }} <button type="button" @click="refresh()">{{ t('library','Retry') }}</button></p>
  <template v-if="overview">
    <h3>{{ t('library','Publications with open findings') }} · {{ overview.total }}</h3>
    <div class="quality-queues" :aria-label="t('library','Review queues')">
      <button v-for="(count,key) in overview.counts" :key="key" type="button" :aria-pressed="queue===key" :disabled="saving || audit" @click="choose(key)"><span>{{ names[key] }}</span><strong>{{ count }}</strong></button>
    </div>
    <details :open="expanded" @toggle="expanded=$event.target.open">
      <summary>{{ t('library','Configure quality checks') }}</summary>
      <form @submit.prevent="saveSettings"><fieldset :disabled="saving || audit"><legend>{{ t('library','Checks for this scope') }}</legend>
        <label v-for="key in optional" :key="key"><input type="checkbox" v-model="settings.pins" :value="key"> {{ names[key] }}</label>
        <label>{{ t('library','Preferred languages') }}<input v-model="settings.languages" :placeholder="t('library','Example: en; de')" :required="settings.pins.includes('outside')"></label>
        <label>{{ t('library','Publication year before') }}<input v-model.number="settings.cutoff" type="number" min="1" max="9999" required></label>
        <button class="button primary">{{ t('library','Save') }}</button>
      </fieldset></form>
    </details>
    <p v-if="Object.hasOwn(overview.counts,'ocr') || Object.hasOwn(overview.counts,'unassessed')">{{ t('library','PDFs assessed') }} · {{ overview.assessed }} / {{ overview.pdfs }}</p>
    <p v-if="!overview.total && !queue">{{ t('library','No open findings in this scope.') }}</p>
    <section v-if="queue" :aria-busy="busy">
      <h3>{{ names[queue] }} · {{ overview.counts[queue] }}</h3>
      <div v-if="queue==='subject' && !Number(scope.root)" class="quality-shelves"><button v-for="shelf in overview.roots.filter(r=>overview.byShelf[r.id])" :key="shelf.id" @click="chooseShelf(shelf.id)">{{ shelf.label }} · {{ overview.byShelf[shelf.id] }}</button></div>
      <template v-if="queue==='refile'">
        <p>{{ t('library','New edits are checked on save. Check existing paths to find earlier changes and shelf convention mismatches.') }}</p>
        <button type="button" :disabled="busy || saving" @click="checkPaths">{{ audit ? t('library','Stop checking') : t('library','Check existing paths') }}</button>
        <span v-if="audited!==null" role="status">{{ t('library','Paths checked') }} · {{ audited }}</span>
      </template>
      <p v-if="queue==='outside'">{{ t('library','Preferred languages') }} · {{ overview.profile.languages }}</p>
      <p v-if="queue==='early'">{{ t('library','Publication year before') }} {{ overview.profile.cutoff }}</p>
      <p v-if="!busy && !problem && !rows.length">{{ t('library','No matching publications.') }}</p>
      <div v-if="visible.length && !['updates','refile'].includes(queue)" class="quality-actions">
        <label><input type="checkbox" :checked="selected.length===visible.length" @change="selected=$event.target.checked ? visible.map(r=>r.id) : []"> {{ t('library','Select this page') }}</label>
        <button v-if="['author','date','outside','language','early','cover','title'].includes(queue)" :disabled="!selected.length" @click="action('lookup')">{{ t('library','Find book details') }} ({{ selected.length }})</button>
        <button v-if="queue==='subject'" :disabled="!selected.length" @click="action('subjects')">{{ t('library','Edit subjects') }} ({{ selected.length }})</button>
        <button v-if="['ocr','unassessed'].includes(queue)" :disabled="!selected.length" @click="action('ocr')">{{ t('library','PDF OCR') }} ({{ selected.length }})</button>
        <button v-if="queue==='series'" :disabled="!proposals.length" @click="seriesPreview=true">{{ t('library','Preview series changes') }} ({{ proposals.length }})</button>
      </div>
      <InferenceApply v-if="seriesPreview && proposals.length" :results="proposals" :labels="{series:t('library','Series'),seriesNumber:t('library','Series number')}" :request-token="requestToken" context="quality-series" preview-fields @changed="refresh()" />
      <div v-for="group in groups" :key="group.key || queue">
        <h4 v-if="group.name">{{ group.name }} · {{ group.rows.length }}</h4>
        <article v-for="item in group.rows" :key="item.id">
          <label><input v-if="!['updates','refile'].includes(queue)" type="checkbox" v-model="selected" :value="item.id"> <strong>{{ item.title }}</strong></label>
          <p><bdi>{{ item.path }}</bdi></p>
          <p v-if="item.value"><bdi>{{ item.value }}</bdi></p>
          <p v-if="item.series">{{ names.series }} · <bdi>{{ item.series.series }} #{{ item.series.number }}</bdi> · {{ item.series.explicit ? t('library','Explicit issue or volume marker') : t('library','Numbered files with the same name in this folder') }}</p>
          <p v-if="item.target">{{ t('library','Proposed destination') }} · <bdi>{{ item.target }}</bdi></p>
          <div class="quality-actions">
            <a class="button secondary" :href="editor(item)">{{ queue==='updates' ? t('library','Imported metadata and scan suggestions') : t('library','Edit metadata') }}</a>
            <a v-if="['author','date','cover'].includes(queue)" class="button secondary" :href="editor(item,true)">{{ t('library','Find book details') }}</a>
            <a v-if="['series','title'].includes(queue)" class="button secondary" :href="extract(item)">{{ t('library','Extract metadata from paths') }}</a>
            <button v-if="item.offer" type="button" @click="openMove=item.id">{{ t('library','Review move') }}</button>
            <button v-if="item.evidence" type="button" :disabled="saving" @click="keep(item)">{{ t('library','Keep as is') }}</button>
            <button type="button" @click="skip(item)">{{ t('library','Skip for now') }}</button>
          </div>
          <InlineFileChange v-if="openMove===item.id && item.offer" :item="item" :offer="item.offer" :request-token="requestToken" @moved="refresh()" />
        </article>
      </div>
      <button v-if="skipped.length" type="button" @click="skipped=[]">{{ t('library','Show skipped publications') }} ({{ skipped.length }})</button>
      <nav v-if="page>1 || more" :aria-label="t('library','Pages')"><button :disabled="page===1 || busy" @click="changePage(-1)">{{ t('library','Previous') }}</button> {{ page }} <button :disabled="!more || busy" @click="changePage(1)">{{ t('library','Next') }}</button></nav>
    </section>
  </template>
  <p v-if="actionError" role="alert">{{ actionError }}</p>
</main>
</template>
<style scoped>
.quality-dashboard{max-width:72rem;margin:auto;padding:1rem clamp(.75rem,3vw,2rem);overflow-wrap:anywhere}
.quality-dashboard fieldset{display:flex;flex-wrap:wrap;align-items:end;gap:.75rem;border:1px solid var(--color-border);border-radius:var(--border-radius-large);padding:.75rem 1rem;margin:.75rem 0}
.quality-dashboard fieldset label:has(select),.quality-dashboard fieldset label:has(input:not([type=checkbox])){display:grid;gap:.25rem}
.quality-dashboard input,.quality-dashboard select{max-width:100%;min-width:0}
.quality-queues{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(14rem,100%),1fr));gap:.5rem;margin-block:.75rem}
.quality-queues button{display:flex;justify-content:space-between;align-items:center;text-align:start;padding:.75rem 1rem;height:auto}
.quality-queues [aria-pressed=true]{background:var(--color-primary-element);color:var(--color-primary-element-text)}
.quality-dashboard summary{cursor:pointer;padding-block:.5rem;font-weight:bold}
.quality-dashboard article{border-block-start:1px solid var(--color-border);padding:.8rem 0}
.quality-dashboard article p{margin:.25rem 0}
.quality-actions,.quality-shelves,.quality-dashboard nav{display:flex;align-items:center;gap:.5rem;flex-wrap:wrap;margin:.6rem 0}
</style>
