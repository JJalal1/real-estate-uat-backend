(() => {
  'use strict';

  const p = window.AqerPlatform, web = window.AqerWeb;
  const { register, surface, links, text, details, rows, row, list, id, button, form, plain, esc } = p;
  const support = '/admin/workspace';
  const readableFields = {
    status:'الحالة', reference:'المرجع', title:'العنوان', name:'الاسم', reason:'السبب', decision:'القرار',
    description:'الوصف', summary:'الملخص', governorate:'المحافظة', created_at:'تاريخ الإنشاء', updated_at:'آخر تحديث',
    due_at:'موعد الاستحقاق', currency:'العملة', amount:'المبلغ', remaining_amount:'المتبقي', paid_amount:'المدفوع',
    open_cases:'القضايا المفتوحة', open_tasks:'المهام المفتوحة', pending_reviews:'المراجعات المعلقة',
    active_listings:'الإعلانات النشطة', pending_listings:'الإعلانات للمراجعة', listings:'الإعلانات',
    listings_pending:'الإعلانات للمراجعة', users:'الحسابات', completed_deals:'الصفقات المكتملة',
    pending_count:'قيد الانتظار', count:'العدد', total:'الإجمالي', unread_count:'غير مقروء',
    scope:'النطاق', action:'الإجراء', kind:'النوع', stage:'المرحلة', role:'الدور', priority:'الأولوية',
    account_status:'حالة الحساب', payment_status:'حالة السداد', moderation_status:'حالة المراجعة',
    actor_name:'المسؤول', assignee_name:'المكلّف', customer_name:'العميل', buyer_name:'المشتري',
    advertiser_name:'المعلن', note:'الملاحظة', purpose:'الغرض', version:'الإصدار',
    monthly_rent:'الإيجار الشهري', price:'السعر', start_date:'تاريخ البداية', end_date:'تاريخ النهاية',
  };
  const displayValue = value => ['string','number','boolean'].includes(typeof value) ? String(value) : '';
  function facts(data) {
    const source = data && typeof data === 'object' && !Array.isArray(data) ? data : {};
    const mapped = Object.entries(readableFields).filter(([key]) => displayValue(source[key]) !== '')
      .map(([key,label]) => [label,displayValue(source[key])]);
    return mapped.length ? details(mapped) : '';
  }
  const recordList = (data, slots, detailType) => {
    const source = list(data,slots);
    return rows(source.map(item => {
      const record = id(item.id ?? item.task_id ?? item.thread_id ?? item.receivable_id);
      return row(text(item.title,item.name,item.customer_name,item.property?.title,item.reference,record ? 'سجل ' + record : 'سجل'),
        text(item.status,item.stage,item.state,item.note,item.created_at),
        detailType && record ? 'platform/' + detailType + '/' + record : '');
    }));
  };

  const workGroups = [
    ['لوحة الدلال',['broker-live','عمل الدلال'],['broker-clients','العملاء'],['broker-stock','توفر العقارات'],
      ['broker-history','نشاط الدلال والصفقات'],['broker-dues','مستحقات الدلال']],
    ['مركز الدعم',['staff-tasks','مهام الدعم'],['staff-messages','التواصل الداخلي'],['staff-members','فريق الدعم'],
      ['staff-log','سجل العمل'],['staff-reports','بلاغات الدعم'],['staff-receivables','متابعة المستحقات']],
    ['لوحة الإدارة',['admin-live','مؤشرات الإدارة'],['manager-live','المدير العام'],['manager-decisions','قرارات الإدارة'],
      ['admin-review','مراجعة الإعلانات'],['admin-identity','توثيق الحسابات'],['admin-broker-identity','توثيق الدلالين'],
      ['admin-users-live','حسابات وصلاحيات'],['admin-settings-live','إعدادات المنصة'],
      ['admin-regions-live','المناطق'],['admin-audit-live','سجل التدقيق'],['admin-finance-live','مالية الإدارة']],
    ['حسابي',['payments-live','مدفوعاتي'],['account-dues','الحساب المالي'],['agreements-live','الاتفاقات'],['rentals-live','عقود الإيجار']],
  ];
  register('work-center',{
    title:'مساحات العمل والحساب',parent:'account',authorized:false,
    show() {
      return '<div class="platform-grid">' + workGroups.map(([title,...items]) => surface(title,
        '<p class="web-meta">تعتمد السجلات على صلاحية حسابك لدى خادم الاختبار.</p>' + links(...items))).join('') + '</div>';
    },
  });

  const registries = [
    ['broker-live','لوحة عمل الدلال','/broker/workspace',['statistics','summary'],null],
    ['broker-clients','عملاء الدلال','/broker/customers',['customers','items'],'broker-client'],
    ['broker-stock','توفر العقارات','/broker/listings/availability',['listings','items','properties'],null],
    ['broker-history','نشاط الدلال والصفقات','/broker/activity',['deals','items'],'broker-deal'],
    ['broker-dues','مستحقات الدلال','/broker/finance',['receivables','dues','items'],'receivable'],
    ['staff-tasks','مهام الدعم',support + '/tasks',['tasks','items'],'staff-task'],
    ['staff-members','حسابات فريق الدعم',support + '/staff',['staff','users','items'],null],
    ['staff-log','سجل عمل الدعم','/admin/support/worklog',['rows','events','items'],null],
    ['staff-reports','بلاغات الدعم','/admin/support/cases',['cases','items'],null],
    ['staff-receivables','متابعة المستحقات',support + '/receivables',['receivables','items'],'receivable'],
    ['staff-messages','التواصل الداخلي',support + '/staff-messages',['threads','items'],'staff-thread'],
    ['admin-live','لوحة الإدارة','/admin/dashboard',['stats','items'],null],
    ['manager-live','لوحة المدير العام',support + '/general-manager/operations',['decisions','items'],'manager-decision'],
    ['manager-decisions','قرارات المدير العام',support + '/general-manager/decisions',['decisions','items'],'manager-decision'],
    ['admin-review','قائمة مراجعة الإعلانات','/admin/listing-review/queue',['items','listings','properties'],'admin-listing'],
    ['admin-identity','مراجعة توثيق الحسابات','/admin/account-verifications',['items','users','profiles'],null],
    ['admin-broker-identity','مراجعة توثيق الدلالين','/admin/broker-account-verifications',['items','users','profiles'],null],
    ['admin-users-live','الحسابات والأدوار','/admin/access/users',['users','items'],null],
    ['admin-settings-live','إعدادات المنصة','/admin/settings',['settings','items'],null],
    ['admin-regions-live','إدارة المناطق','/admin/regions/governorates',['governorates','regions','items'],null],
    ['admin-audit-live','سجل التدقيق','/admin/access/audit-logs',['logs','items'],null],
    ['admin-finance-live','مالية الإدارة','/admin/finance/summary',['receivables','items'],'receivable'],
    ['payments-live','مدفوعاتي','/finance/payments/mine',['payments','items'],'payment-proof'],
    ['account-dues','الحساب المالي','/finance/account',['receivables','items'],'receivable'],
    ['agreements-live','اتفاقات حسابي','/agreements/mine',['agreements','items'],'agreement'],
    ['rentals-live','عقود الإيجار','/rental-contracts/mine',['contracts','items'],'rental'],
  ];
  for (const [key,title,path,slots,detailType] of registries) {
    register(key,{
      title,parent:'work-center',
      async show(ctx) {
        const data = await ctx.api(path);
        const summary = facts(data?.summary ?? data?.statistics ?? data?.stats ?? data?.counts ?? data?.metrics ?? data);
        const entries = recordList(data,slots,detailType);
        return surface(title,summary + (list(data,slots).length || !summary ? entries : '') + links(['work-center','مساحات العمل'])
          + '<div class="web-actions">' + button('reload','حدّث البيانات') + '</div>');
      },
    });
  }

  const records = [
    ['broker-client','بيانات متابعة العميل','/broker/customers/{id}/followup','broker-clients','customer'],
    ['broker-deal','تفاصيل صفقة الدلال','/broker/deals/{id}','broker-history','deal'],
    ['staff-task','تفاصيل مهمة الدعم',support + '/tasks/{id}','staff-tasks','task'],
    ['manager-decision','تفاصيل قرار الإدارة',support + '/general-manager/decisions/{id}','manager-decisions','decision'],
    ['admin-listing','تفاصيل مراجعة الإعلان','/admin/listing-review/listings/{id}','admin-review','property'],
    ['agreement','تفاصيل الاتفاق','/agreements/{id}','agreements-live','agreement'],
    ['rental','تفاصيل عقد الإيجار','/rental-contracts/{id}','rentals-live','contract'],
    ['receivable','تفاصيل المستحق','/finance/receivables/{id}','account-dues','receivable'],
  ];
  for (const [key,title,endpoint,parent,unwrap] of records) register(key,{
    title,parent,detail:true,
    async show(ctx) {
      const result = await ctx.api(endpoint.replace('{id}',ctx.id));
      const record = result?.[unwrap] ?? result;
      return surface(text(record?.title,title),facts(record) || web.notice('لم يُرجع الخادم حقولًا قابلة للعرض.'))
        + (key === 'staff-task' ? surface('متابعة المهمة', '<div class="web-actions">' + button('claim-task','استلم المهمة','primary')
          + button('release-task','أعد المهمة إلى قائمة الفريق') + '</div>') : '')
        + (key === 'broker-client' ? surface('ملاحظة المتابعة',form('update-note',
          p.paragraph('ملاحظة خاصة','private_note',1500,text(record?.private_note)),'احفظ الملاحظة')) : '')
        + (key === 'admin-listing' ? surface('مراجعة الإعلان', '<div class="web-actions">' + button('start-review','ابدأ المراجعة','primary') + '</div>') : '')
        + (key === 'receivable' && id(result?.payment?.id ?? result?.latest_payment?.id) ? links(
          ['platform/payment-proof/' + id(result?.payment?.id ?? result?.latest_payment?.id),'متابعة إثبات السداد']) : '')
        + links([parent,'ارجع إلى السجل']);
    },
    async action(ctx,op) {
      if (key === 'staff-task' && ['claim-task','release-task'].includes(op)) {
        await ctx.api(support + '/tasks/' + ctx.id + (op === 'claim-task' ? '/claim' : '/release'),{method:'POST',body:{}});
        return {reload:true,message:'حُدّثت المهمة.'};
      }
      if (key === 'admin-listing' && op === 'start-review') {
        await ctx.api('/admin/listing-review/listings/' + ctx.id + '/start',{method:'POST',body:{}});
        return {reload:true,message:'تم بدء المراجعة.'};
      }
    },
    async submit(ctx,op,input) {
      if (key !== 'broker-client' || op !== 'update-note') return;
      await ctx.api(endpoint.replace('{id}',ctx.id),{method:'PATCH',body:{private_note:plain(input,'private_note')}});
      return {reload:true,message:'حُفظت ملاحظة المتابعة.'};
    },
  });

  register('staff-thread',{
    detail:true,title:'محادثة الفريق',parent:'staff-messages',
    async show(ctx) {
      const data = await ctx.api(support + '/staff-messages/' + ctx.id);
      const thread = data?.thread ?? data;
      const items = list(data?.messages ?? thread?.messages,['items']);
      const messages = items.map(m => row(text(m.sender_name,m.sender?.name,'الفريق'),text(m.body,m.message)));
      return surface('محادثة الفريق',rows(messages) + form('staff-reply',p.paragraph('رسالة للفريق','body',2000),'أرسل')
        + links(['staff-messages','كل محادثات الفريق']));
    },
    async submit(ctx,op,input) {
      if (op !== 'staff-reply') return;
      const body = plain(input,'body');
      if (!body) throw p.valueError('اكتب الرسالة.');
      await ctx.api(support + '/staff-messages/' + ctx.id,{method:'POST',body:{body}});
      return {reload:true,message:'أُرسلت الرسالة للفريق.'};
    },
  });

  register('payment-proof',{
    detail:true,title:'إثبات السداد',parent:'payments-live',
    async show(ctx) {
      const data = await ctx.api('/finance/payments/mine');
      const payment = list(data,['payments','items']).find(item => id(item.id) === ctx.id);
      if (!payment) return surface('عملية السداد',web.notice('العملية غير موجودة في قائمة مدفوعات الحساب.') + links(['payments-live','مدفوعاتي']));
      const canSubmit = payment.can_submit_proof === true || ['awaiting_proof','pending_payment','pending','proof_rejected','rejected'].includes(payment.status);
      return surface('إثبات السداد',facts(payment)
        + (canSubmit ? form('upload-proof','<label>صورة الإثبات<input type="file" name="proof" required accept="image/jpeg,image/png,image/webp"></label>'
          + p.field('اسم المُرسل','sender_name',{max:160})
          + p.field('رقم المُرسل عند طلبه','sender_phone',{type:'tel',max:40}),
          'أرسل إثبات العملية', 'يرتبط هذا المرفق بعملية سداد قائمة في حسابك.') : web.notice('رفع الإثبات غير متاح في حالة العملية الحالية.'))
        + links(['payments-live','مدفوعاتي']));
    },
    async submit(ctx,op,input) {
      if (op !== 'upload-proof') return;
      const file = input.get('proof');
      if (!file?.size || file.size > 10 * 1024 * 1024 || !/^image\/(jpeg|png|webp)$/.test(file.type)) {
        throw p.valueError('أرفق صورة JPEG أو PNG أو WebP بحجم يصل إلى ١٠ ميغابايت.');
      }
      const body = new FormData();
      body.append('proof',file);
      for (const key of ['sender_name','sender_phone']) {
        const value = plain(input,key);
        if (value) body.append(key,value);
      }
      await ctx.api('/finance/payments/' + ctx.id + '/proof',{method:'POST',body});
      return {reload:true,message:'أُرسل الإثبات للمراجعة.'};
    },
  });
})();
