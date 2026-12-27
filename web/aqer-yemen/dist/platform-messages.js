(() => {
  'use strict';

  const p = window.AqerPlatform, web = window.AqerWeb;
  const { register, surface, links, rows, row, text, details, button, form, plain, esc, id, list } = p;
  const auth = window.AqerAuth;
  const reportReasons = [['abuse','إساءة'],['harassment','مضايقة'],['fraud','احتيال'],['privacy','خصوصية'],
    ['spam','رسائل مزعجة'],['impersonation','انتحال الصفة'],['dangerous_content','تهديد أو محتوى خطر'],
    ['child_safety','سلامة القاصرين'],['extortion','ابتزاز'],['threat','تهديد مباشر'],
    ['intellectual_property','انتهاك حقوق المحتوى'],['other','أخرى']];
  const requestIds = new WeakMap();
  const stableId = (ctx, key) => {
    let draft = requestIds.get(ctx.root);
    if (draft?.key !== key) {
      draft = { key, value: crypto.randomUUID() };
      requestIds.set(ctx.root,draft);
    }
    return draft.value;
  };
  function lines(data, thread) {
    const items = list(data,['messages','items']);
    if (!items.length) return web.notice('لا توجد رسائل بعد.');
    return `<ol class="platform-messages">${items.map(message => {
      const mine = message.mine === true || message.is_mine === true || Number(message.sender_user_id ?? message.actor_user_id) === auth.accountId();
      const author = text(message.sender_name,message.actor_name,mine ? 'أنت' : '',
        message.actor_role === 'assistant' ? 'مساعد الدعم' : 'المحادثة');
      const attachments = list(message.attachments).map(file => esc(text(file.name,file.original_name,'مرفق'))).join(' · ');
      const report = thread && id(message.id) && id(message.sender_user_id) && !mine && message.message_type !== 'call_started'
        ? p.documentLink('platform/report-conversation/'+thread+'-'+id(message.id),'أبلغ عن الرسالة','secondary') : '';
      return `<li data-mine="${mine}"><strong>${esc(author)}</strong><p>${esc(text(message.body,message.message))}</p>
        ${attachments ? `<p class="web-meta">${attachments}</p>` : ''}<small>${esc(text(message.created_at))}</small>${report}
        ${message.actor_role === 'assistant' ? window.AqerAiPrivacy?.reportButton(message.ai_receipt) ?? '' : ''}</li>`;
    }).join('')}</ol>`;
  }

  const unreadInbox = new WeakSet();
  const unreadNumber = new Intl.NumberFormat('ar-YE');
  const inboxTime = new Intl.DateTimeFormat('ar-YE', {
    day:'numeric', month:'short', hour:'numeric', minute:'2-digit', timeZone:'Asia/Aden',
  });
  function inboxRow(item) {
    const title = text(item.title,item.other_user?.name,item.peer?.name,item.other_user_name,'محادثة');
    const preview = text(item.last_message?.body,item.last_message_preview);
    const thread = id(item.id);
    if (!thread) return row(title,preview);
    const unread = Number(item.unread_count);
    const avatar = window.AqerApi.mediaUrl(item.other_user?.avatar_url);
    const timestamp = new Date(item.last_message_at || '');
    return `<a class="web-row inbox-row" data-web-detail="platform/message/${thread}" href="#platform/message/${thread}">
      <span class="web-card-icon inbox-avatar">${avatar ? `<img src="${esc(avatar)}" width="42" height="42" loading="lazy" decoding="async" alt="">` : window.aqIcon('user-circle', 24)}</span>
      <span class="web-row-title"><strong dir="auto">${esc(title)}</strong><small dir="auto">${esc(preview)}</small></span>
      <span class="inbox-row-meta">
        ${Number.isNaN(timestamp.valueOf()) ? '' : `<time datetime="${timestamp.toISOString()}">${inboxTime.format(timestamp)}</time>`}
        ${Number.isInteger(unread) && unread > 0 ? `<span class="inbox-unread" aria-label="${unreadNumber.format(unread)} غير مقروءة">${unreadNumber.format(unread)}</span>` : ''}
      </span>
    </a>`;
  }

  function inboxLayout(ctx, body) {
    const unread = unreadInbox.has(ctx.root);
    return `<section class="web-surface platform-surface inbox-surface">
      <h2>محادثاتك</h2><div class="web-actions inbox-filters" role="group" aria-label="حالة الرسائل">
        <button type="button" class="secondary" data-web-action="platform:inbox-all" aria-pressed="${!unread}">كل الحالات</button>
        <button type="button" class="secondary" data-web-action="platform:inbox-unread" aria-pressed="${unread}">غير المقروء فقط</button>
      </div>${body}</section>`;
  }

  register('account-inbox', {
    title:'الرسائل',parent:'messages',
    loading(ctx) {
      return inboxLayout(ctx, '<div class="inbox-loading" role="status" aria-label="جارٍ تحميل المحادثات"><span></span><span></span><span></span></div>');
    },
    failed(ctx, error) {
      return inboxLayout(ctx, web.notice(p.errorMessage(error)) + button('reload', 'أعد المحاولة'));
    },
    async show(ctx) {
      const unread = unreadInbox.has(ctx.root);
      const query = '/messages/threads?per_page=30&unified=1' + (unread ? '&unread_only=1' : '');
      const response = await ctx.api(query);
      const threads = Array.isArray(response) ? response : response?.threads ?? response?.items;
      if (!Array.isArray(threads)) throw p.valueError('تعذّر تأكيد نتيجة المحادثات. أعد المحاولة.');
      return inboxLayout(ctx, threads.length ? rows(threads.map(inboxRow))
        : `<div class="inbox-empty"><span class="web-card-icon">${window.aqIcon('inbox', 27)}</span>
          <p>${unread ? 'ما عندك رسائل غير مقروءة' : 'لا توجد محادثات بعد'}</p>
          ${unread ? '' : web.anchor('server-catalog','ابحث عن عقار')}</div>`);
    },
    action(ctx,op) {
      if (op === 'inbox-unread') unreadInbox.add(ctx.root);
      else if (op === 'inbox-all') unreadInbox.delete(ctx.root);
      else return;
      return {reload:true};
    },
  });

  register('message', {
    detail:true,title:'المحادثة',parent:'account-inbox',
    async show(ctx) {
      const raw = await ctx.api('/messages/threads/' + ctx.id + '?unified=1');
      const info = raw?.thread ?? raw ?? {};
      const messages = list(raw?.messages,['items','data']);
      return surface(text(info.title,info.other_user?.name,info.other_user_name,'المحادثة'),lines(messages,ctx.id)
        + (info.can_send === false || info.blocked_by_me || info.blocked_by_other ? web.notice('إرسال الرسائل متوقف في هذه المحادثة.')
          : form('send-message',p.paragraph('الرسالة','body',2000),'أرسل الرسالة'))
        + links(['platform/message-profile/' + ctx.id,'ملف طرف المحادثة'],['account-inbox','كل الرسائل'],
          ['platform/report-conversation/' + ctx.id,'أبلغ عن المحادثة'])
        + '<div class="web-actions">' + button('read-message','علّم المحادثة كمقروءة') + button('reload','تحديث') + '</div>');
    },
    async submit(ctx,op,input) {
      if (op !== 'send-message') return;
      const body = plain(input,'body');
      if (!body) throw p.valueError('اكتب الرسالة أولًا.');
      const key=stableId(ctx,body);
      const saved=await ctx.api('/messages/threads/' + ctx.id + '/messages',{
        method:'POST',body:{body,client_message_id:key},
      });
      if (!id(saved?.id) || saved.client_message_id !== key) {
        throw p.valueError('تعذّر تأكيد إرسال الرسالة. راجع المحادثة قبل إعادة المحاولة.');
      }
      requestIds.delete(ctx.root);
      return {reload:true,message:'أُرسلت الرسالة.'};
    },
    async action(ctx,op) {
      if (op !== 'read-message') return;
      await ctx.api('/messages/threads/' + ctx.id + '/read',{method:'POST',body:{}});
      return {message:'عُلّمت المحادثة كمقروءة.'};
    },
  });

  register('report-conversation', {
    detail:true, title:'بلاغ عن محادثة', parent:'account-inbox',
    keyPattern:/^[1-9]\d{0,11}(?:-[1-9]\d{0,11})?$/,
    show(ctx) {
      const [thread, message] = ctx.id.split('-');
      return surface(message ? 'بلاغ عن رسالة' : 'بلاغ عن محادثة',
        web.notice(message ? 'يتضمن البلاغ الرسالة المحددة. يراجعها موظف مخوّل في سياق البلاغ.'
          : 'قد يتضمن البلاغ جزءًا من المحادثة عند وقت الإرسال. يراجعه موظف مخوّل في سياق البلاغ.')
        + form('report-private',window.aqUI.select('سبب البلاغ','reason',reportReasons,'abuse')
          + p.paragraph('تفاصيل البلاغ','details',5000),'إرسال البلاغ')
        + links(['platform/message/'+thread,'العودة إلى المحادثة']));
    },
    async submit(ctx,op,input) {
      if (op !== 'report-private') return;
      const [thread, message] = ctx.id.split('-');
      const details = plain(input,'details');
      if (details.length < 5) throw p.valueError('أضف تفاصيل واضحة للبلاغ.');
      let receipt;
      try {
        receipt = await ctx.api('/messages/threads/'+thread+'/report',{method:'POST',
          body:{reason:plain(input,'reason'),details,...(message ? {message_id:Number(message)} : {})}});
      } catch (error) {
        if (error.code !== 'report_already_received') throw error;
        receipt = {reference:error.reference};
      }
      const reference = typeof receipt?.reference === 'string' ? receipt.reference : '';
      if (ctx.active()) ctx.root.querySelector('[data-platform-body]').innerHTML = surface('تم استلام البلاغ',
        (reference ? '<p>'+esc('رقم البلاغ '+reference)+'</p>' + links(['platform/report-status/'+reference,'متابعة البلاغ']) : '')
        + links(['platform/message/'+thread,'العودة إلى المحادثة']));
      return {message:'وصل بلاغك.'};
    },
  });

  register('message-profile', {
    detail:true,title:'الملف العام لطرف المحادثة',parent:'account-inbox',
    async show(ctx) {
      const item = await ctx.api('/messages/threads/' + ctx.id + '/profile');
      return surface(text(item?.name,'الملف العام'),details([['نوع الحساب',item?.account_type],
        ['المحافظة',item?.governorate],['نبذة',item?.bio]])
        + links(['platform/message/' + ctx.id,'ارجع للمحادثة'],['account-privacy','الحسابات المحظورة'],
          ['platform/report-participant/' + ctx.id,'أبلغ عن الحساب'])
        + (id(item?.id) ? form('block','<label class="platform-toggle"><input type="checkbox" name="confirm" required> أريد حظر رسائل هذا الحساب</label>',
          'احظر الرسائل') : ''));
    },
    async submit(ctx,op,input) {
      if (op !== 'block' || !input.has('confirm')) return;
      const profile = await ctx.api('/messages/threads/' + ctx.id + '/profile');
      const user = id(profile?.id);
      if (!user) throw p.valueError('تعذّر تحديد الحساب.');
      await ctx.api('/users/' + user + '/messaging-block',{method:'PUT',body:{}});
      return {message:'تم حظر الرسائل من هذا الحساب.'};
    },
  });

  register('report-participant', {
    detail:true,title:'بلاغ عن حساب',parent:'account-inbox',
    async show(ctx) {
      const profile = await ctx.api('/messages/threads/'+ctx.id+'/profile');
      return surface(text(profile?.name,'حساب طرف المحادثة'), form('report-participant',
        window.aqUI.select('سبب البلاغ','reason',reportReasons,'abuse')
        + p.paragraph('تفاصيل البلاغ','details',5000),'إرسال البلاغ'));
    },
    async submit(ctx,op,input) {
      if (op !== 'report-participant') return;
      const details = plain(input,'details');
      if (details.length < 5) throw p.valueError('أضف تفاصيل واضحة للبلاغ.');
      const profile = await ctx.api('/messages/threads/'+ctx.id+'/profile');
      const user = id(profile?.id);
      if (!user) throw p.valueError('تعذّر تحديد الحساب.');
      let receipt;
      try {
        receipt = await ctx.api('/reports',{method:'POST',body:{target_type:'advertiser',target_id:Number(user),
          conversation_id:Number(ctx.id),reason:plain(input,'reason'),details}});
      } catch (error) {
        if (error.code !== 'report_already_received') throw error;
        receipt = {reference:error.reference};
      }
      return {route:receipt?.reference ? 'platform/report-status/'+receipt.reference : undefined,message:'وصل بلاغك.'};
    },
  });

  const retiredViewing = new Set(['viewing_requested','booking_confirmed','booking_declined',
    'booking_cancelled','booking_rescheduled','booking_completed','booking_reschedule_accepted']);
  function notificationTarget(notice) {
    if (notice?.type === 'broker_availability_due') return 'broker-stock-due';
    const key = id(notice?.entity_id);
    const type = typeof notice?.type === 'string' ? notice.type : '';
    const entity = notice?.entity_type;
    const data = notice?.data;
    if (type === 'listing_duplicate_rejected') {
      const previous = id(data?.previous_property_id);
      return previous && previous !== key ? 'live-property/' + previous : null;
    }
    if (entity === 'property' && key && ['listing_returned_for_correction','listing_rejected'].includes(type)) {
      return 'platform/listing-decision/' + key;
    }
    const targets = {
      support_staff_thread:'staff-thread', executive_support_task:'manager-decision',
      property_platform_receivable:'receivable', broker_deal_outcome:'broker-deal',
      support_moderation:'moderation-notice', support_report_decision:'publication-hold',
    };
    if (key && Object.hasOwn(targets, entity)) return 'platform/' + targets[entity] + '/' + key;
    if (entity === 'support_task') {
      const task = key || id(data?.task_id);
      return task ? 'platform/staff-task/' + task : 'staff-tasks';
    }
    const thread = id(data?.message_thread_id) || (entity === 'message_thread' ? key : '');
    const agreement = id(data?.agreement_id) || (entity === 'property_agreement' ? key : '');
    const contract = id(data?.rental_contract_id) || (entity === 'rental_contract' ? key : '');
    if (thread) return 'platform/message/' + thread;
    if (contract && (type.startsWith('rental_contract_') || entity === 'rental_contract')) return 'platform/rental/' + contract;
    if (agreement) return 'platform/agreement/' + agreement;
    if (contract) return 'platform/rental/' + contract;
    if (entity === 'viewing_booking' || retiredViewing.has(type) || type.startsWith('agreement_')
        || type.startsWith('rental_contract_') || ['property_agreement','rental_contract'].includes(entity)) return 'messages';
    if (['account_verification','account_verification_profile'].includes(entity)) return 'account-profile';
    if (key && entity === 'support_case') return 'platform/help-case/' + key;
    if (key && ['property','listing'].includes(entity)) return 'live-property/' + key;
    if (type.startsWith('saved_search_')) {
      const property = id(data?.property_id);
      return property ? 'live-property/' + property : 'server-catalog';
    }
    if (entity === 'service_order') return 'services';
    return null;
  }

  function noticeLink(notice) {
    const target = notificationTarget(notice);
    if (!target) return '';
    const label = notice.entity_type === 'property_platform_receivable' ? 'افتح المستحق' : 'افتح التفاصيل';
    return target.includes('/') ? p.documentLink(target,label,'secondary') : web.anchor(target,label,'secondary');
  }

  register('publication-hold', {
    title:'قرار إيقاف النشر',parent:'account-alerts',detail:true,
    async show(ctx) {
      const decision = await ctx.api('/support/publication-holds/' + ctx.id);
      return surface(text(decision?.title,'قرار إيقاف النشر'),web.notice(text(decision?.reason))
        + (decision?.can_request_review === true ? button('review-hold','اطلب مراجعة القرار') : '')
        + links(['account-alerts','سجل الإشعارات']));
    },
    async action(ctx,op) {
      if (op !== 'review-hold') return;
      const result = await ctx.api('/support/publication-holds/' + ctx.id + '/review',{method:'POST',body:{}});
      const caseId = id(result?.id);
      if (!caseId) throw p.valueError('تعذّر تأكيد حالة طلب المراجعة.');
      return {route:'platform/help-case/' + caseId};
    },
  });

  register('moderation-notice', {
    title:'قرار مركز الدعم',parent:'account-alerts',detail:true,
    async show(ctx) {
      const notice = await ctx.api('/support/moderation/'+ctx.id);
      const appeal = notice.appeal;
      if (ctx.active() && notice.automatic === true && notice.scope === 'account' &&
          (notice.expired === true || notice.lifted === true) && id(auth.account()?.automaticSuspensionId) === ctx.id) {
        void auth.refresh().catch(() => {});
      }
      const safeguards = notice.automatic === true && notice.scope === 'account' && notice.active_account_suspension === true
        ? links(['help-cases','طلباتي لدى الدعم'],['account-dues','المستحقات والسداد'],['account-privacy','الأمان والخصوصية']) : '';
      return surface(text(notice.title,'قرار مركز الدعم'),details([
        ['نطاق القرار',window.AqerApi.restrictionScopeLabel(notice.scope) || '—'],
        ['الإعلان',notice.property_title],['سبب القرار',notice.reason],['موعد انتهاء الإجراء',notice.until],
        ...(notice.lifted === true ? [['حالة الإجراء','رُفع الإجراء']]
          : notice.expired === true ? [['حالة الإجراء','انتهت مدة الإجراء']] : []),
        ...(appeal ? [['مرجع الاعتراض',appeal.reference],
          ['حالة الاعتراض',appeal.decision === 'lift' ? 'رُفع الإجراء' : appeal.decision === 'uphold' ? 'أُبقي القرار' : 'قيد المراجعة'],
          ['سبب نتيجة الاعتراض',appeal.reason]] : []),
      ]) + safeguards + (notice.can_request_review === true ? form('moderation-appeal',
        p.paragraph('سبب الاعتراض','body',5000),'أرسل الاعتراض') : ''));
    },
    async submit(ctx,op,input) {
      if (op !== 'moderation-appeal') return;
      const body = plain(input,'body');
      if (body.length < 5) throw p.valueError('اكتب سبب الاعتراض.');
      const receipt = await ctx.api('/support/moderation/'+ctx.id+'/appeal',{method:'POST',body:{body}});
      if (!receipt?.reference) throw p.valueError('تعذّر تأكيد استلام الاعتراض.');
      return {reload:true,message:'وصل الاعتراض إلى الدعم.'};
    },
  });

  register('push-notice',{
    title:'فتح الإشعار',parent:'account-alerts',detail:true,
    async show(ctx) {
      const notice = await ctx.api('/notifications/'+ctx.id+'/open',{method:'POST'});
      const target = notificationTarget(notice);
      return surface(text(notice?.title,'إشعار الحساب'),web.notice(text(notice?.body)) +
        (target ? '<span hidden data-push-target="'+esc(target)+'"></span>' : '') + links(['account-alerts','سجل الإشعارات']));
    },
    after(ctx, root) {
      const target = root.querySelector('[data-push-target]')?.dataset.pushTarget;
      if (target && ctx.active()) window.aqUI.openWebRoute(target);
    },
  });

  const alertHistory=new WeakSet();
  document.addEventListener('aqer-notifications-changed', () => {
    for (const hint of document.querySelectorAll('[data-notifications-fresh]')) {
      if (!hint.closest('[hidden]')) hint.hidden = false;
    }
  });
  register('account-alerts', {
    title:'إشعارات الحساب',parent:'notifications',
    async show(ctx) {
      const history=alertHistory.has(ctx.root);
      const [response,badge]=await Promise.all([
        ctx.raw('/notifications?per_page=25'+(history?'&platform_history=1':'')),
        history?null:ctx.api('/notifications/unread-count').catch(()=>null),
      ]);
      const alertRows = list(response?.data,['notifications','items']).map(notice => `<div class="web-row"><span>
        <strong>${esc(text(notice.title,'إشعار'))}</strong><small>${esc(text(notice.body,notice.message,notice.created_at))}</small></span>
        ${noticeLink(notice)}
        ${!notice.read_at && id(notice.id) ? button('read/' + id(notice.id),'علّم كمقروء') : ''}</div>`);
      const unread=history?response?.meta?.unread_count:badge?.count;
      return surface('الإشعارات من الخادم', '<div class="web-actions">' + button('read-all','علّم الكل كمقروء') + button('reload','حدّث الإشعارات') + '</div>'
        + '<p class="web-meta" data-notifications-fresh role="status" hidden>وصل إشعار جديد. حدّث القائمة لعرضه.</p>'
        + '<div class="web-actions inbox-filters" role="group" aria-label="نوع قائمة الإشعارات">'
        + `<button type="button" class="secondary" data-web-action="platform:alerts-unread" aria-pressed="${!history}">غير المقروءة</button>
          <button type="button" class="secondary" data-web-action="platform:alerts-history" aria-pressed="${history}">السجل الأخير</button></div>`
        + (Number.isInteger(unread) && unread>=0 ? '<p class="web-meta">'+new Intl.NumberFormat('ar-YE').format(unread)+' غير مقروء</p>' : '')
        + rows(alertRows) + links(['notification-preferences','تفضيلات الإشعارات']));
    },
    async action(ctx,op) {
      if (op==='alerts-history' || op==='alerts-unread') {
        if (op==='alerts-history') alertHistory.add(ctx.root);
        else alertHistory.delete(ctx.root);
        return {reload:true};
      }
      const alert = /^read\/([1-9]\d{0,11})$/.exec(op)?.[1];
      if (!alert && op !== 'read-all') return;
      await ctx.api('/notifications/' + (alert ? alert + '/read' : alertHistory.has(ctx.root)?'history/read-all':'read-all'),{method:'POST',body:{}});
      return {reload:true,message:'حُدّثت حالة القراءة.'};
    },
  });

  const attachmentField = '<label>مرفق اختياري<input type="file" name="attachment" accept="image/jpeg,image/png,image/webp,application/pdf"></label>';
  function caseForm(ctx, fields, first) {
    const body = plain(fields,'body'), attachment = fields.get('attachment');
    const size = attachment?.size || 0;
    if (!size && body.length < 2) throw p.valueError('اكتب وصف المشكلة أو أرفق ملفًا.');
    if (size > 10 * 1024 * 1024 || (size && !/^(image\/(jpeg|png|webp)|application\/pdf)$/.test(attachment.type))) {
      throw p.valueError('المرفق المقبول صورة أو PDF بحجم يصل إلى ١٠ ميغابايت.');
    }
    const pair = new FormData();
    if (body) pair.append('body',body);
    if (size) pair.append('attachment',attachment);
    pair.append('client_key',stableId(ctx,JSON.stringify([body,attachment?.name,size,attachment?.lastModified])));
    pair.append('defer_assistant','1');
    if (first) pair.append('channel','assistant');
    return pair;
  }

  register('help-cases', {
    title:'طلباتي لدى الدعم',parent:'support',
    async show(ctx) {
      const data = await ctx.api('/support/cases/mine?per_page=25');
      return surface('طلباتك ومحادثات المساعدة',links(['help-assistant','محادثة جديدة','primary'])
        + form('find-report',p.field('رقم البلاغ','reference',{required:true,max:40}),'متابعة البلاغ')
        + rows(list(data,['cases','items']).map(item => row(text(item.title,item.reference,'طلب دعم'),
          text(item.last_message_preview,item.status,item.created_at),id(item.id) ? 'platform/help-case/' + id(item.id) : ''))));
    },
    submit(ctx,op,input) {
      if (op !== 'find-report') return;
      const reference = plain(input,'reference').toUpperCase();
      if (!/^SUP-[A-Z0-9-]{1,36}$/.test(reference)) throw p.valueError('أدخل رقم البلاغ كما ظهر في الإيصال.');
      return {route:'platform/report-status/'+reference};
    },
  });

  register('report-status', {
    detail:true,title:'متابعة البلاغ',parent:'help-cases',keyPattern:/^SUP-[A-Z0-9-]{1,36}$/,
    async show(ctx) {
      const report = await ctx.api('/reports/'+ctx.id+'/status');
      const labels = {received:'تم استلام البلاغ',in_review:'البلاغ قيد المراجعة',reviewed:'اكتملت مراجعة البلاغ'};
      return surface('حالة البلاغ',details([
        ['رقم البلاغ',report?.reference],['الحالة',labels[report?.status] || 'تعذّر عرض حالة البلاغ'],
      ]) + links(['help-cases','العودة إلى طلبات الدعم']));
    },
  });

  register('help-assistant', {
    title:'مساعد الدعم',parent:'support',
    async show(ctx) {
      const faq = await ctx.api('/support/help').catch(() => []);
      const triggers = rows(list(faq,['questions','items']).map(item => row(text(item.question,item.title),text(item.answer,item.body))));
      return surface('كيف نساعدك؟',form('new-help',p.paragraph('وصف المشكلة','body',5000).replace(' required','') + attachmentField,
        'ابدأ مع المساعد','تستطيع طلب التحويل لموظف عندما يعرض المساعد هذا الخيار.')
        + '<button type="button" class="secondary" data-ai-privacy>خصوصية المساعد الذكي</button>' + links(['help-cases','طلباتي']))
        + (list(faq,['questions','items']).length ? surface('الأسئلة الشائعة',triggers) : '');
    },
    async submit(ctx,op,input) {
      if (op !== 'new-help') return;
      const data = await ctx.api('/support/interactions',{method:'POST',body:caseForm(ctx,input,true)});
      const caseId = id(data?.case?.id ?? data?.case_id ?? data?.id);
      if (!caseId) throw p.valueError('تحقق من الطلبات لدى الدعم قبل إعادة الإرسال.');
      return {route:'platform/help-case/' + caseId};
    },
  });

  const attemptedReplies = new WeakMap();
  register('help-case', {
    detail:true,title:'محادثة الدعم',parent:'help-cases',
    async show(ctx) {
      const raw = await ctx.api('/support/cases/' + ctx.id);
      const item = raw?.case ?? raw ?? {};
      const messages = list(raw?.messages ?? item.messages,['items']);
      const offer = item.assistant_handoff_state === 'offered' ? id(item.assistant_handoff_offer_message_id) : '';
      const pending = id(item.assistant_pending_message_id);
      return surface(text(item.title,'محادثة الدعم'),details([['رقم الطلب',item.reference],['الحالة',item.status]])
        + lines(messages) + (offer ? '<div class="web-actions">' + button('handoff/' + offer,'التحويل إلى موظف','primary')
          + button('continue/' + offer,'المتابعة مع المساعد') + '</div>' : '')
        + (pending ? button('answer-pending/' + pending,'أكمل ردّ المساعد')
          : !['closed','resolved'].includes(item.status) ? form('support-reply',p.paragraph('رسالتك','body',5000).replace(' required','') + attachmentField,'أرسل للدعم') : '')
        + links(['help-cases','طلباتي']) + '<div class="web-actions">' + button('reload','تحديث المحادثة') + '</div>');
    },
    after(ctx, slot) {
      const trigger = slot.querySelector('[data-web-action^="platform:answer-pending/"]');
      const operation = trigger?.dataset.webAction;
      if (!operation || attemptedReplies.get(ctx.root) === operation) return;
      attemptedReplies.set(ctx.root, operation);
      setTimeout(() => { if (ctx.active() && trigger.isConnected) p.action(operation, trigger); }, 0);
    },
    async submit(ctx,op,input) {
      if (op !== 'support-reply') return;
      await ctx.api('/support/cases/' + ctx.id + '/messages',{method:'POST',body:caseForm(ctx,input,false)});
      requestIds.delete(ctx.root);
      return {reload:true,message:'أُرسلت الرسالة إلى الدعم.'};
    },
    async action(ctx,op) {
      const pending = /^answer-pending\/([1-9]\d{0,11})$/.exec(op)?.[1];
      if (pending) {
        ctx.status('أُرسلت رسالتك، ويُعدّ المساعد ردّه…');
        const result = await ctx.api('/support/cases/' + ctx.id + '/assistant-reply',
          {method:'POST',body:{message_id:Number(pending)}});
        return id(result?.assistant_pending_message_id)
          ? {message:'حُفظت رسالتك. يمكنك تحديث المحادثة أو متابعة الرد.'} : {reload:true};
      }
      const match = /^(handoff|continue)\/([1-9]\d{0,11})$/.exec(op);
      if (!match) return;
      await ctx.api('/support/cases/' + ctx.id + '/handoff',{
        method:'POST',body:{offer_message_id:Number(match[2]),accepted:match[1] === 'handoff'},
      });
      return {reload:true,message:'حُدّث مسار المحادثة.'};
    },
  });
})();
