(() => {
  'use strict';
  const auth = window.AqerAuth;
  const active = new Map();
  const uuid = '[a-fA-F0-9-]{36}';
  const privateRoute = new RegExp('^/(?:property-media/[1-9]\\d*|listing-editor-drafts/' + uuid + '/images/' + uuid + ')(?:\\?(?:variant=(?:thumb|card|preview|detail|gallery|zoom)(?:&v=[a-zA-Z0-9_-]{1,64})?|v=[a-zA-Z0-9_-]{1,64}))?$');
  function source(value) {
    const raw = typeof value === 'string' ? value : value?.variants?.card || value?.url || '';
    const url = window.AqerApi.mediaUrl(raw);
    if (!url) return null;
    const parsed = new URL(url), api = new URL(window.AqerApi.baseUrl);
    const path = parsed.pathname.slice(api.pathname.length) + parsed.search;
    if (parsed.origin === api.origin && parsed.pathname.startsWith(api.pathname + '/') && privateRoute.test(path)) return { path };
    // A foreign host never receives the account credential. Private API routes
    // must not be downgraded to anonymous <img> requests after a denial.
    if (/\/(?:property-media|listing-editor-drafts)\//.test(parsed.pathname)) return null;
    return { url };
  }
  function markup(value, label = 'صورة العقار') {
    const media = source(value), esc = window.aqUI.esc;
    if (!media) return '<span class="account-photo-empty">لا توجد صورة</span>';
    const transport = media.path ? '' : window.AqerApi.mediaAttributes(media.url);
    return `<img${transport} class="account-photo" alt="${esc(label)}" ${media.path ? `data-account-photo="${esc(media.path)}"` : `src="${esc(media.url)}"`} loading="lazy" decoding="async"${transport ? '' : ' referrerpolicy="no-referrer"'}>`;
  }
  function release(node, entry) {
    if (entry.url) URL.revokeObjectURL(entry.url);
    node.removeAttribute('src');
    node.removeAttribute('data-photo-loaded');
    active.delete(node);
  }
  function sweep() {
    for (const [node, entry] of active) if (!node.isConnected || entry.scope !== auth.scope()) release(node, entry);
  }
  async function mount(root, scope = auth.scope()) {
    sweep();
    const images = [...root.querySelectorAll('[data-account-photo]:not([data-photo-loaded])')];
    let next = 0;
    async function worker() {
      while (next < images.length) {
        const node = images[next++], path = node.dataset.accountPhoto;
        if (!privateRoute.test(path) || scope !== auth.scope() || !node.isConnected) continue;
        const entry = { scope, url: null };
        node.dataset.photoLoaded = 'pending';
        active.set(node, entry);
        try {
          const blob = await auth.file(path, { scope });
          if (!blob.type.startsWith('image/')) throw new Error('Expected image');
          if (active.get(node) !== entry || scope !== auth.scope() || !node.isConnected) continue;
          entry.url = URL.createObjectURL(blob);
          node.src = entry.url;
          node.dataset.photoLoaded = 'true';
        } catch (error) {
          if (active.get(node) !== entry || !node.isConnected) continue;
          node.alt = error.status === 401 ? 'سجّل الدخول لعرض الصورة' : error.status === 403 ? 'الصورة غير متاحة لصلاحيتك'
            : error.status === 404 || error.status === 410 ? 'الصورة لم تعد متاحة' : 'تعذّر تحميل الصورة؛ أعد المحاولة';
          release(node, entry);
        }
      }
    }
    await Promise.all(Array.from({ length: Math.min(4, images.length) }, worker));
  }
  auth.onChange(() => { for (const [node, entry] of active) release(node, entry); });
  if (typeof MutationObserver !== 'undefined') new MutationObserver(sweep).observe(document.documentElement, { childList: true, subtree: true });
  window.AqerPrivateMedia = { source, markup, mount, sweep };
})();
