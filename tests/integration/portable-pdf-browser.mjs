import assert from 'node:assert/strict'
import {
    readFileSync
} from 'node:fs'
import {
    chromium
} from 'playwright'

// Disposable Nextcloud with the generated Portable shelf and an empty thumbnail cache.
const baseURL = process.env.LIBRARY_FIXTURE_URL
const username = process.env.LIBRARY_FIXTURE_USER
const password = readFileSync(process.env.LIBRARY_FIXTURE_PASSWORD_FILE, 'utf8').trim()
const ids = JSON.parse(readFileSync(process.env.LIBRARY_FIXTURE_IDS, 'utf8'))
const id = name => Number(ids['/Portable/' + name + '.pdf'])
assert.ok(baseURL && username && id('Red'))
async function verify(browser) {
    const page = await browser.newPage({
        baseURL
    })
    const errors = []
    page.on('pageerror', err => errors.push(err.message))
    await page.goto('/login')
    await page.locator('input[autocomplete="username"],input[name="user"]').first().fill(username)
    await page.locator('input[type="password"]').fill(password)
    await page.locator('button[type="submit"]').first().click()
    await page.waitForURL(u => !u.pathname.endsWith('/login'))
    const ranges = []
    page.on('response', r => {
        if (r.url().includes('/fixed/bytes')) ranges.push([r.status(), Number(r.headers()['content-length'])])
    })
    const itemUrl = i => '/index.php/apps/library/items/' + i + '/cover'
    const api = async (i, body) => page.evaluate(async ({
        url,
        body
    }) => {
        const r = await fetch(url + '/browser', {
            method: 'POST',
            headers: {
                requesttoken: document.head.dataset.requesttoken,
                'Content-Type': 'application/json'
            },
            body: JSON.stringify(body)
        })
        return [r.status, await r.json()]
    }, {
        url: itemUrl(i),
        body
    })
    const mode = process.env.LIBRARY_PDF_TEST_MODE
    if (mode === 'large') {
        const pages = []
        page.on('response', r => {
            if (r.url().includes('/cover/browser') && r.headers()['content-type']?.includes('octet-stream')) {
                pages.push(Number(r.headers()['content-length']))
            }
        })
        await page.goto('/apps/library/?details=' + id('Large'))
        await page.waitForFunction(() => [...document.images].some(img => img.src.includes('derived=') && img.naturalWidth))
        assert.ok(pages.length === 1 && pages[0] > 0 && pages[0] <= 4096)
        assert.equal(ranges.length, 0)
        await page.reload()
        await page.waitForFunction(() => [...document.images].some(img => img.src.includes('/cover?') && img.naturalWidth))
        assert.equal(ranges.length, 0)
        assert.equal(pages.length, 1)
        console.log('PASS 2 GiB PDF, extracted bytes', pages[0], 'and zero warm source requests')
        return
    }
    if (mode === 'mount-disabled' || mode === 'browser-disabled') {
        await page.goto('/apps/library/?q=Portable%20Red')
        const result = await api(id('Red'), {})
        assert.equal(result[0], mode === 'mount-disabled' ? 404 : 403)
        const thumbnail = await page.request.get(itemUrl(id('Red')))
        assert.equal(thumbnail.headers()['x-library-cover-status'], 'placeholder')
        assert.equal(ranges.length, 0)
        console.log('PASS private cached cover respects policy', mode)
        return
    }
    if (mode === 'server') {
        await page.goto('/settings/admin/library')
        const form = page.locator('[data-library-pdf-test]')
        await form.getByRole('spinbutton').fill(String(id('Red')))
        await form.getByRole('button').click()
        await form.locator('output').filter({hasText:'The server rendered a PDF cover.'}).waitFor()
        const thumbnail = await page.request.get(itemUrl(id('Red')))
        assert.equal(thumbnail.headers()['x-library-thumbnail-cache'], 'hit')
        assert.equal(ranges.length, 0)
        console.log('PASS admin server test and cache hit with no browser PDF reads')
        return
    }
    await page.goto('/apps/library/?q=Portable%20Red')
    const derived = page.locator('img[src*="/cover"][src*="derived="]').first()
    await derived.waitFor()
    await page.waitForFunction(() => [...document.images].some(i => i.src.includes('derived=') && i.naturalWidth))
    const rgb = await derived.evaluate(img => {
        const canvas = document.createElement('canvas')
        canvas.width = canvas.height = 1
        const ctx = canvas.getContext('2d');
        ctx.drawImage(img, 0, 0, 1, 1);
        return [...ctx.getImageData(0, 0, 1, 1).data]
    })
    assert.ok(rgb[0] > 220 && rgb[2] < 30, 'red first page')
    assert.ok(ranges.length && ranges.every(([status, len]) => status === 206 && len <= 524288))
    const redReads = ranges.length
    await page.reload()
    await page.waitForFunction(() => [...document.images].some(i => i.src.includes('/cover?') && i.naturalWidth))
    assert.equal(ranges.length, redReads, 'warm card requests zero PDF ranges')
    assert.equal((await api(id('Red'), {}))[1].reason, 'browser-pdf-first-page')
    console.log('PASS cold browser cover, colour, bounded 206 reads and warm-cache reuse')
    const offscreen = id('Offscreen')
    const offscreenCover = itemUrl(offscreen) + '?portable=1'
    const missed = page.waitForResponse(r => r.url().endsWith(offscreenCover) && r.status() === 422)
    const probe = page.locator('#offscreen-probe')
    await page.evaluate(src => {
        const img = document.createElement('img')
        img.id = 'offscreen-probe'
        img.style.cssText = 'position:fixed;top:200vh;left:2px;width:40px;height:60px'
        document.body.append(img)
        img.src = src
    }, offscreenCover)
    await missed
    await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))))
    assert.equal(ranges.length, redReads, 'offscreen cover opens no PDF range')
    let unblock
    const gate = new Promise(resolve => {
        unblock = resolve
    })
    const delayed = '**/items/' + offscreen + '/fixed/bytes*'
    await page.route(delayed, async route => {
        await gate;
        await route.continue().catch(() => {})
    })
    const started = page.waitForRequest(r => r.url().includes('/items/' + offscreen + '/fixed/bytes'))
    await probe.evaluate(img => {
        img.style.top = '12px'
    })
    const pending = await started
    const cancelled = page.waitForEvent('requestfailed', {
        predicate: r => r === pending
    })
    await probe.evaluate(img => {
        img.style.top = '200vh'
    })
    await cancelled
    unblock()
    await page.unroute(delayed)
    assert.equal((await api(offscreen, {}))[1].ready, undefined, 'cancelled cover was never stored')
    await probe.evaluate(img => {
        img.style.top = '12px'
    })
    await page.waitForFunction(() => document.querySelector('#offscreen-probe')?.src.includes('derived='))
    assert.equal((await api(offscreen, {}))[1].reason, 'browser-pdf-first-page')
    console.log('PASS offscreen skip, in-flight cancellation and retry on return')
    for (const [fixture, reason] of [
            ['Locked', 'password'],
            ['Budget', 'transfer limit'],
            ['Damaged', 'could not render']
        ]) {
        const before = ranges.length
        await page.goto('/apps/library/?details=' + id(fixture))
        await page.locator('[data-pdf-cover-reason]').filter({
            hasText: reason
        }).waitFor({
            timeout: 30000
        })
        assert.ok(ranges.slice(before).reduce((n, [, bytes]) => n + bytes, 0) <= 8 * 1024 * 1024)
        console.log('PASS details reason and transfer ceiling', fixture)
    }
    await page.goto('/settings/admin/library')
    const form = page.locator('[data-library-pdf-test]')
    await form.getByRole('spinbutton').fill(String(id('Stale')))
    await form.getByRole('button').click()
    await form.locator('output').filter({
        hasText: 'PDF cover is ready'
    }).waitFor()
    assert.equal((await api(id('Stale'), {}))[1].reason, 'browser-pdf-first-page')
    const invalid = await api(id('Red'), {
        image: 'aW52YWxpZA==',
        revision: 'bogus'
    })
    assert.equal(invalid[0], 422)
    const binary = await page.evaluate(async url => {
        const b = await (await fetch(url)).blob()
        return new Promise(resolve => {
            const r = new FileReader();
            r.onload = () => resolve(r.result.split(',')[1]);
            r.readAsDataURL(b)
        })
    }, itemUrl(id('Red')))
    assert.equal((await api(id('Red'), {
        image: binary,
        revision: 'old'
    }))[0], 409)
    assert.equal((await api(999999, {}))[0], 404)
    assert.deepEqual(errors, [])
    console.log('PASS admin test, invalid image, stale edition and inaccessible book')
}

const browser = await chromium.launch()
try {
    await verify(browser)
} finally {
    await browser.close()
}
