(() => {
    const start = () => {
        const root = document.getElementById('fixed-reader')
        if (!root) return
        const config = JSON.parse(root.dataset.config)
        import(config.module).then(module => module.start(config)).catch(() => {
            document.getElementById('feedback').textContent = t('library', 'The reader could not start.')
        })
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, {once:true})
    else start()
})()
