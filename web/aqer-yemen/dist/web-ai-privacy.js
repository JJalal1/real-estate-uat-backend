(() => {
  'use strict';

  const isReceipt = value => typeof value === 'string' && /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(value);
  const isPurpose = value => typeof value === 'string' && /^[a-z_]{1,30}$/.test(value);
  const button = (label, action) => {
    const node = document.createElement('button');
    node.type = 'button';
    node.textContent = label;
    node.onclick = action;
    return node;
  };
  const element = (tag, label) => {
    const node = document.createElement(tag);
    node.textContent = label;
    return node;
  };
  let active;

  function dialog(title, scope) {
    if (!window.AqerAuth.signedIn() || scope !== window.AqerAuth.scope() || active?.open) return null;
    const node = element('dialog', '');
    node.className = 'web-ugc-policy-dialog';
    node.setAttribute('aria-label', title);
    const body = element('div', '');
    const status = element('p', '');
    status.setAttribute('role', 'status');
    const controller = new AbortController();
    const unsubscribe = window.AqerAuth.onChange(() => node.close());
    node.addEventListener('close', () => {
      controller.abort();
      unsubscribe();
      node.remove();
      if (active === node) active = null;
    }, {once:true});
    node.append(element('h2', title), body, status, button('إغلاق', () => node.close()));
    document.body.append(node);
    active = node;
    node.showModal();
    return {body, status, signal:controller.signal,
      current:() => node.isConnected && !controller.signal.aborted && scope === window.AqerAuth.scope()};
  }

  function showRequired(status, purpose, scope) {
    if (!isPurpose(purpose) || !window.AqerAuth.signedIn() || scope !== window.AqerAuth.scope()) return false;
    const prompt = element('span', 'يلزم اختيارك لإرسال هذه البيانات إلى Google Gemini. ');
    prompt.dataset.aiConsentPrompt = '';
    prompt.append(button('راجع الموافقة', () => {
      if (!prompt.isConnected) return;
      void openPreferences(scope, purpose, () => {
        if (prompt.isConnected) status.textContent = 'الموافقة سارية. يمكنك إعادة المحاولة.';
      });
    }));
    status.replaceChildren(prompt);
    return true;
  }

  async function openPreferences(scope = window.AqerAuth.scope(), purpose, onAccepted) {
    const surface = dialog('خصوصية المساعد الذكي', scope);
    if (!surface) return;
    const {body, status, signal, current} = surface;
    const request = (path, method, data) => window.AqerAuth.request(path,
      {authorized:true, scope, signal, method, body:data});
    let saving = false;

    function render(state) {
      if (!current()) return;
      body.replaceChildren(element('p','تُشارك البيانات الموضحة لكل غرض مع Google Gemini عند موافقتك. يمكنك متابعة البحث العادي والعمل يدويًا.'));
      const {url, version, sha256} = state?.document ?? {};
      let disclosure;
      try {
        const link = new URL(url);
        if (link.protocol === 'https:' && !link.username && !link.password && !link.search && !link.hash
            && typeof version === 'string' && /^[a-zA-Z0-9][a-zA-Z0-9._-]{0,79}$/.test(version)
            && typeof sha256 === 'string' && /^[a-f0-9]{64}$/.test(sha256)
            && link.pathname === '/legal/ai/' + version) {
          disclosure = element('a', 'سياسة استخدام الذكاء الاصطناعي · الإصدار ' + version);
          disclosure.href = link.href;
          disclosure.target = '_blank';
          disclosure.rel = 'noopener noreferrer';
          body.append(disclosure);
        }
      } catch { /* An approved disclosure is required before accepting. */ }
      if (state?.eligible !== true) body.append(element('p','الإتاحة الخاصة للمساعد غير مفعلة لحسابك.'));
      else if (!disclosure) body.append(element('p','تعذّر عرض إصدار السياسة الساري.'));
      for (const row of Array.isArray(state?.purposes) ? state.purposes : []) {
        if (!isPurpose(row.key) || (purpose && purpose !== row.key)) continue;
        const group = element('div','');
        group.className = 'web-actions';
        group.append(element('p',row.label));
        if (typeof row.disclosure === 'string') group.append(element('p', row.disclosure));
        if (row.accepted === true) {
          group.append(element('p', 'الموافقة سارية لهذا الغرض.'));
          if (state.eligible === true && disclosure) onAccepted?.();
        }
        const save = decision => async () => {
          if (saving || !current()) return;
          saving = true;
          status.textContent = '';
          try {
            const result = await request('/ai/privacy/' + row.key,'PUT',
              decision === 'revoked' ? {decision} : {decision,version,sha256});
            if (!current()) return;
            render(result?.data);
            status.textContent = 'حُفظ اختيارك. يمكنك العودة إلى الميزة وإعادة المحاولة.';
          } catch (error) {
            if (!current()) return;
            if (error.status === 409) {
              await load('تغيّر إصدار السياسة. راجع الإصدار الساري ثم اختر من جديد.');
            } else status.textContent = 'تعذّر حفظ اختيارك. أعد المحاولة.';
          } finally { saving = false; }
        };
        if (row.decision === 'accepted') group.append(button('اسحب الموافقة', save('revoked')));
        if (state.eligible === true && disclosure && row.accepted !== true) {
          group.append(button('أوافق على الإرسال', save('accepted')), button('أرفض', save('declined')));
        }
        body.append(group);
      }
    }

    async function load(message = '') {
      body.replaceChildren();
      status.textContent = 'جارٍ تحميل خيارات الموافقة…';
      try {
        const result = await request('/ai/privacy','GET');
        if (!current()) return;
        status.textContent = message;
        render(result?.data);
      } catch {
        if (current()) status.textContent = 'تعذّر تحميل خيارات الموافقة. أغلق هذه النافذة ثم حاول مرة أخرى.';
      }
    }
    await load();
  }

  function report(reference, scope) {
    if (!isReceipt(reference)) return;
    const surface = dialog('الإبلاغ عن الإجابة', scope);
    if (!surface) return;
    const {body, status, signal, current} = surface;
    let saving = false;
    for (const [reason, label] of Object.entries({
      incorrect:'معلومة غير صحيحة', unsafe:'محتوى غير آمن', privacy:'خصوصية البيانات', other:'سبب آخر',
    })) {
      body.append(button(label, async () => {
        if (saving || !current()) return;
        saving = true;
        try {
          const receipt = await window.AqerAuth.request('/ai/feedback/'+reference,
            {authorized:true, scope, signal, method:'POST', body:{reason}});
          if (!current()) return;
          body.replaceChildren();
          status.textContent = 'وصل البلاغ إلى الدعم.';
          const reportReference = receipt?.data?.reference;
          if (typeof reportReference === 'string' && /^SUP-[A-Z0-9-]{1,36}$/.test(reportReference)) {
            status.textContent += ' رقم البلاغ '+reportReference;
          }
        } catch {
          if (current()) status.textContent = 'تعذّر إرسال البلاغ. أعد المحاولة.';
        } finally { saving = false; }
      }));
    }
  }

  function reportButton(receipt) {
    return isReceipt(receipt) && window.AqerAuth.signedIn()
      ? `<button type="button" class="secondary" data-ai-report="${receipt}" data-ai-scope="${window.AqerAuth.scope()}">أبلغ عن الإجابة</button>`
      : '';
  }

  document.addEventListener('click', event => {
    const target = event.target.closest?.('[data-ai-report],[data-ai-privacy]');
    if (!target) return;
    if (target.hasAttribute('data-ai-privacy')) void openPreferences();
    else report(target.dataset.aiReport, Number(target.dataset.aiScope));
  });

  window.AqerAuth.onChange(() => {
    document.querySelectorAll('[data-ai-consent-prompt]').forEach(prompt => prompt.remove());
  });
  window.AqerAiPrivacy = Object.freeze({openPreferences, reportButton, showRequired});
})();
