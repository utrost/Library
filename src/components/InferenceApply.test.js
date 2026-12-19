import { afterEach, expect, it, vi } from 'vitest'
import { mount, flushPromises, enableAutoUnmount } from '@vue/test-utils'
import InferenceApply from './InferenceApply.vue'
vi.mock('@nextcloud/router', () => ({ generateUrl: path => path }))
enableAutoUnmount(afterEach)
afterEach(() => vi.unstubAllGlobals())
const response = data => ({ ok:true,json:async()=>data })
const results=[{id:1,path:'Books/01_Title.epub',revision:'r',status:'conflict',changes:[{field:'seriesNumber',before:'',value:'01',status:'ready'},{field:'title',before:'Old',value:'New',status:'conflict'},{field:'author',before:'',value:'Joe',status:'ready'}]}]
const props={results,labels:{seriesNumber:'Part in series',title:'Title',author:'Authors'},requestToken:'csrf',context:'pattern'}
it('selects only empty supported fields; replacements are opt-in and authors retain ordered arrays',async()=>{
 const fetch=vi.fn().mockResolvedValue(response({batches:[]}));vi.stubGlobal('fetch',fetch)
 const wrapper=mount(InferenceApply,{props});await flushPromises()
 expect(wrapper.findAll('.library-inference-approval-field input')).toHaveLength(3)
 await wrapper.findAll('button').find(b=>b.text()==='Select empty fields').trigger('click')
 expect(wrapper.findAll('.library-inference-approval-field input').map(i=>i.element.checked)).toEqual([false,true,true])
 fetch.mockResolvedValueOnce(response({id:'p',status:'applied',entries:[],appliedCount:1,expiresAt:1}))
 await wrapper.findAll('button').find(b=>b.text().startsWith('Apply (')).trigger('click');await flushPromises()
 expect(JSON.parse(fetch.mock.calls[1][1].body).proposals).toEqual([{id:1,revision:'r',changes:{seriesNumber:'01',author:['Joe']}}])
 expect(fetch.mock.calls[1][1].headers.requesttoken).toBe('csrf')
 expect(JSON.parse(fetch.mock.calls[1][1].body)).toMatchObject({directApply:true,writeFiles:false})
 expect(fetch.mock.calls.some(([url]) => url.endsWith('/p/apply'))).toBe(false)
 await wrapper.get('input[aria-label^="Title:"]').setValue(true);expect(wrapper.text()).not.toContain('Apply reviewed changes')
 await wrapper.setProps({context:'changed rule'});expect(wrapper.findAll('input').every(i=>!i.element.checked)).toBe(true)
})
it('shows stale conflicts without claiming success',async()=>{
 const fetch=vi.fn().mockResolvedValueOnce(response({batches:[]})).mockResolvedValue({ok:false,status:409,json:async()=>({error:'stale_preview'})});vi.stubGlobal('fetch',fetch)
 const wrapper=mount(InferenceApply,{props});await flushPromises()
 await wrapper.findAll('button').find(b=>b.text()==='Select empty fields').trigger('click')
 await wrapper.findAll('button').find(b=>b.text().startsWith('Apply (')).trigger('click');await flushPromises()
 expect(wrapper.get('[role=alert]').text()).toContain('stale or expired');expect(wrapper.emitted('changed')).toBeUndefined()
})
it('keeps applied batch history visible when the compact worklist has no selected fields',async()=>{
 const fetch=vi.fn().mockResolvedValue(response({batches:[{id:'saved',status:'applied',created_at:1}]}));vi.stubGlobal('fetch',fetch)
 const wrapper=mount(InferenceApply,{props:{...props,compact:true,externalSelection:[]}});await flushPromises()
 expect(wrapper.isVisible()).toBe(true)
 expect(wrapper.get('.library-inference-history').isVisible()).toBe(true)
 expect(wrapper.find('h2').exists()).toBe(false)
 expect(wrapper.findAll('button').some(button=>button.text().startsWith('Apply ('))).toBe(false)
})

it('retries malformed history without losing field selection or logging a render error', async () => {
  const logged = vi.spyOn(console, 'error')
  try {
    const request = vi.fn().mockResolvedValueOnce(response({})).mockResolvedValue(response({batches: []}))
    vi.stubGlobal('fetch', request)
    const wrapper = mount(InferenceApply, { props })
    await flushPromises()
    expect(wrapper.get('[role=alert]').text()).toContain('Could not load batch history')
    await wrapper.get('input[aria-label^="Title:"]').setValue(true)
    await wrapper.get('[role=alert] button').trigger('click')
    await flushPromises()
    expect(wrapper.find('[role=alert]').exists()).toBe(false)
    expect(wrapper.get('input[aria-label^="Title:"]').element.checked).toBe(true)
    expect(logged).not.toHaveBeenCalled()
  } finally { logged.mockRestore() }
})
