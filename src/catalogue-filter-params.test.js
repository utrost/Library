import { expect, it } from 'vitest'
import { catalogueFormParams, remainingFilterParams } from './catalogue-filter-params.js'

it('retains the selected publication when applying the form and removes only its chip', () => {
  const filters = { publication: 'Quarterly', q: 'atlas', language: 'en', sort: 'relevance', view: 'compact' }
  const form = new URLSearchParams({ ...filters, publicationSearch: 'Qua', page: '3' })
  const applied = catalogueFormParams(form, filters, 'atlas')
  expect(Object.fromEntries(applied)).toEqual({ publication: 'Quarterly', q: 'atlas', language: 'en' })
  expect(Object.fromEntries(remainingFilterParams('publication', filters, {}, '50'))).toEqual({ limit: '50', q: 'atlas', language: 'en' })
})
