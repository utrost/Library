import { expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import LookupAuthorCredits from './LookupAuthorCredits.vue'
import { metadataFilingSelection } from '../metadata-draft.js'

it('preserves local credits, resolves homonyms explicitly, and stages creation until Save', async () => {
  const local = [{ id: 1, name: 'Local Writer' }, { id: 2, name: 'Local Inker' }]
  const onChange = vi.fn()
  const wrapper = mount(LookupAuthorCredits, { props: {
    onChange, current: local, credits: [{ name: 'Alex', roles: ['writer','artist'] }, { name: 'New Person' }],
    matches: { Alex: [{ id: 8, name: 'Alex', sort: 'Alex' }, { id: 9, name: 'Alex', sort: 'Alex' }] },
  } })
  expect(wrapper.text()).toContain('writer, artist')
  await wrapper.find('select').setValue('Alex')
  const add = wrapper.findAll('button')[0]
  expect(add.element.disabled).toBe(true)
  await wrapper.findAll('select')[1].setValue('9')
  await wrapper.findAll('select')[2].setValue('0')
  await add.trigger('click')
  expect(onChange.mock.lastCall[0]).toEqual([{ id: 9, name: 'Alex' }, local[1]])
  await wrapper.find('select').setValue('New Person')
  await add.trigger('click')
  const proposed = onChange.mock.lastCall[0]
  expect(proposed.at(-1)).toEqual({ id: null, create: true, name: 'New Person' })
  expect(metadataFilingSelection({ id: 4, canonicalAuthors: local }, {authorLinks: proposed})).toEqual({ ids:[4], previous:['Local Writer'], previousAuthor:1 })
  await wrapper.findAll('li button')[1].trigger('click')
  expect(onChange.mock.lastCall[0]).not.toContainEqual(local[1])
  wrapper.unmount()
  expect(local.map(row => row.id)).toEqual([1, 2])
})

it('offers a new author for a book with no credits', async () => {
  const onChange = vi.fn()
  const wrapper = mount(LookupAuthorCredits, {props:{onChange,current:[], credits:[{name:'Ada'}], matches:{}}})
  await wrapper.find('select').setValue('Ada')
  await wrapper.find('button').trigger('click')
  expect(onChange.mock.lastCall[0]).toEqual([{id:null,name:'Ada',create:true}])
})

it('offers one filename preview for title or year changes and ignores edits within the same year', () => {
  const item = { id: 8, title: 'First', publicationDate: '2000-04-04', canonicalAuthors: [] }
  const draft = { title: 'First', publicationDate: '2000-08-08', authorLinks: [] }
  expect(metadataFilingSelection(item, draft)).toBeNull()
  for (const change of [{title:'Correct title'}, {publicationDate:'2001'}, {publicationDate:''}]) {
    expect(metadataFilingSelection(item, {...draft,...change})).toEqual({ids:[8],filenameOnly:true})
  }
  expect(metadataFilingSelection(item, {...draft,title:'Correct title',authorLinks:[{id:7,name:'Ada'}]})).toEqual({ids:[8],previous:[],previousAuthor:0})
})
