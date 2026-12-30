<script setup>
import ComicCreditReview from './ComicCreditReview.vue'
import { syncState } from '../file-sync-labels.js'
import { fileReason } from '../provider-runs.js'
import WriteBack from './WriteBack.vue'
import { ref, onMounted, onBeforeUnmount, computed } from 'vue'
import { generateUrl } from '@nextcloud/router'
import { t } from '@nextcloud/l10n'
const props=defineProps({filters:Object,ids:Array,initialRun:String,initialItem:Number,initialFormat:String,namingRun:String,requestToken:String,lockedScope:Boolean,closeLabel:String,accountHistory:Boolean})
const emit=defineEmits(['close'])
const available=ref([]), fields=ref([]), history=ref([]), run=ref(null), busy=ref(false), error=ref('')
const legacyFields=ref({}), groupFields=ref([]), report=ref(null)
const checked=ref(Boolean(props.ids?.length)), destinations=ref([]), page=ref(1), status=ref('')
const historyOnly=ref(props.accountHistory)
const focusItem=ref(props.initialItem || 0)
const focusedBatch=computed(()=>focusItem.value > 0 && Object.values(run.value?.counts || {}).reduce((a,b)=>a+b,0)>1)
const working=computed(()=>run.value && !run.value.paused && ['edit_queued','manual_compare','previewing','applying','restoring'].includes(run.value.phase))
const fieldNames = {
  authors: () => t('library', 'Authors (in order)'),
  publicationDate: () => t('library', 'Publication or cover date'),
  publication: () => t('library', 'Publication name'),
  printedIssue: () => t('library', 'Printed issue'),
  coverDateLabel: () => t('library', 'Original cover-date wording'),
  coverDateEnd: () => t('library', 'Cover date end'),
  seriesNumber: () => t('library', 'Collection position'),
}
function label(key){
  if (key === 'series') return t('library', 'Series name')
  if (key === 'inheritedSubjects') return t('library','Subjects added from the hierarchy')
  if (key === 'invalid_credit_roles') return t('library', 'Assign every catalogue author to at least one role.')
  if (key === 'manual_compare') return t('library', 'Comparing edited fields')
  if (key === 'fields_needed') return t('library', 'Choose fields for this earlier edit')
  if (key === 'no_writable_edits') return t('library', 'No edited fields can be written to this file')
  if (Object.hasOwn(fieldNames, key)) return fieldNames[key]()
  return t('library', key.replace(/_/g,' ').replace(/^./, c=>c.toUpperCase()))
}
const actions=computed(()=>{
  const r=run.value
  if(!r)return []
  const a=[['list',t('library', 'All file syncs')],['show',t('library', 'Refresh')]]
  if(focusedBatch.value)return a
  const labels = {
    cancel: t('library', 'Cancel'),
    resume: t('library', 'Resume'),
    pause: t('library', 'Pause'),
    recheck: t('library', 'Review changed files'),
    retry: t('library', 'Retry approved changes'),
    restore: t('library', 'Restore original files'),
  }
  for (const action of r.allowedActions || []) if (labels[action]) a.push([action, labels[action]])
  return a
})
function tr(text){return t('library',text)}
function backup(id){return generateUrl('/apps/library/api/writeback/{id}/backup',{id})}
function size(bytes){return new Intl.NumberFormat(undefined,{maximumFractionDigits:2}).format(bytes/1048576)+' MiB'}
let timer, closed=false
async function act(action,extra={}) {
  if(busy.value) return
  if(action==='recheck'){page.value=1;status.value='';destinations.value=[]}
  clearTimeout(timer);busy.value=true;error.value=''
  try{
    const response=await fetch(generateUrl('/apps/library/api/file-sync'),{method:'POST',credentials:'same-origin',
      headers:{'Content-Type':'application/json',requesttoken:props.requestToken},
      body:JSON.stringify({...props.filters,id:run.value?.id||'',status:status.value,page:page.value,focusItem:focusItem.value,action,...extra})})
    const data=await response.json()
    if(!response.ok) throw Error(data.error||t('library','Request failed'))
    if(action==='list'){available.value=data.fields;history.value=data.runs}
    else if(action==='outcomes') report.value=data
    else {
      if(run.value?.id!==data.id || run.value?.phase!==data.phase) { report.value=null; groupFields.value=[] }
      run.value=data
    }
  }catch(e){error.value=e.message === 'invalid_credit_roles' ? label(e.message) : t('library', 'Request failed')}
  finally{busy.value=false;if(!closed && working.value) timer=setTimeout(()=>act('show'),3500)}
}
function toggleLegacyField(item,field,on) {
  const values = legacyFields.value[item] || []
  legacyFields.value[item] = on ? [...values, field] : values.filter(value => value !== field)
}
function outcomeLabel(key, total=false) {
  if(total && working.value && key==='unchanged') return t('library','Matching supported fields')
  if(key==='partial_applied') return t('library','Partially written')
  if(key==='partial_unchanged') return t('library','Partially matching')
  return syncState(key)
}
function outcome(entry) {
  if (entry.phase !== 'restored') return syncState(entry.phase)
  return t('library', '{restored} restored · {failed} to review', { restored: entry.counts?.restored || 0, failed: entry.counts?.restore_failed || 0 })
}
function open(id, attention=false){page.value=1;status.value=attention?'attention':'';destinations.value=[];act('show',{id})}
function showAttention(){status.value='attention'; pageTo(1)}
function showBatch(){focusItem.value=0;pageTo(1)}
function list(account = true){historyOnly.value=account;focusItem.value=0;run.value=null;page.value=1;status.value='';destinations.value=[];act('list')}
function preview(refreshParents=false){act('preview',{selection:{fields:refreshParents ? ['subjects'] : fields.value,refreshParents,namingRun:props.namingRun||'',ids:(props.lockedScope ? props.ids?.length : checked.value) ? props.ids : null}})}
function compareGroup(reason) {
  page.value=1
  status.value=''
  destinations.value=[]
  act('compareGroup',{selection:{reason}})
}
function pageTo(n){page.value=n;act('show')}
onMounted(() => props.initialRun ? open(props.initialRun) : list(props.accountHistory));onBeforeUnmount(()=>{closed=true;clearTimeout(timer)})
</script>
<template>
  <section class="library-naming">
    <button @click="emit('close')">{{closeLabel || tr('Back to results')}}</button>
    <h2>{{historyOnly ? tr('Recent file syncs') : tr('Sync metadata to files')}}</h2>
    <slot v-if="!historyOnly" name="scope" />
    <p v-if="error" role="alert">{{ error }}</p>
    <template v-if="!run">
      <WriteBack v-if="historyOnly" account-history :request-token="requestToken" />
      <template v-else>
        <p v-if="namingRun">{{tr('Preview the fields actually changed by this naming run for each book.')}}</p>
        <template v-else>
          <label v-if="ids?.length && !lockedScope"><input type="checkbox" v-model="checked"> {{tr('Limit to checked books')}} ({{ids.length}})</label>
          <fieldset><legend>{{tr('Fields to sync')}}</legend>
            <label v-for="field in available" :key="field"><input type="checkbox" :value="field" v-model="fields"> {{label(field)}} </label>
          </fieldset>
        </template>
        <button :disabled="busy || (!namingRun && !fields.length)" @click="preview()">{{tr('Prepare file comparison')}}</button>
        <button v-if="!namingRun" :disabled="busy" @click="preview(true)">{{t('library','Preview inherited subjects in files')}}</button>
      </template>
      <h3 v-if="history.length">{{historyOnly ? tr('File sync runs') : tr('Recent file syncs')}}</h3>
      <ul><li v-for="entry in history" :key="entry.id"><button :disabled="busy" @click="open(entry.id, entry.counts?.restore_failed > 0)">
        {{new Date(Number(entry.created_at)*1000).toLocaleString()}} · {{outcome(entry)}}</button></li></ul>
    </template>
    <template v-else>
      <p v-if="run.catalogueApplied">{{t('library','Catalogue')}} · {{t('library','Applied')}} {{run.catalogueApplied}}</p>
      <p v-if="run.pendingIndex">{{t('library','Indexing metadata')}} · {{run.pendingIndex}}</p>
      <p v-if="run.filing">{{t('library','Filing')}} · <a :href="generateUrl('/apps/library/')+'?moves=1&amp;filing='+run.filing.id">{{label(run.filing.status)}} (1)</a></p>
      <button v-if="run.exceptions" @click="showAttention" :disabled="busy">{{t('library','Needs attention')}} ({{run.exceptions}})</button>
      <p role="status">{{outcome(run)}} <strong v-if="run.capacityWait"> · {{t('library','Waiting for space for a verified file write. Library will retry automatically.')}}</strong><strong v-else-if="run.paused"> · {{tr('Paused')}} {{run.reason && fileReason(run.reason)}}</strong></p>
      <p><span v-for="(n,key) in (run.outcomes || run.counts)" :key="key">{{outcomeLabel(key,true)}} ({{n}}) · </span></p>
      <p>{{tr('Original bytes in selected changes')}} {{size(run.backupBytes)}} · {{tr('Largest staging estimate')}} {{size(run.stagingBytes)}}</p>
      <p v-if="run.catalogueWins">{{t('library','Recorded catalogue edits replace file values, including clears.')}}</p>
      <template v-if="!focusedBatch && ['review','complete'].includes(run.phase)">
        <button :disabled="busy" @click="act('outcomes')">{{t('library','Show failure groups and I/O totals')}}</button>
        <template v-if="report">
          <p>{{t('library','Measured comparisons')}} ({{report.io.compared}}) · {{t('library','Source bytes compared')}} {{size(report.io.sourceBytes)}} · {{t('library','Bytes read by the PDF inspector')}} {{size(report.io.pdfReaderBytes)}} · {{t('library','Source bytes staged for comparison')}} {{size(report.io.stagedBytes)}} · {{t('library','Verified bytes installed')}} {{size(report.io.installedBytes)}}</p>
          <ul><li v-for="group in report.groups" :key="group.reason">{{group.label || label(group.reason)}} ({{group.count}})
            <button :disabled="busy" @click="compareGroup(group.reason)">{{t('library','Compare this group again')}}</button>
          </li></ul>
        </template>
        <fieldset v-if="run.phase==='review' && run.counts.fields_needed">
          <legend>{{t('library','Fields to compare for all books with unknown edit history')}} ({{run.counts.fields_needed}})</legend>
          <label v-for="field in run.fields" :key="field"><input type="checkbox" v-model="groupFields" :value="field">{{label(field)}}</label>
          <button :disabled="busy || !groupFields.length" @click="act('chooseFields',{selection:{item:'unknownGroup',fields:groupFields}})">{{t('library','Compare chosen fields for this group')}}</button>
        </fieldset>
      </template>
      <button v-for="[key,name] in actions" :key="key" :disabled="busy" @click="key==='list'?list():act(key)">{{name}}</button>
      <div v-if="focusedBatch">
        <p>{{t('library','Approving or restoring this batch can affect other books. Open the full batch to review all affected files.')}}</p>
        <button @click="showBatch">{{t('library','Review entire batch')}}</button>
      </div>
      <template v-if="run.allowedActions?.includes('approve') && !focusedBatch">
        <p>{{t('library','Ready books: {count}',{count:run.counts.ready || 0})}} · {{t('library','Selected files in conflicting books: {count}',{count:destinations.length})}}</p>
        <button :disabled="busy || (!run.counts.ready && !destinations.length)" @click="act('approve',{destinations})">
          {{tr('Approve writing original files')}}
        </button>
      </template>
      <label>{{tr('Review rows')}} <select v-model="status" @change="pageTo(1)" :disabled="busy"><option value="">{{tr('All')}}</option>
        <option value="attention">{{t('library','Needs attention')}}</option><option v-for="key in Object.keys(run.outcomes || run.counts)" :key="key" :value="['applied','unchanged'].includes(key) ? 'full_'+key : key">{{outcomeLabel(key)}}</option></select></label>
      <ul><li v-for="row in run.rows" :key="row.item"><strong>{{row.name}}</strong> · {{outcomeLabel(row.unsupportedFields?.length && ['applied','unchanged'].includes(row.status) ? 'partial_'+row.status : row.status)}} <span v-if="row.reason"> · {{row.reasonText || fileReason(row.reason)}}<template v-if="row.reasonField"> · {{label(row.reasonField)}}</template></span>
        <p v-if="row.knownEdits?.length">{{t('library','Recorded later edits')}} · {{row.knownEdits.map(label).join(', ')}}</p>
        <p v-if="row.unsupportedFields?.length">{{t('library','Catalogue only')}} · {{row.unsupportedFields.map(label).join(', ')}}</p>
        <a v-if="row.name && (status==='attention' || row.status==='changed')" :href="generateUrl('/apps/library/') + '?details=' + row.item">{{t('library','Book details')}}</a>
        <button v-if="row.allowedActions?.includes('retryItem')" :disabled="busy" @click="act('retryItem',{destinations:[row.item]})">{{tr('Retry')}}</button>
        <form v-if="row.allowedActions?.includes('chooseFields')" @submit.prevent="act('chooseFields',{selection:{item:row.item,fields:legacyFields[row.item]}})">
          <fieldset><legend>{{t('library', 'Choose which fields to compare for this earlier edit')}}</legend>
            <label v-for="field in run.fields" :key="field">
              <input type="checkbox" :value="field" :checked="legacyFields[row.item]?.includes(field)"
                @change="toggleLegacyField(row.item,field,$event.target.checked)"> {{label(field)}}
            </label>
          </fieldset>
          <button :disabled="busy || !legacyFields[row.item]?.length">{{t('library', 'Sync chosen fields')}}</button>
        </form>
        <details v-for="dest in row.destinations" :key="dest.name" :open="dest.needsRoles || dest.format === 'cbr' || focusItem === row.item && dest.format === initialFormat || undefined"><summary>{{ dest.format === 'cbz' ? dest.name + ' · ComicInfo.xml' : dest.name }}</summary>
          <p v-if="dest.conversion">{{ t('library', 'CBR requires conversion. Approving replaces this file with {name} and keeps a recovery backup.', { name: dest.name.replace(/\.(cbr|rar)$/i, '.cbz') }) }}</p>
          <ComicCreditReview v-if="dest.needsRoles && row.allowedActions?.includes('chooseCredits')" :key="run.id + row.item" :destination="dest" :authors="row.values.authors" :busy="busy" @review="roles => act('chooseCredits', { selection: { item: row.item, roles } })" />
          <label v-if="!dest.needsRoles && run.allowedActions?.includes('approve') && !focusedBatch && row.status==='conflict' && dest.differs">
            <input v-model="destinations" type="checkbox" :value="row.item+':'+dest.format" :disabled="busy">
            {{t('library','Approve changes to {file}',{file:dest.name})}}
          </label>
          <p v-else-if="dest.differs && (!dest.selected || row.status==='skipped')">{{tr('Skipped')}}</p>
          <p v-if="dest.receipt">{{syncState(dest.state)}} · <a :href="backup(dest.receipt)">{{tr('Download original')}}</a></p>
          <table><thead><tr><th v-for="name in ['Field','Catalogue','In file','Proposed']" :key="name">{{tr(name)}}</th></tr></thead>
          <tbody><tr v-for="(value,field) in dest.after" :key="field"><th>{{label(field)}}</th><td>{{row.values[field]?.join(' · ') || '—'}}</td><td>{{dest.before[field]?.join(' · ') || '—'}}</td><td>{{value.join(' · ') || '—'}}</td></tr></tbody></table>
        </details></li></ul>
      <button :disabled="busy || page===1" @click="pageTo(page-1)">{{tr('Previous')}}</button>
      <button :disabled="busy || !run.more" @click="pageTo(page+1)">{{tr('Next')}}</button>
    </template>
  </section>
</template>
<style scoped>
section { max-width:76rem; margin:1.5rem auto; padding:1rem }
fieldset label {display:inline-flex; gap:.3rem; padding:.4rem}
li {margin:.5rem 0; overflow-wrap:anywhere} table {width:100%; table-layout:fixed} th, td {text-align:start; vertical-align:top}
</style>
