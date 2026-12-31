(() => {
  'use strict';
  const a = window.AqerAdmin, p = window.AqerPlatform, web = window.AqerWeb, auth = window.AqerAuth;
  const { register, collection, section, table, list, select, field, note, facts, actions, actionForm, routeLink, caption } = a;
  const { id, text, esc, plain, button, form, valueError } = p;
  const root = a.rootPath, tasks = root + '/tasks', support = '/admin/support';
  const staffGroup = 'admin-inbox';
  const supportAccess = ['@support'];
  const priorities = [['urgent','عاجلة'],['normal','عادية'],['low','منخفضة']];
  const severities = [['','غير محددة'],['low','منخفضة'],['medium','متوسطة'],['high','عالية'],['critical','حرجة']];
  const types = [['','كل المهام'],['listing_review','مراجعة إعلان'],['account_verification','توثيق حساب'],
    ['support_ticket','محادثة دعم'],['report','بلاغ'],['payment_review','مراجعة سداد'],['receivable_followup','متابعة مستحق'],['contact_followup','متابعة تواصل']];
  const scopes = [['inbox','الوارد الجديد'],['assigned','المسندة إليك'],['received','المستلمة'],['open_tickets','محادثات الدعم المفتوحة'],
    ['waiting_user','بانتظار المستخدم'],['unreceived_overdue','المتأخرة دون استلام'],['completed','المنجزة'],['all','كل الأعمال'],
    ['processing','قيد العمل'],['intervention','تحتاج تدخلك']];
  const taskStatuses = [['','الكل'],['new','جديد'],['in_progress','قيد العمل'],['waiting_user','بانتظار المستخدم'],
    ['waiting_internal','بانتظار الفريق'],['needs_followup','تحتاج متابعة'],['escalated','مصعّدة'],['completed','منجزة'],['rejected','مرفوضة']];
  const taskColumns = [['المهمة',caption],['الحالة','status','status'],['المحافظة',row=>text(row.governorate_name,row.reported_governorate)],
    ['المسؤول','assigned_to_name'],['الأولوية','priority','status'],['آخر نشاط',row=>text(row.last_activity_at,row.created_at),'date']];
  const cases = new WeakMap(), reportData = new WeakMap(), contactsByPage = new WeakMap(), keys = new WeakMap();

  function clientKey(ctx,signature) {
    const stored = keys.get(ctx.root);
    if (stored?.signature === signature) return stored.value;
    const value = crypto.randomUUID();
    keys.set(ctx.root,{value,signature});
    return value;
  }
  const agentBody = () => a.mode() === 'support' ? {acting_as_agent:true} : {};
  const agentQuery = () => a.mode() === 'support' ? '?acting_as_agent=1' : '';
  const visibleScopes = () => a.mode() === 'support' ? scopes.filter(([key])=>!['all','processing','intervention'].includes(key)) : scopes;
  const taskConfig = {filterKeys:['scope','type','status','priority','governorate','created_from','created_to','overdue'],
    defaults:{scope:'inbox'},query:{workspace_v2:1}};
  register('admin-inbox',{
    title:'الوارد',group:staffGroup,parent:'admin-support',requires:supportAccess,
    async show(ctx) {
      const config = {...taskConfig,query:{...taskConfig.query,...(a.mode()==='support'?{acting_as_agent:1}:{})}};
      const current = a.pages(ctx,config);
      const response = await a.fetchList(ctx,tasks,current,config);
      const t = window.AqerSupportUI.t;
      const chips = [['','الكل'],['report','بلاغ'],['support_ticket','محادثة دعم'],['listing_review','مراجعة إعلان'],
        ['contact_followup','متابعة'],['receivable_followup','متابعة مستحق']];
      const active = taskConfig.filterKeys.filter(key=>current[key] && !(key==='scope' && current[key]==='inbox'));
      const rows = list(response?.data,'tasks','items');
      return section('مهام الدعم',`<div class="support-chips" role="group" aria-label="نوع المهمة">${chips.map(([value,label])=>
        `<button type="button" data-web-action="platform:task-type/${value || 'all'}" aria-pressed="${(current.type || '')===value}">${esc(t(label))}</button>`).join('')}</div>`
        + `<details class="support-advanced"><summary>${esc(t('الفلاتر المتقدمة'))}${active.length ? `<span class="support-active-filters">${esc(t('فلاتر نشطة'))}: ${active.length}</span>` : ''}</summary>`
        + form('filter',select('الصندوق','scope',visibleScopes(),current.scope)
        + select('نوع المهمة','type',types,current.type) + select('الحالة','status',taskStatuses,current.status)
        + select('الأولوية','priority',[['','الكل'],...priorities],current.priority)
        + select('المحافظة','governorate',window.aqUI.cityOptions,current.governorate)
        + field('من تاريخ','created_from',{type:'date',value:current.created_from})
        + field('إلى تاريخ','created_to',{type:'date',value:current.created_to})
        + select('المهام المتأخرة','overdue',[['','الكل'],['1','المتأخرة فقط']],current.overdue),t('تطبيق الفلاتر'))
        + button('clear-filters',t('مسح الفلاتر')) + '</details>'
        + (rows.length ? table(rows,taskColumns,{detail:'admin-task',preview:true}) : window.AqerSupportUI.empty('لا توجد مهام مطابقة لهذه الفلاتر.'))
        + a.pager(response?.meta,current));
    },
    submit(ctx,op,input) {
      if (op !== 'filter') return;
      a.member(input,'scope',visibleScopes().map(([key])=>key));
      return a.fillQuery(ctx,input,taskConfig);
    },
    async action(ctx,op) {
      if (op.startsWith('task-type/')) {
        const type=op.slice('task-type/'.length);
        if (!['all',...types.map(([value])=>value)].includes(type)) throw valueError('نوع مهمة غير متاح.');
        const current=a.pages(ctx,taskConfig);
        current.type=type==='all'?'':type;
        current.page=1;
        return {reload:true};
      }
      const result = a.movePage(ctx,op,taskConfig);
      if (result) return result;
      const ref = /^preview\/([1-9]\d{0,11})$/.exec(op)?.[1];
      if (ref) {
        const task = await ctx.api(tasks + '/' + ref + agentQuery());
        if (ctx.active()) a.webPreview(caption(task),facts(task,[['الحالة','status'],['المحافظة','governorate_name'],['مسؤول المهمة','assigned_to_name']])
          + actions(routeLink('platform/admin-task/' + ref,'افتح المهمة','primary')));
      }
    },
  });

  collection('admin-reported',{
    title:'البلاغات',group:staffGroup,parent:'admin-inbox',requires:supportAccess,path:tasks,slots:['tasks','items'],
    query:{type:'report',workspace_v2:1},detail:'admin-task',columns:taskColumns,
    defaults:{scope:'inbox'},filterKeys:['scope','status','governorate','severity'],
    filters:state=>select('الصندوق','scope',visibleScopes(),state.scope)
      + select('الحالة','status',taskStatuses,state.status)
      + select('المحافظة','governorate',window.aqUI.cityOptions,state.governorate)
      + select('درجة الخطورة','severity',severities,state.severity),
  });

  function taskOperations(task, staff) {
    const status = task.status;
    const open = !['completed','rejected','closed'].includes(status);
    const canWork = task.is_mine || a.mode() === 'manager' || a.has('support.manage');
    const manage = a.has('support.manage','support.reassign');
    const claim = open && task.can_claim ? actionForm('claim','استلم المهمة') : '';
    return claim
      + (open && manage && staff.length ? actionForm('assign','أسند المهمة',select('الموظف','user_id',staff.map(user=>[id(user.id ?? user.user_id),caption(user)]))) : '')
      + (open && canWork ? actionForm('classify','تصنيف المهمة',select('الأولوية','priority',priorities,task.priority)
        + select('الخطورة','severity',severities,task.severity)
        + select('التصنيف','category',[['','تصنيف المهمة الحالي'],['support_ticket','طلب دعم'],['report','بلاغ'],['support_question','سؤال']],task.category))
        + actionForm('status','تحديث حالة العمل',select('الحالة','status',[['in_progress','قيد العمل'],['waiting_internal','انتظار إجراء داخلي']],task.status))
        + actionForm('escalate','تصعيد للمدير العام',note('سبب التصعيد'))
        + (task.is_mine || manage ? actionForm('release','إعادة إلى الوارد') : '') : '')
      + (open && canWork && task.source_type === 'account_verification'
        ? actionForm('request-documents','طلب مستند إضافي',note('المستند المطلوب','note')) + actionForm('reject-verification','رفض طلب التحقق',note('السبب')) : '')
      + (status==='escalated' && manage ? actionForm('resolve-escalation','معالجة التصعيد',note('توجيه الإدارة','note')) : '')
      + (!open && manage ? actionForm('reopen','إعادة فتح المهمة') : '');
  }

  register('admin-task',{
    title:'تفاصيل المهمة',group:staffGroup,parent:'admin-inbox',detail:true,requires:supportAccess,
    async show(ctx) {
      const [task,events] = await Promise.all([
        ctx.api(tasks + '/' + ctx.id + agentQuery()),ctx.api(tasks + '/' + ctx.id + '/events').catch(error=>error.status === 401 ? Promise.reject(error) : []),
      ]);
      const resource = id(task.source_id);
      const customer = id(task.customer_case_id ?? (task.source_type === 'support_ticket' ? task.source_id : null));
      const staff = a.has('support.manage','support.reassign') ? list(await ctx.api(root + '/staff').catch(()=>[]),'staff','users').filter(r=>id(r.id ?? r.user_id)) : [];
      cases.set(ctx.root,{task,staff});
      const jumps = [
        customer ? routeLink('platform/admin-support-case/' + customer,'محادثة صاحب الطلب') : '',
        task.source_type === 'report' ? routeLink('platform/admin-report-case/' + ctx.id,'مراجعة البلاغات','primary') : '',
        task.source_type === 'listing_review' && resource && a.has('listings.moderate') ? routeLink('platform/admin-listing-case/' + resource,'مراجعة الإعلان','primary') : '',
        task.source_type === 'account_verification' && a.has('accounts.verify_profiles') && id(task.requester_user_id)
          ? routeLink('platform/admin-verification-case/' + id(task.requester_user_id),'تفاصيل التوثيق') : '',
        task.source_type === 'payment_review' && resource && a.has('payments.review') ? routeLink('platform/admin-payment/' + resource,'مراجعة إيصال السداد') : '',
        task.source_type === 'receivable_followup' && resource ? routeLink('platform/admin-receivable/' + resource,'متابعة المستحق') : '',
      ];
      return section(caption(task),facts(task,[['المرجع','source_reference'],['صاحب الطلب','requester_name'],['المسؤول','assigned_to_name'],
        ['الحالة','status'],['الأولوية','priority'],['درجة الخطورة','severity'],['المحافظة','governorate_name'],['موعد الاستجابة',row=>a.prettyDate(row.sla_due_at)]])
        + actions(...jumps) + (task.last_message_preview ? web.notice(task.last_message_preview) : ''))
        + section('إجراءات المهمة',taskOperations(task,staff) || web.notice('اختيارات التنفيذ تظهر حسب حالة المهمة وصلاحيتك.'))
        + section('سجل المهمة',table(list(events,'events','items'),[['الإجراء',row=>text(row.label,row.action,row.event_type)],
          ['المسؤول',row=>text(row.actor_name,row.actor?.name)],['الوقت','created_at','date']]));
    },
    submit(ctx,op,input) {
      const cached = cases.get(ctx.root);
      if (!cached) return;
      const task = cached.task;
      const path=tasks + '/' + ctx.id + '/';
      const body={...agentBody()};
      if (op === 'assign') {
        const target=a.member(input,'user_id',cached.staff.map(row=>id(row.id ?? row.user_id)));
        return a.change(ctx,input,path+'assign','PUT',{user_id:Number(target)},'أُسندت المهمة.');
      }
      if (op==='classify') {
        const priority=a.member(input,'priority',priorities.map(([value])=>value));
        const severity=plain(input,'severity'), category=plain(input,'category');
        return a.change(ctx,input,path+'classification','PATCH',{...body,priority,...(severity?{severity}:{}),...(category?{category}:{})},'حُفظ تصنيف المهمة.');
      }
      if (op==='status') return a.change(ctx,input,path+'operational-status','PATCH',
        {...body,status:a.member(input,'status',['in_progress','waiting_internal'])},'حُدّثت المهمة.');
      if (op === 'claim' && task.can_claim) return a.change(ctx,input,path+op,'POST',body,'تم استلام المهمة.');
      if (['release','reopen'].includes(op)) return a.change(ctx,input,path+op,'POST',{},'حُدّثت المهمة.');
      if (['escalate','reject-verification','resolve-escalation','request-documents'].includes(op)) {
        const key = ['resolve-escalation','request-documents'].includes(op) ? 'note' : 'reason';
        return a.change(ctx,input,path+op,'POST',{...body,[key]:a.required(input,key,'أضف ملاحظة واضحة.')},'سُجل الإجراء في المهمة.');
      }
    },
  });

  const caseStatuses = [['in_progress','قيد المعالجة'],['waiting_requester','بانتظار المستخدم'],['resolved','تم الحل'],['closed','مغلقة']];
  function privateAppealReport(item,caseId) {
    const evidence=item?.target_preview?.private_message;
    return item?.target_type === 'moderation_appeal' && id(evidence?.appeal_case_id) === caseId
      && a.has('conversations.review_private') ? id(evidence.conversation_report_id) : null;
  }
  register('admin-support-case',{
    title:'محادثة الدعم',group:'admin-support-messages',parent:'admin-support-messages',detail:true,requires:supportAccess,
    async show(ctx) {
      const raw=await ctx.api(support + '/cases/' + ctx.id);
      const item=raw?.case ?? raw;
      const messages=list(raw?.messages ?? item?.messages,'messages','items');
      const active=!['resolved','closed','dismissed'].includes(item?.status);
      const files=messages.flatMap(message=>list(message.attachments,'files')).filter(file=>id(file.id));
      cases.set(ctx.root,{files,item});
      return section(caption(item),facts(item,[['المرجع','reference'],['الحالة','status'],['صاحب الطلب','requester_name'],['القرار','resolution']])
        + table(messages,[['المرسل',row=>text(row.actor_name,row.sender_name,row.actor_role)],
          ['الرسالة',row=>text(row.body,row.message)],['الوقت','created_at','date']])
        + (files.length ? actions(...files.map(f=>button('file/'+id(f.id),text(f.original_name,f.name,'مرفق')))) : '')
        + (item.target_preview?.video ? actions(button('appeal-video','شاهد فيديو الاعتراض')) : '')
        + (active && privateAppealReport(item,ctx.id) ? actions(button('appeal-private-message','اعرض الرسالة محل الاعتراض')) : '')
        + (active ? form('reply',note('الرسالة للمستخدم','body'),'أرسل الرسالة') : ''))
        + section('معالجة الحالة', actionForm('note','أضف ملاحظة داخلية',note('الملاحظة','body'))
          + (item?.target_type === 'moderation_appeal' ? (active ? actionForm('appeal-decision','سجّل نتيجة الاعتراض',
            select('القرار','decision',[['','اختر الإجراء'],['uphold','أبقِ القرار'],['lift','ارفع الإجراء']]) + note('سبب القرار')) : '')
            : active ? actionForm('case-status','حالة الطلب',select('الحالة','status',caseStatuses,item?.status)) : actionForm('reopen-case','إعادة فتح الحالة'))
          + (a.has('support.escalate') ? actionForm('case-escalate','تصعيد الحالة',note('سبب التصعيد')) : '')
          + (a.mode()==='manager' && item?.kind==='publication_hold' ? actionForm('restore-publication','رفع تعليق النشر',note('سبب الإجراء')) : ''));
    },
    async action(ctx,op) {
      const item=cases.get(ctx.root)?.item;
      if (op === 'appeal-private-message') {
        const report=privateAppealReport(item,ctx.id);
        if (!report) throw valueError('راجع حالة الاعتراض لتأكيد صلاحية عرض الرسالة.');
        const data=await ctx.api('/admin/messages/reports/'+report+'/content?purpose=report_review&appeal_case_id='+ctx.id);
        if (!ctx.active()) return;
        const messages=list(data,'messages');
        const message=messages[0];
        if (data?.thread || data?.report || data?.evidence?.mode !== 'message' || messages.length !== 1
          || !id(message?.id) || id(message.id) !== id(data.evidence.message_id) || typeof message.body !== 'string') {
          throw valueError('تعذّر تأكيد الرسالة محل الاعتراض.');
        }
        a.webPreview('الرسالة محل الاعتراض',facts(message,[['نص الرسالة',row=>row.body || 'لا تحتوي الرسالة على نص.']]));
        return;
      }
      const video = item?.target_preview?.video;
      if (op === 'appeal-video' && video) {
        const videoModule = await window.AqerApi.loadListingVideo();
        if (!ctx.active()) return;
        a.webPreview('فيديو الاعتراض',videoModule ? '<div data-admin-video></div>' : web.notice('تعذّر فتح المشغل. أعد المحاولة.'));
        videoModule?.mount(document.querySelector('#panel [data-admin-video]'),video,true);
        return;
      }
      const file=/^file\/([1-9]\d{0,11})$/.exec(op)?.[1];
      if(file && cases.get(ctx.root)?.files.some(row=>id(row.id)===file)) return a.filePreview(ctx,support + '/cases/' + ctx.id + '/files/' + file,'مرفق الدعم');
    },
    async submit(ctx,op,input) {
      const path=support + '/cases/' + ctx.id + '/';
      if (op==='reply') {
        const body=a.required(input,'body','اكتب الرسالة.',1);
        await ctx.api(path + 'reply',{method:'POST',body:{body,client_key:clientKey(ctx,body)}});
        keys.delete(ctx.root);
        return {reload:true,message:'أُرسلت الرسالة.'};
      }
      if (op==='note') return a.change(ctx,input,path+'note','POST',{body:a.required(input,'body','اكتب الملاحظة.')},'حُفظت الملاحظة.');
      if (op==='appeal-decision') {
        const decision=a.member(input,'decision',['uphold','lift']);
        const reason=a.required(input,'reason','اكتب سبب القرار.',5);
        return a.change(ctx,input,path+'moderation-appeal','POST',
          {decision,reason,client_key:clientKey(ctx,decision+':'+reason)},'سُجّلت نتيجة الاعتراض.');
      }
      if (op==='case-status') return a.change(ctx,input,path+'status','PATCH',{status:a.member(input,'status',caseStatuses.map(([value])=>value))},'حُدثت الحالة.');
      if (op==='reopen-case') return a.change(ctx,input,path+'reopen','POST',{},'أُعيد فتح الحالة.');
      if (op==='case-escalate' || op==='restore-publication') return a.change(ctx,input,path+(op==='case-escalate'?'escalate':op),'POST',
        {reason:a.required(input,'reason','أدخل سبب الإجراء.')},'سُجل الإجراء.');
    },
  });

  const directContacts = member => id(member.id ?? member.user_id ?? member.member_id);
  const threads = root + '/staff-messages';
  register('admin-support-messages',{
    title:'الرسائل',group:'admin-support-messages',parent:'admin-support',requires:supportAccess,
    async show(ctx) {
      const current=a.pages(ctx,{defaults:{tab:'support'}});
      const t=window.AqerSupportUI.t;
      const tabs=`<div class="support-message-tabs" role="group" aria-label="${esc(t('الرسائل'))}">${[['support','محادثات الدعم'],['staff','مراسلات الدعم']].map(([value,label])=>
        `<button type="button" data-web-action="platform:message-tab/${value}" aria-pressed="${current.tab===value}">${esc(t(label))}</button>`).join('')}</div>`;
      if (current.tab!=='staff') {
        const customer=await ctx.api(root+'/support-messages'+agentQuery());
        const rows=list(customer,'tasks','items');
        contactsByPage.delete(ctx.root);
        return section(t('محادثات الدعم'),tabs+(rows.length ? table(rows,taskColumns,{detail:'admin-task'})
          : window.AqerSupportUI.empty('لا توجد محادثات دعم مستلمة.','mail')));
      }
      const [internal,contacts] = await Promise.all([ctx.api(threads),ctx.api(root+'/staff-contacts')]);
      const members = list(contacts,'contacts','members').filter(member=>directContacts(member));
      contactsByPage.set(ctx.root,members);
      const open = members.length ? form('new-thread',select('الموظف','member',members.map(member=>[
        directContacts(member),text(member.name,member.user_name,'موظف الدعم')])), 'افتح محادثة داخلية') : '';
      const rows=list(internal,'threads','items');
      return section(t('مراسلات الدعم'),tabs+(rows.length ? table(rows,[['المحادثة',item=>text(item.name,item.peer_name,item.title,'محادثة الفريق')],
        ['آخر رسالة',item=>text(item.last_message_preview,item.last_message)],['غير مقروء','unread_count'],['الوقت','last_message_at','date']],{detail:'admin-staff-message'})
        : window.AqerSupportUI.empty('لا توجد مراسلات داخلية.','mail')) + open);
    },
    action(ctx,op) {
      const tab=/^message-tab\/(support|staff)$/.exec(op)?.[1];
      if (!tab) return;
      a.pages(ctx,{defaults:{tab:'support'}}).tab=tab;
      return {reload:true};
    },
    async submit(ctx,op,input) {
      if(op!=='new-thread')return;
      const selected=a.member(input,'member',(contactsByPage.get(ctx.root)??[]).map(directContacts));
      const record=contactsByPage.get(ctx.root).find(member=>directContacts(member)===selected);
      const channel=record?.channel==='executive_direct' || a.mode()==='manager' ? 'executive_direct' : 'peer';
      const data=await ctx.api(threads,{method:'POST',body:{member_id:Number(selected),channel}});
      const thread=id(data?.thread?.id??data?.id);
      if(thread) return {route:'platform/admin-staff-message/'+thread};
    },
  });
  register('admin-staff-message',{
    title:'محادثة الفريق',group:'admin-support-messages',parent:'admin-support-messages',detail:true,requires:supportAccess,
    async show(ctx) {
      const data=await ctx.api(threads+'/'+ctx.id);
      const thread=data?.thread??data;
      return section(text(thread?.title,thread?.peer_name,'محادثة الفريق'),
        window.AqerSupportUI.messages(list(data?.messages??thread?.messages,'items'))
        + (thread?.can_reply === false ? web.notice('المحادثة مؤرشفة.') : form('staff-send',note('الرسالة','body'),'أرسل للفريق')));
    },
    async submit(ctx,op,input) {
      if(op!=='staff-send')return;
      const body=a.required(input,'body','اكتب الرسالة.',1);
      await ctx.api(threads+'/'+ctx.id,{method:'POST',body:{body,client_key:clientKey(ctx,body)}});
      keys.delete(ctx.root);
      return {reload:true,message:'أُرسلت الرسالة.'};
    },
  });

  const reportDecisions = [['resolve','إغلاق بعد المعالجة'],['dismiss','رفض البلاغ'],['ban_listing','حظر الإعلان'],['suspend_listing','تعليق الإعلان'],
    ['ban_account','حظر الحساب'],['suspend_account','إيقاف الحساب مؤقتًا'],['hide_image','إخفاء الصورة'],['hide_video','إخفاء الفيديو'],['lift','رفع إجراء سابق']];
  const reportTypes = {listing:'إعلان',listing_image:'صورة إعلان',listing_video:'فيديو إعلان',advertiser:'معلن',conversation_thread:'محادثة',comment:'تعليق',rating:'تقييم'};
  const violationSeverities = [['minor','بسيطة'],['moderate','متوسطة'],['serious','خطيرة']];
  const contentReceipts = new WeakMap();
  function reportedContent(report) {
    if (!['comment','rating'].includes(report.type) || report.evidence?.type !== report.type) return null;
    const target=id(report.evidence.target_id);
    return target ? {kind:report.type,target} : null;
  }
  function reportOptions(data) {
    const permissions=data?.permissions ?? {};
    const reports=list(data,'reports');
    const properties=new Map(reports.filter(report=>report.property?.belongs_to_target === true && id(report.property.id))
      .map(report=>[id(report.property.id),text(report.property.title,'الإعلان '+report.property.id)]));
    const photos=new Map(reports.filter(report=>report.type === 'listing_image' && id(report.id) && id(report.image_id)
      && report.property?.belongs_to_target === true)
      .map(report=>[id(report.id),text(report.property.title)+' · صورة '+id(report.image_id)]));
    const videos=new Map(reports.filter(report=>report.type === 'listing_video' && id(report.id)
      && report.video_id && report.property?.belongs_to_target === true)
      .map(report=>[id(report.id),text(report.property.title)+' · فيديو']));
    const existing=list(data,'actions');
    const liftable=new Map(existing.filter(item=>item.effective === true && permissions[item.scope] === true && id(item.id))
      .map(item=>[id(item.id),text(item.property_title,item.scope === 'account' ? 'الحساب' : 'الإعلان')+' · '+item.id]));
    const choices=reportDecisions.filter(([key])=>key==='lift' ? liftable.size
      : permissions.decide === true && (key === 'hide_image' ? permissions.image === true && photos.size
        : key === 'hide_video' ? permissions.video === true && videos.size
        : key.endsWith('_listing') ? permissions.listing === true && properties.size
        : !key.endsWith('_account') || permissions.account === true));
    return {reports,properties,photos,videos,existing,liftable,choices};
  }
  register('admin-report-case',{
    title:'مراجعة البلاغات',group:staffGroup,parent:'admin-reported',detail:true,requires:['support.handle_reports'],
    async show(ctx) {
      const data=await ctx.api(tasks+'/'+ctx.id+'/reports');
      const {reports,properties,photos,videos,existing,liftable,choices}=reportOptions(data);
      reportData.set(ctx.root,data);
      const evidence=reports.filter(row=>id(row.id) && (row.type === 'conversation_thread'
        ? data.permissions?.conversation === true && a.has('conversations.review_private') && id(row.conversation_report_id)
        : row.property || row.evidence));
      const contributions=data.permissions?.decide === true && a.has('content.moderate') ? evidence.filter(reportedContent) : [];
      const confirmable=data.permissions?.decide === true ? reports.filter(row=>row.can_confirm_violation === true && id(row.id)) : [];
      const receipts=contentReceipts.get(ctx.root);
      return section('ملف البلاغ',facts(data,[['الحالة','status'],['الحساب المعني',row=>row.target?.name],['عدد البلاغات','total_reports']])
        + table(reports,[['نوع البلاغ',row=>reportTypes[row.type] ?? 'بلاغ'],['السبب','reason'],['المبلّغ','reporter_name'],['تاريخ البلاغ','created_at','date']])
        + actions(...evidence.map(row=>button('evidence/'+id(row.id),'عرض أدلة البلاغ ' + id(row.id))),
          ...evidence.filter(row=>row.type === 'listing_image').map(row=>button('photo/'+id(row.id),'افتح صورة البلاغ '+id(row.id)))))
        + section('سجل إجراءات البلاغ', table(existing,[['النطاق',item=>item.scope === 'account' ? 'الحساب' : item.scope === 'image' ? 'صورة الإعلان' : item.scope === 'video' ? 'فيديو الإعلان' : 'الإعلان'],
          ['الحالة',item=>item.lifted_at ? 'رُفع الإجراء' : item.effective === true ? 'نافذ' : 'منتهي'],
          ['العقار','property_title'],['السبب','reason'],['وقت القرار','created_at','date'],['ينتهي','expires_at','date'],['سبب الرفع','lift_reason']]))
        + contributions.map(report=>{
          const content=reportedContent(report);
          const hidden=(report.content_status ?? receipts?.get(content.kind+'/'+content.target)) === 'hidden';
          const label=reportTypes[report.type];
          const action=hidden ? 'unhide' : 'hide';
          return section(label+' وارد في بلاغ '+id(report.id),facts(report,[['المحتوى وقت البلاغ',item=>item.evidence.body]])
            + actionForm(action+'-content/'+id(report.id),hidden ? 'أعد إظهار '+label : 'أخفِ '+label,hidden ? '' : p.paragraph('سبب الإخفاء','reason',500)));
        }).join('')
        + (confirmable.length ? section('إثبات المخالفات',confirmable.map(report=>actionForm(
          'confirm-violation/'+id(report.id),'إثبات مخالفة البلاغ '+id(report.id),
          select('درجة المخالفة','severity',[['','اختر الدرجة'],...violationSeverities])+note('سبب إثبات المخالفة')
        )).join('')) : '')
        + (choices.length ? section('قرار البلاغ',actionForm('report-decision','سجّل قرار المراجعة',
          select('القرار','action',[['','اختر الإجراء'],...choices]) + note('السبب')
          + (properties.size ? select('الإعلان المعني','property_id',[['','اختر الإعلان'],...properties]) : '')
          + (photos.size && choices.some(([key])=>key==='hide_image') ? select('الصورة المبلّغ عنها','case_id',[['','اختر الصورة'],...photos]) : '')
          + (videos.size && choices.some(([key])=>key==='hide_video') ? select('الفيديو المبلّغ عنه','video_case_id',[['','اختر الفيديو'],...videos]) : '')
          + (choices.some(([name])=>name.startsWith('suspend_')) ? field('نهاية التعليق المؤقت بتوقيت اليمن','expires_at',{type:'datetime-local'}) : '')
          + (liftable.size ? select('الإجراء المراد رفعه','moderation_id',[['','اختر الإجراء'],...liftable]) : ''))) : '');
    },
    async action(ctx,op) {
      const trigger=/^(evidence|photo)\/([1-9]\d{0,11})$/.exec(op);
      const ref=trigger?.[2];
      const group=reportData.get(ctx.root);
      const report=list(group,'reports').find(row=>id(row.id)===ref);
      if (!report) return;
      if (trigger[1] === 'photo') {
        const image=id(report.image_id);
        if (report.type !== 'listing_image' || !image) return;
        return a.filePreview(ctx,tasks+'/'+ctx.id+'/reports/'+ref+'/listing/photos/'+image,'صورة البلاغ');
      }
      const conversation=report.type === 'conversation_thread';
      const threadReport=id(report.conversation_report_id);
      if (conversation && (!threadReport || group.permissions?.conversation !== true || !a.has('conversations.review_private'))) {
        throw valueError('حسابك لا يملك صلاحية مراجعة أدلة المحادثة.');
      }
      const data=conversation ? await ctx.api('/admin/messages/reports/'+threadReport+'/content?purpose=report_review')
        : report.property ? await ctx.api(tasks+'/'+ctx.id+'/reports/'+ref+'/listing') : null;
      if (!ctx.active()) return;
      const item=data?.current ?? data?.listing ?? data ?? {};
      const snapshot=conversation ? null : report.evidence;
      if (report.type === 'listing_video' && item.video) {
        const videoModule = await window.AqerApi.loadListingVideo();
        if (!ctx.active()) return;
        a.webPreview('فيديو البلاغ',videoModule ? '<div data-admin-video></div>' : web.notice('تعذّر فتح المشغل. أعد المحاولة.'));
        videoModule?.mount(document.querySelector('#panel [data-admin-video]'),item.video,true);
        return;
      }
      a.webPreview('أدلة البلاغ',facts(item,[['العقار',row=>text(row.title,snapshot?.listing?.title)],['الحالة','status'],
        ['الظهور للزوار',row=>typeof row.visible === 'boolean' ? row.visible ? 'ظاهر' : 'مخفي' : '—'],
        ['البلاغ',()=>text(report.details)],['المحتوى وقت البلاغ',()=>text(snapshot?.body)]])
        + table(list(data,'messages','evidence'),[['المحتوى',row=>text(row.body,row.description)],['الوقت','created_at','date']]));
      if (conversation) return {reload:true};
    },
    async submit(ctx,op,input) {
      const contentOp=/^(hide|unhide)-content\/([1-9]\d{0,11})$/.exec(op);
      if (contentOp) {
        const data=reportData.get(ctx.root), [,action,key]=contentOp;
        if (data?.permissions?.decide !== true || !a.has('content.moderate')) throw valueError('حسابك لا يملك صلاحية إدارة هذا المحتوى.');
        const report=list(data,'reports').find(item=>id(item.id)===key);
        const content=report && reportedContent(report);
        if (!content) throw valueError('تعذّر التحقق من المحتوى المرتبط بالبلاغ.');
        const tracked=content.kind+'/'+content.target, receipts=contentReceipts.get(ctx.root) ?? new Map();
        if ((action === 'unhide') !== ((report.content_status ?? receipts.get(tracked)) === 'hidden')) throw valueError('حدّث حالة المحتوى قبل تنفيذ الإجراء.');
        a.assertConfirm(input);
        const body=action === 'hide' ? {reason:a.required(input,'reason','أدخل سبب الإخفاء من خمسة أحرف على الأقل.',5)} : undefined;
        if (body?.reason.length>500) throw valueError('سبب الإخفاء لا يتجاوز ٥٠٠ حرف.');
        const response=await ctx.raw('/admin/community/'+content.kind+'s/'+content.target+'/'+action,{method:'POST',body});
        const status=action === 'hide' ? 'hidden' : 'visible';
        const confirmed=content.kind === 'comment'
          ? id(response?.data?.id) === content.target && response?.data?.status === status
          : typeof response?.message === 'string' && Boolean(response.message.trim());
        if (!confirmed) throw valueError('تعذّر تأكيد الإجراء من الخادم. راجع حالة المحتوى قبل التكرار.');
        if (ctx.active()) {
          receipts.set(tracked,status);
          contentReceipts.set(ctx.root,receipts);
        }
        return {reload:true,message:status === 'hidden' ? 'أُخفي المحتوى عن الزوار.' : 'أُعيد إظهار المحتوى.'};
      }
      const violation=/^confirm-violation\/([1-9]\d{0,11})$/.exec(op);
      if (violation) {
        const data=reportData.get(ctx.root);
        if (data?.permissions?.decide !== true || !list(data,'reports').some(row=>id(row.id)===violation[1] && row.can_confirm_violation===true)) {
          throw valueError('راجع الملف لتأكيد صلاحية إثبات هذه المخالفة.');
        }
        const body={action:'confirm_violation',case_id:Number(violation[1]),
          severity:a.member(input,'severity',violationSeverities.map(([key])=>key)),
          reason:a.required(input,'reason','اكتب سبب إثبات المخالفة.')};
        return saveReportDecision(ctx,input,body,'سُجّل إثبات المخالفة.');
      }
      if(op!=='report-decision')return;
      const {properties,photos,videos,liftable,choices}=reportOptions(reportData.get(ctx.root));
      const action=a.member(input,'action',choices.map(([value])=>value));
      const reason=a.required(input,'reason','اكتب سبب القرار.');
      const body={action,reason};
      if (action === 'hide_image' || action === 'hide_video') {
        const image=action === 'hide_image';
        const selected=id(plain(input,image ? 'case_id' : 'video_case_id'));
        if (!(image ? photos : videos).has(selected)) throw valueError(image ? 'اختر الصورة المبلّغ عنها.' : 'اختر الفيديو المبلّغ عنه.');
        body.case_id=Number(selected);
      }
      if (action.endsWith('_listing')) {
        const property=id(plain(input,'property_id'));
        if (!properties.has(property)) throw valueError('اختر إعلانًا تابعًا للملف من القائمة.');
        body.property_id=Number(property);
      }
      if (action.startsWith('suspend_')) {
        const expiresAt=plain(input,'expires_at');
        if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(expiresAt)) throw valueError('حدّد نهاية التعليق.');
        body.expires_at=expiresAt+':00+03:00';
      }
      if (action==='lift') {
        const moderation=id(plain(input,'moderation_id'));
        if (!liftable.has(moderation)) throw valueError('اختر إجراءً نافذًا من سجل البلاغ.');
        body.moderation_id=Number(moderation);
      }
      return saveReportDecision(ctx,input,body,'سُجّل قرار البلاغ.');
    },
  });

  async function saveReportDecision(ctx,input,body,message) {
    a.assertConfirm(input);
    const receipt=await ctx.api(tasks+'/'+ctx.id+'/report-decision',{method:'POST',body:{...body,client_key:clientKey(ctx,JSON.stringify(body))}});
    if (receipt?.saved !== true) throw valueError('تعذّر تأكيد قرار البلاغ. حدّث الملف قبل إعادة المحاولة.');
    keys.delete(ctx.root);
    return {reload:true,message};
  }

  collection('admin-team',{title:'حسابات فريق الدعم',group:'admin-support',parent:'admin-support',requires:supportAccess,path:root+'/staff',
    slots:['staff','users','items'],columns:[['الموظف',caption],['الفريق','team_name'],['الدور','role'],['الحالة','status','status']]});
  collection('admin-support-users',{title:'المستخدمون - الدعم',group:'admin-support',parent:'admin-support',requires:['users.view'],
    path:'/admin/access/users',slots:['users','items'],detail:'admin-support-user',filterKeys:['search'],
    filters:state=>field('ابحث باسم المستخدم أو رقمه','search',{value:state.search,max:120}),
    columns:[['المستخدم',caption],['الحالة','effective_account_status','status'],['نوع الحساب','account_category']]});
  register('admin-support-user',{
    title:'حساب المستخدم لدى الدعم',group:'admin-support',parent:'admin-support-users',detail:true,requires:['support.handle_reports'],
    async show(ctx) {
      const result=await ctx.api(support+'/users/'+ctx.id);
      const user=result?.user??result;
      return section(caption(user),facts(user,[['الاسم','name'],['الحالة','account_status'],['نوع الحساب','account_type']]))
        + section('طلبات المستخدم',table(list(result,'cases','support_cases'),[['الطلب',caption],['الحالة','status','status'],['التاريخ','created_at','date']],{detail:'admin-support-case'}));
    },
  });
  collection('admin-support-log',{title:'سجل عمل الدعم',group:'admin-support',parent:'admin-support',requires:['support.view_worklog'],
    path:support+'/worklog',slots:['events','logs','items'],
    columns:[['الإجراء',row=>text(row.action,row.event_type,row.title)],['المسؤول','actor_name'],['المرجع','reference'],['التاريخ','created_at','date']]});
  collection('admin-support-receivables',{title:'مستحقات المستخدمين',group:'admin-support',parent:'admin-support',requires:['payments.review'],
    path:root+'/receivables',detail:'admin-receivable',slots:['receivables','items'],idFrom:row=>row.receivable_id??row.id,
    columns:[['المستحق','reference'],['المستخدم','debtor_name'],['المتبقي','remaining_amount'],['العملة','currency'],['الحالة','status','status']]});
})();
