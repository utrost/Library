import { effectScope, ref } from 'vue'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { useFilterSuggestions } from './use-filter-suggestions.js'

const scopes = []
beforeEach(() => vi.useFakeTimers())
afterEach(() => {
  scopes.splice(0).forEach(scope => scope.stop())
  vi.useRealTimers()
})

function fixture(minimum = 3) {
  const input = ref(''), context = ref('owner')
  const requests = []
  function load(query, signal) {
    return new Promise((resolve, reject) => requests.push({ query, signal, resolve, reject }))
  }
  const scope = effectScope()
  scopes.push(scope)
  const state = scope.run(() => useFilterSuggestions(input, context, minimum, load, () => 'Try again'))
  return { input, context, requests, scope, ...state }
}

it('debounces rapid typing and applies the configured minimum to trimmed input', async () => {
  const { input, status, requests } = fixture(2)
  input.value = ' a '
  await vi.advanceTimersByTimeAsync(200)
  expect(requests).toHaveLength(0)
  input.value = ' ab'
  expect(status.loading).toBe(true)
  await vi.advanceTimersByTimeAsync(199)
  input.value = ' abc '
  await vi.advanceTimersByTimeAsync(200)
  expect(requests.map(r => r.query)).toEqual(['abc'])
})

it('ignores late successes and failures when searches are replaced or cleared', async () => {
  const { input, options, status, requests } = fixture()
  for (const query of ['first', 'second', 'third']) {
    input.value = query
    await vi.advanceTimersByTimeAsync(200)
  }
  expect(requests[0].signal.aborted).toBe(true)
  requests[2].resolve(['current'])
  requests[0].reject(new Error())
  await vi.advanceTimersByTimeAsync(0)
  expect(options.value).toEqual(['current'])
  expect(status).toEqual({ loading: false, error: '' })
  input.value = 'fourth'
  await vi.advanceTimersByTimeAsync(200)
  input.value = ''
  expect(requests[3].signal.aborted).toBe(true)
  requests[3].resolve(['cleared'])
  requests[1].resolve(['stale'])
  await vi.advanceTimersByTimeAsync(0)
  expect(options.value).toEqual([])
})

it('retries failures immediately and discards results from the previous share', async () => {
  const { input, context, requests, status, options, retry } = fixture()
  input.value = 'shared'
  await vi.advanceTimersByTimeAsync(200)
  requests[0].reject(new Error())
  await vi.advanceTimersByTimeAsync(0)
  expect(status.error).toBe('Try again')
  retry()
  expect(status).toEqual({ loading: true, error: '' })
  context.value = 'recipient'
  requests[1].resolve(['owner-only'])
  await vi.advanceTimersByTimeAsync(200)
  expect(options.value).toEqual([])
  requests[2].resolve(['permitted'])
  await vi.advanceTimersByTimeAsync(0)
  expect(options.value).toEqual(['permitted'])
})

it('disposes pending timers and in-flight requests on unmount', async () => {
  const pending = fixture(), running = fixture()
  running.input.value = 'third'
  await vi.advanceTimersByTimeAsync(200)
  pending.input.value = 'first'
  pending.scope.stop()
  running.scope.stop()
  expect(running.requests[0].signal.aborted).toBe(true)
  running.requests[0].resolve(['late'])
  await vi.advanceTimersByTimeAsync(200)
  expect(pending.requests).toHaveLength(0)
  expect(running.options.value).toEqual([])
})
