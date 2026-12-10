(() => {
  'use strict';

  const a=window.AqerAdmin, p=window.AqerPlatform, web=window.AqerWeb;
  const {esc}=p;
  // View-model labels. The server's public moderation routes, permissions and
  // receipts have not been supplied. This module makes no API requests.
  const decisions={
    allow:'سماح',mask:'إخفاء الكلمات المخالفة',block:'منع النشر',review:'مراجعة بشرية',
  };
  const contentKinds={
    listing_title:'عنوان الإعلان',listing_description:'وصف الإعلان',comment:'تعليق',rating:'تقييم',
    public_name:'اسم حساب عام',public_text:'نص عام',conversation:'محادثة خاصة',
  };
  const number=new Intl.NumberFormat('ar-YE');

  function feedback({action,reason='',maskedText='',privateContext=false}) {
    if (!Object.hasOwn(decisions,action) || action === 'allow') return '';
    const title={
      mask:'أُخفيت الكلمات المخالفة في النسخة المعروضة.',
      block:'تعذّر نشر المحتوى. راجع النص ثم أعد المحاولة.',
      review:'أُحيل المحتوى إلى المراجعة قبل النشر.',
    }[action];
    return `<div class="web-notice" role="${action==='block'?'alert':'status'}" data-moderation-outcome="${action}">
      <strong>${title}</strong>${reason && !privateContext ? '<p>'+esc(reason)+'</p>' : ''}
      ${action==='mask' && !privateContext && maskedText ? '<p>'+esc(maskedText)+'</p>' : ''}</div>`;
  }

  function operation(key, label, fields, id) {
    return `<form class="form-stack platform-form" method="post" data-moderation-operation="${key}">
      ${id == null ? '' : '<input type="hidden" name="entry" value="'+esc(id)+'">'}${fields}
      <button class="secondary" type="submit">${esc(label)}</button></form>`;
  }

  function management(model) {
    const {capabilities={},categories=[],words=[],exceptions=[],scopes=[],counts=[],history=[]}=model;
    const categoryOptions=categories.map(category=>[category.key,category.label]);
    const category=key=>categories.find(item=>item.key===key)?.label ?? '—';
    const dictionaryWord=value=>p.field('الكلمة','term',{value,required:true,max:120});
    let html='';
    if (capabilities.dictionary) {
      const add=operation('create-word','أضف كلمة محظورة',dictionaryWord('')+a.select('الفئة','category',categoryOptions));
      const wordsList=words.map(entry=>`<details class="platform-disclosure"><summary>${esc(entry.term)}</summary>
        ${operation('edit-word','احفظ الكلمة',dictionaryWord(entry.term)+a.select('الفئة','category',categoryOptions,entry.category),entry.id)}
        ${operation('delete-word','احذف الكلمة',a.checkbox('أؤكد حذف الكلمة'),entry.id)}</details>`).join('');
      html+=a.section('الكلمات المحظورة',add+wordsList);
    }
    if (capabilities.exceptions) {
      html+=a.section('الكلمات المستثناة',operation('create-exception','أضف استثناء',dictionaryWord(''))
        +exceptions.map(entry=>`<details class="platform-disclosure"><summary>${esc(entry.term)}</summary>
          ${operation('edit-exception','احفظ الاستثناء',dictionaryWord(entry.term),entry.id)}
          ${operation('delete-exception','احذف الاستثناء',a.checkbox('أؤكد حذف الاستثناء'),entry.id)}</details>`).join(''));
    }
    if (capabilities.policies) {
      const policyChoices=Object.entries(decisions);
      html+=a.section('سياسة التعامل حسب فئة المخالفة',categories.map(entry=>
        operation('set-policy','احفظ السياسة',a.select(entry.label,'decision',policyChoices,entry.action),entry.key)).join(''));
    }
    if (capabilities.scopes) {
      html+=a.section('تفعيل الرقابة حسب نوع المحتوى',operation('set-scopes','احفظ أنواع المحتوى',scopes
        .filter(entry=>Object.hasOwn(contentKinds,entry.kind)).map(entry=>
          `<label class="platform-toggle"><input type="checkbox" name="scope" value="${entry.kind}"${entry.enabled===true?' checked':''}> ${contentKinds[entry.kind]}</label>`).join('')));
    }
    if (capabilities.statistics) {
      html+=a.section('إحصائيات المخالفات',a.table(counts,[
        ['الفئة',item=>category(item.category)],['نوع المحتوى',item=>contentKinds[item.kind]],['عدد المخالفات',item=>Number.isInteger(item.count)?number.format(item.count):'—'],
      ]));
    }
    if (capabilities.history) {
      // History is decision metadata, never private conversation or matched text.
      html+=a.section('سجل قرارات المراجعة',a.table(history,[
        ['المرجع','reference'],['نوع المحتوى',item=>contentKinds[item.kind]],['الفئة',item=>category(item.category)],
        ['القرار',item=>decisions[item.action]],['المراجع','reviewer'],['الوقت','date','date'],
      ]));
    }
    return html;
  }

  async function mountManagement(root, {read, perform}) {
    root.innerHTML='<p class="web-status" role="status"></p><div data-moderation-management></div>';
    const status=root.querySelector('[role=status]'), content=root.querySelector('[data-moderation-management]');
    const load=async()=>{content.innerHTML=management(await read());};
    await load();
    content.addEventListener('submit',async event=>{
      const form=event.target.closest('form[data-moderation-operation]');
      if (!form) return;
      event.preventDefault();
      if (form.getAttribute('aria-busy')==='true') return;
      const input=new FormData(form), key=form.dataset.moderationOperation;
      if (key.startsWith('delete-') && !input.has('confirm')) {
        status.textContent='أكّد الحذف قبل المتابعة.';
        return;
      }
      const button=form.querySelector('button[type=submit]');
      form.setAttribute('aria-busy','true');
      button.disabled=true;
      status.textContent='جارٍ حفظ القرار…';
      try {
        await perform(key,input);
        await load();
        status.textContent='حُفظ التعديل.';
      } catch {
        status.textContent='تعذّر تأكيد التعديل. راجع الحالة قبل إعادة المحاولة.';
      } finally {
        button.disabled=false;
        form.removeAttribute('aria-busy');
      }
    });
  }

  a.register('admin-content-moderation',{
    title:'الرقابة على المحتوى',group:'admin-tools',parent:'admin-tools',requires:['content.moderate','support.handle_reports'],
    show() {
      return a.section('مراجعة المحتوى',web.notice('إدارة القاموس والسياسات والإحصائيات بانتظار ربط الخادم.')
        +(a.has('support.handle_reports')?p.links(['admin-reported','افتح البلاغات وقراراتها']):''));
    },
  });
  window.AqerContentModeration=Object.freeze({feedback,mountManagement});
})();
