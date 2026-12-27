(() => {
  'use strict';

  const writes = {
    POST: /^\/(?:properties(?:\/\d+(?:\/submit|\/comments|\/conversation)?)?|brokers\/\d+\/conversation|messages\/threads\/\d+\/messages|broker\/profile\/photo|listing-editor-drafts\/[^/]+\/(?:images\/[^/]+|uploads\/[^/]+(?:\/(?:offset|complete))?))$/,
    PUT: /^\/(?:listing-editor-drafts\/[^/]+|advertisers\/\d+\/rating)$/,
    PATCH: /^\/(?:comments\/\d+|broker\/profile)$/,
  };
  let checkedScope, checkedAt = 0, active;

  async function beforeWrite(path, method, scope, read) {
    if (!writes[method]?.test(path.split('?')[0])) return;
    if (checkedScope === scope && Date.now() - checkedAt < 45000) return;
    let state;
    try {
      state = (await read())?.data;
    } catch (error) {
      if (error.status !== 404) throw error;
    }
    if (state?.accepted === false) {
      throw Object.assign(new Error('UGC policy acceptance required'),
        { status:428, code:'ugc_policy_acceptance_required', policy:state.policy });
    }
    checkedScope = scope;
    checkedAt = Date.now();
  }

  function https(value) {
    if (typeof value !== 'string') return null;
    try {
      const url = new URL(value);
      return url.protocol === 'https:' && !url.username && !url.password ? url.href : null;
    } catch { return null; }
  }

  function element(tag, text, className) {
    const node = document.createElement(tag);
    node.textContent = text;
    if (className) node.className = className;
    return node;
  }

  function link(title, href) {
    const node = element('a',title,'secondary');
    node.href = href;
    node.target = '_blank';
    node.rel = 'noopener noreferrer';
    return node;
  }

  function invalidate(scope) {
    if (checkedScope === scope) checkedAt = 0;
  }

  function canPrompt(policy) {
    return Boolean(https(policy?.terms_url) && https(policy?.rules_url)
      && /^[a-f0-9]{64}$/.test(policy?.id ?? '')
      && /^[a-zA-Z0-9][a-zA-Z0-9._-]{0,79}$/.test(policy?.version ?? ''));
  }

  function prompt(policy, scope, onAccepted) {
    invalidate(scope);
    if (window.AqerAuth.scope() !== scope || !canPrompt(policy)) return;
    const terms = https(policy?.terms_url), rules = https(policy?.rules_url);
    if (active?.id === policy.id) return;
    active?.dialog.close();

    const dialog = element('dialog','','web-ugc-policy-dialog');
    dialog.setAttribute('aria-labelledby','web-ugc-policy-title');
    const heading = element('h2','شروط الاستخدام وقواعد النشر');
    heading.id = 'web-ugc-policy-title';
    const links = element('div','','web-actions');
    links.append(link('شروط الاستخدام',terms),link('قواعد النشر والمحادثات',rules));
    const status = element('p','');
    status.setAttribute('role','status');
    const actions = element('div','','web-actions');
    const later = element('button','ليس الآن','secondary');
    const accept = element('button','أوافق وأتابع','primary');
    actions.append(accept,later);
    dialog.append(heading,element('p','الإصدار '+policy.version),links,
      element('p','بالموافقة تؤكد أنك قرأت شروط الاستخدام وقواعد النشر والمحادثات وتوافق عليها.'),
      status,actions);
    active = { id:policy.id, dialog };

    const control = new AbortController();
    const unsubscribe = window.AqerAuth.onChange(() => dialog.close());
    dialog.addEventListener('close',() => {
      control.abort();
      unsubscribe();
      if (active?.dialog === dialog) active = null;
      dialog.remove();
    },{once:true});
    later.onclick = () => dialog.close();
    accept.onclick = async () => {
      if (accept.disabled || window.AqerAuth.scope() !== scope) return;
      accept.disabled = true;
      status.textContent = '';
      try {
        const result = await window.AqerAuth.request('/account/ugc-policy/accept', {
          authorized:true, scope, method:'POST', signal:control.signal,
          body:{policy_id:policy.id,accepted:true},
        });
        if (result?.data?.accepted !== true || result.data.policy?.id !== policy.id
          || result.data.policy?.version !== policy.version) throw new Error('Missing receipt');
        if (control.signal.aborted) return;
        checkedScope = scope;
        checkedAt = Date.now();
        if (onAccepted) {
          dialog.close();
          void onAccepted();
          return;
        }
        status.textContent = 'تم تسجيل الموافقة. أعد المحاولة لإرسال المحتوى.';
        accept.remove();
        later.textContent = 'إغلاق';
      } catch (error) {
        if (control.signal.aborted) return;
        status.textContent = window.AqerApi.moderationMessage(error) || 'تعذّر تسجيل الموافقة. حاول مجددًا.';
        accept.disabled = false;
      }
    };
    document.body.append(dialog);
    dialog.showModal();
  }

  window.AqerUgc = Object.freeze({ beforeWrite, prompt, invalidate, canPrompt });
})();
