import assert from 'node:assert/strict'
import { test } from 'node:test'
import { runInNewContext } from 'node:vm'
import { poolStrings } from './pool-strings.mjs'

test('pooled comparison strings immediately after return preserve runtime behavior', () => {
  const source = `
    function matches(value){return"document-fragment-namespace"===value}
    function differs(value){return"document-fragment-namespace"!==value}
    [matches("other"),differs("other"),matches("document-fragment-namespace")].join(",")
  `
  const pooled = poolStrings(source)
  assert.match(pooled, /var __libraryPooledString\d+=/)
  assert.equal(runInNewContext(pooled), 'false,true,true')
})

test('pooled conditional branches preserve both results', () => {
  const source = `function label(x){return x?"selected-directory-entry":"unselected-directory-entry"}
    function other(x){return !x?"unselected-directory-entry":"selected-directory-entry"}
    [label(true),label(false),other(true),other(false)].join(",")`
  const pooled = poolStrings(source)
  assert.match(pooled, /var __libraryPooledString\d+=/)
  assert.equal(runInNewContext(pooled), runInNewContext(source))
})
