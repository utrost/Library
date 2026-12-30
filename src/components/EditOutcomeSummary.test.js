import { mount } from '@vue/test-utils'
import { expect, it, vi } from 'vitest'
import EditOutcomeSummary from './EditOutcomeSummary.vue'

vi.mock('@nextcloud/l10n', () => ({ t: (_, text) => text }))
vi.mock('@nextcloud/router', () => ({ generateUrl: path => path }))

it('resolves mixed shelves independently and keeps the filing rule on a catalogue-only correction', async () => {
  const common = { format:'epub', writable:true, count:1, convention:null, tags:[] }
  const groups = [
    { ...common, shelf:'Intake', mode:'two-way', convention:'Title layout', tags:['title'] },
    { ...common, shelf:'Archive', mode:'import' },
    { ...common, shelf:'Home', mode:'legacy', eligibleEdits:true },
  ]
  const wrapper = mount(EditOutcomeSummary, { props:{ preview:{ groups, fields:['title'], managedFields:['title'] }, fields:['title'], explicit:false, write:false } })
  expect(wrapper.findAll('p')[0].text()).toContain('Eligible file writes pending comparison')
  expect(wrapper.findAll('p')[1].text()).toContain('Catalogue only')
  expect(wrapper.findAll('p')[2].text()).toContain('Shelf settings')
  expect(wrapper.findAll('p')[2].text()).toContain('Eligible file writes pending comparison')
  await wrapper.setProps({ explicit:true })
  expect(wrapper.findAll('p')[0].text()).toContain('Catalogue only')
  expect(wrapper.findAll('p')[0].text()).toContain('Title layout')
  await wrapper.setProps({ fields:['personalRating'] })
  expect(wrapper.text()).not.toContain('Title layout')
  await wrapper.setProps({ fields:['title'], write:true, preview:{ groups:[{...groups[0],writable:false}], managedFields:['title'],fields:['title'] } })
  expect(wrapper.text()).toContain('Read-only or unavailable file')
})

it('previews only representable embedded fields for each selected format', async () => {
  const group = { mode:'two-way', embedded:true, writable:true, count:1, convention:null, tags:[] }
  const groups = [
    { ...group, shelf:'Books', format:'epub', writeFields:['title','subjects'] },
    { ...group, shelf:'Comics', format:'cbz', writeFields:['title'] },
  ]
  const wrapper = mount(EditOutcomeSummary, { props:{ preview:{ groups, fields:[], managedFields:['title','subjects'] }, fields:['subjects'] } })
  expect(wrapper.findAll('p')[0].text()).toContain('Compare embedded metadata in the book file.')
  expect(wrapper.findAll('p')[1].text()).toContain('Catalogue only')
  await wrapper.setProps({ fields:['title'] })
  expect(wrapper.findAll('p')[1].text()).toContain('Compare embedded metadata in the book file.')
  expect(wrapper.text()).not.toContain('OPF')
})
