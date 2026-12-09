import { generateUrl } from '@nextcloud/router'

// The reader resolves this file ID with its own signed-in Nextcloud account.
export function rustreaderLink(item, fileId, origin) {
  const id = String(fileId ?? '')
  if ((typeof fileId === 'number' && !Number.isSafeInteger(fileId))
      || !/^[1-9]\d*$/.test(id) || item?.scanStatus === 'missing'
      || !['epub', 'pdf', 'cbz', 'cbr'].includes(item?.extension?.toLowerCase())) return ''
  const url = new URL(generateUrl('/f/{id}', { id }), origin)
  if (url.protocol !== 'https:' || url.origin !== origin) return ''
  return 'rustreader://' + url.host + url.pathname
}
