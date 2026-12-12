/* Library's native Dashboard widget. No external requests or shared private metadata. */
(function () {
  'use strict';
  function register() {
    if (!window.OCA?.Dashboard) return;
    OCA.Dashboard.register('library', function (element) {
      const status = document.createElement('p');
      status.setAttribute('role', 'status');
      const list = document.createElement('ul');
      list.className = 'library-dashboard-books';
      const reload = document.createElement('button');
      reload.type = 'button';
      reload.textContent = t('library', 'Refresh');
      const home = document.createElement('a');
      home.href = OC.generateUrl('/apps/library/?home=1');
      home.textContent = t('library', 'Open Library');
      const actions = document.createElement('div');
      actions.className = 'library-dashboard-actions';
      actions.append(reload, home);
      element.replaceChildren(status, list, actions);

      const libraryPath = OC.generateUrl('/apps/library').replace(/\/$/, '');
      function libraryUrl(value) {
        if (typeof value !== 'string' || !value) return null;
        try {
          const url = new URL(value, window.location.href);
          return url.origin === window.location.origin &&
            (url.pathname === libraryPath || url.pathname.startsWith(libraryPath + '/')) ? url : null;
        } catch { return null; }
      }

      function render(rows) {
        const previous = list.contains(document.activeElement) ? document.activeElement.href : null;
        const fragment = document.createDocumentFragment();
        let restore = null;
        for (const row of rows.slice(0, 12)) {
          const target = libraryUrl(row?.link);
          if (!target || typeof row.title !== 'string' || !row.title.trim()) continue;
          const item = document.createElement('li');
          const link = document.createElement('a');
          const title = document.createElement('span');
          const subtitle = document.createElement('small');
          const imageFrame = document.createElement('span');
          imageFrame.className = 'library-dashboard-cover';
          imageFrame.setAttribute('aria-hidden', 'true');
          link.href = target.href;
          title.textContent = row.title;
          subtitle.textContent = typeof row.subtitle === 'string' ? row.subtitle : '';
          const cover = libraryUrl(row.iconUrl);
          if (cover) {
            const image = document.createElement('img');
            image.src = cover.href;
            image.alt = '';
            image.loading = 'lazy';
            image.addEventListener('error', () => image.remove(), {once: true});
            imageFrame.append(image);
          }
          link.append(imageFrame, title, subtitle);
          item.append(link);
          fragment.append(item);
          if (previous === link.href) restore = link;
        }
        list.replaceChildren(fragment);
        if (previous) (restore ?? reload).focus();
      }

      let busy = false;
      async function load() {
        if (busy || !element.isConnected) return;
        busy = true;
        reload.setAttribute('aria-disabled', 'true');
        list.setAttribute('aria-busy', 'true');
        status.textContent = t('library', 'Loading…');
        try {
          const response = await fetch(OC.getRootPath() + '/ocs/v2.php/apps/dashboard/api/v1/widget-items?format=json&widgets[]=library&limit=7', {
            credentials: 'same-origin', cache: 'no-store', signal: AbortSignal.timeout(10000), headers: {'OCS-APIRequest': 'true', Accept: 'application/json'},
          });
          if (response.status === 401 || response.status === 403) render([]);
          if (!response.ok) throw new Error('unavailable');
          const rows = (await response.json()).ocs?.data?.library;
          if (!Array.isArray(rows)) throw new Error('unavailable');
          if (!element.isConnected) return;
          render(rows);
          status.textContent = list.children.length ? '' : t('library', 'No books in this section yet.');
        } catch {
          if (element.isConnected) status.textContent = t('library', 'Could not load books. Use Refresh to try again.');
        } finally {
          busy = false;
          reload.removeAttribute('aria-disabled');
          list.removeAttribute('aria-busy');
        }
      }
      reload.addEventListener('click', load);
      load();
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', register, {once: true}); else register();
})();
