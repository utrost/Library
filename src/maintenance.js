import { createApp, h, ref } from 'vue'
import MetadataValuePicker from './components/MetadataValuePicker.vue'
import PublisherMergePicker from './components/PublisherMergePicker.vue'
import CurationArchives from './components/CurationArchives.vue'
import ReadingCheckpoints from './components/ReadingCheckpoints.vue'
import { enhanceShelfEligibility } from './shelf-eligibility.js'
import ShareRecipientPicker from './components/ShareRecipientPicker.vue'

/** Enhance server-rendered review forms without changing their POST/CSRF contract. */
export function mountMaintenance() {
  const directoryForm = document.querySelector('[data-library-directory-search]')
  directoryForm?.elements.sort.addEventListener('change', () => directoryForm.requestSubmit())
  const picker = document.querySelector('[data-library-publisher-picker]')
  if (picker) {
    const form = picker.closest('form')
    const { sources, target } = form.elements
    const review = form.querySelector('[type="submit"]')
    const shortcuts = document.querySelectorAll('[data-library-publisher-source]')
    const selection = createApp(PublisherMergePicker, {
      url: picker.dataset.url, initialSources: sources.value, initialTarget: target.value,
      onSelection(names, keep) {
        sources.value = names.join('\n')
        target.value = keep
        review.disabled = !names.length || !keep || names.includes(keep)
        for (const link of shortcuts) {
          const name = link.dataset.libraryPublisherSource
          link.setAttribute('aria-disabled', String(name === keep || (names.length >= 7 && !names.includes(name))))
        }
      },
    }).mount(picker)
    sources.required = target.required = false
    form.querySelector('[data-library-publisher-fallback]').hidden = true
    for (const link of shortcuts) {
      link.addEventListener('click', event => {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) return
        event.preventDefault()
        if (link.getAttribute('aria-disabled') === 'true') return
        selection.addSource({ label: link.dataset.libraryPublisherSource })
        form.querySelector('[role="combobox"], [type="submit"]').focus()
      })
    }
    picker.hidden = false
  }
  const archives = document.querySelector('[data-library-curation-archives]')
  const importExport = archives?.closest('details')
  if (importExport) {
    const openArchives = () => {
      if (!importExport.open) return
      importExport.removeEventListener('toggle', openArchives)
      createApp(CurationArchives, { requestToken: archives.dataset.requestToken }).mount(archives)
    }
    importExport.addEventListener('toggle', openArchives)
    openArchives()
  }

  for (const mount of document.querySelectorAll('[data-library-reading-activity]')) {
    createApp(ReadingCheckpoints, {
      state: JSON.parse(mount.dataset.libraryReadingActivity),
      baseUrl: mount.dataset.itemBase,
      requestToken: mount.dataset.requestToken,
    }).mount(mount)
  }
  const toggle = document.querySelector('[data-library-navigation-open]')
  const menu = document.querySelector('#library-maintenance-menu')
  if (toggle && menu) {
    document.querySelector('.library-maintenance-navigation-mobile').hidden = true
    toggle.hidden = false
    toggle.addEventListener('click', () => { menu.showModal(); toggle.setAttribute('aria-expanded', 'true') })
    menu.querySelector('[data-library-navigation-close]').addEventListener('click', () => menu.close())
    menu.addEventListener('click', event => {
      const rect = menu.getBoundingClientRect()
      if (event.target === menu && (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom)) menu.close()
    })
    menu.addEventListener('keydown', event => {
      if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); menu.close() }
    })
    menu.addEventListener('close', () => { toggle.setAttribute('aria-expanded', 'false'); toggle.focus() })
    const desktop = window.matchMedia('(min-width: 1025px)')
    desktop.addEventListener('change', () => { if (desktop.matches && menu.open) menu.close() })
  }
  for (const [index, mount] of [...document.querySelectorAll('[data-library-language-picker]')].entries()) {
    const form = mount.closest('form')
    const field = form.querySelector('[name="codes"]')
    const apply = form.querySelector('[name="action"][value="map"]')
    const app = createApp({
      setup() {
        const value = ref(field.value.replaceAll(';', '\n'))
        return () => h(MetadataValuePicker, {
          kind: 'language', modelValue: value.value,
          'onUpdate:modelValue': next => {
            value.value = next
            field.value = next.split('\n').filter(Boolean).join(';')
            apply.disabled = !field.value
          },
        })
      },
    })
    app.config.idPrefix = `library-review-language-${index}`
    app.mount(mount)
    field.required = false
    field.type = 'hidden'
    field.closest('label').hidden = true
    mount.hidden = false
    apply.disabled = !field.value
  }
  for (const mount of document.querySelectorAll('[data-library-multi-picker]')) {
    const form = mount.closest('form')
    const recipientField = form.elements.people
    createApp(ShareRecipientPicker, { url: mount.dataset.url, form, recipientField, multiple: true }).mount(mount)
    recipientField.required = false
    recipientField.closest('label').hidden = true
    mount.hidden = false
  }
  for (const mount of document.querySelectorAll('[data-library-share-recipient-picker]')) {
    const form = mount.closest('form')
    const recipientField = form?.querySelector('input[name="recipient"]')
    const rootSelect = form?.querySelector('select[name="rootId"]')
    if (!form || !recipientField || !rootSelect) continue
    const app = createApp(ShareRecipientPicker, {
      url: mount.dataset.url, form, recipientField, rootSelect,
    })
    app.config.idPrefix = 'library-share-recipient'
    app.mount(mount)
    recipientField.value = ''
    recipientField.required = false
    recipientField.type = 'hidden'
    recipientField.closest('label').hidden = true
    mount.hidden = false
    enhanceShelfEligibility(form, rootSelect, recipientField, mount.dataset)
  }
  for (const form of document.querySelectorAll('form.library-shared-form')) {
    const mode = form.querySelector('[data-library-share-mode]')
    const list = form.querySelector('[data-library-share-list]')
    const label = form.querySelector('[data-library-share-list-label]')
    const help = form.querySelector('[data-library-share-list-help]')
    if (!mode || !list || !label || !help) continue
    const update = () => {
      const selected = mode.value === 'library_only'
      label.hidden = !selected
      help.hidden = !selected
      list.required = selected
    }
    mode.addEventListener('change', update)
    update()
  }
}
