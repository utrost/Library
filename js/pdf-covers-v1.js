// Load gallery rendering tools only when a participating PDF has no server image.
(() => {
    const moduleUrl = new URL('../reader/cover-gallery.mjs', document.currentScript.src).href
    const load = () => import(moduleUrl).then(module => module.gallery)

    function missing(img) {
        if (img instanceof HTMLImageElement && img.src.includes('portable=1'))
            void load().then(gallery => gallery.register(img))
    }
    window.addEventListener('error', event => missing(event.target), true)

    function start() {
        for (const img of document.images)
            if (img.complete && !img.naturalWidth) missing(img)
        const form = document.querySelector('[data-library-pdf-test]')
        if (form) void load().then(gallery => gallery.test(form))
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, {
        once: true
    })
    else start()
})()
