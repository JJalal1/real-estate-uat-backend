(() => {
  'use strict';

  const a=window.AqerAdmin, p=window.AqerPlatform, web=window.AqerWeb, auth=window.AqerAuth;
  const {esc}=p;
  // These labels belong to the view. Only an approved server integration may
  // supply the data, available operations, and confirmed results.
  const decisions={
    allow:'سماح',mask:'إخفاء الكلمات المخالفة',block:'منع النشر',review:'مراجعة بشرية',
  };
  const contentKinds={
    listing_title:'عنوان الإعلان',listing_description:'وصف الإعلان',comment:'تعليق',rating:'تقييم',
    public_name:'اسم حساب عام',public_text:'نص عام',conversation:'محادثة خاصة',
  };
  const reviewStatuses=new Set(['pending_review','in_progress','resolved','approved','rejected','returned']);
  const number=new Intl.NumberFormat('ar-YE');
  const label=(labels,key)=>Object.hasOwn(labels,key) ? labels[key] : '—';

  function feedback({action,reason='',maskedText='',privateContext}={}) {
    if (!Object.hasOwn(decisions,action) || action === 'allow') return '';
    const titles=privateContext === true ? {
      mask:'أُخفيت الكلمات المخالفة في الرسالة.',
      block:'تعذّر إرسال الرسالة. راجع النص ثم أعد المحاولة.',
      review:'أُحيلت الرسالة إلى المراجعة.',
    } : {
      mask:'أُخفيت الكلمات المخالفة في النسخة المعروضة.',
      block:'تعذّر نشر المحتوى. راجع النص ثم أعد المحاولة.',
      review:'أُحيل المحتوى إلى المراجعة قبل النشر.',
    };
    const showDetails=privateContext === false;
    return `<div class="web-notice" role="${action==='block'?'alert':'status'}" data-moderation-outcome="${action}">
      <strong>${titles[action]}</strong>${showDetails && reason ? '<p>'+esc(reason)+'</p>' : ''}
      ${showDetails && action==='mask' && maskedText ? '<p>'+esc(maskedText)+'</p>' : ''}</div>`;
  }

  function operation(key, label, fields, id) {
    return `<form class="form-stack platform-form" method="post" data-moderation-operation="${key}">
      ${id == null ? '' : '<input type="hidden" name="entry" value="'+esc(id)+'">'}${fields}
      <button class="secondary" type="submit">${esc(label)}</button></form>`;
  }

  function management(model, writable) {
    const {capabilities={},operations=[],categories=[],words=[],exceptions=[],scopes=[],counts=[],reviewCases=[],history=[]}=model;
    const categoryOptions=categories.map(category=>[category.key,category.label]);
    const category=key=>categories.find(item=>item.key===key)?.label ?? '—';
    const dictionaryWord=value=>p.field('الكلمة','term',{value,required:true,max:120});
    const granted=new Set(writable && Array.isArray(operations) ? operations : []);
    const form=(key,title,fields,id)=>granted.has(key) ? operation(key,title,fields,id) : '';
    let html='';
    if (capabilities.dictionary === true) {
      const add=categories.length ? form('create-word','أضف كلمة محظورة',dictionaryWord('')+a.select('الفئة','category',categoryOptions)) : '';
      const wordsList=words.map(entry=>{
        const edit=categories.length ? form('edit-word','احفظ الكلمة',dictionaryWord(entry.term)
          +a.select('الفئة','category',categoryOptions,entry.category),entry.id) : '';
        const remove=form('delete-word','احذف الكلمة',a.checkbox('أؤكد حذف الكلمة'),entry.id);
        return `<details class="platform-disclosure"><summary>${esc(entry.term)}</summary>
          ${a.facts(entry,[['الفئة',item=>category(item.category)]])}${edit}${remove}</details>`;
      }).join('');
      html+=a.section('الكلمات المحظورة',add+(wordsList || web.notice('لا توجد كلمات محظورة.')));
    }
    if (capabilities.exceptions === true) {
      const exceptionsList=exceptions.map(entry=>{
        const edit=form('edit-exception','احفظ الاستثناء',dictionaryWord(entry.term),entry.id);
        const remove=form('delete-exception','احذف الاستثناء',a.checkbox('أؤكد حذف الاستثناء'),entry.id);
        return edit || remove ? `<details class="platform-disclosure"><summary>${esc(entry.term)}</summary>
          ${edit}${remove}</details>` : `<p>${esc(entry.term)}</p>`;
      }).join('');
      html+=a.section('الكلمات المستثناة',form('create-exception','أضف استثناء',dictionaryWord(''))
        +(exceptionsList || web.notice('لا توجد كلمات مستثناة.')));
    }
    if (capabilities.policies === true) {
      const policyChoices=Object.entries(decisions);
      const policies=categories.map(entry=>form('set-policy','احفظ السياسة',
        a.select(esc(entry.label),'decision',policyChoices,entry.action),entry.key)).filter(Boolean);
      html+=a.section('سياسة التعامل حسب فئة المخالفة',policies.length ? policies.join('') : a.table(categories,[
        ['الفئة','label'],['السياسة',item=>label(decisions,item.action)],
      ]));
    }
    if (capabilities.scopes === true) {
      const visibleScopes=scopes.filter(entry=>Object.hasOwn(contentKinds,entry.kind));
      const toggles=visibleScopes.map(entry=>`<label class="platform-toggle">
        <input type="checkbox" name="scope" value="${entry.kind}"${entry.enabled===true?' checked':''}> ${contentKinds[entry.kind]}</label>`).join('');
      const edit=toggles && form('set-scopes','احفظ أنواع المحتوى',toggles);
      html+=a.section('تفعيل الرقابة حسب نوع المحتوى',edit || a.table(visibleScopes,[
        ['نوع المحتوى',item=>label(contentKinds,item.kind)],['الرقابة',item=>item.enabled === true ? 'مفعّلة' : 'معطّلة'],
      ]));
    }
    if (capabilities.statistics === true) {
      html+=a.section('إحصائيات المخالفات',a.table(counts,[
        ['الفئة',item=>category(item.category)],['نوع المحتوى',item=>label(contentKinds,item.kind)],
        ['عدد المخالفات',item=>Number.isSafeInteger(item.count) && item.count >= 0 ? number.format(item.count) : '—'],
      ]));
    }
    if (capabilities.reviewCases === true) {
      html+=a.section('حالات المراجعة البشرية',a.table(reviewCases,[
        ['المرجع','reference'],['نوع المحتوى',item=>label(contentKinds,item.kind)],['الفئة',item=>category(item.category)],
        ['الحالة',item=>reviewStatuses.has(item.status) ? item.status : null,'status'],['وقت الإحالة','date','date'],
      ]));
    }
    if (capabilities.history === true) {
      html+=a.section('سجل قرارات المراجعة',a.table(history,[
        ['المرجع','reference'],['نوع المحتوى',item=>label(contentKinds,item.kind)],['الفئة',item=>category(item.category)],
        ['القرار',item=>label(decisions,item.action)],['المراجع','reviewer'],['الوقت','date','date'],
      ]));
    }
    return html || web.notice('لا توجد أقسام متاحة لصلاحية حسابك.');
  }

  async function mountManagement(root, {read, perform}) {
    const scope=auth.scope();
    root.innerHTML=`<p class="web-status" role="status" tabindex="-1"></p>
      <button class="secondary" type="button" data-moderation-refresh hidden>حدّث بيانات الرقابة</button>
      <div data-moderation-management></div>`;
    const status=root.querySelector('[role=status]'), content=root.querySelector('[data-moderation-management]');
    const refresh=root.querySelector('[data-moderation-refresh]');
    const active=()=>content.isConnected && !root.closest('[hidden]') && scope === auth.scope();
    let busy=false, refreshNeeded=true;

    function denied(error) {
      if (![401,403].includes(error?.status)) return false;
      content.replaceChildren();
      refresh.hidden=true;
      refreshNeeded=true;
      status.textContent=error.status === 401 ? 'انتهت الجلسة. سجّل الدخول مجددًا.'
        : 'حسابك لا يملك صلاحية الوصول إلى بيانات الرقابة أو تعديلها.';
      return true;
    }

    function requireRefresh(message) {
      refreshNeeded=true;
      refresh.hidden=false;
      status.textContent=message;
    }

    async function load(saved=false) {
      try {
        const model=await read();
        if (!active()) return;
        content.innerHTML=management(model,typeof perform === 'function');
        refreshNeeded=false;
        refresh.hidden=true;
        status.textContent=saved ? 'حُفظ التعديل.' : '';
      } catch (error) {
        if (!active() || denied(error)) return;
        requireRefresh(saved ? 'حُفظ التعديل. تعذّر تحديث بيانات الرقابة.'
          : 'تعذّر تحميل بيانات الرقابة. حاول تحديثها.');
      }
    }

    async function run(message, task, restoreFocus=false) {
      if (busy || !active()) return;
      busy=refresh.disabled=true;
      content.setAttribute('aria-busy','true');
      const controls=content.querySelectorAll(':is(input, select, button):enabled');
      controls.forEach(control=>{control.disabled=true;});
      status.textContent=message;
      try {
        await task();
      } finally {
        busy=refresh.disabled=false;
        content.removeAttribute('aria-busy');
        if (!refreshNeeded) controls.forEach(control=>{control.disabled=false;});
        if (restoreFocus && active()) (refresh.hidden ? status : refresh).focus();
      }
    }

    refresh.addEventListener('click',()=>run('جارٍ تحديث بيانات الرقابة…',()=>load(),true));
    content.addEventListener('submit',async event=>{
      const form=event.target.closest('form[data-moderation-operation]');
      if (!form) return;
      event.preventDefault();
      if (busy || refreshNeeded || !active() || typeof perform !== 'function') return;
      const input=new FormData(form), key=form.dataset.moderationOperation;
      if (key.startsWith('delete-') && !input.has('confirm')) {
        status.textContent='أكّد الحذف قبل المتابعة.';
        return;
      }
      await run('جارٍ حفظ التعديل…',async ()=>{
        try {
          await perform(key,input);
        } catch (error) {
          if (!active() || denied(error)) return;
          if ([400,422].includes(error?.status)) status.textContent='لم تُقبل البيانات. راجع المدخلات ثم حاول مجددًا.';
          else if (error?.status === 429) status.textContent=window.AqerApi.retryMessage(error);
          else requireRefresh('تعذّر تأكيد التعديل. حدّث البيانات وراجع الحالة قبل إعادة المحاولة.');
          return;
        }
        if (active()) await load(true);
      },true);
    });
    await run('جارٍ تحميل بيانات الرقابة…',()=>load());
  }

  a.register('admin-content-moderation',{
    title:'الرقابة على المحتوى',group:'admin-tools',parent:'admin-tools',requires:['content.moderate','support.handle_reports'],
    show() {
      return a.section('إدارة الرقابة',web.notice('إدارة القاموس والسياسات والإحصائيات بانتظار ربط الخادم.'))
        +(a.has('support.handle_reports') ? a.section('المراجعة البشرية للبلاغات',
          p.links(['admin-reported','افتح البلاغات وقراراتها'])) : '');
    },
  });
  window.AqerContentModeration=Object.freeze({feedback,mountManagement});
})();
