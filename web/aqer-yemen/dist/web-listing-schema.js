(() => {
  'use strict';

  // Schema v9 from backend-api-runtime/resources/property-schema.json at
  // 0120d7b26d44ab29ddd8fa06eb58439608a8c7ef. Historical records keep their
  // input version; editing text must not silently upgrade their requirements.
  const definition = {
    version:9,
    fields:{
      tenure_type:{types:['apartment','building','house','villa','land','farm'],purposes:['sale'],required:true},
      area_value:{exclude:[{type:'apartment',purpose:'rent'}],required:true,aliases:['area_m2','area_unit']},
      bedrooms:{types:['apartment','house','villa'],required:true},
      bathrooms:{types:['apartment','house','villa'],required:true},
      has_parking:{types:['apartment','building','house','villa','office'],required:true},
      has_elevator:{retired:true},
      building_facade:{types:['apartment','building','house','villa','office','land'],required_cases:[{type:'apartment'},{type:'building'},{type:'house'},{type:'villa'},{type:'office'}]},
      floor_number:{types:['apartment','office'],required:true},
      unit_number:{types:['apartment','office'],exclude:[{unit_occupies_entire_floor:true}],required_cases:[{type:'apartment',purpose:'sale'},{type:'office'}]},
      building_reference:{types:['apartment','office']},
      unit_occupies_entire_floor:{types:['apartment']},
      land_boundary_geojson:{types:['land']},
      monthly_rent:{purposes:['rent']},
      rental_conditions:{purposes:['rent'],aliases:['rental_term_months','advance_months','rental_guarantor','rental_deposit','rental_special_0','rental_special_1','rental_special_2','rental_special_3']},
      broker_sai_rate_percent:{exclude:[{sai_amount_type:'fixed'}]},
      fixed_sai_amount:{exclude:[{sai_amount_type:'percentage'}]},
      parking_spaces:{types:['apartment','building','house','villa','office']},
      has_separate_majlis:{types:['house','villa']},
      has_majlis_bathroom:{types:['house','villa']},
      land_use:{types:['land']},
      street_width_m:{types:['land','shop']},
      has_yard:{types:['villa']},
      office_rooms:{types:['office']},
      farm_water_source:{types:['farm']},
      farm_crop_type:{types:['farm']},
      section_elevator:{types:['apartment','building','office']},
      floors_count:{types:['building','house'],required:true,required_since:9},
      units_per_floor:{types:['building','house'],required:true,required_since:9},
      shop_openings:{types:['shop'],required:true,required_since:9},
    },
  };
  const options = {
    address_mode:[['free','عنوان نصي كامل'],['structured','عنوان مفصل بحسب المحافظة والمدينة']],
    type:[['apartment','شقة'],['house','منزل'],['villa','فيلا'],['building','عمارة'],['land','أرض'],['shop','محل'],['office','مكتب'],['farm','مزرعة']],
    purpose:[['sale','للبيع'],['rent','للإيجار']],
    currency:[['YER','ريال يمني'],['YER_NEW','ريال يمني جديد'],['SAR','ريال سعودي'],['USD','دولار أمريكي']],
    area_unit:[['sqm','متر مربع'],['libna_sanaani','لبنة صنعاني'],['libna_dhamari','لبنة ذمار'],['qasaba_taizi_ashari','قصبة تعزي عشاري'],['qasaba_taizi_hadawi','قصبة تعزي هذوي'],['qasaba_ibbi','قصبة إبي']],
    tenure_type:[['freehold','حر'],['waqf','وقف']],
    building_facade:[['north','شمالية'],['south','جنوبية'],['east','شرقية'],['west','غربية'],['northeast','شمالية شرقية'],['northwest','شمالية غربية'],['southeast','جنوبية شرقية'],['southwest','جنوبية غربية'],['multiple','أكثر من واجهة']],
    land_use:[['residential','سكني'],['commercial','تجاري'],['agricultural','زراعي'],['mixed','مختلط']],
    farm_water_source:[['well','بئر'],['network','شبكة'],['rain','أمطار'],['other','مصدر آخر']],
    farm_crop_type:[['fruit','فواكه'],['vegetables','خضروات'],['grains','حبوب'],['mixed','مختلط'],['other','محصول آخر']],
    ownership_document_type:[['purchase_deed','بصيرة شراء'],['registry_record','سجل عقاري'],['partition_deed','قسمة'],['court_judgment','حكم محكمة'],['inheritance_document','وثيقة وراثة'],['ownership_contract','عقد ملكية'],['other','مستند آخر']],
    owner_relationship_type:[['owner','مالك'],['agent','وكيل'],['heir','وارث'],['co_owner','شريك في الملكية'],['other','صفة أخرى']],
  };
  const metadata = {
    title:{label:'عنوان الإعلان',max:160}, type:{label:'نوع العقار'}, purpose:{label:'الغرض'},
    address_mode:{label:'طريقة كتابة العنوان',local:true},
    governorate:{label:'المحافظة',max:120,local:true}, city:{label:'المدينة',max:120,local:true},
    district:{label:'المديرية',max:120,local:true}, neighborhood:{label:'الحي',max:120,local:true},
    street:{label:'الشارع أو تفاصيل العنوان الإضافية',max:255,local:true},
    address:{label:'العنوان الكامل',max:255}, description:{label:'وصف العقار',max:5000},
    price:{label:'سعر البيع',number:'money'}, monthly_rent:{label:'الإيجار الشهري',number:'money'}, currency:{label:'العملة'},
    area_value:{label:'المساحة',number:'area'}, area_unit:{label:'وحدة المساحة'},
    latitude:{label:'خط العرض',number:'latitude'}, longitude:{label:'خط الطول',number:'longitude'},
    tenure_type:{label:'نوع الملكية'}, building_facade:{label:'واجهة المبنى أو الأرض'},
    bedrooms:{label:'غرف النوم',number:'integer',min:1,maxValue:100}, bathrooms:{label:'الحمامات',number:'integer',min:1,maxValue:100},
    has_parking:{label:'موقف سيارة',boolean:true}, parking_spaces:{label:'عدد مواقف السيارات',number:'integer',min:0,maxValue:100},
    floor_number:{label:'رقم الدور',max:32,number:'floor'}, unit_number:{label:'رقم الوحدة أو موضعها',max:64},
    building_reference:{label:'معرّف المبنى',max:160}, unit_occupies_entire_floor:{label:'نطاق الدور المسجل',boolean:true},
    floors_count:{label:'عدد الأدوار',number:'integer',min:1,maxValue:50}, units_per_floor:{label:'عدد الوحدات لكل دور بالترتيب',max:250},
    shop_openings:{label:'عدد فتحات المحل',number:'integer',min:1,maxValue:100},
    section_elevator:{label:'مصعد',boolean:true}, has_separate_majlis:{label:'مجلس مستقل',boolean:true},
    has_majlis_bathroom:{label:'حمام المجلس',boolean:true}, has_yard:{label:'حوش',boolean:true},
    land_use:{label:'استخدام الأرض'}, street_width_m:{label:'عرض الشارع بالمتر',number:'street'},
    office_rooms:{label:'عدد غرف المكتب',number:'integer',min:1,maxValue:100},
    farm_water_source:{label:'مصدر مياه المزرعة'}, farm_crop_type:{label:'نوع المحصول'},
    contact_phone:{label:'هاتف التواصل',max:32,number:'phone'}, contact_whatsapp:{label:'واتساب التواصل',max:32,number:'phone'},
    ownership_document_type:{label:'نوع مستند الملكية'}, document_owner_name:{label:'اسم المالك في المستند',max:160},
    owner_relationship_type:{label:'علاقتك بمالك العقار'}, owner_relationship_note:{label:'توضيح العلاقة بالمالك',max:255},
    land_boundary_geojson:{label:'حدود الأرض'}, rental_conditions:{label:'شروط الإيجار'},
    rental_term_months:{label:'مدة الإيجار بالأشهر',number:'integer',min:1,maxValue:24,virtual:true},
    advance_months:{label:'الأشهر المدفوعة مقدمًا',number:'integer',min:1,maxValue:24,virtual:true},
    rental_guarantor:{label:'ضمانة تجارية',boolean:true,virtual:true}, rental_deposit:{label:'تأمين',boolean:true,virtual:true},
    ...Object.fromEntries(Array.from({length:4},(_,i)=>['rental_special_'+i,{label:'شرط إيجار خاص '+(i+1),max:300,virtual:true}])),
  };
  const digits = value => window.AqerListingSai.digits(value);
  const fault = (key, message) => Object.assign(new Error(message), {inputMessage:message, invalidFields:[key]});
  // Flutter account drafts store category booleans as yes/no; API property
  // responses use booleans and multipart writes use 1/0.
  const flag = value => value === true || value === 1 || value === '1' || value === 'true' || value === 'yes';
  const version = source => Number.isInteger(Number(source?.listing_input_version)) && Number(source?.listing_input_version) >= 1
    && Number(source?.listing_input_version) <= 9 ? Number(source.listing_input_version) : null;

  const addressKeys = ['governorate','city','district','neighborhood','street'];
  const addressLabels = ['المحافظة','المدينة','المديرية','الحي','الشارع'];
  const addressText = value => typeof value === 'string' ? value.trim() : '';
  function addressCombined(values) {
    const clean = Object.fromEntries(addressKeys.map(key=>[key,addressText(values?.[key])]));
    if (!clean.city && !clean.neighborhood) return ['governorate','district','street'].map(key=>clean[key]).filter(Boolean).join(' - ');
    return addressKeys.flatMap((key,index)=>clean[key] ? [`${addressLabels[index]}: ${clean[key]}`] : []).join(' - ');
  }
  function addressFromStored(value) {
    const text=addressText(value), empty=Object.fromEntries(addressKeys.map(key=>[key,'']));
    if (!text) return {...empty,formatted_address:'',legacyMixedArea:false};
    const parts=text.split(/\s+-\s+/).map(part=>part.trim()).filter(Boolean);
    if (parts[0]?.startsWith('المحافظة:') && parts.every(part=>addressLabels.some(label=>part.startsWith(label+':')))) {
      return {...Object.fromEntries(addressKeys.map((key,index)=>[key,addressText(parts.find(part=>part.startsWith(addressLabels[index]+':'))?.slice(addressLabels[index].length+1))])),
        formatted_address:text,legacyMixedArea:false};
    }
    return {...empty,governorate:parts[0] || '',district:parts[1] || '',street:parts.slice(2).join(' - '),formatted_address:text,legacyMixedArea:true};
  }
  function addressInitial(source = {}) {
    const raw=addressText(source.address), explicit=Object.fromEntries(addressKeys.map(key=>[key,addressText(source[key])]));
    const parsed=addressFromStored(raw);
    let mode=source.address_mode, fields=explicit;
    if (!['free','structured'].includes(mode)) {
      if (Object.hasOwn(source,'street')) mode=raw && (!explicit.street || explicit.street === raw) ? 'free'
        : addressKeys.slice(0,4).some(key=>explicit[key]) ? 'structured' : 'free';
      else if (raw && !parsed.legacyMixedArea) { mode='structured'; fields=Object.fromEntries(addressKeys.map(key=>[key,parsed[key]])); }
      else mode=!raw && addressKeys.some(key=>explicit[key]) ? 'structured' : 'free';
    }
    const address=raw || addressCombined(fields);
    // Unknown free text is kept whole as explicitly labelled address details.
    // Do not infer a city, district or street by splitting an arbitrary phrase.
    if (mode === 'free') fields={...fields,street:address};
    return {...fields,address,address_mode:mode};
  }
  function addressDraft(row, property = {}) {
    const payload=row?.payload || {}, fields=payload.fields || {}, context=payload.location_context || {};
    const values=Object.fromEntries(addressKeys.map(key=>[key,Object.hasOwn(fields,key) ? addressText(fields[key]) : addressText(property[key])]));
    if (Number(payload.editor_version ?? 0) < 11 && !values.neighborhood && values.district) {
      values.neighborhood=values.district; values.district='';
    }
    const hasFields=addressKeys.some(key=>Object.hasOwn(fields,key));
    const hasFormatted=typeof context.formatted_address === 'string';
    const raw=hasFormatted ? context.formatted_address.trim() : '';
    if (!hasFields && !hasFormatted) return addressInitial(property);
    if (hasFormatted && (!Object.hasOwn(fields,'street') || values.street === raw)) {
      return {...values,street:raw,address:raw,address_mode:'free'};
    }
    const combined=addressCombined(values);
    return {...values,address:combined,address_mode:addressKeys.slice(0,4).some(key=>values[key]) ? 'structured' : 'free'};
  }

  function scope(values) {
    return {...values, type:values.type === 'floor' ? 'apartment' : values.type,
      unit_occupies_entire_floor:values.type === 'floor' || flag(values.unit_occupies_entire_floor)};
  }
  const matches = (test, values) => Object.entries(test).every(([key,value]) => values[key] === value);
  function applies(key, values) {
    const rule = definition.fields[key] ?? Object.values(definition.fields).find(item => item.aliases?.includes(key));
    if (!rule) return true;
    const facts = scope(values);
    return !rule.retired && (!rule.types || rule.types.includes(facts.type))
      && (!rule.purposes || rule.purposes.includes(facts.purpose))
      && !(rule.exclude ?? []).some(test => matches(test,facts));
  }
  function visible(key, values) {
    if (key === 'price') return values.purpose !== 'rent';
    if (key === 'parking_spaces' && !flag(values.has_parking)) return false;
    if (key === 'has_majlis_bathroom' && !flag(values.has_separate_majlis)) return false;
    return applies(key, values);
  }
  function required(values, inputVersion = 9) {
    const facts = scope(values);
    return Object.entries(definition.fields).filter(([key,rule]) => applies(key,facts)
      && (rule.required_since ?? 0) <= inputVersion
      && (rule.required || rule.required_cases?.some(test => matches(test,facts)))).map(([key]) => key);
  }

  function floor(value) {
    const raw = digits(value).replace(/[أإ]/g,'ا').replace(/^(?:الدور|الطابق)\s*/u,'');
    return ({ارضي:'0',الارضي:'0',الاول:'1',الثاني:'2',الثالث:'3',الرابع:'4',الخامس:'5',السادس:'6',السابع:'7',الثامن:'8',التاسع:'9',العاشر:'10'})[raw] ?? raw;
  }
  const currentApartmentFloor = value => /^[0-7]$/.test(value);
  function ownedEditable(source) {
    return /^[1-9]\d*$/.test(String(source?.id)) && source.is_owner === true && source.can_edit !== false
      && source.status !== 'archived' && !['sold','rented'].includes(source.availability_status)
      && !['submitted','under_review','rejected_blocked','rejected_duplicate'].includes(source.review_status);
  }
  function legacyListing(source) {
    if (!ownedEditable(source)) return false;
    const stored = floor(source.floor_number);
    return source.type === 'floor' || source.type === 'apartment' && stored !== '' && !currentApartmentFloor(stored);
  }
  function retainsLegacyFloor(source, values) {
    return legacyListing(source) && source.type === values.type && floor(source.floor_number) !== ''
      && floor(source.floor_number) === floor(values.floor_number);
  }
  const rentProjectionKnown = source => Boolean(version(source)) && (source.purpose !== 'rent' || Object.hasOwn(source,'monthly_rent'));
  function normalize(key, value) {
    if (value === null || value === undefined) return '';
    if (key === 'units_per_floor' && Array.isArray(value)) return value.join(', ');
    if (key === 'land_boundary_geojson' && typeof value === 'object') return JSON.stringify(value);
    if (metadata[key]?.boolean) return value === '' ? '' : flag(value) ? '1' : '0';
    if (key === 'floor_number') return floor(value);
    if (metadata[key]?.number) {
      const raw = digits(value);
      return ['money','area','street'].includes(metadata[key].number)
        ? window.AqerListingSai.decimal(raw)?.text ?? raw : raw;
    }
    return String(value).trim();
  }
  function initial(source = {}, editing = false) {
    const result = Object.fromEntries(Object.keys(metadata).map(key => [key, normalize(key,source[key])]));
    Object.assign(result,addressInitial(source));
    if (!editing) {
      result.type ||= 'apartment'; result.purpose ||= 'sale'; result.currency ||= 'YER';
    }
    if (!result.area_value && source.area_m2 !== undefined && source.area_m2 !== null) {
      result.area_value = normalize('area_value',source.area_m2); result.area_unit = 'sqm';
    }
    result.area_unit ||= 'sqm';
    result.unit_occupies_entire_floor = source.type === 'floor' || flag(source.unit_occupies_entire_floor) ? '1' : '0';
    const conditions = Array.isArray(source.rental_conditions) ? source.rental_conditions : [];
    result.rental_term_months = normalize('rental_term_months',conditions.find(row=>row.kind === 'duration')?.months ?? source.rental_term_months);
    result.advance_months = normalize('advance_months',conditions.find(row=>row.kind === 'advance')?.months ?? source.advance_months);
    result.rental_guarantor = conditions.some(row=>row.kind === 'guarantor') ? '1' : '';
    result.rental_deposit = conditions.some(row=>row.kind === 'deposit') ? '1' : '';
    const special = conditions.filter(row=>row.kind === 'special');
    for(let index=0;index<4;index++) result['rental_special_'+index] = special[index]?.text ?? '';
    return result;
  }
  function read(input, source = {}, editing = false) {
    const baseline=initial(source,editing), result = {...baseline};
    for (const key of Object.keys(metadata)) if (input.has(key) && typeof input.get(key) === 'string') result[key] = normalize(key,input.get(key));
    if (result.address_mode === 'structured') {
      result.address=baseline.address_mode === 'structured' && addressKeys.every(key=>result[key] === baseline[key])
        ? baseline.address : addressCombined(result);
    } else {
      result.address_mode='free'; result.street=result.address;
    }
    return result;
  }

  function rental(values, source = {}) {
    const existing = Array.isArray(source.rental_conditions) ? source.rental_conditions : [];
    if (existing.some(row=>!['advance','duration','guarantor','deposit','special'].includes(row.kind))) {
      throw fault('rental_conditions','توجد شروط إيجار غير معروفة لهذا المحرر. راجع الدعم قبل تعديلها.');
    }
    const selected = new Map();
    for (const [field,kind] of [['rental_term_months','duration'],['advance_months','advance']]) {
      if (!values[field]) continue;
      if (!/^\d{1,2}$/.test(values[field]) || +values[field] < 1 || +values[field] > 24) throw fault(field,'مدة العقد وأشهر المقدم يجب أن تكون بين شهر واحد و٢٤ شهرًا.');
      selected.set(kind,{kind,months:+values[field]});
    }
    if (selected.has('duration') && selected.has('advance') && selected.get('advance').months > selected.get('duration').months) {
      throw fault('advance_months','عدد أشهر المقدم لا يمكن أن يتجاوز مدة التأجير.');
    }
    if (flag(values.rental_guarantor)) selected.set('guarantor',{kind:'guarantor'});
    if (flag(values.rental_deposit)) selected.set('deposit',{kind:'deposit'});
    const special = [];
    for (let index=0;index<4;index++) {
      const value = values['rental_special_'+index].trim();
      if (value.length > 300) throw fault('rental_special_'+index,'الشرط الخاص لا يتجاوز ٣٠٠ حرف.');
      if (value) special.push({kind:'special',text:value});
    }
    const result = [];
    for (const row of existing) {
      if (row.kind === 'special') { if (special.length) result.push(special.shift()); }
      else if (selected.has(row.kind)) { result.push(selected.get(row.kind)); selected.delete(row.kind); }
    }
    result.push(...selected.values(), ...special);
    return result;
  }

  function validateValue(key, value, values, source) {
    const meta = metadata[key];
    if (!value) return;
    if (meta.max && value.length > meta.max) throw fault(key,`${meta.label}: الحد الأقصى ${meta.max} حرفًا.`);
    if (options[key] && !options[key].some(([choice])=>choice === value)) {
      if (key === 'type' && value === 'floor') return;
      throw fault(key,'اختر قيمة صحيحة لحقل '+meta.label+'.');
    }
    if (meta.number === 'integer' && (!/^\d+$/.test(value) || +value < meta.min || +value > meta.maxValue)) {
      throw fault(key,`${meta.label}: أدخل عددًا صحيحًا من ${meta.min} إلى ${meta.maxValue}.`);
    }
    if (['money','area','street'].includes(meta.number)) {
      const amount = window.AqerListingSai.decimal(value);
      const max = meta.number === 'money' ? 9999999999999 : meta.number === 'area' ? 10000000 : 1000;
      if (!amount || amount.value <= 0 || amount.value > max) throw fault(key,'أدخل قيمة صحيحة أكبر من صفر لحقل '+meta.label+'، بمنزلتين عشريتين كحد أقصى.');
    }
    if (['latitude','longitude'].includes(meta.number)) {
      const limit = key === 'latitude' ? 90 : 180;
      if (!/^-?\d+(?:\.\d+)?$/.test(value) || !Number.isFinite(+value) || Math.abs(+value) > limit) throw fault(key,'أدخل إحداثيين صحيحين لموقع العقار.');
    }
    if (key === 'floor_number' && values.type === 'apartment' && !currentApartmentFloor(value) && !retainsLegacyFloor(source,values)) {
      throw fault(key,'اختر دورًا من الأرضي إلى السابع.');
    }
  }

  function serialize(input, source = {}, editing = false, {full = false} = {}) {
    const baseline = initial(source,editing), values = read(input,source,editing);
    const knownVersion = editing ? version(source) : 9;
    const inputVersion = full ? 9 : knownVersion ?? 1;
    const changed = key => values[key] !== baseline[key];
    const changedScope = changed('type') || changed('purpose');
    if (full && (!legacyListing(source) || values.type !== source.type)) throw fault('type','أعد فتح المسودة المرتبطة بالإعلان القديم قبل إرسال النموذج الكامل.');
    if (!options.type.some(([key])=>key === values.type) && !(editing && source.type === 'floor' && values.type === 'floor')) {
      throw fault('type','اختر نوع عقار متاحًا. نطاق الدور القديم محفوظ للإعلانات السابقة فقط.');
    }
    const requiredKeys = ['title','type','purpose','address','currency', ...(values.purpose === 'rent' ? ['monthly_rent'] : ['price'])];
    if (!editing || full || knownVersion >= 8 || changedScope) requiredKeys.push(...required(values,full ? 9 : knownVersion ?? 9));
    if (!editing || full) requiredKeys.push('latitude','longitude');
    for (const key of requiredKeys) {
      if ((!editing || full || changed(key) || changedScope) && visible(key,values) && !values[key]) throw fault(key,'أكمل الحقل المطلوب: '+metadata[key].label+'.');
    }
    if (flag(values.unit_occupies_entire_floor) && !(editing && (source.type === 'floor' || flag(source.unit_occupies_entire_floor)))) {
      throw fault('unit_occupies_entire_floor','نطاق الدور القديم محفوظ للإعلانات السابقة فقط.');
    }
    const rentalFields = Object.entries(metadata).filter(([,meta])=>meta.virtual).map(([key])=>key);
    const rentFinanceChanged = full || ['purpose','currency','monthly_rent',...rentalFields].some(changed);
    if (editing && (source.purpose === 'rent' || values.purpose === 'rent') && rentFinanceChanged
      && !rentProjectionKnown(source)) {
      throw fault('monthly_rent','بيانات الإيجار المالية أو إصدار الإعلان غير مكتملة في استجابة الخادم. يمكنك حفظ التعديلات الأخرى؛ يلزم تحديث بيانات المالك قبل تغيير الإيجار أو غرضه.');
    }
    if (values.purpose === 'rent' && rentFinanceChanged) {
      if (!values.monthly_rent) throw fault('monthly_rent','أدخل الإيجار الشهري صراحةً قبل تعديل البيانات المالية. يمكنك حفظ التقدم في مسودة الحساب.');
      validateValue('monthly_rent',values.monthly_rent,values,source);
    }
    if (values.purpose === 'rent' && values.currency !== 'YER'
      && !(editing && source.purpose === 'rent' && values.currency === source.currency)) {
      throw fault('currency','الإعلانات الجديدة للإيجار تستخدم الريال اليمني. تُحفظ عملة إعلان الإيجار السابق دون تحويل.');
    }
    const output = {};
    for (const [key,meta] of Object.entries(metadata)) {
      if (meta.local || meta.virtual || ['rental_conditions','units_per_floor','land_boundary_geojson','unit_occupies_entire_floor'].includes(key)
        || !visible(key,values) || (key === 'area_unit' && !values.area_value)) continue;
      const value = values[key];
      if (editing && !full ? !changed(key) : !value && !(full && ['description','contact_whatsapp'].includes(key))) continue;
      // An unknown historical currency is display-only until explicitly changed.
      if (!(full && key === 'currency' && !changed(key))) validateValue(key,value,values,source);
      output[key] = key === 'floor_number' && retainsLegacyFloor(source,values) ? String(source.floor_number) : value;
    }
    if (!editing || full) { output.listing_input_version='9'; output.sai_policy_version='2'; }
    if (full) {
      output.unit_occupies_entire_floor=values.unit_occupies_entire_floor;
      if (['includes_sai','excludes_sai'].includes(source.price_display_mode)) output.price_display_mode=source.price_display_mode;
      if (values.purpose !== 'rent') output.rental_conditions='[]';
    }
    if (output.area_value !== undefined || output.area_unit !== undefined) {
      if (!values.area_value || !values.area_unit) throw fault('area_value','أدخل المساحة ووحدتها معًا.');
      validateValue('area_unit',values.area_unit,values,source);
      if (values.type === 'shop' && values.area_unit !== 'sqm') throw fault('area_unit','مساحة المحل بالمتر المربع. اختر الوحدة وراجع المساحة؛ لا نحوّل القيمة تلقائيًا.');
      output.area_value=values.area_value; output.area_unit=values.area_unit;
    }
    if (visible('units_per_floor',values) && (!editing || full || changed('units_per_floor') || changed('floors_count') || changedScope)) {
      const units = digits(values.units_per_floor).split(/[،,\s]+/).filter(Boolean);
      if (units.some(value=>!/^\d+$/.test(value) || +value<1 || +value>100) || units.length>50
        || units.length && values.floors_count && units.length !== +values.floors_count) throw fault('units_per_floor','حدد عدد الوحدات في كل دور؛ العدد من ١ إلى ١٠٠ ويطابق عدد الأدوار.');
      if (units.length) output.units_per_floor=JSON.stringify(units.map(Number));
      else if (editing && baseline.units_per_floor) output.units_per_floor='';
    }
    if (visible('land_boundary_geojson',values) && (!editing || full || changed('land_boundary_geojson'))) {
      if (values.land_boundary_geojson) {
        let geometry;
        try { geometry=JSON.parse(values.land_boundary_geojson); } catch { throw fault('land_boundary_geojson','راجع حدود الأرض المرسومة.'); }
        if (geometry?.type !== 'Polygon' || !Array.isArray(geometry.coordinates)) throw fault('land_boundary_geojson','راجع حدود الأرض المرسومة.');
        output.land_boundary_geojson=JSON.stringify(geometry);
      } else if (editing && baseline.land_boundary_geojson) output.land_boundary_geojson='';
    }
    if (visible('unit_occupies_entire_floor',values) && flag(values.unit_occupies_entire_floor) && changed('type')) output.unit_occupies_entire_floor='1';
    if (values.purpose === 'rent' && (!editing || full || changedScope || rentalFields.some(changed))) {
      output.rental_conditions=JSON.stringify(rental(values,source));
      if (editing && !full && knownVersion < 6) {
        for (const key of ['monthly_rent','rental_term_months','advance_months']) {
          if (!values[key]) throw fault(key,'الإعلان السابق يحتاج الإيجار الشهري ومدة العقد والمقدم معًا لتعديل شروطه المالية.');
          output[key]=values[key];
        }
      }
    }
    if (values.purpose === 'rent' && (!editing || output.monthly_rent !== undefined) && inputVersion >= 6) output.price=values.monthly_rent;
    if (editing && !full && values.purpose === 'rent' && knownVersion < 6 && output.monthly_rent !== undefined) {
      for (const key of ['monthly_rent','rental_term_months','advance_months']) {
        if (!values[key]) throw fault(key,'أكمل بيانات الإيجار السابق قبل تعديل قيمه المالية.');
        output[key]=values[key];
      }
    }
    if ((output.latitude !== undefined) !== (output.longitude !== undefined)) {
      if (!values.latitude || !values.longitude) throw fault('latitude','أدخل إحداثيين صحيحين لموقع العقار.');
      output.latitude=values.latitude; output.longitude=values.longitude;
    }
    return {fields:output, values};
  }

  window.AqerListingSchema = Object.freeze({definition, metadata, options, digits, version, flag, floor,
    addressKeys,addressCombined,addressFromStored,addressDraft,addressInitial,
    applies, visible, required, normalize, initial, read, rental, serialize,rentProjectionKnown,ownedEditable,legacyListing,retainsLegacyFloor,currentApartmentFloor});
})();
