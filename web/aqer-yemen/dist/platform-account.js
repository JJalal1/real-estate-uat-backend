(() => {
  'use strict';

  const p = window.AqerPlatform;
  const web = window.AqerWeb;
  const { register, surface, links, form, field, plain, details, list, rows, button, text, esc, id } = p;
  const readUser = async ctx => {
    const response = await ctx.api('/auth/me');
    return response?.user ?? response ?? {};
  };
  const verifyLinks = () => links(['verify-phone','تأكيد الجوال'], ['verify-email','تأكيد البريد'], ['account-verification','متابعة التوثيق']);
  const readOnlyReader = user => user?.roles?.includes('infrastructure_reader') === true;
  const readerMessage = 'هذه جلسة قراءة مؤقتة للخدمات والتكاليف، وليست جلسة حسابك الشخصي. لا تسمح بتغيير البريد أو الهاتف أو طلب رموز التحقق. سجّل الخروج منها ثم ادخل ببريد حساب عقاري الشخصي لإدارة بياناته.';
  const readerView = () => surface('جلسة قراءة الإدارة',web.notice(readerMessage)+links(['admin-infrastructure','الخدمات والتكاليف'],['login','إدارة الجلسة']));
  const emailContact = user => typeof user?.email === 'string' && !/\.invalid\s*$/i.test(user.email) ? user.email.trim() : '';
  const requirePersonalSession = () => {
    if (readOnlyReader(window.AqerAuth.account())) throw p.valueError(readerMessage);
  };

  const erasurePages = new WeakMap();
  const dueStates = {open:'مفتوح', overdue:'متأخر', under_review:'قيد المراجعة', disputed:'قيد النزاع'};
  function erasureOverview(data, user) {
    const totals = (values, label) => Object.entries(values ?? {}).map(([currency, amount]) => [label, `${amount} ${currency}`]);
    const dues = list(data, ['receivables']).map(due => {
      const fields = [[due.reference, `${due.remaining_amount} ${due.currency}`], ['السبب',due.reason],
        ['الحالة',dueStates[due.status] ?? due.status]];
      if (due.proof_under_review) fields.push(['الدفع','إثبات سداد قيد المراجعة']);
      if (due.due_at) fields.push(['موعد السداد', new Intl.DateTimeFormat('ar-YE-u-nu-latn', {
        timeZone:'Asia/Aden', dateStyle:'short', timeStyle:'short',
      }).format(new Date(due.due_at))]);
      const permitted = id(due.id) && (!user.temporary_account_suspension_id || user.automatic_account_suspension === true) &&
        (!user.payment_only_receivable_id || id(user.payment_only_receivable_id) === id(due.id));
      return details(fields) + (permitted ? links(['platform/receivable/' + id(due.id),'التفاصيل والسداد']) : '');
    });
    return details([
      ...totals(data.outstanding_by_currency,'إجمالي المتبقي للمنصة'),
      ...totals(data.pending_payouts_by_currency,'دفعات مستحقة لك قيد التسوية'),
    ]) + dues.join('') + '<div class="web-actions">'
      + (data.page > 1 ? button('erasure-previous','المستحقات السابقة') : '')
      + (data.has_more ? button('erasure-next','المستحقات التالية') : '') + '</div>';
  }

  register('account-profile', {
    title: 'الملف الشخصي', parent: 'account',
    async show(ctx) {
      const user = await readUser(ctx);
      if (readOnlyReader(user)) return readerView();
      return surface('بيانات حسابك', details([
        ['حالة الحساب', user.account_status], ['رقم الجوال', user.phone_verified_at ? 'مؤكّد' : 'بانتظار التحقق'],
        ['البريد الإلكتروني', user.email_verified_at ? 'مؤكّد' : 'بانتظار التحقق'],
      ]) + form('profile-save',
        field('الاسم الكامل','name',{value:user.name,required:true,autocomplete:'name',max:120})
          + field('رقم الجوال مع رمز البلد','phone',{type:'tel',value:user.phone,autocomplete:'tel',max:30})
          + field('البريد الإلكتروني','email',{type:'email',value:emailContact(user),autocomplete:'email'}),
        'احفظ البيانات', 'قد يتطلب تغيير الهاتف أو البريد تأكيد الوسيلة الجديدة.') + verifyLinks());
    },
    async submit(ctx, op, input) {
      if (op !== 'profile-save') return;
      requirePersonalSession();
      const name = plain(input,'name'), phone = p.digits(plain(input,'phone')), email = plain(input,'email');
      if (name.length < 2) throw p.valueError('أدخل الاسم الكامل.');
      if (phone && !/^\+?\d{7,18}$/.test(phone)) throw p.valueError('أدخل رقم الجوال مع رمز البلد.');
      const saved=await ctx.api('/auth/profile',{method:'PATCH',body:{name,...(phone ? {phone} : {}),...(email ? {email} : {})}});
      if (Number(saved?.user?.id) !== window.AqerAuth.accountId() || typeof saved.user.name !== 'string') {
        throw p.valueError('تعذّر تأكيد حفظ بيانات الحساب. راجعها قبل إعادة المحاولة.');
      }
      if (ctx.active()) await window.AqerAuth.refresh().catch(() => {});
      return { reload:true, message:'حُفظت بيانات الحساب.' };
    },
  });

  for (const [kind,title,fieldName] of [['phone','تأكيد رقم الجوال','phone'],['email','تأكيد البريد الإلكتروني','email']]) {
    const requested = new WeakSet();
    register('verify-' + kind, {
      title, parent:'account-profile',
      async show(ctx) {
        const user = await readUser(ctx);
        if (readOnlyReader(user)) return readerView();
        const verified = user[fieldName + '_verified_at'];
        const contact = kind === 'email' ? emailContact(user) : user[fieldName];
        return surface(title, !contact ? web.notice('أضف بيانات الاتصال في ملفك الشخصي أولًا.') + links(['account-profile','الملف الشخصي'])
          : verified ? web.notice('تم تأكيد هذه الوسيلة على حسابك.') + verifyLinks()
          : details([[kind === 'phone' ? 'الجوال' : 'البريد', contact]])
            + '<div class="web-actions">' + button('send-code', requested.has(ctx.root) ? 'أعد إرسال الرمز' : 'أرسل رمز التحقق', 'primary') + '</div>'
            + form('verify-code', p.codeInput(), 'أكّد الرمز'));
      },
      async action(ctx, op) {
        if (op !== 'send-code') return;
        requirePersonalSession();
        if (kind === 'email' && !emailContact(await readUser(ctx))) throw p.valueError('احفظ بريدًا صحيحًا في الملف الشخصي أولًا.');
        await ctx.api('/auth/' + kind + '/request',{method:'POST',body:{}});
        requested.add(ctx.root);
        return { reload:true,message:'تم طلب رمز التأكيد.' };
      },
      async submit(ctx, op, input) {
        if (op !== 'verify-code') return;
        requirePersonalSession();
        const code = p.digits(plain(input,'code'));
        if (!/^\d{6}$/.test(code)) throw p.valueError('أدخل ستة أرقام.');
        await ctx.api('/auth/' + kind + '/verify',{method:'POST',body:{code}});
        if (kind === 'phone' && ctx.active()) await window.AqerAuth.refresh().catch(() => {});
        return { reload:true,message:'تم تأكيد وسيلة الاتصال.' };
      },
    });
  }

  for (const [key,title,path] of [
    ['account-verification','توثيق هوية الحساب','/account-verification'],
    ['broker-verification','توثيق الدلال أو المكتب','/broker/account-verification'],
  ]) register(key, {
    title, parent:'account',
    async show(ctx) {
      const result = await ctx.api(path);
      const data = result?.verification ?? result?.profile ?? result ?? {};
      const statuses = { not_submitted:'لم يُرسل', pending:'قيد المراجعة', approved:'معتمد',
        needs_more_info:'يحتاج استكمالًا', rejected:'غير معتمد', not_required:'غير مطلوب' };
      return surface(title, details([['الحالة',statuses[data.status] || text(data.status,'غير متاحة')],
        ['تاريخ الإرسال',data.submitted_at], ['تاريخ المراجعة',data.reviewed_at], ['ملاحظة',data.note]])
        + '<p>مراجعة الحالة متاحة هنا. تصوير الهوية والسيلفي المطلوبان للتوثيق من تطبيق عقاري.</p>'
        + links(['account-profile','بيانات الحساب'],[key === 'broker-verification' ? 'account-verification' : 'broker-verification',
          key === 'broker-verification' ? 'توثيق الحساب' : 'توثيق الدلال أو المكتب']));
    },
  });

  register('account-privacy', {
    title:'أمان الحساب والخصوصية', parent:'account',
    async show(ctx) {
      const user = await readUser(ctx);
      const limited = user.payment_only_receivable_id || user.temporary_account_suspension_id ||
        user.account_status && user.account_status !== 'active';
      const [overview, blocked, ticket] = await Promise.all([
        ctx.api('/account/deletion-overview?page=' + (erasurePages.get(ctx.root) ?? 1)),
        limited ? null : ctx.api('/account/blocked-users'),
        limited ? null : ctx.api('/account/deletion-request'),
      ]);
      const content = list(blocked,['users']).map(user => `<div class="web-row"><span>${esc(text(user.name,'حساب محظور'))}</span>
        ${id(user.id) ? button('unblock/' + id(user.id),'إلغاء الحظر') : ''}</div>`);
      return (limited ? '' : surface('الحسابات المحظورة',rows(content)))
        + surface('حذف الحساب','<p>الحذف مجاني. تبقى المستحقات والعقود قائمة، ويمكنك متابعة الحذف قبل السداد.</p>'
          + erasureOverview(overview, user)
          + '<div class="web-actions">'+button('erase-account','حذف الحساب نهائيًا','primary destructive')+web.publicPolicyLinks()+'</div>')
        + (limited ? '' : '<button type="button" class="secondary" data-ai-privacy>خصوصية المساعد الذكي</button>'
        + surface('طلب مراجعة حذف الحساب', ticket?.case_id
          ? details([['رقم الطلب',ticket.reference],['الحالة',ticket.status]]) + links(['platform/help-case/' + id(ticket.case_id),'تابع الطلب'])
          : form('deletion-review','<label>ملاحظة للدعم<textarea name="note" rows="3" maxlength="1000"></textarea></label>'
            + '<label class="platform-toggle"><input type="checkbox" name="confirmed" required> أطلب من الدعم مراجعة حذف حسابي</label>',
            'أرسل طلب المراجعة','إرسال الطلب يفتح مراجعة لدى الدعم.')));
    },
    async action(ctx, op) {
      if (op === 'erasure-previous' || op === 'erasure-next') {
        const current = erasurePages.get(ctx.root) ?? 1;
        erasurePages.set(ctx.root, Math.max(1, current + (op === 'erasure-next' ? 1 : -1)));
        return {reload:true};
      }
      if (op === 'erase-account') {
        let reference;
        p.confirmRemoval(ctx,{
          title:'حذف الحساب نهائيًا',label:'تأكيد حذف الحساب',
          description:'سيلغى دخولك وتزال بيانات هويتك من الحساب وتختفي إعلاناتك من العرض. تبقى المستحقات والعقود والحقوق القائمة بعد الحذف.',
          async perform() {
            const receipt=await ctx.api('/account',{method:'DELETE',body:{confirm_phrase:'حذف حسابي نهائيًا'}});
            if (!['account_deleted','access_revoked','personal_identity_erased','public_listings_archived'].every(key=>receipt?.[key] === true)) {
              throw p.valueError('تعذّر تأكيد حذف الحساب. تحقق من الاتصال ثم أعد المحاولة.');
            }
            reference = receipt.receipt_reference;
          },
          complete(current) {
            if (window.AqerAuth.endErasedAccount(ctx.scope) && current) window.aqUI.open('تم حذف حسابك نهائيًا',
              (reference ? '<p>مرجع الحذف <bdi>'+esc(reference)+'</bdi></p>' : '')
              + '<div class="web-actions">'+web.anchor('home','العودة للرئيسية','primary')+'</div>');
          },
        });
        return;
      }
      const match = /^unblock\/([1-9]\d{0,11})$/.exec(op);
      if (!match) return;
      await ctx.api('/users/' + match[1] + '/messaging-block',{method:'DELETE'});
      return { reload:true,message:'تم إلغاء الحظر.' };
    },
    async submit(ctx, op, input) {
      if (op !== 'deletion-review') return;
      if (!input.has('confirmed')) throw p.valueError('أكّد طلب المراجعة أولًا.');
      await ctx.api('/account/deletion-request',{method:'POST',body:{confirmed:true,note:plain(input,'note')}});
      return { reload:true,message:'أُرسل طلب المراجعة إلى الدعم.' };
    },
  });

  const preferenceLabels = {
    messages:'الرسائل', agreements:'الاتفاقات', listing_activity:'نشاط الإعلانات',
    discovery_alerts:'تنبيهات البحث', services:'الخدمات',
  };
  register('notification-preferences', {
    title:'تفضيلات الإشعارات', parent:'account',
    async show(ctx) {
      const values = await ctx.api('/notification-preferences');
      const checks = Object.entries(preferenceLabels).map(([name,label]) => `<label class="platform-toggle"><input type="checkbox"
        name="${name}"${values[name] === false ? '' : ' checked'}> ${label}</label>`).join('');
      const profile = await window.AqerWebPush?.settings();
      const push = profile?.push ? '<div class="web-actions">' +
        button('enable-web-push','فعّل تنبيهات هذا المتصفح') + button('disable-web-push','أوقف تنبيهات هذا المتصفح') + '</div>' : '';
      const telemetry = profile?.telemetry ? form('web-telemetry',
        '<label class="platform-toggle"><input type="checkbox" name="enabled"' + (profile.optedIn ? ' checked' : '') +
        '> أسمح بقياسات الاستخدام والأداء الاختيارية لهذا الحساب على هذا المتصفح</label>',
        'احفظ تفضيل القياسات', 'تُرسل قياسات عامة إلى Firebase دون أسماء أو نصوص الإشعارات.') : '';
      return surface('تفضيلات حسابك',form('preferences',checks,'احفظ التفضيلات',
        'تتعلق الاختيارات بأنواع الإشعارات التي يرسلها الخادم لحسابك.') + push + telemetry);
    },
    async action(_, op) {
      if (op === 'enable-web-push') {
        try { await window.AqerWebPush.enable(); }
        catch (_) { throw p.valueError('تعذّر تفعيل تنبيهات المتصفح. تحقق من الإذن أو افتح سجل إشعارات الحساب.'); }
        return {message:'فُعّلت تنبيهات هذا المتصفح.'};
      }
      if (op === 'disable-web-push') {
        try { await window.AqerWebPush.disable(); }
        catch (_) { throw p.valueError('تعذّر تأكيد إلغاء تسجيل التنبيهات. تحقق من الاتصال وأعد المحاولة.'); }
        return {message:'أُوقفت تنبيهات هذا المتصفح.'};
      }
    },
    async submit(ctx, op, input) {
      if (op === 'web-telemetry') {
        if (!ctx.active() || !window.AqerWebPush?.setTelemetryOptIn(input.has('enabled'))) {
          throw p.valueError('تعذّر حفظ تفضيل القياسات في هذا المتصفح.');
        }
        return { message:'حُفظ تفضيل القياسات في هذا المتصفح.' };
      }
      if (op !== 'preferences') return;
      const values = Object.fromEntries(Object.keys(preferenceLabels).map(key => [key,input.has(key)]));
      await ctx.api('/notification-preferences',{method:'PATCH',body:values});
      return { message:'حُفظت تفضيلات إشعارات الحساب.' };
    },
  });

  const theme = name => {
    document.documentElement.dataset.theme = ['light','dark'].includes(name) ? name : 'system';
  };
  try { theme(localStorage.getItem('aqer.web.theme')); } catch { theme('system'); }
  register('appearance', {
    title:'المظهر',parent:'account',authorized:false,
    show() {
      const selected = document.documentElement.dataset.theme;
      return surface('مظهر الموقع',form('appearance','<label>الألوان<select name="theme">'
        + [['system','حسب إعداد الجهاز'],['light','فاتح'],['dark','داكن']].map(([value,label]) =>
          `<option value="${value}"${value === selected ? ' selected' : ''}>${label}</option>`).join('')
        + '</select></label>','احفظ المظهر'));
    },
    submit(ctx, op, input) {
      if (op !== 'appearance') return;
      const selected = plain(input,'theme');
      if (!['system','light','dark'].includes(selected)) return;
      theme(selected);
      localStorage.setItem('aqer.web.theme',selected);
      return { message:'حُفظ المظهر.' };
    },
  });
})();
