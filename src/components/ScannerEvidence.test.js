import { expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import ScannerEvidence from './ScannerEvidence.vue'

it('shows matching normalized values once and keeps the original inside a disclosure', () => {
  const wrapper = mount(ScannerEvidence, { props: { row: { label: 'Language', source: 'pdf-info',
    current: 'en', candidate: 'en', hasCandidate: true, sourceOriginal: 'eng' } } })
  expect(wrapper.get('span bdi').text()).toBe('en')
  expect(wrapper.findAll('span bdi')).toHaveLength(1)
  expect(wrapper.get('details bdi').text()).toBe('eng')
  expect(wrapper.get('details').element.open).toBe(false)
})

it('preserves long values, rejected evidence and the saved value independently', () => {
  const candidate = 'Lengthy description '.repeat(30)
  const wrapper = mount(ScannerEvidence, { props: { row: { label: 'Description', source: 'pdf-info',
    current: 'Saved', candidate, changed: true, rejected: true, hasCandidate: true } } })
  expect(wrapper.get('details').element.open).toBe(false)
  expect(wrapper.get('details bdi').element.textContent).toBe(candidate)
  expect(wrapper.get('span bdi').text()).toBe('Saved')
  expect(wrapper.text()).toContain('exceeds field limits')
})
