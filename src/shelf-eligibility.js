import { t } from '@nextcloud/l10n'

export function enhanceShelfEligibility(form, shelves, recipient, dataset) {
  const panel = form.querySelector('[data-library-share-eligibility]')
  const status = panel.querySelector('[role="status"]')
  const reasons = panel.querySelector('ul')
  const retry = panel.querySelector('button')
  const submit = form.querySelector('button[type="submit"]')
  const mode = form.elements.filesMode
  const options = [...shelves.options]
  const messages = JSON.parse(dataset.messages)
  let controller
  let preferred = shelves.value

  async function check() {
    controller?.abort()
    const signal = (controller = new AbortController()).signal
    const reuse = mode.value === 'reuse'
    panel.hidden = !reuse
    reasons.replaceChildren()
    for (const option of options) option.disabled = reuse
    shelves.disabled = reuse
    submit.disabled = reuse
    retry.hidden = !recipient.value
    if (!reuse) {
      shelves.value = preferred || options[0]?.value || ''
      return
    }
    shelves.selectedIndex = -1
    if (!recipient.value) {
      status.textContent = t('library', 'Choose a Nextcloud user to check which shelves can be shared.')
      return
    }
    status.textContent = t('library', 'Checking Files access…')
    try {
      const url = new URL(dataset.eligibilityUrl, window.location.href)
      url.searchParams.set('recipient', recipient.value)
      const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', signal })
      if (!response.ok) throw new Error()
      const { shelves: eligibility } = await response.json()
      if (signal.aborted) return
      for (const option of options) {
        const reason = eligibility[option.value]
        option.disabled = reason !== 'eligible'
        if (!option.disabled) continue
        const row = document.createElement('li')
        const name = document.createElement('bdi')
        name.textContent = option.textContent
        row.append(name, ' · ', messages[reason] || messages.invalid_root)
        reasons.append(row)
      }
      const available = options.filter(option => !option.disabled)
      shelves.disabled = !available.length
      shelves.value = available.find(option => option.value === preferred)?.value || available[0]?.value || ''
      submit.disabled = !shelves.value
      status.textContent = available.length ? '' : t('library', 'This user has no eligible shelves yet.')
    } catch (error) {
      if (!signal.aborted) status.textContent = t('library', 'Could not check Files access. Try again.')
    }
  }

  shelves.addEventListener('change', () => { if (shelves.value) preferred = shelves.value })
  mode.addEventListener('change', check)
  recipient.addEventListener('change', check)
  retry.addEventListener('click', check)
  void check()
}
