import { expect, test } from 'vitest'
import { mixedDirectionFixtureFields } from '../scripts/mixed-direction-fixtures.mjs'
import { assessAxFieldEvidence } from '../scripts/browser-evidence-helpers.mjs'

test('Arabic smoke covers the expected catalogue and quick view fields', () => {
  expect(mixedDirectionFixtureFields.ar.map(field => field.id).sort()).toEqual(['title', 'creator', 'publication', 'publicationType', 'publicationDate', 'description', 'publisher', 'language', 'shelf', 'cachedPath', 'extension', 'metadataSource', 'fieldName', 'fieldSource', 'candidate', 'tag'].sort())
})

test.each(mixedDirectionFixtureFields.ar)('$id requires a visible accessible value with the expected name', field => {
  expect(field.axSelector).toBeTruthy()
  const value = { nodeId: 'v', backendDOMNodeId: 3, role: { value: field.axRole }, name: { value: field.axName } }
  const nodes = [{ nodeId: 'root', childIds: ['field'], backendDOMNodeId: 1 }, { nodeId: 'field', childIds: ['v'], backendDOMNodeId: 2 }, value]
  const contract = { rootBackendNodeId: 1, fieldBackendNodeId: 2, valueBackendNodeId: 3, value: field.value }
  expect(assessAxFieldEvidence(nodes, contract).ok).toBe(true)
  value.ignored = true
  expect(assessAxFieldEvidence(nodes, contract).ok).toBe(false)
})
