(() => {
  'use strict';

  const web = window.AqerWeb;
  const auth = window.AqerAuth;
  const definitions = new Map();
  const scopes = new WeakMap();
  const views = {};
  const ui = () => window.aqUI;
  const esc = value => ui().esc(value);
  const id = value => /^[1-9]\d{0,11}$/.test(String(value ?? '')) ? String(value) : '';
  const request = async (path, options) => {
    const response = await auth.request(path, options);
    return response && Object.hasOwn(response, 'data') ? response.data : response;
  };
  const list = (data, keys = []) => {
    if (Array.isArray(data)) return data;
    for (const key of keys) if (Array.isArray(data?.[key])) return data[key];
    return [];
  };
  const text = (...values) => values.find(value => ['number','string','boolean'].includes(typeof value)
    && String(value).trim()) ?? '';
  const label = (key, value) => `<div><dt>${esc(key)}</dt><dd>${esc(value ?? '—')}</dd></div>`;
  const details = (fields = []) => `<dl class="platform-facts">${fields.map(([key, value]) => label(key, value)).join('')}</dl>`;
  const surface = (title, content) => `<section class="web-surface platform-surface"><h2>${esc(title)}</h2>${content}</section>`;
  const links = (...items) => `<div class="web-actions platform-links">${items.map(([target, title, style]) =>
    /^(platform|live-property)\//.test(target) ? documentLink(target, title, style || 'secondary') : web.anchor(target, title, style || 'secondary')).join('')}</div>`;
  const button = (operation, title, style = 'secondary') => `<button type="button" class="${style}" data-web-action="platform:${esc(operation)}">${esc(title)}</button>`;
  const form = (operation, fields, title, intro = '') => `<form class="form-stack platform-form" method="post" data-web-form="platform:${esc(operation)}">
    ${intro ? `<p class="web-meta">${esc(intro)}</p>` : ''}${fields}<button type="submit" class="primary">${esc(title)}</button></form>`;
  const field = (title, name, { type = 'text', value = '', required = false, autocomplete = 'off', max = 190, inputmode = '' } = {}) =>
    `<label>${esc(title)}<input type="${type}" name="${name}" maxlength="${max}" autocomplete="${autocomplete}" value="${esc(value)}"${inputmode ? ` inputmode="${inputmode}"` : ''}${required ? ' required' : ''}></label>`;
  const paragraph = (title, name, max = 2000, value = '') => `<label>${esc(title)}<textarea name="${name}" maxlength="${max}" rows="4" required>${esc(value)}</textarea></label>`;
  const documentLink = (route, title, style = 'web-link') =>
    `<a class="${style}" href="#${esc(route)}" data-web-detail="${esc(route)}">${esc(title)}</a>`;
  const row = (title, subtitle, route = '') => route
    ? `<a class="web-row" href="#${esc(route)}" data-web-detail="${esc(route)}"><span><strong>${esc(title)}</strong><small>${esc(subtitle)}</small></span></a>`
    : `<div class="web-row"><span><strong>${esc(title)}</strong><small>${esc(subtitle)}</small></span></div>`;
  const rows = markup => markup.length ? `<div class="web-rows">${markup.join('')}</div>` : web.notice('لا توجد نتائج للعرض.');
  const codeInput = () => field('رمز التحقق', 'code', { required: true, max: 6, autocomplete: 'one-time-code', inputmode: 'numeric' });
  const digits = value => String(value ?? '').trim().replace(/[٠-٩۰-۹]/g, char => String(char.charCodeAt() - (char.charCodeAt() < 1776 ? 1632 : 1776)));
  const plain = (form, key) => String(form.get(key) ?? '').trim();
  const valueError = message => Object.assign(new Error(message), { inputMessage: message });

  function register(key, definition) {
    definitions.set(key, definition);
    if (!definition.detail) views[key] = definition.title;
  }

  function resolve(route) {
    if (definitions.has(route) && !definitions.get(route).detail) return { spec: definitions.get(route), route, key: route, id: '' };
    const match = /^platform\/([a-z-]+)\/([a-zA-Z0-9-]+)$/.exec(route);
    const spec = match && definitions.get(match[1]);
    if (!spec?.detail || !(spec.keyPattern || /^[1-9]\d{0,11}$/).test(match[2])) return null;
    return { spec, route, key: match[1], id: match[2] };
  }

  function needsLogin(context) {
    return context.spec.authorized !== false && !auth.signedIn();
  }

  function loginPrompt() {
    return surface('سجّل الدخول للمتابعة', '<p>تُعرض بيانات الحساب بعد تسجيل الدخول.</p>'
      + links(['login', 'تسجيل الدخول', 'primary'], ['register', 'إنشاء حساب']));
  }

  function getPage(context) {
    if (needsLogin(context)) return web.page(loginPrompt());
    if (context.spec.allowed && !context.spec.allowed()) return web.page(surface('صلاحيات الإدارة', web.notice('حسابك لا يملك صلاحية الوصول إلى هذه الصفحة.')));
    const content = `<div class="platform-page" data-platform-page="${esc(context.route)}">
      <p data-platform-status role="status" aria-live="polite"></p>
      <div data-platform-body aria-busy="true">${web.notice('جارٍ تحميل الصفحة…')}</div>
    </div>`;
    return context.spec.admin ? window.AqerAdmin.chrome(context,content) : web.page(content);
  }

  function render(view) {
    const context = resolve(view);
    return context ? getPage(context) : null;
  }

  function detail(route) {
    const context = resolve(route);
    return context ? [context.spec.title, getPage(context)] : null;
  }

  function errorMessage(error) {
    if (error.inputMessage) return error.inputMessage;
    const restriction = window.AqerApi?.restrictionMessage?.(error);
    if (restriction) return restriction;
    if (error.status === 419) return 'أعد التحقق من جلسة المتصفح ثم راجع المدخلات قبل إعادة الإجراء.';
    if (error.status === 401) return 'سجّل الدخول من جديد للمتابعة.';
    if (error.status === 403) return 'هذه البيانات أو الإجراءات غير متاحة لصلاحية حسابك.';
    if (error.status === 404 || error.status === 410) return 'هذه الخدمة أو السجل غير متاح في خادم الاختبار.';
    if (error.status === 409) return 'تغيّرت حالة السجل. حدّث الصفحة ثم راجع الحالة قبل التكرار.';
    if (error.status === 422 || error.status === 400) return window.AqerApi.validationText(error) || 'لم تُقبل البيانات. راجع القيم وشروط الخدمة الظاهرة في الصفحة.';
    if (error.status === 429) return window.AqerApi.retryMessage(error);
    return 'تعذّر الاتصال بخادم الاختبار. تحقق من الاتصال وحاول مرة أخرى.';
  }

  function confirmRemoval(ctx, {title, description, label, perform, complete}) {
    let waiting = false;
    const dismiss = () => { if (!waiting) ui().dismissPanel(); };
    ui().open(title,`<div class="form-stack" data-confirm-removal>
      <p>${esc(description)}</p><p class="web-status" role="status" aria-live="polite"></p>
      <div class="web-actions"><button type="button" class="primary destructive" data-confirm-yes>${esc(label)}</button>
      <button type="button" class="secondary" data-confirm-no>إلغاء</button></div></div>`,{onBack:dismiss});
    const content = document.querySelector('[data-confirm-removal]');
    const cancel = content.querySelector('[data-confirm-no]');
    const confirm = content.querySelector('[data-confirm-yes]');
    const status = content.querySelector('[role=status]');
    cancel.focus();
    cancel.addEventListener('click',dismiss);
    confirm.addEventListener('click',async ()=>{
      if (waiting || !ctx.active()) return;
      confirm.disabled = cancel.disabled = waiting = true;
      status.textContent = 'جارٍ تنفيذ الطلب…';
      try {
        await perform();
        const current=ctx.active();
        if (current) ui().dismissPanel(false);
        complete(current);
      } catch (error) {
        if (ctx.active()) status.textContent = errorMessage(error);
      } finally {
        confirm.disabled = cancel.disabled = waiting = false;
      }
    });
  }

  function addContext(root, context) {
    if (!scopes.has(root)) scopes.set(root, auth.scope?.());
    const scope = scopes.get(root);
    const active = () => root.isConnected && !root.closest('[hidden]')
      && (context.spec.authorized === false || scope === auth.scope?.());
    return {
      ...context, root, scope,
      api: (path, options = {}) => request(path, { authorized: context.spec.authorized !== false, ...options, scope }),
      raw: (path,options = {}) => auth.request(path,{authorized:context.spec.authorized !== false,...options,scope}),
      status: message => {
        const output = root.querySelector('[data-platform-status]');
        if (output && active()) output.textContent = message;
      },
      active,
    };
  }

  async function load(root, context) {
    const slot = root.querySelector('[data-platform-body]');
    const page = addContext(root, context);
    slot.setAttribute('aria-busy', 'true');
    try {
      await auth.ready?.();
      if (!page.active()) return;
      const markup = await context.spec.show(page);
      if (page.active()) {
        slot.innerHTML = markup;
        await context.spec.after?.(page,slot);
      }
    } catch (error) {
      if (!page.active()) return;
      slot.innerHTML = error.status === 401 ? loginPrompt()
        : surface('تعذّر فتح الصفحة', web.notice(errorMessage(error)) + '<div class="web-actions">' + button('reload', 'أعد المحاولة') + '</div>');
    } finally {
      slot.removeAttribute('aria-busy');
    }
  }

  function mount() {
    const root = document.querySelector('#other-view [data-platform-page]');
    const context = root && resolve(root.dataset.platformPage);
    if (context && !root.closest('[hidden]') && !root.dataset.mounted) {
      root.dataset.mounted = 'true';
      void load(root, context);
    }
  }

  async function invoke(trigger, operation, fields) {
    const root = trigger.closest('[data-platform-page]');
    const context = root && resolve(root.dataset.platformPage);
    if (!context || root.dataset.busy) return;
    const page = addContext(root, context);
    root.dataset.busy = 'true';
    const controls = [...root.querySelectorAll('button:not([disabled])')];
    controls.forEach(control => { control.disabled = true; });
    page.status('');
    try {
      const handler = context.spec[fields ? 'submit' : 'action'];
      const result = operation === 'reload' ? { reload: true } : await handler?.(page, operation, fields);
      if (!page.active() || !result) return;
      if (result.route) {
        ui().openWebRoute(result.route);
        return;
      }
      if (result.reload) await load(root, context);
      if (result.message) page.status(result.message);
    } catch (error) {
      if (error.status === 401 && page.active()) root.querySelector('[data-platform-body]').innerHTML = loginPrompt();
      page.status(errorMessage(error));
      if (page.active() && error.code === 'WEB_SESSION_CSRF_INVALID') {
        const output = root.querySelector('[data-platform-status]');
        output?.insertAdjacentHTML('beforeend',' <button type="button" class="secondary" data-web-action="auth-revalidate">أعد التحقق من الجلسة</button>');
      }
    } finally {
      controls.forEach(control => { control.disabled = false; });
      delete root.dataset.busy;
    }
  }

  function submit(action, input) {
    if (!action.startsWith('platform:')) return false;
    void invoke(input, action.slice(9), new FormData(input));
    return 'handled';
  }

  function action(action, trigger) {
    if (!action.startsWith('platform:')) return false;
    void invoke(trigger, action.slice(9));
    return 'handled';
  }

  window.AqerPlatform = { views, register, render, detail, mount, submit, action, parent: route => resolve(route)?.spec.parent,
    isAdmin: route => Boolean(resolve(route)?.spec.admin && auth.signedIn() && resolve(route)?.spec.allowed?.()),
    id, text, esc, surface, links, button, form, field, paragraph, codeInput, digits, plain, label, details,
    row, rows, list, documentLink, request, valueError, errorMessage, confirmRemoval };
  auth.onChange?.(() => {
    for (const root of document.querySelectorAll('[data-platform-page]')) {
      const context = resolve(root.dataset.platformPage);
      if (context && context.spec.authorized !== false) {
        // Remove old account fields, private media and files immediately. A new
        // account must obtain a fresh page, not reuse an old form's authority.
        root.innerHTML = loginPrompt();
      }
    }
  });
})();
