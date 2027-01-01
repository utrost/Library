import { readFileSync } from 'node:fs'

const controller = readFileSync(new URL('../lib/Service/FrontendAssets.php', import.meta.url), 'utf8')

function wiredAsset(constant) {
  const match = controller.match(new RegExp(`${constant}\\s*=\\s*'([^']+)'`))
  if (!match) throw new Error(`Could not read ${constant} from FrontendAssets.php`)
  return match[1]
}

export function releaseFrontendFiles(_version) {
  const scriptAsset = wiredAsset('VUE_SCRIPT_ASSET')
  const styleAsset = wiredAsset('VUE_STYLE_ASSET')
  return [
    'css/style.css',
    'css/settings-workspace.css',
    'css/fixed-page-v2.css',
    'css/reader-parity-v2.css',
    'js/fixed-page-v2.js',
    'css/library-reader-v4.css',
    'js/library-reader-v5.js',
    'js/library-reader-return-v1.js',
    'css/dashboard.css',
    'js/library-dashboard.js',
    'css/ui-contract.css',
    'css/shelf-sync.css',
    'css/shelf-progress-v1.css',
    'js/filing-conventions-v1.js',
    'js/shelf-sync-review-v2.js',
    `css/${styleAsset}.css`,
    'js/library-help.js',
    'js/pdf-covers-v1.js',
    `js/${scriptAsset}.mjs`,
    'js/library-shell.js',
    'js/scan-progress-worker.js',
    'js/settings-operations.js',
    'js/background-jobs.js',
    'js/provider-settings.js',
    'js/reading-apps.js',
    'js/reading-app-check-v1.js',
    'js/settings-folder-picker-dialog.js',
    'js/settings-workspace.js',
  ]
}
