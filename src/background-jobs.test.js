import { expect, it, vi } from 'vitest'
import source from '../js/background-jobs.js?raw'

it('retains the snapshot and focus on failure, slows down when idle and resumes on visibility', async () => {
  vi.useFakeTimers()
  const visibility = vi.spyOn(document, 'hidden', 'get').mockReturnValue(false)
  const listeners = vi.spyOn(document, 'addEventListener')
  document.body.innerHTML = `<section id="library-background-jobs" data-jobs-url="/jobs"
    data-disconnected="Disconnected" data-updated="Last successful refresh">
    <article data-job="authors"><span data-field="remaining"></span><span data-job-failure hidden></span></article>
    <section class="library-work-schedules" data-states='{"scheduled":"Scheduled"}' data-intervals='{"30":"30 seconds","60":"1 minute"}'>
      <div data-worker="FileSyncJob"><span data-state></span><span data-seconds></span>
        <form data-interval-form><select name="seconds"><option value="30">30</option><option value="60">60</option></select><button disabled>Save</button><span data-save-result></span></form>
      </div>
    </section>
    <button data-refresh>Refresh</button><span data-connection role="status"></span></section>`
  const jobs = remaining => ({ ok: true, json: async () => ({
    scans: { status: 'idle' }, authors: { remaining, failed: 0 },
    inventory: { FileSyncJob: { status: 'scheduled', seconds: 30 } },
  }) })
  const fetch = vi.fn().mockResolvedValueOnce(jobs(3)).mockRejectedValueOnce(new Error())
    .mockResolvedValue(jobs(0))
  vi.stubGlobal('fetch', fetch)
  try {
    window.eval(source)
    await vi.advanceTimersByTimeAsync(0)
    const field = document.querySelector('[data-field]')
    const button = document.querySelector('[data-refresh]')
    const select = document.querySelector('select')
    expect(select.value).toBe('30')
    select.value = '60'
    select.dispatchEvent(new Event('change', { bubbles: true }))
    expect(field.textContent).toBe('3')
    button.focus()
    await vi.advanceTimersByTimeAsync(5000)
    expect(document.querySelector('[role=status]').textContent).toContain('Disconnected Last successful refresh')
    expect(field.textContent).toBe('3')
    button.click()
    await vi.advanceTimersByTimeAsync(0)
    expect(field.textContent).toBe('0')
    expect(document.activeElement).toBe(button)
    expect(select.value).toBe('60')
    expect(document.querySelector('[data-seconds]').textContent).toBe('30 seconds')
    await vi.advanceTimersByTimeAsync(29000)
    expect(fetch).toHaveBeenCalledTimes(3)
    visibility.mockReturnValue(true)
    document.dispatchEvent(new Event('visibilitychange'))
    await vi.advanceTimersByTimeAsync(30000)
    expect(fetch).toHaveBeenCalledTimes(3)
    visibility.mockReturnValue(false)
    document.dispatchEvent(new Event('visibilitychange'))
    await vi.advanceTimersByTimeAsync(0)
    expect(fetch).toHaveBeenCalledTimes(4)
  } finally {
    for (const [type, handler] of listeners.mock.calls) document.removeEventListener(type, handler)
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
    vi.useRealTimers()
  }
})
