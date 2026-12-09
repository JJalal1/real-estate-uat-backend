(() => {
  'use strict';

  const p = window.AqerPlatform;
  const web = window.AqerWeb;
  const { register, surface, links, rows, row, text, details, form, field, button, plain, id, list, esc } = p;
  const cities = () => window.aqUI.cityOptions;
  const types = [['apartment','شقة'],['house','منزل'],['villa','فيلا'],['building','عمارة'],['floor','دور'],
    ['land','أرض'],['shop','محل'],['office','مكتب'],['farm','مزرعة']];
  const purposes = [['sale','للبيع'],['rent','للإيجار']];
  const areaUnits = { sqm:'متر مربع', libna_sanaani:'لبنة صنعاني', libna_dhamari:'لبنة ذماري',
    qasaba_taizi_ashari:'قصبة تعزي عشاري', qasaba_taizi_hadawi:'قصبة تعزي هدوي', qasaba_ibbi:'قصبة إبي' };
  const currencies = [['YER','ريال يمني'],['YER_NEW','ريال يمني جديد'],['SAR','ريال سعودي'],['USD','دولار أمريكي']];
  const select = (title,name,choices,value='') => window.aqUI.select(title,name,choices,value);
  const catalog = 'server-catalog';
  let listingMap;
  const listingEditorSnapshots = new WeakMap();
  const uncertainSave = 'تعذّر تأكيد حفظ المسودة. بياناتك وصورك ما زالت في النموذج. راجع إعلانات حسابك قبل إعادة الحفظ.';
  const listingLink = record => {
    const key = id(record.id);
    return key ? `<a class="web-row" href="#live-property/${key}" data-web-detail="live-property/${key}">
      <span><strong>${esc(text(record.title,'إعلان عقاري'))}</strong><small>${esc(text(record.governorate,record.address))}</small></span></a>` : '';
  };
  const platformListings = (data, keys = ['properties','items']) => rows(list(data,keys).map(listingLink).filter(Boolean));

  const brokerFilters = new WeakMap();
  register('live-brokers', {
    title:'دليل الدلالين والمكاتب',parent:'brokers',authorized:false,
    async show(ctx) {
      const saved = brokerFilters.get(ctx.root) || {search:'',governorate:'',account_type:'',page:1};
      const query = new URLSearchParams({page:saved.page,per_page:15});
      if (saved.search) query.set('search',saved.search);
      if (saved.governorate) { query.set('governorate',saved.governorate); query.set('region_only','1'); }
      if (saved.account_type) query.set('account_type',saved.account_type);
      const response = await window.AqerAuth.request('/brokers?' + query);
      const found = list(response?.data,['brokers','items']);
      const content = found.map(item => row(text(item.office_name,item.name,'ملف معلن'),
        text(item.governorate,item.account_type), id(item.id) ? 'platform/advertiser/' + id(item.id) : ''));
      const pages = response?.meta;
      return surface('دليل الدلالين والمكاتب من خادم الاختبار',
        form('broker-filter',field('اسم الدلال أو المكتب','search',{value:saved.search,max:120})
          + select('المحافظة','governorate',cities(),saved.governorate)
          + select('نوع الحساب','account_type',[['','الكل'],['broker','دلال'],['office','مكتب']],saved.account_type),'بحث')
        + rows(content) + '<div class="web-actions">' + (saved.page > 1 ? button('broker-prev','السابق') : '')
        + (Number(pages?.last_page) > saved.page ? button('broker-next','التالي') : '') + '</div>');
    },
    submit(ctx,op,input) {
      if (op !== 'broker-filter') return;
      brokerFilters.set(ctx.root,{search:plain(input,'search').slice(0,120),governorate:plain(input,'governorate'),
        account_type:plain(input,'account_type'),page:1});
      return { reload:true };
    },
    action(ctx,op) {
      const saved = brokerFilters.get(ctx.root) || {search:'',governorate:'',account_type:'',page:1};
      if (!['broker-prev','broker-next'].includes(op)) return;
      brokerFilters.set(ctx.root,{...saved,page:Math.min(500,Math.max(1,saved.page + (op.endsWith('next') ? 1 : -1)))});
      return { reload:true };
    },
  });

  register('advertiser', {
    detail:true,title:'الملف العام للمعلن',parent:'live-brokers',authorized:false,
    async show(ctx) {
      const [profile, properties, rating] = await Promise.all([
        ctx.api('/advertisers/' + ctx.id + '/profile'),
        ctx.api('/properties?advertiser_id=' + ctx.id + '&per_page=12'),
        ctx.api('/advertisers/' + ctx.id + '/ratings/summary').catch(() => null),
      ]);
      return surface(text(profile.office_name,profile.name,'المعلن'),details([
        ['المحافظة',profile.governorate],['نبذة',text(profile.bio,profile.public_bio)],
        ['التقييم',text(rating?.average,rating?.rating_average,profile.rating_average)],
        ['عدد التقييمات',text(rating?.count,rating?.rating_count,profile.rating_count)],
      ]) + links(['platform/contact-advertiser/' + ctx.id,'راسل المعلن','primary'],
        ['platform/report-advertiser/' + ctx.id,'الإبلاغ عن المعلن'])
        + (window.AqerAuth.signedIn() ? form('rating',select('التقييم من خمس نجوم','rating',
          [[1,'نجمة'],[2,'نجمتان'],[3,'ثلاث نجوم'],[4,'أربع نجوم'],[5,'خمس نجوم']],5)
          + '<label>تعليق اختياري<textarea name="comment" maxlength="1000" rows="3"></textarea></label>',
          'احفظ التقييم','يتحقق الخادم من وجود صفقة مؤكدة بين الطرفين.') : ''))
        + surface('إعلانات المعلن',platformListings(properties));
    },
    async submit(ctx,op,input) {
      if (op !== 'rating') return;
      const value = Number(plain(input,'rating'));
      if (![1,2,3,4,5].includes(value)) throw p.valueError('اختر تقييمًا من نجمة إلى خمس نجوم.');
      await ctx.api('/advertisers/' + ctx.id + '/rating',{method:'PUT',authorized:true,body:{rating:value,comment:plain(input,'comment')}});
      return {reload:true,message:'حُفظ تقييمك.'};
    },
  });

  register('favorites-account', {
    title:'مفضلة الحساب',parent:'saved',
    async show(ctx) {
      const result = await ctx.api('/favorites');
      const items = list(result,['favorites','items','properties']).map(item=>item.property ?? item);
      return surface('المفضلة المرتبطة بحسابك',platformListings(items) + links([catalog,'تصفّح الإعلانات'],['saved','مفضلة المتصفح']));
    },
  });

  register('listing-engagement', {
    title:'التفاعل مع الإعلان',parent:catalog,detail:true,authorized:false,
    async show(ctx) {
      const comments = await ctx.api('/properties/' + ctx.id + '/comments');
      const commentsMarkup = rows(list(comments,['comments','items']).map(item =>
        row(text(item.author?.name,item.user_name,item.author_name,'مستخدم عقار اليمن'),text(item.body,item.comment,item.text))));
      const signed = window.AqerAuth.signedIn();
      return surface('التعليقات والتواصل',links(['live-property/' + ctx.id,'العودة إلى الإعلان'],
        ['platform/contact-property/' + ctx.id,'التواصل مع المعلن','primary'],['platform/report-property/' + ctx.id,'الإبلاغ عن الإعلان'])
        + commentsMarkup
        + (signed ? form('comment',p.paragraph('تعليقك','body',1000),'انشر التعليق')
          + '<div class="web-actions">' + button('favorite-save','احفظ في مفضلة الحساب') + button('favorite-remove','أزل من مفضلة الحساب') + '</div>'
          : links(['login','سجّل الدخول للتعليق والحفظ'])));
    },
    async submit(ctx,op,input) {
      if (op !== 'comment') return;
      const body = plain(input,'body');
      if (body.length < 2) throw p.valueError('اكتب تعليقًا من حرفين على الأقل.');
      await ctx.api('/properties/' + ctx.id + '/comments',{method:'POST',body:{body},authorized:true});
      return {reload:true,message:'تم إرسال التعليق.'};
    },
    async action(ctx,op) {
      if (!['favorite-save','favorite-remove'].includes(op)) return;
      await ctx.api('/properties/' + ctx.id + '/favorite',{method:op === 'favorite-save' ? 'PUT' : 'DELETE',authorized:true});
      return {message:op === 'favorite-save' ? 'حُفظ الإعلان في حسابك.' : 'أُزيل الإعلان من مفضلة حسابك.'};
    },
  });

  for (const [key,target] of [['report-property','listing'],['report-advertiser','advertiser']]) {
    register(key, {
      title:target === 'listing' ? 'بلاغ عن إعلان' : 'بلاغ عن معلن',parent:catalog,detail:true,
      show() {
        return surface('إرسال بلاغ للدعم',form('report',
          select('سبب البلاغ','reason',[['fraud','احتيال'],['misleading','معلومات مضللة'],['duplicate','تكرار'],
            ['spam','محتوى مزعج'],['abuse','إساءة'],['privacy','خصوصية'],['other','أخرى']])
          + p.paragraph('تفاصيل البلاغ','details',5000),'إرسال البلاغ'));
      },
      async submit(ctx,op,input) {
        if (op !== 'report') return;
        const why = plain(input,'reason'), body = plain(input,'details');
        if (body.length < 5) throw p.valueError('أضف تفاصيل واضحة للبلاغ.');
        await ctx.api('/reports',{method:'POST',body:{target_type:target,target_id:Number(ctx.id),reason:why,details:body}});
        if (ctx.active()) ctx.root.querySelector('[data-platform-body]').innerHTML = surface('تم إرسال البلاغ',links(['help-cases','طلبات الدعم']));
        return {message:'أُرسل البلاغ إلى الدعم.'};
      },
    });
  }

  for (const [key,endpoint] of [['contact-property','/properties/'],['contact-advertiser','/brokers/']]) {
    register(key, {
      title:'التواصل مع المعلن',parent:catalog,detail:true,
      show() {
        return surface('تواصل عبر حسابك',form('open-conversation','<p>ستُفتح محادثة مرتبطة بحسابك لدى عقار اليمن.</p>','افتح المحادثة')
          + (key === 'contact-property' ? '<div class="web-actions">' + button('phone','اعرض رقم الاتصال المتاح') + '</div><div data-contact-result></div>' : ''));
      },
      async submit(ctx,op) {
        if (op !== 'open-conversation') return;
        const data = await ctx.api(endpoint + ctx.id + '/conversation',{method:'POST',body:{}});
        const thread = id(data?.thread?.id ?? data?.thread_id ?? data?.id);
        if (!thread) throw p.valueError('لم يرجع الخادم رابط المحادثة.');
        return {route:'platform/message/' + thread};
      },
      async action(ctx,op) {
        if (op !== 'phone' || key !== 'contact-property') return;
        const data = await ctx.api('/properties/' + ctx.id + '/contact');
        const phone = p.digits(text(data?.phone,data?.contact_phone)).replace(/[\s()-]/g,'');
        const slot = ctx.root.querySelector('[data-contact-result]');
        if (/^\+?\d{7,18}$/.test(phone)) slot.innerHTML = `<a class="secondary" href="tel:${phone}"><bdi>${phone}</bdi></a>`;
        else slot.textContent = 'رقم الاتصال غير متاح لهذا الإعلان.';
      },
    });
  }

  const directions = [['','اختر الواجهة'],['north','شمالية'],['south','جنوبية'],['east','شرقية'],['west','غربية'],
    ['northeast','شمالية شرقية'],['northwest','شمالية غربية'],['southeast','جنوبية شرقية'],['southwest','جنوبية غربية'],['multiple','أكثر من واجهة']];
  const dimensions = [
    ['bedrooms','غرف النوم'],['bathrooms','الحمامات'],['floor_number','رقم الدور'],
    ['unit_number','رقم الوحدة'],['building_reference','معرّف المبنى'],['floors_count','عدد الأدوار'],
    ['shop_openings','عدد فتحات المحل'],['monthly_rent','الإيجار الشهري'],['rental_term_months','مدة الإيجار بالأشهر'],
    ['advance_months','الأشهر المدفوعة مقدمًا'],
  ];
  function listingFields(draft, editing) {
    const conditions = Array.isArray(draft.rental_conditions) ? draft.rental_conditions : [];
    const v = key => key === 'rental_term_months' ? conditions.find(row => row.kind === 'duration')?.months ?? draft[key] ?? ''
      : key === 'advance_months' ? conditions.find(row => row.kind === 'advance')?.months ?? draft[key] ?? '' : draft[key] ?? '';
    const otherConditions = conditions.filter(row => !['duration','advance'].includes(row.kind));
    const hasRecordedArea = editing && v('area_value') !== '';
    const areaValue = hasRecordedArea ? v('area_value') : v('area_m2');
    const areaUnit = hasRecordedArea ? v('area_unit') || 'sqm' : 'sqm';
    return '<div class="platform-listing-fields">'
      + field('عنوان الإعلان','title',{value:v('title'),required:true,max:160})
      + select('نوع العقار','type',types,v('type'))
      + select('الغرض','purpose',purposes,v('purpose'))
      + select('المحافظة','governorate',cities(),v('governorate'))
      + field('الحي أو المديرية','district',{value:v('district'),max:120})
      + field('العنوان','address',{value:v('address'),required:true,max:250})
      + field('السعر','price',{value:v('price'),inputmode:'decimal',required:true,max:14})
      + select('العملة','currency',currencies,v('currency'))
      + field('المساحة (' + (areaUnits[areaUnit] || 'الوحدة المسجلة') + ')','area_value',{value:areaValue,inputmode:'decimal',max:10})
      + `<input type="hidden" name="area_unit" value="${esc(areaUnit)}">`
      + field('خط العرض','latitude',{value:v('latitude'),inputmode:'decimal',required:!editing,max:14})
      + field('خط الطول','longitude',{value:v('longitude'),inputmode:'decimal',required:!editing,max:14})
      + '</div>' + p.paragraph('وصف العقار','description',5000,v('description'))
      + '<details class="platform-disclosure" data-editor-map><summary>اختر الموقع وحدود الأرض على الخريطة</summary>'
      + '<p class="web-meta">اضغط على الخريطة لتثبيت الموقع. لرسم الحدود، اختر وضع الحدود ثم أضف ثلاث زوايا على الأقل.</p>'
      + '<div class="web-actions"><button type="button" class="secondary" data-map-boundary>ابدأ رسم الحدود</button>'
      + '<button type="button" class="secondary" data-map-clear>امسح الحدود</button></div>'
      + '<p role="status" data-map-message></p><div class="platform-pin-map" data-pin-map aria-label="تحديد موقع العقار"></div></details>'
      + `<input type="hidden" name="land_boundary_geojson" value="${esc(draft.land_boundary_geojson && typeof draft.land_boundary_geojson === 'object'
        ? JSON.stringify(draft.land_boundary_geojson) : v('land_boundary_geojson'))}">`
      + '<details class="platform-disclosure" open><summary>مواصفات العقار والملكية</summary><div class="platform-listing-fields">'
      + select('نوع الملكية','tenure_type',[['','اختر الملكية'],['freehold','حر'],['waqf','وقف']],v('tenure_type'))
      + select('واجهة المبنى أو الأرض','building_facade',directions,v('building_facade'))
      + select('موقف سيارة','has_parking',[['','اختر'],['1','متوفر'],['0','غير متوفر']],v('has_parking') === '' ? '' : v('has_parking') ? '1' : '0')
      + dimensions.map(([key,title]) => field(title,key,{value:v(key),max:64})).join('')
      + field('عدد الوحدات لكل دور بالترتيب','units_per_floor',{value:Array.isArray(draft.units_per_floor) ? draft.units_per_floor.join(', ') : '',max:250})
      + field('هاتف التواصل','contact_phone',{value:v('contact_phone'),type:'tel',max:32})
      + '</div>' + (otherConditions.length ? '<p class="web-meta">شروط إيجار أخرى محفوظة: '
        + otherConditions.map(row => esc(row.kind === 'guarantor' ? 'ضمانة تجارية' : row.kind === 'deposit' ? 'تأمين'
          : row.kind === 'special' ? row.text : 'شرط مسجل')).join('، ') + '</p>' : '') + '</details>'
      + '<label>صور العقار<input name="images" type="file" accept="image/jpeg,image/png,image/webp" multiple></label>'
      + '<label>مستندات العقار عند الحاجة<input name="proof_documents" type="file" accept="image/jpeg,image/png,image/webp" multiple></label>'
      + (editing ? '<label class="platform-toggle"><input type="checkbox" name="replace_images">استبدل الصور الحالية بالصور المختارة</label>' : '');
  }

  async function saveListing(ctx, input) {
    const editor = ctx.root.querySelector('[data-web-form="platform:listing-save"]');
    editor.querySelectorAll('[aria-invalid="true"]').forEach(control => control.removeAttribute('aria-invalid'));
    const upload = new FormData();
    const required = ['title','type','purpose','governorate','address','price','currency','description'];
    for (const key of [...required,'district','area_value','latitude','longitude','tenure_type','has_parking','building_facade',
      'contact_phone',...dimensions.map(([name]) => name)]) {
      const original = plain(input,key);
      const value = ['price','area_value','latitude','longitude','contact_phone',...dimensions.map(([name]) => name)].includes(key)
        ? p.digits(original) : original;
      if (required.includes(key) && !value) throw p.valueError('أكمل الحقول المطلوبة، بما فيها المحافظة.');
      if (value) upload.append(key,value);
    }
    if (!/^\d{1,12}(?:\.\d{1,2})?$/.test(upload.get('price')) || Number(upload.get('price')) <= 0) {
      throw p.valueError('أدخل سعرًا أكبر من صفر.');
    }
    const lat = upload.get('latitude'), lon = upload.get('longitude');
    if ((!ctx.id || lat || lon) && (!lat || !lon || !Number.isFinite(Number(lat) + Number(lon))
      || Number(lat) < -90 || Number(lat) > 90 || Number(lon) < -180 || Number(lon) > 180)) {
      throw p.valueError('أدخل إحداثيين صحيحين لموقع العقار.');
    }
    if (!ctx.id) upload.append('listing_input_version','9');
    upload.append('sai_policy_version','2');
    if (upload.has('area_value')) {
      const areaUnit = plain(input,'area_unit') || 'sqm';
      if (!Object.hasOwn(areaUnits,areaUnit)) throw p.valueError('وحدة المساحة المسجلة غير مدعومة في هذا المحرر. راجع الدعم قبل تعديلها.');
      upload.append('area_unit',areaUnit);
    }
    const boundary = plain(input,'land_boundary_geojson');
    if (upload.get('type') === 'land' && boundary) upload.append('land_boundary_geojson',boundary);
    const units = p.digits(plain(input,'units_per_floor')).split(/[،,\s]+/).filter(Boolean);
    if (units.length) {
      if (units.some(value => !/^\d{1,3}$/.test(value))) throw p.valueError('أدخل عدد الوحدات لكل دور بالأرقام.');
      upload.append('units_per_floor',JSON.stringify(units.map(Number)));
    }
    const files = input.getAll('images').filter(file => file.size);
    if (files.length > 12 || files.some(file => file.size > 8 * 1024 * 1024 || !/^image\/(jpeg|png|webp)$/.test(file.type))) {
      throw p.valueError('أرفق حتى ١٢ صورة JPEG أو PNG أو WebP، بحجم يصل إلى ٨ ميغابايت للصورة.');
    }
    for (const file of files) upload.append('images[]',file);
    const documents = input.getAll('proof_documents').filter(file => file.size);
    if (documents.length > 5 || documents.some(file => file.size > 10 * 1024 * 1024 || !/^image\/(jpeg|png|webp)$/.test(file.type))) {
      throw p.valueError('أرفق حتى ٥ صور للمستندات بحجم يصل إلى ١٠ ميغابايت لكل صورة.');
    }
    for (const file of documents) upload.append('proof_documents[]',file);
    if (input.has('replace_images') && files.length) upload.append('replace_images','1');
    if (upload.get('purpose') === 'rent') {
      const snapshot = listingEditorSnapshots.get(ctx.root);
      if (ctx.id && !snapshot) throw p.valueError('أعد فتح الإعلان لتحميل شروط الإيجار المسجلة قبل الحفظ.');
      const conditions = (snapshot?.rentalConditions ?? []).map(row => ({...row}));
      for (const [key,kind] of [['rental_term_months','duration'],['advance_months','advance']]) {
        const raw = p.digits(plain(input,key));
        const index = conditions.findIndex(row => row.kind === kind);
        if (!raw) { if (index >= 0) conditions.splice(index,1); continue; }
        if (!/^\d{1,2}$/.test(raw) || Number(raw) < 1 || Number(raw) > 24) {
          throw p.valueError('مدة العقد وأشهر المقدم يجب أن تكون بين شهر واحد و٢٤ شهرًا.');
        }
        const condition = {kind,months:Number(raw)};
        if (index >= 0) conditions[index] = condition;
        else conditions.push(condition);
      }
      const duration = conditions.find(row => row.kind === 'duration')?.months;
      const advance = conditions.find(row => row.kind === 'advance')?.months;
      if (duration && advance && advance > duration) throw p.valueError('عدد أشهر المقدم لا يمكن أن يتجاوز مدة التأجير.');
      upload.append('rental_conditions',JSON.stringify(conditions));
    }
    let data;
    try {
      data = await ctx.api('/properties' + (ctx.id ? '/' + ctx.id : ''),{method:'POST',body:upload});
    } catch (error) {
      if (error.uncertainResponse) throw p.valueError(uncertainSave);
      const invalid = Array.from(editor.elements).filter(control => error.invalidFields?.includes(control.name));
      if (!invalid.length) throw error;
      const labels = invalid.map(control => {
        const section = control.closest('details');
        if (section) section.open = true;
        control.setAttribute('aria-invalid','true');
        return control.labels?.[0]?.firstChild?.textContent?.trim();
      }).filter(Boolean);
      invalid[0].focus();
      if (!labels.length) throw error;
      throw p.valueError('راجع بيانات الإعلان في الحقول التالية. ' + labels.join('، ')
        + (window.AqerApi.validationText(error) ? '. ' + window.AqerApi.validationText(error) : ''));
    }
    const saved = id(data?.property?.id ?? data?.id);
    if (!saved) throw p.valueError(uncertainSave);
    return {route:'platform/listing-status/' + saved};
  }

  function publicationBasis(property) {
    const purpose = property?.purpose;
    const amount = Number(purpose === 'rent' ? property.monthly_rent : property?.price);
    const currency = property?.currency;
    return ['sale','rent'].includes(purpose) && currencies.some(([key]) => key === currency)
      && Number.isFinite(amount) && amount > 0 ? `${purpose}|${currency}|${amount.toFixed(2)}` : '';
  }

  function publicationForm(property, policy, access) {
    if (policy?.sai_policy_version !== 2 || !Array.isArray(policy.allowed_rate_percents) || !publicationBasis(property)) {
      return web.notice('راجع السعر وشروط السعي قبل إرسال الإعلان.');
    }
    const payer = property.purpose === 'rent'
      ? [['tenant','المستأجر'],['landlord','المؤجر']]
      : [['buyer','المشتري'],['seller','البائع']];
    const rates = policy.allowed_rate_percents.filter(rate => typeof rate === 'number' && rate >= 0 && rate <= 100);
    return form('listing-submit', select('من يتحمّل السعي','sai_payer',payer,policy.payer)
      + select('نسبة السعي','sai_rate',[['','اختر النسبة'],...rates.map(rate => [String(rate),`${rate}%`])])
      + `<input type="hidden" name="sai_basis" value="${esc(publicationBasis(property))}">`
      + (policy.platform_terms_message
        ? `<label class="platform-toggle"><input name="platform_terms" type="checkbox">${esc(policy.platform_terms_message)}</label>` : '')
      + (access.upgrade_required
        ? '<label class="platform-toggle"><input name="upgrade" type="checkbox" required>أوافق على ترقية حسابي إلى دلال لنشر إعلان إضافي</label>' : '')
      + '<label class="platform-toggle"><input name="confirm" type="checkbox" required>راجعت البيانات وأريد إرسال الإعلان للمراجعة</label>',
      'أرسل للمراجعة');
  }

  function disposePicker() {
    if (!listingMap) return;
    listingMap.remove();
    listingMap = null;
  }
  window.AqerDisposeListingMap = disposePicker;

  async function openPicker(disclosure) {
    const panel = disclosure.querySelector('[data-pin-map]');
    const status = disclosure.querySelector('[data-map-message]');
    if (panel.dataset.ready) {
      listingMap?.invalidateSize();
      return;
    }
    panel.dataset.ready = 'true';
    status.textContent = 'جارٍ تحميل الخريطة…';
    try {
      const L = await window.AqerExplore.loadLeaflet();
      if (!panel.isConnected) return;
      const editor = disclosure.closest('form');
      const latitude = editor.elements.namedItem('latitude'), longitude = editor.elements.namedItem('longitude');
      const boundary = editor.elements.namedItem('land_boundary_geojson');
      const begin = disclosure.querySelector('[data-map-boundary]');
      const reset = disclosure.querySelector('[data-map-clear]');
      const initial = latitude.value && longitude.value ? [Number(latitude.value),Number(longitude.value)] : null;
      const valid = initial?.every(Number.isFinite);
      const map = L.map(panel,{scrollWheelZoom:false}).setView(valid ? initial : [15.355,44.20],valid ? 15 : 11);
      listingMap = map;
      L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png',{maxZoom:19,
        attribution:'&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'}).addTo(map);
      let marker, outline, drawing = false, corners = [];
      if (valid) marker = L.circleMarker(initial,{radius:7,color:'#087c7c'}).addTo(map);
      try {
        const geometry = JSON.parse(boundary.value);
        if (geometry.type === 'Polygon') corners = geometry.coordinates[0].slice(0,-1);
      } catch { /* No prior boundary. */ }

      function showBoundary() {
        if (outline) outline.remove();
        if (corners.length) outline = (corners.length >= 3 ? L.polygon : L.polyline)(
          corners.map(([lon,lat])=>[lat,lon]),{color:'#087c7c'}).addTo(map);
        boundary.value = corners.length >= 3 ? JSON.stringify({type:'Polygon',coordinates:[[...corners,corners[0]]]}) : '';
      }
      showBoundary();
      begin.onclick = () => {
        if (editor.elements.namedItem('type').value !== 'land') {
          status.textContent = 'رسم الحدود متاح عند اختيار نوع العقار «أرض».';
          return;
        }
        drawing = !drawing;
        begin.textContent = drawing ? 'أنهِ رسم الحدود' : 'ابدأ رسم الحدود';
        begin.setAttribute('aria-pressed',String(drawing));
        status.textContent = drawing ? 'أضف زوايا حدود الأرض على الخريطة.' : 'يمكنك الآن تثبيت نقطة الموقع.';
      };
      reset.onclick = () => { corners=[]; showBoundary(); status.textContent='مُسحت حدود الأرض.'; };
      map.on('click',event => {
        const {lat,lng} = event.latlng;
        if (drawing) {
          if (corners.length >= 30) {status.textContent='الحد الأقصى ٣٠ نقطة.';return;}
          corners.push([Number(lng.toFixed(6)),Number(lat.toFixed(6))]);
          showBoundary();
          status.textContent = 'عدد نقاط الحدود: ' + corners.length;
        } else {
          latitude.value = lat.toFixed(6);
          longitude.value = lng.toFixed(6);
          if (marker) marker.setLatLng(event.latlng);
          else marker = L.circleMarker(event.latlng,{radius:7,color:'#087c7c'}).addTo(map);
          status.textContent = 'تم تحديد موقع العقار.';
        }
      });
      status.textContent = 'الخريطة جاهزة لاختيار الموقع.';
    } catch {
      delete panel.dataset.ready;
      status.textContent = 'تعذّر تحميل الخريطة. يمكنك إدخال الإحداثيات في النموذج.';
    }
  }
  document.addEventListener('toggle', event => {
    if (event.target.matches?.('[data-editor-map][open]')) void openPicker(event.target);
  }, true);

  for (const [key,title,editing] of [['listing-create','إضافة إعلان عقاري',false],['listing-edit','تعديل إعلان عقاري',true]]) {
    register(key,{
      title,parent:'account-listings',detail:editing,
      async show(ctx) {
        const raw = editing ? await ctx.api('/properties/' + ctx.id) : {};
        const draft = raw?.property ?? raw ?? {};
        listingEditorSnapshots.set(ctx.root,{rentalConditions:Array.isArray(draft.rental_conditions)
          ? draft.rental_conditions.map(row => ({...row})) : []});
        if (editing && draft.can_edit === false) return surface(title,web.notice('هذا الإعلان غير متاح للتحرير في حالته الحالية.'));
        return surface(title,form('listing-save',listingFields(draft,editing),'احفظ المسودة',
          'الحفظ يحفظ بيانات الإعلان وصوره. إرسال الإعلان للمراجعة خطوة مستقلة.'));
      },
      submit(ctx,op,input) { return op === 'listing-save' ? saveListing(ctx,input) : null; },
    });
  }

  const accountListingPages = new WeakMap();
  register('account-listings', {
    title:'إعلانات حسابي',parent:'my-listings',
    async show(ctx) {
      const current = accountListingPages.get(ctx.root) || 1;
      const result = await ctx.raw('/properties/mine/list?view=workspace&per_page=25&page=' + current);
      const data = result?.data;
      const lastPage = Math.max(1, Number(result?.meta?.last_page) || 1);
      return surface('إعلانات حسابي',links(['listing-create','أضف إعلانًا','primary'],['my-listings','المسودات المحلية'])
        + rows(list(data,['properties','listings','items']).map(item => row(text(item.title,'إعلان'),text(item.status,item.lifecycle_status),
          id(item.id) ? 'platform/listing-status/' + id(item.id) : '')))
        + (lastPage > 1 || current > 1 ? '<nav class="web-actions" aria-label="صفحات إعلانات حسابي">'
          + (current > 1 ? button('listings-prev','السابق') : '')
          + '<span>صفحة ' + new Intl.NumberFormat('ar-YE').format(current) + '</span>'
          + (current < lastPage ? button('listings-next','التالي') : '') + '</nav>' : ''));
    },
    action(ctx,op) {
      if (!['listings-prev','listings-next'].includes(op)) return;
      const current = accountListingPages.get(ctx.root) || 1;
      accountListingPages.set(ctx.root,Math.max(1,current + (op === 'listings-next' ? 1 : -1)));
      return {reload:true};
    },
  });

  register('listing-status', {
    detail:true,title:'حالة الإعلان',parent:'account-listings',
    async show(ctx) {
      const raw = await ctx.api('/properties/' + ctx.id);
      const property = raw?.property ?? raw;
      const state = text(property?.status,property?.lifecycle_status);
      const review = text(property?.review_status);
      const canSubmit = state === 'draft' || review === 'returned_for_correction';
      const [proofs, rules] = await Promise.all([
        ctx.api('/properties/' + ctx.id + '/proof-documents'),
        canSubmit ? Promise.all([ctx.api('/listing-sai-policy?purpose=' + encodeURIComponent(property.purpose) + '&sai_policy_version=2'),
          ctx.api('/listing-access')]) : null,
      ]);
      return surface(text(property?.title,'حالة الإعلان'),details([['الحالة',state],['السعر',property?.price],['المحافظة',property?.governorate]])
        + links(['platform/listing-edit/' + ctx.id,'تعديل الإعلان'],['platform/listing-decision/' + ctx.id,'ملاحظات المراجعة'])
        + (list(proofs).filter(doc => id(doc.id)).map(doc => button('view-proof/' + id(doc.id),
          text(doc.original_name,'فتح مستند العقار'))).join(''))
        + (rules ? publicationForm(property,...rules) : ''));
    },
    async action(ctx,op) {
      const match = /^view-proof\/([1-9]\d{0,11})$/.exec(op);
      if (match) await window.AqerAdmin.filePreview(ctx,'/listing-documents/' + match[1],'مستند العقار');
    },
    async submit(ctx,op,input) {
      if (op !== 'listing-submit') return;
      if (!input.has('confirm')) throw p.valueError('أكّد رغبتك في إرسال الإعلان.');
      const propertyPath = '/properties/' + ctx.id;
      const basis = plain(input,'sai_basis');
      const rate = plain(input,'sai_rate');
      if (!rate || !/^\d{1,3}$/.test(rate) || Number(rate) > 100) throw p.valueError('اختر نسبة السعي.');
      if (Number(rate) > 0 && !input.has('platform_terms')) throw p.valueError('أكّد قبول شروط نسبة التطبيق.');
      await ctx.api(propertyPath + '/sai',{method:'PUT',body:{
        sai_policy_version:2,sai_choice_basis:basis,sai_payer:plain(input,'sai_payer'),
        sai_amount_type:'percentage',broker_sai_rate_percent:Number(rate),
        ...(Number(rate) > 0 ? {platform_terms_decision:'accept'} : {}),
      }});
      await ctx.api(propertyPath + '/submit',{method:'POST',body:{publish_now:true,
        ...(input.has('upgrade') ? {upgrade_to_broker:true} : {}),
      }});
      return {message:'أُرسل الإعلان للمراجعة.',reload:true};
    },
  });

  register('listing-decision', {
    detail:true,title:'قرار مراجعة الإعلان',parent:'account-listings',
    async show(ctx) {
      const item = await ctx.api('/support/listing-decisions/' + ctx.id);
      return surface('قرار مراجعة الإعلان',details([['الحالة',text(item?.status,item?.decision)],
        ['الملاحظات',text(item?.reason,item?.note,item?.message)]]) + links(['platform/listing-edit/' + ctx.id,'عدّل إعلانك'])
        + form('review-decision',p.paragraph('ماذا تريد من فريق المراجعة؟','body',4000),'اطلب مراجعة القرار'));
    },
    async submit(ctx,op,input) {
      if (op !== 'review-decision') return;
      const body = plain(input,'body');
      if (body.length < 2) throw p.valueError('اكتب سبب طلب المراجعة.');
      const result = await ctx.api('/support/listing-decisions/' + ctx.id + '/review',{
        method:'POST',body:{body,client_key:crypto.randomUUID()},
      });
      const caseId = id(result?.case?.id ?? result?.case_id ?? result?.id);
      return caseId ? {route:'platform/help-case/' + caseId} : {message:'وصل طلب المراجعة إلى الدعم.'};
    },
  });

  register('live-projects', {
    title:'المشاريع العقارية المنشورة',parent:'projects',authorized:false,
    async show(ctx) {
      const result = await ctx.api('/developments');
      return surface('المشاريع في خادم الاختبار',rows(list(result,['projects','developments','items']).map(item =>
        row(text(item.name,item.title,'مشروع'),text(item.governorate,item.city,item.address),
          id(item.id) ? 'platform/development/' + id(item.id) : ''))) + links(['projects','مشاريع المعاينة']));
    },
  });
  register('development', {
    title:'تفاصيل المشروع العقاري',parent:'live-projects',detail:true,authorized:false,
    async show(ctx) {
      const data = await ctx.api('/developments/' + ctx.id);
      const item = data?.development ?? data?.project ?? data ?? {};
      return surface(text(item.name,item.title,'مشروع عقاري'),details([['الموقع',text(item.address,item.governorate,item.city)],
        ['الحالة',item.status],['عن المشروع',item.description]]) + links(['live-projects','ارجع إلى المشاريع']));
    },
  });

  register('property-journey', {
    title:'رحلة البحث عن عقار',parent:'account',authorized:false,
    show() {
      return '<div class="platform-grid">' + surface('ابدأ البحث',links([catalog,'الإعلانات المنشورة'],['nearby','بالقرب منك'],['saved-searches','بحوثك']))
        + surface('راجع اختياراتك',links(['favorites-account','مفضلة الحساب'],['recent','شوهد مؤخرًا'],['compare','قارن العقارات']))
        + surface('تابع التواصل والاتفاق',links(['account-inbox','الرسائل'],['agreements-live','الاتفاقات'],['rentals-live','عقود الإيجار'])) + '</div>';
    },
  });

  register('nearby', {
    title:'عقارات بالقرب منك',parent:catalog,authorized:false,
    show() {
      return surface('عقارات بالقرب منك', '<p>يمكنك طلب البحث بموقع جهازك. يعرض الموقع إعلانات الاختبار الأقرب إلى النقطة المحددة.</p>'
        + '<div class="web-actions">' + button('locate','استخدم موقعي','primary') + '</div><div data-nearby-results></div>'
        + links([catalog,'البحث حسب المحافظة']));
    },
    async action(ctx,op) {
      if (op !== 'locate') return;
      if (!navigator.geolocation) throw p.valueError('ميزة الموقع غير متاحة في هذا المتصفح.');
      const position = await new Promise((resolve,reject) => navigator.geolocation.getCurrentPosition(resolve,
        () => reject(p.valueError('تعذّر تحديد موقعك. تحقّق من إذن الموقع أو ابحث حسب المحافظة.')),
        {timeout:10000,maximumAge:60000}));
      if (!ctx.active()) return;
      const query = new URLSearchParams({latitude:position.coords.latitude.toFixed(3),
        longitude:position.coords.longitude.toFixed(3),radius_km:20,per_page:15});
      const data = await ctx.api('/properties/nearby?' + query);
      if (ctx.active()) ctx.root.querySelector('[data-nearby-results]').innerHTML = platformListings(data);
    },
  });

  register('saved-searches', {
    title:'البحوث المحفوظة',parent:catalog,authorized:false,
    show() {
      const saved = readSearches();
      return surface('البحوث على هذا المتصفح',web.notice('تُحفظ روابط البحوث هنا ويمكن فتحها مرة أخرى.')
        + rows(saved.map((s,index)=>`<div class="web-row"><a class="web-link" href="#${esc(s.route)}">${esc(s.name)}</a>
          ${button('delete/' + index,'أزل')}</div>`)) + links([catalog,'اختر فلاتر البحث']));
    },
    action(ctx,op) {
      const index = /^delete\/(\d{1,2})$/.exec(op);
      if (!index) return;
      localStorage.setItem('aqer.web.saved-searches',JSON.stringify(readSearches().filter((_,i)=> i !== Number(index[1]))));
      return {reload:true,message:'أُزيل البحث المحفوظ.'};
    },
  });
  function readSearches() {
    try {
      const value = JSON.parse(localStorage.getItem('aqer.web.saved-searches') || '[]');
      return Array.isArray(value) ? value.filter(s => s && typeof s.name === 'string'
        && /^server-catalog(?:\?|$)/.test(s.route) && s.route.length < 1600).slice(0,20) : [];
    } catch { return []; }
  }
  window.AqerSaveWebSearch = function(route) {
    const entries = readSearches();
    if (entries.some(item => item.route === route)) { window.aqUI.toast('هذا البحث محفوظ مسبقًا.'); return; }
    const filters = new URLSearchParams(route.split('?')[1]);
    const name = [filters.get('search'),filters.get('governorate'),types.find(([k])=>k===filters.get('type'))?.[1]]
      .filter(Boolean).join(' · ') || 'بحث العقارات';
    try {
      localStorage.setItem('aqer.web.saved-searches',JSON.stringify([{name,route},...entries].slice(0,20)));
      window.aqUI.toast('حُفظ البحث على هذا المتصفح.');
    } catch { window.aqUI.toast('تعذّر حفظ البحث على هذا المتصفح.'); }
  };
})();
