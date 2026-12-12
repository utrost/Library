const MAX_ITEM_ID = 2147483647

function requestChannel() {
  let generation = 0
  let controller = null

  function advance() {
    generation += 1
    controller?.abort()
    controller = null
    return generation
  }

  return {
    get generation() { return generation },
    advance,
    isCurrent(token) { return token === generation },
    start() {
      controller?.abort()
      controller = new AbortController()
      return controller.signal
    },
    finish(token) {
      if (token === generation) controller = null
    },
  }
}

export function createCatalogueNavigation(browser = window) {
  const catalogue = requestChannel()
  const sidebar = requestChannel()
  let lastQuery = null

  function writeHistory(mode, location) {
    if (mode === 'none') return
    browser.history[mode === 'push' ? 'pushState' : 'replaceState']({}, '', location)
  }

  function readLocation() {
    const url = new URL(browser.location.href)
    const values = url.searchParams.getAll('item')
    const raw = values.length === 1 ? values[0] : ''
    const numeric = /^[1-9]\d*$/.test(raw) ? Number(raw) : 0
    const itemId = numeric > 0 && numeric <= MAX_ITEM_ID ? numeric : null
    url.searchParams.delete('item')
    if (itemId === null && values.length) writeHistory('replace', url.pathname + url.search + url.hash)
    return { itemId, params: url.searchParams }
  }

  function writeItem(itemId, mode) {
    const url = new URL(browser.location.href)
    url.searchParams.delete('item')
    if (itemId !== null) url.searchParams.set('item', String(itemId))
    writeHistory(mode, url.pathname + url.search + url.hash)
  }

  function writeCatalogue(params, mode) {
    const query = params.toString()
    writeHistory(mode, query ? `?${query}` : browser.location.pathname)
  }

  return {
    catalogue, sidebar, readLocation, writeItem, writeCatalogue,
    remember(params) { lastQuery = params.toString() },
    lastRequest() { return lastQuery === null ? null : new URLSearchParams(lastQuery) },
    currentParams() { return new URLSearchParams(lastQuery || browser.location.search) },
  }
}

export function isCatalogueLinkActivation(event) {
  const primary = event.type === 'keydown' ? event.key === 'Enter' : event.button === 0
  return primary && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey
}

export function createDrawerFocusRestore(browser = window) {
  let generation = 0
  let frame = null

  function cancel() {
    generation += 1
    if (frame !== null) browser.cancelAnimationFrame(frame)
    frame = null
  }

  function schedule(opener, canRestore) {
    cancel()
    if (!opener?.isConnected) return
    const token = generation
    // Let the sidebar finish its own focus handling before restoring the opener.
    frame = browser.requestAnimationFrame(() => {
      frame = null
      if (token === generation && opener.isConnected && canRestore()) opener.focus()
    })
  }

  return { cancel, schedule }
}
