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
  const picker = label => wrapper.findAll('label').find(entry => entry.text().startsWith(label)).get('select')
  await picker('Choose a credit').setValue('Alex')
  const add = wrapper.findAll('button').find(button => button.text() === 'Update preview')
  expect(add.element.disabled).toBe(true)
  await picker('Library author').setValue('9')
  await picker('Assignment').setValue('0')
  await add.trigger('click')
  expect(onChange.mock.lastCall[0]).toEqual([{ id: 9, name: 'Alex' }, local[1]])
  await picker('Choose a credit').setValue('New Person')
  await add.trigger('click')
  const proposed = onChange.mock.lastCall[0]
  expect(proposed.at(-1)).toEqual({ id: null, create: true, name: 'New Person' })
  expect(metadataFilingSelection({ id: 4, canonicalAuthors: local }, {authorLinks: proposed})).toEqual({ ids:[4], previous:['Local Writer'], previousAuthor:1 })
  await wrapper.findAll('button').find(button => button.attributes('aria-label') === 'Remove Local Inker').trigger('click')
  expect(onChange.mock.lastCall[0]).not.toContainEqual(local[1])
  wrapper.unmount()
  expect(local.map(row => row.id)).toEqual([1, 2])
})

it('offers a new author for a book with no credits', async () => {
  const onChange = vi.fn()
  const wrapper = mount(LookupAuthorCredits, {props:{onChange,current:[], credits:[{name:'Ada'}], matches:{}}})
  expect(wrapper.text()).toContain('No author will be added.')
  await wrapper.findAll('button').find(button => button.text() === 'Add Ada as author').trigger('click')
  expect(wrapper.text()).not.toContain('No author will be added.')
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

it('appends a unique existing identity once and keeps ambiguous names pending', async () => {
  const onChange = vi.fn()
  const current = [{ id: 1, name: 'Existing Writer' }]
  const wrapper = mount(LookupAuthorCredits, { props: {
    onChange, current, credits: [{ name: 'Ada' }, { name: 'Alex' }],
    matches: { Ada: [{ id: 2, name: 'Ada' }], Alex: [{ id: 3, name: 'Alex' }, { id: 4, name: 'Alex' }] },
  } })
  expect(wrapper.text()).toContain('No author will be added.')
  await wrapper.findAll('button').find(button => button.text() === 'Choose identity for Alex').trigger('click')
  expect(wrapper.get('select').element.value).toBe('Alex')
  expect(onChange.mock.lastCall).toEqual([null])
  await wrapper.findAll('button').find(button => button.text() === 'Add Ada as author').trigger('click')
  expect(onChange.mock.lastCall).toEqual([[...current, { id: 2, name: 'Ada' }]])
  expect(wrapper.text()).not.toContain('Add Ada as author')
})

it('replaces only the chosen co-author and preserves the credit order', async () => {
  const onChange = vi.fn()
  const local = [{ id: 1, name: 'First Writer' }, { id: 2, name: 'Old Name' }, { id: 3, name: 'Illustrator' }]
  const wrapper = mount(LookupAuthorCredits, { props: {
    onChange, current: local, credits: [{ name: 'New Name' }], matches: { 'New Name': [{ id: 4, name: 'New Name' }] },
  } })
  await wrapper.get('select[aria-label="Replace a book author with New Name"]').setValue('1')
  expect(onChange.mock.lastCall[0]).toEqual([local[0], { id: 4, name: 'New Name' }, local[2]])
  expect(local[1].name).toBe('Old Name')
})

it.each([{ matches: [] }, { matches: [{ id: 21, name: "D'Armata & <Friends>" }] }])('uses the literal provider name in accessible controls', async ({ matches }) => {
  const name = "D'Armata & <Friends>"
  const onChange = vi.fn()
  const wrapper = mount(LookupAuthorCredits, { props: { onChange, current: [], credits: [{ name }], matches: { [name]: matches } } })
  await wrapper.findAll('button').find(button => button.text() === 'Add ' + name + ' as author').trigger('click')
  expect(onChange.mock.lastCall[0][0]).toMatchObject({ name, id: matches[0]?.id ?? null })
  expect(wrapper.findAll('button').some(button => button.attributes('aria-label') === 'Remove ' + name)).toBe(true)
  expect(wrapper.find('friends').exists()).toBe(false)
})

it('uses literal names in replacement and ambiguous-identity controls', async () => {
  const name = "D'Armata & <Friends>"
  const prior = "L'Enfant & Co."
  const current = [{ id: 5, name: prior }]
  const wrapper = mount(LookupAuthorCredits, { props: { current, credits: [{ name }], matches: {} } })
  expect(wrapper.findAll('button').map(button => button.text())).toContain('Replace ' + prior + ' with ' + name)
  await wrapper.setProps({ current: [...current, { id: 6, name: 'Other' }] })
  expect(wrapper.findAll('select').some(select => select.attributes('aria-label') === 'Replace a book author with ' + name)).toBe(true)
  await wrapper.setProps({ matches: { [name]: [{ id: 7, name }, { id: 8, name }] } })
  await wrapper.findAll('button').find(button => button.text() === 'Choose identity for ' + name).trigger('click')
  expect(wrapper.get('select').element.value).toBe(name)
  expect(wrapper.find('friends').exists()).toBe(false)
})
