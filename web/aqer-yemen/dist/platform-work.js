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
    advertiser_name:'المعلن', property_title:'الإعلان', confirmed_at:'وقت التأكيد', note:'الملاحظة', purpose:'الغرض', version:'الإصدار',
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
  const brokerMonth = /^\d{4}-(?:0[1-9]|1[0-2])$/;
  const metric = new Intl.NumberFormat('ar-YE-u-nu-latn',{maximumFractionDigits:2});
  const localDate = new Intl.DateTimeFormat('ar-YE-u-nu-latn',{dateStyle:'medium',timeZone:'Asia/Aden'});
  function displayedDate(value) {
    const time=Date.parse(value);
    return Number.isFinite(time) ? localDate.format(time) : '';
  }
  const monthKey = value => brokerMonth.test(value ?? '') ? value : '';
  function brokerCards(achievements) {
    const first=id(achievements?.first_confirmed_deal_id), month=monthKey(achievements?.inquiries_month);
    const count = key => Number.isInteger(achievements?.[key]) && achievements[key]>=0 ? metric.format(achievements[key]) : 'عرض التفاصيل';
    const cards=[
      ['أول صفقة مؤكدة',displayedDate(achievements?.first_confirmed_at)||'عرض التفاصيل',first?'platform/broker-deal/'+first:'broker-first-deal'],
      ['تقييمات العملاء',count('customer_ratings_count'),'broker-ratings'],
      ['استفسارات على إعلاناتك',[month,count('listing_inquiries_this_month')].filter(Boolean).join(' · '),
        month?'platform/broker-inquiries/'+month:'broker-inquiries-current'],
      ['العقارات المكتملة',count('completed_properties_count'),'completed-properties'],
    ];
    return surface('إنجازاتك',`<div class="broker-achievements">
      <div class="broker-achievement-rail" aria-label="بطاقات إنجازاتك">${cards.map(([label,value,route],index)=>
        `<a class="broker-achievement-card" href="#${esc(route)}" ${route.startsWith('platform/')?'data-web-detail':'data-view'}="${esc(route)}" data-achievement="${index}"><strong>${esc(label)}</strong><span>${esc(value)}</span></a>`).join('')}</div>
      <div class="home-rotation-controls" aria-label="التنقل بين إنجازاتك">${cards.map(([label],index)=>
        `<button type="button" class="rotation-dot" data-achievement-nav="${index}" aria-label="${esc(label)}" aria-pressed="${index===0}"></button>`).join('')}</div></div>`);
  }
  function connectBrokerCards(root) {
    const slides=root.querySelector('.broker-achievement-rail');
    if (!slides) return;
    const cards=[...slides.children], controls=[...root.querySelectorAll('[data-achievement-nav]')];
    slides.addEventListener('scroll',()=>{
      const start=slides.getBoundingClientRect().right;
      const nearest=cards.reduce((a,b)=>Math.abs(b.getBoundingClientRect().right-start)<Math.abs(a.getBoundingClientRect().right-start)?b:a);
      controls.forEach((control,index)=>control.setAttribute('aria-pressed',String(nearest===cards[index])));
    },{passive:true});
    controls.forEach((control,index)=>control.addEventListener('click',()=>cards[index].scrollIntoView({inline:'start',block:'nearest'})));
  }

  register('broker-first-deal',{
    title:'أول صفقة مؤكدة',parent:'broker-live',
    async show(ctx) {
      const {achievements}=await ctx.api('/broker/workspace');
      const first=id(achievements?.first_confirmed_deal_id);
      return surface('أول صفقة مؤكدة',first?links(['platform/broker-deal/'+first,'تفاصيل أول صفقة'])
        : web.notice(achievements?.first_confirmed_deal ? 'للصفقة التاريخية سجل مؤكد من دون وقت تأكيد يحدد ترتيبها.' : 'لا توجد صفقات مؤكدة لهذا الحساب.'));
    },
  });
  register('broker-ratings',{
    title:'تقييمات العملاء',parent:'broker-live',
    async show(ctx) {
      const data=await ctx.api('/broker/achievements/ratings');
      if (!Number.isFinite(data?.average) || !Number.isInteger(data?.count) || !Array.isArray(data?.latest)) throw p.valueError('تعذّر تأكيد ملخص التقييمات.');
      return surface('تقييمات العملاء',details([['متوسط التقييم',metric.format(data.average)+' / 5'],['عدد التقييمات',metric.format(data.count)]])
        + rows(data.latest.map(item=>row(text(item.rater_name,'عميل'),[metric.format(item.rating)+' / 5',text(item.comment),displayedDate(item.created_at)].filter(Boolean).join(' · '))
          + (id(item.id) ? links(['platform/report-rating/'+id(item.id),'أبلغ عن التقييم']) : ''))));
    },
  });
  const inquiryPages=new WeakMap();
  const inquiries={
    title:'استفسارات على إعلاناتك',parent:'broker-live',
    async show(ctx) {
      const page=inquiryPages.get(ctx.root)?.page ?? 1;
      const filter=ctx.id?'&month='+encodeURIComponent(ctx.id):'';
      const result=await ctx.raw('/broker/achievements/inquiries?page='+page+filter);
      const {month,last_page:last,current_page:current,total}=result?.meta ?? {};
      if (!monthKey(month) || ctx.id && ctx.id!==month || current!==page || !Number.isInteger(last)
        || last<1 || !Number.isInteger(total) || !Array.isArray(result?.data)) throw p.valueError('تعذّر تأكيد فترة الاستفسارات.');
      inquiryPages.set(ctx.root,{page,last});
      return surface('استفسارات على إعلاناتك',`<p class="web-meta">شهر <bdi>${esc(month)}</bdi> بتوقيت اليمن · ${metric.format(total)} استفسار</p>`
        + rows(result.data.filter(item=>id(item.thread_id)).map(item=>`<div class="web-row"><span><strong>${esc(text(item.property_title,'إعلان'))}</strong>
        <small>${esc([text(item.customer_name),displayedDate(item.created_at)].filter(Boolean).join(' · '))}</small><small>${esc(text(item.body))}</small></span>
        ${p.documentLink('platform/message/'+id(item.thread_id),'فتح المحادثة','secondary')}</div>`))
        + (last>1?'<div class="web-actions">'+(page>1?button('inquiries-prev','السابق'):'')+(page<last?button('inquiries-next','التالي'):'')+'</div>':''));
    },
    action(ctx,op) {
      const state=inquiryPages.get(ctx.root);
      if (!state || !['inquiries-prev','inquiries-next'].includes(op)) return;
      state.page=Math.max(1,Math.min(state.last,state.page+(op==='inquiries-next'?1:-1)));
      return {reload:true};
    },
  };
  register('broker-inquiries-current',inquiries);
  register('broker-inquiries',{...inquiries,detail:true,keyPattern:brokerMonth});

  const workGroups = [
    ['لوحة الدلال',['broker-live','عمل الدلال'],['broker-clients','العملاء'],['broker-stock','توفر العقارات'],
      ['broker-history','نشاط الدلال والصفقات'],['broker-dues','مستحقات الدلال']],
    ['حسابي',['payments-live','مدفوعاتي'],['account-dues','الحساب المالي'],['agreements-live','الاتفاقات'],['rentals-live','عقود الإيجار']],
  ];
  register('work-center',{
    title:'مساحات العمل والحساب',parent:'account',authorized:false,
    show() {
      const admin = window.AqerAdmin?.entry();
      return (admin ? surface('مساحة الإدارة','<div class="web-actions">' + admin + '</div>') : '')
        + '<div class="platform-grid">' + workGroups.map(([title,...items]) => surface(title,
        '<p class="web-meta">تعتمد السجلات على صلاحية حسابك لدى خادم الاختبار.</p>' + links(...items))).join('') + '</div>';
    },
  });

  const registries = [
    ['broker-live','لوحة عمل الدلال','/broker/workspace',['statistics','summary'],null],
    ['broker-clients','عملاء الدلال','/broker/customers',['customers','items'],'broker-client'],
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
        return (key==='broker-live'?brokerCards(data?.achievements):'')
          + surface(title,summary + (list(data,slots).length || !summary ? entries : '') + links(['work-center','مساحات العمل'])
          + '<div class="web-actions">' + button('reload','حدّث البيانات') + '</div>');
      },
      after(_ctx,slot) { if (key==='broker-live') connectBrokerCards(slot); },
    });
  }

  register('payments-live', {
    title:'مدفوعاتي', parent:'account',
    async show(ctx) {
      const data = await ctx.api('/finance/payments/mine');
      const entries = list(data, ['payments','items']).length
        ? recordList(data, ['payments','items'], 'payment-proof')
        : web.notice('لا توجد مدفوعات مسجّلة في حسابك.');
      return surface('مدفوعاتي', entries
        + '<div class="web-actions">' + button('reload','حدّث البيانات') + '</div>');
    },
  });

  const stockPage = new WeakMap();
  function availability(onlyDue) {
    const endpoint = '/broker/listings/availability';
    return {
      title:'توفر العقارات',parent:'work-center',
      async show(ctx) {
        const page = stockPage.get(ctx.root) || 1;
        const response = await ctx.raw(endpoint+'?page='+page+'&per_page=25'+(onlyDue?'&only_due=1':''));
        const items = list(response?.data,['listings','items','properties']);
        return surface('توفر العقارات',links([onlyDue?'broker-stock':'broker-stock-due',onlyDue?'كل الإعلانات':'المستحقة للتحديث']) +
          rows(items.map(item => {
            const key = id(item.id), closure = item.purpose === 'rent' ? 'rented' : item.purpose === 'sale' ? 'sold' : '';
            return '<div class="web-row"><span><strong>'+esc(text(item.title,'إعلان'))+'</strong><small>'+
              esc(item.needs_confirmation ? 'يحتاج تأكيد التوفر' : displayedDate(item.due_at))+'</small></span>' +
              (key ? button('stock-available/'+key,'ما زال متاحًا') : '') +
              (key && closure ? button('stock-'+closure+'/'+key,closure==='sold'?'تم البيع':'تم التأجير') : '')+'</div>';
          })) + '<div class="web-actions">'+(page>1?button('stock-prev','السابق'):'')+
          (page<Number(response?.meta?.last_page)?button('stock-next','التالي'):'')+'</div>');
      },
      async action(ctx,op) {
        if (['stock-prev','stock-next'].includes(op)) {
          stockPage.set(ctx.root,Math.max(1,(stockPage.get(ctx.root)||1)+(op==='stock-next'?1:-1)));
          return {reload:true};
        }
        const match = /^stock-(available|sold|rented)\/([1-9]\d{0,11})$/.exec(op);
        if (!match) return;
        const [,state,key] = match;
        if (state!=='available' && !window.confirm(state==='sold'?'هل تم بيع العقار؟':'هل تم تأجير العقار؟')) return;
        const result = await ctx.api(endpoint,{method:'POST',body:{state,property_ids:[Number(key)]}});
        if (result?.state !== state || !(result.property_ids || []).some(value => String(value)===key)) {
          throw p.valueError('تعذّر تأكيد تحديث العقار. حدّث القائمة قبل إعادة المحاولة.');
        }
        return {reload:true,message:'حُدّثت حالة العقار.'};
      },
    };
  }
  register('broker-stock',availability(false));
  register('broker-stock-due',availability(true));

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
      const payments = key === 'receivable' ? list(result?.payments).filter(payment => id(payment.id)) : [];
      const oldPayment = key === 'receivable' ? id(result?.payment?.id ?? result?.latest_payment?.id) : '';
      const settled = key === 'receivable' && record?.status === 'paid' && (record.remaining_amount === 0 || /^0(?:\.0{1,2})?$/.test(record.remaining_amount));
      const currencies={YER:'ريال',YER_NEW:'ريال يمني جديد',SAR:'ريال سعودي',USD:'دولار أمريكي'};
      return surface(text(record?.title, key==='broker-deal'?record?.property_title:null,title),
        (settled ? '<p class="web-status"><strong>'+esc(metric.format(0)+' '+(currencies[record.currency]||text(record.currency)))+'</strong> · تم سداد مستحق المنصة</p>' : '')
        +(facts(record) || web.notice('لم يُرجع الخادم حقولًا قابلة للعرض.')))
        + (key === 'staff-task' ? surface('متابعة المهمة', '<div class="web-actions">' + button('claim-task','استلم المهمة','primary')
          + button('release-task','أعد المهمة إلى قائمة الفريق') + '</div>') : '')
        + (key === 'broker-client' ? surface('ملاحظة المتابعة',form('update-note',
          p.paragraph('ملاحظة خاصة','private_note',1500,text(record?.private_note)),'احفظ الملاحظة')) : '')
        + (key === 'admin-listing' ? surface('مراجعة الإعلان', '<div class="web-actions">' + button('start-review','ابدأ المراجعة','primary') + '</div>') : '')
        + (payments.length ? links(...payments.map(payment => [
          `platform/payment-proof/${id(payment.id)}-${ctx.id}`,
          ['متابعة إثبات السداد',text(payment.reference)].filter(Boolean).join(' · '),
        ])) : oldPayment ? links(['platform/payment-proof/'+oldPayment,'متابعة إثبات السداد']) : '')
        + (['agreement','rental','receivable'].includes(key) ? web.financialDisclosureLink?.() ?? '' : '')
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
    keyPattern:/^[1-9]\d{0,11}(?:-[1-9]\d{0,11})?$/,
    async show(ctx) {
      const [paymentId, receivableId] = ctx.id.split('-');
      const data = receivableId ? await ctx.api('/finance/receivables/'+receivableId) : await ctx.api('/finance/payments/mine');
      const payment = list(data,['payments','items']).find(item => id(item.id) === paymentId);
      const back = receivableId ? links(['platform/receivable/'+receivableId,'تفاصيل المستحق']) : links(['payments-live','مدفوعاتي']);
      if (!payment) return surface('عملية السداد',web.notice('العملية غير موجودة في سجل السداد المعني.') + back);
      const canSubmit = payment.can_submit_proof === true || ['waiting_payment','correction_required',
        'awaiting_proof','pending_payment','pending','proof_rejected','rejected'].includes(payment.status);
      return surface('إثبات السداد',facts(payment)
        + (canSubmit ? form('upload-proof','<label>صورة الإثبات<input type="file" name="proof" required accept="image/jpeg,image/png,image/webp"></label>'
          + p.field('اسم المُرسل','sender_name',{max:160})
          + p.field('رقم المُرسل عند طلبه','sender_phone',{type:'tel',max:40}),
          'أرسل إثبات العملية', 'يرتبط هذا المرفق بعملية سداد قائمة في حسابك.') : web.notice('رفع الإثبات غير متاح في حالة العملية الحالية.'))
        + back);
    },
    async submit(ctx,op,input) {
      if (op !== 'upload-proof') return;
      const file = input.get('proof');
      if (!file?.size || file.size > 10 * 1024 * 1024 || !/^image\/(jpeg|png|webp)$/.test(file.type)) {
        throw p.valueError('أرفق صورة JPEG أو PNG أو WebP بحجم يصل إلى 10 ميغابايت.');
      }
      const body = new FormData();
      body.append('proof',file);
      for (const key of ['sender_name','sender_phone']) {
        const value = plain(input,key);
        if (value) body.append(key,value);
      }
      const [paymentId] = ctx.id.split('-');
      await ctx.api('/finance/payments/' + paymentId + '/proof',{method:'POST',body});
      return {reload:true,message:'أُرسل الإثبات للمراجعة.'};
    },
  });
})();
