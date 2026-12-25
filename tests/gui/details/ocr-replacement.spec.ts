import { expandBookMetadata } from '../fixtures/book-details'
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { login, requiredEnvironment } from '../fixtures/nextcloud'

for (const suffix of ['', ' @mobile']) {
  test('replace eligible OCR returns in place after confirmation' + suffix, { tag: '@dedicated-fixture' }, async ({ page }) => {
    test.setTimeout(150_000)
    const container = requiredEnvironment('LIBRARY_LISTS_CONTAINER')
    expect(execFileSync('docker', ['inspect', '--format', '{{index .Config.Labels "library.disposable"}}', container], { encoding: 'utf8' }).trim()).toBe('personal-lists')
    const docker = (...args: string[]) => execFileSync('docker', ['exec', '-u', 'www-data', ...args], { encoding: 'utf8', timeout: 90_000 })
    docker('-e', 'LIBRARY_DISPOSABLE_FIXTURE=1', '-e', 'LIBRARY_OCR_REPLACE_BROWSER_FIXTURE=1', container, 'php', '/tmp/ocr_replace_integration.php', '/tmp/ocr-replace-pilot')
    const fixture = JSON.parse(docker(container, 'cat', '/tmp/ocr-replace-browser-fixture.json'))
    try {
      await login(page, fixture.user, fixture.password)
      await page.goto(`/apps/library/?details=${fixture.book}`)
      await expandBookMetadata(page)
      const workbench = page.locator('.library-ocr')
      await workbench.locator('summary').click()
      await workbench.getByRole('button', { name: /^Ready to replace ·/ }).first().click()
      const firstRow = workbench.locator('li').filter({ has: page.getByRole('button', { name: 'Compare returned PDF', exact: true }) }).first()
      await firstRow.getByRole('button', { name: 'Compare returned PDF', exact: true }).click()
      const replace = firstRow.getByRole('button', { name: 'Replace original', exact: true })
      await expect(replace).toHaveClass(/\bprimary\b/)
      await expect(firstRow.getByRole('button', { name: 'Keep searchable copy', exact: true })).not.toHaveClass(/\bprimary\b/)
      await replace.click()
      await page.getByRole('dialog').getByRole('button', { name: 'Replace original', exact: true }).click()
      await expect(workbench).toContainText('Replaced: 1')
      await expect(workbench.getByRole('button', { name: 'Replace original', exact: true })).toBeVisible()
      const batch = workbench.getByRole('button', { name: 'Replace 6 original PDFs', exact: true })
      await expect(batch).toHaveClass(/\bprimary\b/)
      await batch.click()
      await page.getByRole('dialog').getByRole('button', { name: 'Cancel', exact: true }).click()
      await expect(batch).toBeVisible()
      await batch.click()
      await page.getByRole('dialog').getByRole('button', { name: 'Replace 6 original PDFs', exact: true }).click()
      await expect(workbench).toContainText('Replacing originals: 6')
      docker(container, 'php', '-r', String.raw`define('OC_CONSOLE',true); require '/var/www/html/lib/base.php';
        $uid=$argv[1]; $server=\OCP\Server::class;
        $server::get(\OCP\IUserSession::class)->setUser($server::get(\OCP\IUserManager::class)->get($uid));
        $worker=$server::get(\OCA\Library\Service\OcrWorkflow::class); while($worker->advance()) {}`, fixture.user)
      await expect(workbench).toContainText('Replaced: 7')
      await expect(workbench).toContainText('Needs review: 1')
      await expect(workbench.getByRole('link', { name: 'Open searchable copy' })).toHaveCount(0)
    } finally {
      expect(fixture.user).toMatch(/^ocr-replace-[a-f0-9]{10}$/)
      docker(container, 'php', 'occ', 'user:delete', fixture.user)
    }
  })
}
