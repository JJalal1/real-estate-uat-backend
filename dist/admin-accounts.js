(() => {
  'use strict';
  const a = window.AqerAdmin, p = window.AqerPlatform, web = window.AqerWeb;
  const { register, collection, section, table, actions, routeLink, list, select, field, note, caption, facts, checkbox, actionForm } = a;
  const { esc, id, text, plain, form, button, valueError } = p;
  const access = '/admin/access';
  const executive = a.executivePath;
  const accountStates = [['active','نشط'],['pending_verification','بانتظار التحقق'],['suspended','موقوف'],['banned','محظور']];
  const userTypes = [['','كل الحسابات'],['user','مستخدم'],['owner','مالك'],['broker','دلال'],['office','مكتب'],['staff','موظف']];
  const group = 'admin-tools';
  const roleFrame = {group,parent:'admin-tools'};
  const keyOf = (x) => /^[a-z][a-z0-9_.-]{0,119}$/i.test(String(x??'')) ? String(x) : '';
  const columns = [['الاسم','name'],['النوع','account_category'],['الحالة',item=>text(item.effective_account_status,item.account_status),'status'],
    ['التحقق','verification_status','status'],['الانضمام','created_at','date']];

  collection('admin-people',{
    ...roleFrame,title:'الحسابات والأدوار',requires:['users.view'],path:access + '/users',
    slots:['users','items'],detail:'admin-person',columns,
    filterKeys:['search','type','status'],filters:state=>field('الاسم أو الرقم','search',{value:state.search,max:120})
      + select('نوع الحساب','type',userTypes,state.type) + select('الحالة','status',[['','كل الحالات'],...accountStates],state.status),
  });
  const selectedRoles = user => list(user?.roles).map(value => keyOf(value?.key ?? value)).filter(Boolean);
  const selectedOverrides = user => new Map(list(user?.permission_overrides).map(row=>[row.permission_key,row]));
  const restrictionKinds = [
    ['publication','تقييد النشر'],['debt_payment_only','قيد السداد'],['account_temporary','إيقاف مؤقت'],['permanent','حظر دائم'],
  ];

  register('admin-person',{
    title:'إدارة الحساب',group,parent:'admin-people',detail:true,requires:['users.view'],
    async show(ctx) {
      const result = await ctx.api(access + '/users?user_id=' + ctx.id + '&per_page=1');
      const user = list(result,'users','items').find(row=>id(row.id) === ctx.id);
      if (!user) return section('إدارة الحساب',web.notice('الحساب غير متاح.'));
      const catalog = await ctx.api(access + '/catalog');
      const roles = list(catalog,'roles').filter(row=>keyOf(row.key) && row.key !== 'support_manager');
      const permissionList = list(catalog,'permissions').filter(row=>keyOf(row.key));
      const chosen = selectedRoles(user);
      const rules = selectedOverrides(user);
      const disabled = user.is_platform_owner === true;
      const choices = roles.map(role=>checkbox(text(role.name_ar,role.key),'role_keys',chosen.includes(role.key),false)
        .replace('name="role_keys"',`name="role_keys" value="${esc(role.key)}"`)).join('');
      const overrideFields = permissionList.map(permission=>{
        const current = rules.get(permission.key);
        return select(text(permission.name_ar,permission.key),'permission-' + permission.key,
          [['','من الدور'],['allow','سماح'],['deny','منع']],current?.effect ?? '');
      }).join('');
      const restrictFields = select('القيد','kind',restrictionKinds) + note('مبرر القيد')
        + field('مدة القيد بالأيام','duration_days',{inputmode:'numeric',max:3}) + field('رقم المستحق عند اختيار قيد السداد','receivable_id',{inputmode:'numeric',max:12});
      return section(caption(user),facts(user,[['الاسم','name'],['البريد','email'],['الهاتف','phone'],['التصنيف','account_category'],
        ['حالة الحساب',item=>text(item.effective_account_status,item.account_status)],['التحقق','verification_status'],
        ['الدور الإداري',()=>chosen.join(' · ')],['الانضمام',item=>a.prettyDate(item.created_at)]])
        + actions(routeLink('platform/admin-account-restrictions/' + ctx.id,'سجل القيود')))
        + (disabled ? '' : section('إدارة الوصول',
          (a.has('users.manage_status') ? actionForm('status','حالة الحساب',select('الحالة','account_status',accountStates,user.account_status)) : '')
          + (a.has('users.manage_roles') && choices ? actionForm('roles','الدور الإداري',choices,'الحفظ يستبدل الأدوار المحددة للحساب.') : '')
          + (a.has('users.manage_permissions') && overrideFields ? actionForm('permissions','الصلاحيات المباشرة',
            '<div class="admin-field-grid">' + overrideFields + '</div>' + note('سبب التعديل','reason',false),
            'تظهر صلاحيات الدور عند اختيار «من الدور».') : '')
          + (a.has('@manager') ? actionForm('restrict','فرض قيد على الحساب',restrictFields) : '')));
    },
    async submit(ctx,op,input) {
      const base = access + '/users/' + ctx.id;
      if (op === 'status' && a.has('users.manage_status')) {
        return a.change(ctx,input,base + '/status','PATCH',{account_status:a.member(input,'account_status',accountStates.map(([value])=>value))},'حُدّثت حالة الحساب.');
      }
      if (op === 'roles' && a.has('users.manage_roles')) {
        a.assertConfirm(input);
        const current = await ctx.api(access + '/catalog');
        const validKeys = new Set(list(current,'roles').map(role=>role.key).filter(key=>key !== 'support_manager'));
        const roleKeys = [...new Set(input.getAll('role_keys').map(String))];
        if (roleKeys.length > 8 || roleKeys.some(key=>!validKeys.has(key))) throw valueError('راجع الأدوار المحددة.');
        return a.change(ctx,input,base + '/roles','PUT',{role_keys:roleKeys},'حُفظت أدوار الحساب.');
      }
      if (op === 'permissions' && a.has('users.manage_permissions')) {
        a.assertConfirm(input);
        const current = await ctx.api(access + '/catalog');
        const reason = plain(input,'reason').slice(0,500);
        const overrides = list(current,'permissions').flatMap(permission=>{
          const effect = plain(input,'permission-' + permission.key);
          return ['allow','deny'].includes(effect) ? [{permission_key:permission.key,effect,...(reason ? {reason} : {})}] : [];
        });
        if (overrides.length > 50) throw valueError('يمكن حفظ ٥٠ صلاحية مباشرة في المرة الواحدة.');
        return a.change(ctx,input,base + '/permission-overrides','PUT',{overrides},'حُفظت الصلاحيات المباشرة.');
      }
      if (op === 'restrict' && a.has('@manager')) {
        const kind = a.member(input,'kind',restrictionKinds.map(([value])=>value));
        const reason = a.required(input,'reason','اكتب سبب القيد.');
        const days = Number(plain(input,'duration_days'));
        const receivable = id(plain(input,'receivable_id'));
        if (kind === 'account_temporary' && (!Number.isInteger(days) || days < 1 || days > 365)) throw valueError('أدخل مدة من يوم إلى ٣٦٥ يومًا.');
        if (kind === 'debt_payment_only' && !receivable) throw valueError('أدخل رقم المستحق المرتبط بالحساب.');
        const body = {kind,reason,...(kind === 'account_temporary' || kind === 'debt_payment_only' && days > 0 ? {duration_days:days} : {}),
          ...(kind === 'debt_payment_only' ? {receivable_id:Number(receivable)} : {})};
        return a.change(ctx,input,executive + '/accounts/' + ctx.id + '/restrictions','POST',body,'سُجل القيد.');
      }
    },
  });

  const restrictColumns = [['الحساب','user_name'],['النوع',item=>restrictionKinds.find(([key])=>key===item.kind)?.[1] ?? item.kind],
    ['السبب','reason'],['الحالة',item=>item.active?'active':'lifted','status'],['تاريخ الإجراء','created_at','date']];
  collection('admin-restrictions',{
    ...roleFrame,title:'الحسابات المقيّدة',requires:['@manager'],path:executive + '/restrictions',
    slots:['restrictions','items'],detail:'admin-restriction',columns:restrictColumns,
    filterKeys:['search','scope','active'],filters:state=>field('اسم الحساب','search',{value:state.search,max:120})
      + select('النطاق','scope',[['','كل القيود'],['publication','النشر'],['account','الحساب']],state.scope)
      + select('الحالة','active',[['','النشطة والمرفوعة'],['true','النشطة'],['false','المرفوعة']],state.active),
  });
  register('admin-account-restrictions',{
    title:'سجل قيود الحساب',group,parent:'admin-people',detail:true,requires:['@manager'],
    async show(ctx) {
      const data = await ctx.api(executive + '/restrictions?per_page=50&user_id=' + ctx.id);
      return section('سجل القيود',table(list(data,'restrictions','items'),restrictColumns,{detail:'admin-restriction'}));
    },
  });
  register('admin-restriction',{
    title:'تفاصيل القيد',group,parent:'admin-restrictions',detail:true,requires:['@manager'],
    async show(ctx) {
      const raw = await ctx.api(executive + '/restrictions?per_page=100');
      const item = list(raw,'restrictions','items').find(row=>id(row.id)===ctx.id);
      if (!item) return section('تفاصيل القيد',web.notice('يمكن فتح القيد من قائمة الحسابات وتصفية النتائج.'));
      return section('القيد على ' + text(item.user_name,'الحساب'),facts(item,[['النوع','kind'],['السبب','reason'],['المسؤول','actor_name'],
        ['بدء القيد',row=>a.prettyDate(row.created_at)],['انتهاء القيد',row=>a.prettyDate(row.expires_at)],
        ['سبب رفع القيد','lift_reason'],['مرجع المستحق','receivable_reference']])
        + (id(item.user_id) ? actions(routeLink('platform/admin-person/' + id(item.user_id),'ملف الحساب')) : '')
        + (id(item.receivable_id) ? actions(routeLink('platform/admin-receivable/' + id(item.receivable_id),'متابعة المستحق')) : '')
        + (item.active ? actionForm('lift','رفع القيد',note('سبب رفع القيد')):''));
    },
    submit(ctx,op,input) {
      if (op !== 'lift') return;
      return a.change(ctx,input,executive + '/restrictions/' + ctx.id + '/lift','POST',
        {reason:a.required(input,'reason','اكتب سبب رفع القيد.')},'رُفع القيد.');
    },
  });

  const verStates = [['pending','قيد المراجعة'],['needs_more_info','يحتاج استكمالًا'],['approved','معتمد'],['rejected','مرفوض']];
  const verKinds = [['','الكل'],['owner','مالك'],['broker','دلال'],['office','مكتب']];
  const memo = new WeakMap();
  const applicantId = item => id(item.user_id ?? item.user?.id ?? item.id);
  for (const [key,detail,path,accessRule,title] of [
    ['admin-verification','admin-verification-case','/admin/account-verifications','accounts.verify_profiles','طلبات توثيق الحسابات'],
    ['admin-broker-verification','admin-broker-case','/admin/broker-account-verifications','brokers.verify_accounts','طلبات توثيق الدلالين'],
  ]) {
    const broker = detail === 'admin-broker-case';
    const statuses = broker ? verStates.filter(([state])=>state !== 'needs_more_info') : verStates;
    collection(key,{...roleFrame,title,path,detail,requires:[accessRule],slots:['applications','users','items'],idFrom:applicantId,
      columns:[['الاسم',item=>text(item.name,item.user?.name,'حساب')],['النوع',item=>text(item.type,item.account_type)],
        ['الحالة','status','status'],['تاريخ الطلب','submitted_at','date']],
      defaults:{status:'pending'},filterKeys:broker?['status']:['status','type'],
      filters:current=>select('الحالة','status',statuses,current.status) + (broker ? '' : select('نوع الطلب','type',verKinds,current.type)),
    });
    register(detail,{
      title:'مراجعة التحقق',group,parent:key,detail:true,requires:[accessRule],
      async show(ctx) {
        let item;
        for (const [state] of statuses) {
          const raw = await ctx.api(path + '?status=' + state + (broker ? '' : '&user_id=' + ctx.id));
          item = list(raw,'applications','users','items').find(row=>applicantId(row) === ctx.id);
          if (item) break;
        }
        if (!item) return section('مراجعة التحقق',web.notice('الطلب غير متاح لهذا الحساب.'));
        const documents = list(item.documents).filter(doc=>/^[a-z0-9_-]{1,80}$/i.test(doc.kind??''));
        memo.set(ctx.root,new Set(documents.map(row=>row.kind)));
        return section(text(item.name,item.user?.name,'طلب التوثيق'),facts(item,[['الحالة','status'],['نوع الحساب',row=>text(row.type,row.account_type)],
          ['الهاتف',row=>text(row.phone,row.user?.phone)],['المحافظة','governorate'],['مناطق العمل',row=>Array.isArray(row.work_areas)?row.work_areas.join(' · '):row.work_areas],
          ['الملاحظة','note'],['تاريخ التقديم',row=>a.prettyDate(row.submitted_at)]])
          + section('مستندات الطلب',documents.length ? actions(...documents.map(doc=>button('doc/' + doc.kind,text(doc.label,doc.original_name,doc.kind)))) : web.notice('لا توجد مرفقات متاحة.')))
          + (['pending','needs_more_info'].includes(item.status) ? section('قرار التوثيق',
            actionForm('approve','اعتماد التحقق',note('ملاحظة الاعتماد','note',false))
              + (broker ? '' : actionForm('more-info','طلب مستند أو توضيح إضافي',note('المطلوب')))
              + actionForm('reject','رفض الطلب',note('سبب الرفض'))) : '');
      },
      async action(ctx,op) {
        const kind = /^doc\/([a-z0-9_-]+)$/i.exec(op)?.[1];
        if (!kind || !memo.get(ctx.root)?.has(kind)) return;
        return a.filePreview(ctx,(broker ? '/broker/account-verification' : '/account-verification') + '/users/' + ctx.id + '/documents/' + kind,'مستند التوثيق');
      },
      submit(ctx,op,input) {
        if (!['approve','reject',...(broker?[]:['more-info'])].includes(op)) return;
        const body = op === 'approve' ? {note:plain(input,'note')} : {reason:a.required(input,'reason','أدخل سبب القرار.')};
        return a.change(ctx,input,path + '/' + ctx.id + '/' + op,'POST',body,'حُفظ قرار التوثيق.');
      },
    });
  }

  collection('admin-audit',{
    ...roleFrame,title:'سجل النشاط الإداري',requires:['audit.view'],path:access + '/audit-logs',slots:['logs','items'],
    columns:[['الإجراء','action'],['المسؤول','actor_name'],['نوع السجل','subject_type'],['مرجع السجل','subject_id'],['الوقت','created_at','date']],
    filterKeys:['action_prefix','target_user_id'],filters:state=>field('بداية اسم الإجراء','action_prefix',{value:state.action_prefix,max:120})
      + field('رقم الحساب المعني','target_user_id',{value:state.target_user_id,inputmode:'numeric',max:12}),
  });

  const settingCache = new WeakMap();
  register('admin-platform-settings',{
    ...roleFrame,title:'إعدادات المنصة',requires:['settings.view'],
    async show(ctx) {
      const raw = await ctx.api('/admin/settings');
      const settings = list(raw,'settings','items').filter(setting=>keyOf(setting.key));
      settingCache.set(ctx.root,new Map(settings.map(setting=>[setting.key,setting])));
      const editable = setting => {
        if (!a.has('settings.manage')) return '';
        const value = setting.value;
        const type = setting.value_type;
        const input = ['boolean','bool'].includes(type) ? select('القيمة','value',[['1','مفعّل'],['0','متوقف']],value?'1':'0')
          : field('القيمة','value',{value:text(value),max:180,inputmode:['integer','int','float','number'].includes(type)?'decimal':''});
        return actionForm('setting/' + setting.key,'تعديل ' + text(setting.label_ar,setting.key),input);
      };
      return section('إعدادات المنصة',table(settings,[['الإعداد',row=>text(row.label_ar,row.key)],
        ['المجموعة','group'],['القيمة',row=>row.value]]) + settings.map(editable).join(''));
    },
    submit(ctx,op,input) {
      if (!op.startsWith('setting/') || !a.has('settings.manage')) return;
      const key = op.slice(8);
      const setting = settingCache.get(ctx.root)?.get(key);
      if (!setting) return;
      let value = plain(input,'value');
      if (['boolean','bool'].includes(setting.value_type)) value = a.member(input,'value',['1','0']) === '1';
      if (['integer','int','float','double','number'].includes(setting.value_type)) {
        if (!value || !Number.isFinite(Number(value))) throw valueError('أدخل قيمة رقمية.');
        value = Number(value);
        if (['integer','int'].includes(setting.value_type) && !Number.isInteger(value)) throw valueError('أدخل عددًا صحيحًا.');
      }
      return a.change(ctx,input,'/admin/settings','PATCH',{settings:[{key,value}]},'حُفظ الإعداد.');
    },
  });

  const regionApi = '/admin/regions';
  const geoFields = row => field('اسم المنطقة','name_ar',{value:row?.name_ar,required:true,max:120})
    + field('الاسم بالإنجليزية','name_en',{value:row?.name_en,max:120})
    + field('الرمز','code',{value:row?.code,required:true,max:40});
  function regionValues(input) {
    const code=plain(input,'code');
    if(!/^[\w-]{1,40}$/.test(code)) throw valueError('أدخل رمزًا صحيحًا بحروف لاتينية أو أرقام.');
    return {code,name_ar:a.required(input,'name_ar','أدخل اسم المنطقة.',1),name_en:plain(input,'name_en') || null};
  }
  const boundaryField = '<label>نقاط الحدود، خط العرض ثم خط الطول في كل سطر<textarea name="points" rows="5" maxlength="4000" placeholder="15.35, 44.20"></textarea></label>';
  function boundaryPoints(input,required) {
    const source = p.digits(plain(input,'points'));
    if (!source && !required) return null;
    const points=source.split(/\n/).filter(line=>line.trim()).map(line=>{
      const values=line.trim().split(/[,،\s]+/).map(Number);
      if (values.length!==2 || !values.every(Number.isFinite) || Math.abs(values[0])>90 || Math.abs(values[1])>180) {
        throw valueError('اكتب خط العرض وخط الطول في كل سطر.');
      }
      return {latitude:values[0],longitude:values[1]};
    });
    if (points.length<3 || points.length>100) throw valueError('أدخل من ٣ إلى ١٠٠ نقطة حدود.');
    return points;
  }
  register('admin-regions',{
    ...roleFrame,title:'المناطق والخريطة',requires:['regions.manage'],
    async show(ctx) {
      const places = list(await ctx.api(regionApi + '/governorates'),'governorates');
      return section('المحافظات',table(places,[['المحافظة','name_ar'],['الرمز','code'],['عدد المناطق','cells_count'],['نشطة','is_active']],
        {detail:'admin-governorate'}) + actionForm('new-place','أضف محافظة',geoFields()) + actions(routeLink('admin-cells','المناطق الجغرافية')));
    },
    submit(ctx,op,input) {
      if (op === 'new-place') return a.change(ctx,input,regionApi + '/governorates','POST',regionValues(input),'أُضيفت المحافظة.');
    },
  });
  register('admin-governorate',{
    title:'إدارة المحافظة',group,parent:'admin-regions',detail:true,requires:['regions.manage'],
    async show(ctx) {
      const places = list(await ctx.api(regionApi + '/governorates'),'governorates');
      const place = places.find(row=>id(row.id)===ctx.id);
      if (!place) return section('إدارة المحافظة',web.notice('المحافظة غير متاحة.'));
      const cells = list(await ctx.api(regionApi + '/cells?governorate_id=' + ctx.id),'cells');
      return section(place.name_ar,actionForm('edit-place','حفظ بيانات المحافظة',geoFields(place)
        + checkbox('محافظة نشطة','is_active',Boolean(place.is_active),false)))
        + section('المناطق الجغرافية في المحافظة',table(cells,[['المنطقة','name_ar'],['الرمز','code'],['الإعلانات المنشورة','published_properties_count'],['نشطة','is_active']],{detail:'admin-cell'})
          + actionForm('new-cell','أضف منطقة جغرافية',geoFields() + boundaryField));
    },
    submit(ctx,op,input) {
      if(op === 'edit-place') return a.change(ctx,input,regionApi + '/governorates/' + ctx.id,'PATCH',
        {...regionValues(input),is_active:input.has('is_active')},'حُفظت المحافظة.');
      if(op === 'new-cell') return a.change(ctx,input,regionApi + '/cells','POST',
        {...regionValues(input),governorate_id:Number(ctx.id),points:boundaryPoints(input,true)},'أُضيفت المنطقة.');
    },
  });
  collection('admin-cells',{
    ...roleFrame,title:'المناطق الجغرافية',requires:['regions.manage'],path:regionApi + '/cells',slots:['cells'],detail:'admin-cell',
    columns:[['المنطقة','name_ar'],['المحافظة',item=>text(item.governorate?.name_ar,item.governorate_name)],['الرمز','code'],
      ['الإعلانات','published_properties_count'],['نشطة','is_active']],
    filterKeys:['search'],filters:state=>field('اسم المنطقة أو رمزها','search',{max:120,value:state.search}),
  });
  register('admin-cell',{
    title:'منطقة جغرافية',group,parent:'admin-cells',detail:true,requires:['regions.manage'],
    async show(ctx) {
      const [raw,cells] = await Promise.all([ctx.api(regionApi + '/cells/' + ctx.id + '/properties'),ctx.api(regionApi + '/cells')]);
      const cell = list(cells,'cells').find(row=>id(row.id)===ctx.id);
      const entries = list(raw,'properties','items');
      return (cell ? section(text(cell.name_ar,'المنطقة'),facts(cell,[['المحافظة',row=>row.governorate?.name_ar],['الرمز','code'],['نشطة','is_active']])
        + actionForm('edit-cell','تعديل المنطقة والحدود',geoFields(cell) + boundaryField
          + checkbox('منطقة نشطة','is_active',Boolean(cell.is_active),false))) : '')
        + section('عقارات المنطقة',table(entries,[['الإعلان','title'],['الحالة',row=>text(row.review_status,row.status),'status'],['الإنشاء','created_at','date']],
        {detail:'admin-listing-case'}) + actions(routeLink('admin-cells','كل المناطق')));
    },
    submit(ctx,op,input) {
      if (op!=='edit-cell') return;
      const points=boundaryPoints(input,false);
      return a.change(ctx,input,regionApi+'/cells/'+ctx.id,'PATCH',
        {...regionValues(input),is_active:input.has('is_active'),...(points?{points}:{})},'حُفظت المنطقة.');
    },
  });
})();
