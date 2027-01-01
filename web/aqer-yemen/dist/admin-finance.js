(() => {
  'use strict';
  const a=window.AqerAdmin,p=window.AqerPlatform,web=window.AqerWeb;
  const {register,collection,section,table,list,facts,select,field,checkbox,note,actionForm,actions,routeLink,cards,stats,caption}=a;
  const {text,id,plain,form,button,valueError}=p;
  const finance='/admin/finance', support=a.rootPath, group='admin-cash';
  const access=['finance.view','@manager'];
  const periods=[['day','اليوم'],['7d','آخر 7 أيام'],['30d','آخر 30 يومًا'],['all','كل الفترات']];
  const markets=[['','كل الأغراض'],['sale','بيع'],['rent','إيجار']];
  const ledger=[
    ['deals','الصفقات'],['payments','الإيصالات والمدفوعات'],['receivables','المستحقات'],
    ['overdue','المتأخرات'],['holds','القيود'],['refunds','الاستردادات'],['disputes','النزاعات'],['audit_log','سجل العمليات المالية'],
  ];
  const selection={defaults:{period:'30d',ledger:'payments'},filterKeys:['period','transaction_type','debtor_group','ledger','governorate_id','receivable_status']};
  const stateFor=ctx=>a.pages(ctx,selection);
  const conditions = state=>new URLSearchParams(Object.entries(state).filter(([key,value])=>key!=='page'&&key!=='ledger'&&Boolean(value)));
  const summaryLabels=[
    ['confirmed_collections','المقبوض المؤكد'],['confirmed_amount','المقبوض المؤكد'],['total_confirmed','المقبوض المؤكد'],
    ['deals_count','الصفقات المكتملة'],['confirmed_deals','الصفقات المكتملة'],['open_receivables','المستحقات القائمة'],
    ['outstanding_total','المستحق القائم الآن'],['pending_payments','مدفوعات للمراجعة'],['overdue_count','المستحقات المتأخرة'],
    ['refunds_count','الاستردادات'],['disputes_count','النزاعات'],['active_holds','القيود النشطة'],
  ];
  const datasets = new WeakMap();
  const transferKeys = new WeakMap();

  function metricValue(value) {
    if (typeof value === 'number' || typeof value === 'string') return value;
    if (!value || Array.isArray(value)) return undefined;
    return Object.entries(value).filter(([key,total])=>/^(YER|YER_NEW|USD|SAR)$/.test(key)&&Number.isFinite(Number(total)))
      .map(([key,total])=>new Intl.NumberFormat('ar-YE-u-nu-latn').format(Number(total))+' '+key).join(' · ') || undefined;
  }
  function filters(state,governorates,includeLedger) {
    return select('الفترة','period',periods,state.period)
      + select('نوع الصفقة','transaction_type',markets,state.transaction_type)
      + select('الطرف المستحق عليه','debtor_group',[['','الكل'],['broker','الدلال'],['user','المستخدم']],state.debtor_group)
      + (governorates.length ? select('المحافظة','governorate_id',[['','كل المحافظات'],...governorates.filter(row=>id(row.id)).map(row=>[id(row.id),text(row.name_ar,row.name)])],state.governorate_id) : '')
      + select('حالة المستحق','receivable_status',[['','الكل'],['open','مفتوح'],['under_review','قيد المراجعة'],['overdue','متأخر'],['disputed','متنازع عليه']],state.receivable_status)
      + (includeLedger ? select('السجل المالي','ledger',ledger,state.ledger) : '');
  }
  const financeColumns=[
    ['السجل',row=>text(row.reference,row.property_title,row.title,row.action,row.debtor_name,'عملية')],
    ['الطرف',row=>text(row.debtor_name,row.payer_name,row.buyer_name,row.actor_name)],
    ['المبلغ',row=>text(row.remaining_amount,row.required_amount,row.amount,row.base_amount)],
    ['العملة','currency'],['الحالة',row=>text(row.status,row.transaction_type),'status'],
    ['الوقت',row=>text(row.created_at,row.frozen_at,row.due_at),'date'],
  ];
  const destination = key=>key==='payments'?'admin-payment':['receivables','overdue'].includes(key)?'admin-receivable'
    :key==='disputes'?'admin-post-erasure-dispute':'';
  const finRows = (rows,key) => table(rows,financeColumns,{detail:destination(key),
    idFrom:row=>key==='payments'?row.payment_id??row.id:key==='disputes'?(row.post_erasure===true?row.id:null):row.receivable_id??row.id});

  register('admin-cash',{
    title:'المالية',group,requires:access,
    async show(ctx) {
      const state = stateFor(ctx);
      const wrap = await ctx.api(finance+'/workspace?'+conditions(state));
      let regions=list(wrap,'governorates');
      if (!regions.length) {
        try { const choices=await ctx.api('/admin/regions/governorates'); regions=list(choices,'governorates'); } catch {}
      }
      const summary=wrap?.summary??{};
      const collection=wrap?.collection ?? {};
      const metrics=[['المقبوض المؤكد',metricValue(collection.confirmed_amounts),'admin-finance-ledger'],
        ['المستحق القائم الآن',metricValue(collection.outstanding_amounts),'admin-receivables'],
        ['على الدلالين',metricValue(collection.outstanding_broker_amounts),'admin-receivables'],
        ['على المستخدمين',metricValue(collection.outstanding_user_amounts),'admin-support-receivables'],
        ...summaryLabels.map(([key,label])=>[label,metricValue(summary[key]), key.includes('receivable')?'admin-receivables':'admin-finance-ledger'])];
      const waiting=list(wrap?.collection,'unassigned','unassigned_receivables','needs_assignment');
      return section('الملخص المالي',form('filter',filters(state,regions,false),'تصفية المالية') + stats(metrics)
        + cards([['admin-finance-ledger','الصفقات والإيصالات والعمليات'],['admin-receivables','متابعة المستحقات'],['admin-unassigned','مستحقات تنتظر الإسناد'],['admin-payment-methods','طرق الدفع']]))
        + section('إيصالات حديثة',finRows(list(wrap,'payments').slice(0,8),'payments'))
        + (waiting.length ? section('مستحقات تنتظر الإسناد',finRows(waiting.slice(0,8),'receivables')) : '');
    },
    submit(ctx,op,input) {
      if(op==='filter') return a.fillQuery(ctx,input,selection);
    },
  });
  for(const [key,title,source] of [['admin-finance-ledger','السجلات المالية',''],['admin-receivables','متابعة المستحقات','receivables'],['admin-unassigned','مستحقات تنتظر الإسناد','unassigned']]) {
    register(key,{
      title,group,parent:'admin-cash',requires:access,
      async show(ctx) {
        const state=stateFor(ctx);
        const data=await ctx.api(finance+'/workspace?'+conditions(state));
        const selected=source||state.ledger||'payments';
        const overview=selected==='unassigned' ? await ctx.api(a.executivePath+'/operations?'+new URLSearchParams({
          period: ['day','7d','30d'].includes(state.period)?state.period:'30d',
          ...(id(state.governorate_id)?{governorate_id:state.governorate_id}:{}),
        })) : null;
        const rows=selected==='unassigned' ? list(overview?.finance_follow_up,'unassigned_receivables')
          : selected==='receivables' && list(data?.collection,'receivables').length ? list(data.collection,'receivables') : list(data,selected);
        const seen=new Set();
        const unique=rows.filter(row=>{const key=id(row.receivable_id??row.id);if(!key)return true;if(seen.has(key))return false;seen.add(key);return true;});
        return section(title,form('filter',filters(state,list(data,'governorates'),!source),'عرض السجلات')
          + finRows(unique,selected==='unassigned'?'receivables':selected));
      },
      submit(ctx,op,input) {
        if(op==='filter') return a.fillQuery(ctx,input,selection);
      },
    });
  }

  register('admin-post-erasure-dispute',{
    title:'اعتراض على مستحق بعد حذف الحساب',group,parent:'admin-finance-ledger',detail:true,requires:access,
    async show(ctx) {
      const dispute=await ctx.api(finance+'/post-erasure-disputes/'+ctx.id);
      const canResolve=dispute?.can_resolve===true&&a.has('finance.manage');
      return section(text(dispute?.reference,'اعتراض مالي'),facts(dispute,[['الحالة','status'],['السبب','reason'],
        ['النتيجة','resolution'],['تاريخ الإغلاق',row=>a.prettyDate(row.resolved_at)]])
        + (canResolve?actionForm('resolution','سجّل قرار الاعتراض',select('القرار','decision',[
          ['resolved','تمت المعالجة'],['dismissed','رفض الاعتراض']])+note('النتيجة','resolution')):''));
    },
    submit(ctx,op,input) {
      if(op!=='resolution'||!a.has('finance.manage'))return;
      return a.change(ctx,input,finance+'/post-erasure-disputes/'+ctx.id+'/resolution','POST',{
        decision:a.member(input,'decision',['resolved','dismissed']),
        resolution:a.required(input,'resolution','اكتب نتيجة المراجعة.'),
      },'سُجل قرار الاعتراض.');
    },
  });

  register('admin-payment',{
    title:'مراجعة إيصال السداد',group,parent:'admin-finance-ledger',detail:true,requires:['payments.review'],
    async show(ctx) {
      const data=await ctx.api(finance+'/payments/'+ctx.id);
      const item=data?.payment??data;
      datasets.set(ctx.root,item);
      const allowed=item?.can_review!==false&&['under_review','awaiting_review','submitted','proof_submitted','pending_review'].includes(item?.status);
      return section(text(item?.property_title,item?.reference,'إيصال السداد'),facts(item,[['المرجع','reference'],['حالة السداد','status'],
        ['المبلغ المطلوب','required_amount'],['العملة','currency'],['طريقة الدفع',row=>row.payment_method?.name_ar],
        ['اسم المُرسل','sender_name'],['هاتف المُرسل','sender_phone'],['ملاحظة المراجعة','review_note']])
        + (item?.has_proof&&item?.proof_url?actions(button('show-proof','افتح صورة الإثبات')):'')
        + (allowed ? actionForm('review','قرار مراجعة الإثبات',select('القرار','decision',[
          ['confirm','اعتماد الإثبات'],['correction','طلب تصحيح'],['reject','رفض الإثبات']])+note('الملاحظة','note',false)):''));
    },
    async action(ctx,op) {
      if(op==='show-proof'&&datasets.get(ctx.root)?.has_proof) return a.filePreview(ctx,'/finance/payments/'+ctx.id+'/proof','إثبات السداد');
    },
    submit(ctx,op,input) {
      if(op!=='review')return;
      const decision=a.member(input,'decision',['confirm','correction','reject']);
      const explanation= decision==='confirm'?plain(input,'note'):a.required(input,'note','اكتب سبب التصحيح أو الرفض.');
      return a.change(ctx,input,finance+'/payments/'+ctx.id+'/review','POST',{decision,note:explanation,...(a.mode()==='support'?{acting_as_agent:true}:{})},'سُجل قرار مراجعة الإثبات.');
    },
  });

  register('admin-receivable',{
    title:'متابعة المستحق',group,parent:'admin-receivables',detail:true,requires:['finance.view','@manager','@support'],
    async show(ctx) {
      const existing=await ctx.api(finance+'/receivables/'+ctx.id+'/follow-up');
      const data=existing?.receivable??existing;
      const eligible=list(existing,'candidates','eligible_employees','assignable_employees','agents').filter(row=>id(row.id??row.user_id));
      const payment=id(data?.pending_payment_id??data?.latest_payment_id??existing?.payment_id??data?.payment?.id);
      const thread=id(existing?.staff_thread_id??existing?.thread?.id);
      datasets.set(ctx.root,{existing,eligible});
      return section(text(data?.reference,'المستحق'),facts(data,[['الحالة','status'],['على','debtor_name'],
        ['حالة حساب المدين',row=>row.debtor_account_deleted?'محذوف':''],['المبلغ المتبقي','remaining_amount'],
        ['العملة','currency'],['موعد السداد',row=>a.prettyDate(row.due_at)],['موظف المتابعة',row=>text(row.assignee_name,existing?.assigned_to_name)]])
        + actions(payment&&a.has('payments.review')?routeLink('platform/admin-payment/'+payment,'مراجعة الإيصال'):'',
          thread?routeLink('platform/admin-staff-message/'+thread,'محادثة الفريق'):'')
        + (eligible.length&&existing?.can_assign!==false&&a.has(...access) ? actionForm('assign','إسناد لموظف',select('الموظف','employee_id',
          eligible.map(employee=>[id(employee.id??employee.user_id),caption(employee)]))) : '')
        + (a.has(...access)&&existing?.can_message!==false ? actionForm('collection-thread','افتح محادثة المتابعة') : '')
        + (a.has('@support')&&existing?.can_remind!==false ? actionForm('reminder','إرسال تذكير',note('نص التذكير','body')) : ''));
    },
    async submit(ctx,op,input) {
      a.assertConfirm(input);
      const path=finance+'/receivables/'+ctx.id+'/follow-up';
      if(op==='assign') {
        const ids=(datasets.get(ctx.root)?.eligible??[]).map(row=>id(row.id??row.user_id));
        return a.change(ctx,input,path+'/assign','POST',{employee_id:Number(a.member(input,'employee_id',ids))},'أُسندت متابعة المستحق.');
      }
      if(op==='collection-thread'&&a.has(...access)) {
        const data=await ctx.api(path+'/conversation',{method:'POST',body:{}});
        const thread=id(data?.thread?.id??data?.thread_id??data?.id);
        return thread?{route:'platform/admin-staff-message/'+thread}:{message:'سُجل طلب فتح المحادثة.'};
      }
      if(op==='reminder') {
        const body=a.required(input,'body','اكتب نص التذكير.');
        let event=transferKeys.get(ctx.root);
        if(event?.body!==body){event={body,key:crypto.randomUUID()};transferKeys.set(ctx.root,event);}
        const result=await a.change(ctx,input,support+'/receivables/'+ctx.id+'/reminder','POST',{body,client_key:event.key},'أُرسل التذكير.');
        transferKeys.delete(ctx.root);
        return result;
      }
    },
  });

  const methodKeys=[
    ['name_ar','اسم الطريقة',80],['beneficiary_name','المستفيد',160],['destination_label','عنوان الحساب',80],
    ['destination_value','بيانات الوجهة',120],['currency','العملة',7],['min_amount','الحد الأدنى',18],['max_amount','الحد الأعلى',18],
    ['sort_order','ترتيب الظهور',4],
  ];
  const methodFlags=[['is_enabled','مفعّلة'],['allows_full_payment','تسمح بالسداد الكامل'],['allows_sai_only','تسمح بسداد السعي فقط'],['requires_sender_phone','تطلب رقم المرسل']];
  collection('admin-payment-methods',{title:'طرق الدفع',group,parent:'admin-cash',requires:['finance.manage'],path:finance+'/payment-methods',
    slots:['methods','items'],detail:'admin-payment-method',
    columns:[['الطريقة','name_ar'],['العملة','currency'],['الحد الأدنى','min_amount'],['الحد الأعلى','max_amount'],['مفعّلة','is_enabled']]});
  register('admin-payment-method',{
    title:'تفاصيل طريقة الدفع',group,parent:'admin-payment-methods',detail:true,requires:['finance.manage'],
    async show(ctx) {
      const data=await ctx.api(finance+'/payment-methods');
      const record=list(data,'methods','items').find(r=>id(r.id)===ctx.id);
      if(!record)return section('طريقة الدفع',web.notice('طريقة الدفع غير متاحة.'));
      return section(text(record.name_ar,'طريقة الدفع'),actionForm('save-method','حفظ إعدادات الطريقة',
        methodKeys.map(([key,label,max])=>field(label,key,{value:record[key],max})).join('')
        + note('تعليمات الدفع','instructions_ar',false,text(record.instructions_ar))
        + methodFlags.map(([key,label])=>checkbox(label,key,Boolean(record[key]),false)).join('')));
    },
    submit(ctx,op,input) {
      if(op!=='save-method')return;
      const body=Object.fromEntries(methodKeys.map(([key])=>[key,plain(input,key)]));
      if(!body.name_ar || !/^(?:[A-Z]{3}|YER_NEW)$/.test(body.currency.toUpperCase())) throw valueError('راجع اسم طريقة الدفع والعملة.');
      body.currency=body.currency.toUpperCase();
      for(const key of ['min_amount','max_amount']) {
        if(body[key]&&!/^\d+(?:\.\d{1,2})?$/.test(body[key])) throw valueError('أدخل حدودًا مالية صحيحة.');
        body[key]=body[key]?Number(body[key]):null;
      }
      if(body.min_amount!==null&&body.max_amount!==null&&body.min_amount>body.max_amount) throw valueError('الحد الأعلى أقل من الحد الأدنى.');
      if(body.sort_order&&!/^\d{1,4}$/.test(body.sort_order)) throw valueError('أدخل رقم ترتيب صحيحًا.');
      return a.change(ctx,input,finance+'/payment-methods/'+ctx.id,'PATCH',
        {...body,sort_order:Number(body.sort_order)||0,instructions_ar:plain(input,'instructions_ar'),
          ...Object.fromEntries(methodFlags.map(([key])=>[key,input.has(key)]))},'تم تحديث طريقة الدفع.');
    },
  });

  collection('admin-service-offers',{title:'الخدمات',group:'admin-tools',parent:'admin-tools',requires:['services.manage'],
    path:'/admin/services/offers',slots:['services','offers','items'],columns:[['الخدمة','name_ar'],['الرمز','code'],['الحالة','is_active'],['السعر','price_amount'],['العملة','currency']]});
  collection('admin-service-orders',{title:'طلبات الخدمات والمدفوعات',group:'admin-tools',parent:'admin-tools',requires:['payments.manage'],
    path:'/admin/payments/orders',slots:['orders','items'],detail:'admin-service-order',columns:financeColumns});
  register('admin-service-order',{
    title:'طلب خدمة',group:'admin-tools',parent:'admin-service-orders',detail:true,requires:['payments.manage'],
    async show(ctx) {
      const data=await ctx.api('/admin/payments/orders/'+ctx.id);
      const order=data?.order??data;
      return section(text(order?.service_name,order?.reference,'طلب الخدمة'),facts(order,[['المرجع','reference'],['الحالة','status'],['المبلغ','amount'],
        ['العملة','currency'],['تاريخ الطلب',item=>a.prettyDate(item.created_at)]])
        + (order?.status==='pending'?actionForm('settle','تسجيل تسوية الطلب القائمة',select('وسيلة السداد','provider',
          [['manual_admin','إثبات إداري'],['bank_transfer','تحويل مصرفي'],['external_gateway','مزود الدفع']])
          + field('مرجع الدفع','provider_reference',{required:true,max:120})):'')
        + (order?.status==='paid'?actionForm('refund','تسجيل قرار الاسترداد',note('سبب الاسترداد')):''))
        + section('سجل الطلب',table(list(order?.events??data?.events,'items'),[['الحدث',row=>text(row.event_type,row.action,row.type)],['الوقت','created_at','date']]));
    },
    submit(ctx,op,input) {
      const path='/admin/payments/orders/'+ctx.id+'/';
      if(op==='settle') return a.change(ctx,input,path+op,'POST',{provider:a.member(input,'provider',['manual_admin','bank_transfer','external_gateway']),
        provider_reference:a.required(input,'provider_reference','أدخل مرجع السداد.')},'سُجلت التسوية.');
      if(op==='refund') return a.change(ctx,input,path+op,'POST',{reason:a.required(input,'reason','اكتب سبب الاسترداد.')},'سُجل قرار الاسترداد.');
    },
  });
})();
