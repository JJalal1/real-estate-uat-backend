(() => {
  'use strict';

  const officialOrigin = 'https://aqariye.com';
  const publicSite = window.location.origin === officialOrigin
    || window.location.origin === 'https://www.aqariye.com';
  const retiredHost = /(?:^|\.)(?:onrender\.com|supabase\.co)\.?$/;

  // Deployment configuration only. Never place IAM or user credentials here.
  // A local test harness may set AQER_API_BASE before this script loads.
  const requested = window.AQER_API_BASE ?? document.querySelector('meta[name="aqer-api-base"]')?.content
    ?? new URL('/api', publicSite ? officialOrigin : window.location.origin).href;
  const endpoint = new URL(requested);
  const loopback = host => ['localhost', '127.0.0.1', '[::1]'].includes(host);
  const localHttp = endpoint.protocol === 'http:' && loopback(endpoint.hostname) && loopback(window.location.hostname);
  if ((endpoint.protocol !== 'https:' && !localHttp) || endpoint.username || endpoint.password
      || endpoint.search || endpoint.hash || endpoint.pathname.replace(/\/$/, '') !== '/api'
      || (publicSite && endpoint.href.replace(/\/$/, '') !== officialOrigin + '/api')) {
    throw new Error('Invalid Aqer API configuration');
  }
  const baseUrl = endpoint.href.replace(/\/$/, '');
  const acceptanceOrigin = window.AQARI_PRIVATE_IAP_ORIGIN;
  const privateAcceptance = acceptanceOrigin !== undefined;
  if (privateAcceptance && (endpoint.protocol !== 'https:' || acceptanceOrigin !== endpoint.origin
      || acceptanceOrigin !== window.location.origin)) {
    throw new Error('Invalid private acceptance origin');
  }

  function apiFetch(path, options) {
    if (!privateAcceptance) return fetch(baseUrl + path, options);
    const url = new URL(baseUrl + path);
    if (url.origin !== acceptanceOrigin || !url.pathname.startsWith('/api/')
        || url.username || url.password || url.hash || !path.startsWith('/')) {
      throw new Error('Private acceptance requires an approved API route');
    }
    // Both HttpOnly cookies remain managed by the browser. A gateway login
    // redirect is surfaced as a request failure instead of being followed.
    return fetch(url.href, { ...options, credentials: 'same-origin', redirect: 'error',
      cache: 'no-store', referrerPolicy: 'same-origin' }).then(response => {
      if (response.headers.get('X-Goog-IAP-Generated-Response')?.toLowerCase() === 'true') {
        throw Object.assign(new Error('Private acceptance sign-in is required'), {code: 'IAP_ACCESS_REQUIRED'});
      }
      return response;
    });
  }

  function mediaAttributes(url) {
    return privateAcceptance && url.startsWith(acceptanceOrigin + '/')
      ? ' crossorigin="anonymous" referrerpolicy="same-origin"' : '';
  }
  const legacyMediaOrigins = new Set((Array.isArray(window.AQER_LEGACY_MEDIA_ORIGINS) ? window.AQER_LEGACY_MEDIA_ORIGINS : [])
    .filter(value => typeof value === 'string' && /^https:\/\/[a-zA-Z0-9.-]+(?::[0-9]+)?$/.test(value))
    .flatMap(value => {
      try {
        const url = new URL(value);
        return publicSite && retiredHost.test(url.hostname) ? [] : [url.origin];
      } catch { return []; }
    }));

  function publicPolicyUrl(path) {
    const policy = /^\/legal(?:\/(?:privacy|terms|ugc|reports|intellectual-property|deletion|support|financial|ai|about)(?:\/[a-zA-Z0-9][a-zA-Z0-9._-]{0,79})?)?(?:\?locale=en)?(?:#[a-z][a-z0-9-]{0,63})?$/;
    const siteOrigin = window.location.origin;
    const origin = retiredHost.test(endpoint.hostname)
      ? (/^https:\/\/(?:www\.)?aqariye\.com$/.test(siteOrigin) ? siteOrigin : null)
      : endpoint.origin;
    return typeof path === 'string' && (path === '/account-deletion' || policy.test(path))
      && origin ? new URL(path, origin).href : '';
  }

  function publicListingUrl(id) {
    const publicOrigin = /^https:\/\/(?:www\.)?aqariye\.com$/;
    return !privateAcceptance && publicOrigin.test(window.location.origin) && publicOrigin.test(endpoint.origin)
      && /^[1-9]\d{0,11}$/.test(String(id)) ? 'https://aqariye.com/l/properties/' + id : '';
  }
  // This is deployment input from the approved HTTPS origin. No shipped page
  // supplies it. Origin cannot be set by our fetch code.
  const candidate = window.AQER_WEB_SESSION;
  const webSession = candidate?.enabled === true && endpoint.protocol === 'https:'
    && typeof window.location.origin === 'string' && window.location.origin.startsWith('https://')
    && candidate.siteOrigin === window.location.origin && candidate.apiOrigin === endpoint.origin
    && typeof window.navigator?.locks?.request === 'function';

  function mediaUrl(value) {
    if (typeof value !== 'string' || !value) return '';
    try {
      const url = new URL(value, endpoint.origin);
      if (url.username || url.password) return '';
      if (url.origin === endpoint.origin && (url.protocol === 'https:' || localHttp)) return url.href;
      if (url.protocol === 'https:' && legacyMediaOrigins.has(url.origin)) return url.href;
    } catch { /* Invalid media is represented by the existing placeholder. */ }
    return '';
  }

  const moderationErrors = {
    ugc_policy_acceptance_required: [428, 'وافق على شروط الاستخدام وقواعد النشر قبل المتابعة. يمكنك متابعة التصفح.'],
    ugc_policy_changed: [409, 'تغيّر إصدار شروط النشر. أعد المحاولة لمراجعة الإصدار الحالي.'],
    ugc_policy_unavailable: [503, 'تعذّر تحميل الإصدار الساري من شروط النشر. حاول لاحقًا.'],
    ai_consent_required: [428, 'راجع موافقة إرسال البيانات إلى Gemini ثم أعد المحاولة.'],
    ai_policy_unavailable: [503, 'المساعد غير متاح لهذا الطلب. يمكنك متابعة البحث العادي.'],
    ai_operation_pending: [409, 'هناك طلبات قيد المعالجة لهذه الميزة. انتظر اكتمالها ثم حاول مجددًا.'],
    ai_operation_completed: [409, 'اكتمل هذا الطلب من قبل. يمكنك متابعة العمل أو بدء طلب جديد.'],
    content_moderation_review_required: [202, 'أُحيل النص إلى المراجعة. احتفظ بالمدخلات وأعد الإرسال بعد الموافقة.'],
    content_moderation_blocked: [422, 'تعذّر إرسال النص بسبب سياسة المحتوى. عدّل الحقول المحددة وحاول مجددًا.'],
    content_moderation_review_requires_identity: [422, 'عدّل الاسم لإكمال التسجيل. يمكنك طلب مراجعته من الحساب بعد الدخول.'],
    content_moderation_private_review_required: [422, 'تعذّر إرسال الرسالة. عدّل النص أو استخدم البلاغ في المحادثة عند الحاجة.'],
    content_moderation_unavailable: [503, 'الرقابة على المحتوى غير متاحة الآن. احتفظ بمدخلاتك وحاول مجددًا لاحقًا.'],
    moderation_revision_conflict: [409, 'تغيّرت بيانات الرقابة. راجع النسخة الحالية قبل إعادة الحفظ.'],
    moderation_event_revision_conflict: [409, 'تغيّرت حالة المراجعة. راجع القرار الحالي.'],
    moderation_catalog_changed: [409, 'تغيّرت سياسة الرقابة. يلزم إعادة إرسال النص للفحص وفق السياسة الحالية.'],
  };
  const aiQuotaFeatures = {
    smart_search: ['من البحث الذكي', 'يمكنك متابعة البحث العادي واستخدام الفلاتر.'],
    semantic_search: ['من البحث حسب المعنى', 'يمكنك متابعة البحث العادي واستخدام الفلاتر.'],
    voice_transcription: ['من تفريغ الصوت', 'يمكنك كتابة النص يدويًا.'],
    listing_assistant: ['من تجهيز الإعلان', 'يمكنك تعبئة بيانات إعلانك يدويًا.'],
    listing_description: ['من إنشاء الوصف وتحسينه', 'يمكنك كتابة الوصف وتعديله يدويًا.'],
    property_question: ['من سؤال العقار', 'يمكنك مراجعة تفاصيل العقار أو التواصل مع المعلن.'],
  };
  const moderationMessage = error => {
    if (error.status === 429 && error.code === 'ai_feature_quota_exceeded' && Object.hasOwn(aiQuotaFeatures, error.aiFeature)) {
      const [label, alternative] = aiQuotaFeatures[error.aiFeature];
      return `استخدمت محاولاتك الخمس اليوم ${label}. تتجدد الحصة عند منتصف الليل بتوقيت اليمن. ${alternative}`;
    }
    return Object.hasOwn(moderationErrors, error.code) && moderationErrors[error.code][0] === error.status
      ? moderationErrors[error.code][1] : '';
  };
  const maskedNotice = payload => payload?.moderation?.action === 'hide'
    ? 'أُخفيت بعض العبارات في النص الذي حفظه الخادم.' : '';
  const restrictionScopes = {
    comments:'التعليقات والتقييمات', messaging:'إرسال الرسائل', publication:'نشر الإعلانات',
    account:'الحساب وإعلاناته', listing:'الإعلان المعني', image:'الصورة المعنية', video:'الفيديو المعني',
    comment:'التعليق المعني', rating:'التقييم المعني', warning:'تنبيه بشأن المحتوى',
  };
  const restrictionScopeLabel = scope => typeof scope === 'string' && Object.hasOwn(restrictionScopes, scope)
    ? restrictionScopes[scope] : '';

  function failure(response, payload = {}) {
    const error = Object.assign(new Error('API request failed'), { status: response.status });
    error.code = ['ACCOUNT_SUSPENDED','ACCOUNT_BANNED','ACCOUNT_MODERATED','ACCOUNT_PAYMENT_ONLY','WEB_SESSION_DISABLED',
      'WEB_SESSION_CSRF_INVALID','WEB_SESSION_HTTPS_REQUIRED','WEB_SESSION_ORIGIN_REJECTED','draft_revision_conflict','ai_unavailable',
      'report_already_received','registration_terms_required','registration_terms_changed','registration_terms_unavailable',
      'PRICE_REDUCTION_FORBIDDEN','LISTING_NOT_REDUCIBLE','PRICE_PREVIEW_STALE','SAI_TERMS_MISSING',
      'SAI_TERMS_INVALID','PRICE_PREVIEW_EXPIRED','PRICE_PREVIEW_INVALID'].includes(payload?.code) ? payload.code : '';
    if (error.code === 'report_already_received') error.reference = payload.reference;
    if (response.status === 429 && payload?.code === 'ai_feature_quota_exceeded' && Object.hasOwn(aiQuotaFeatures, payload.feature)) {
      error.code = payload.code;
      error.aiFeature = payload.feature;
    }
    if (Object.hasOwn(moderationErrors,payload?.code) && moderationErrors[payload.code][0] === response.status) {
      error.code=payload.code;
      if (error.code === 'ugc_policy_acceptance_required') error.policy = payload.policy;
      if (error.code === 'ai_consent_required') error.consentPurpose = payload.consent?.purpose;
      const eventId=payload.moderation?.event_id;
      if (response.status === 202 && payload.moderation?.surface !== 'private_message'
        && Number.isSafeInteger(eventId) && eventId > 0) error.reviewId=eventId;
    }
    const requestId = response.headers.get('X-Request-ID');
    if (/^[a-zA-Z0-9._:-]{1,128}$/.test(requestId ?? '')) error.requestId = requestId;
    if (error.code === 'ACCOUNT_MODERATED' && response.status === 403) {
      error.moderationReason = typeof payload.reason === 'string' ? payload.reason.trim().slice(0,2000) : '';
      if (restrictionScopeLabel(payload.scope)) {
        error.moderationScope = payload.scope;
        if (Number.isSafeInteger(payload.notice_id) && payload.notice_id > 0 && payload.notice_id < 1e12) {
          error.moderationNoticeId = payload.notice_id;
        }
      }
      const expires = typeof payload.expires_at === 'string' ? Date.parse(payload.expires_at) : NaN;
      if (Number.isFinite(expires)) error.moderationEnds = expires;
    }
    if ((response.status === 422 || error.code === 'content_moderation_review_required')
      && payload?.errors && typeof payload.errors === 'object') {
      const entries = Object.entries(payload.errors).filter(([key]) => /^[a-z][a-z0-9_]*(?:\.[a-z0-9_]+)*$/.test(key))
        .slice(0, 60).map(([key, values]) => [key, (Array.isArray(values) ? values : [values])
          .filter(value => typeof value === 'string').slice(0, 5).map(value => value.trim().slice(0, 500)).filter(Boolean)]);
      error.validationErrors = Object.fromEntries(entries);
      error.invalidFields = [...new Set(entries.map(([key]) => key.split('.')[0]))];
    }
    if (response.status === 429) {
      const raw = response.headers.get('Retry-After');
      const seconds = raw && /^\d+$/.test(raw.trim()) ? Number(raw)
        : raw ? Math.ceil((Date.parse(raw) - Date.now()) / 1000) : NaN;
      if (Number.isFinite(seconds) && seconds >= 0) error.retryAfterSeconds = Math.ceil(seconds);
    }
    return error;
  }

  const validationText = error => Object.values(error.validationErrors ?? {}).flat().join(' ');
  const retryMessage = error => Number.isFinite(error.retryAfterSeconds)
    ? 'طلبات كثيرة. أعد المحاولة بعد ' + new Intl.NumberFormat('ar-YE-u-nu-latn').format(error.retryAfterSeconds) + ' ثانية.'
    : 'طلبات كثيرة خلال وقت قصير. انتظر قليلًا ثم حاول مرة أخرى.';
  const restrictionMessage = error => {
    if (error.code === 'ACCOUNT_PAYMENT_ONLY') return 'حسابك مقيّد بالإجراءات المتعلقة بسداد المستحق المسموح.';
    if (error.code !== 'ACCOUNT_MODERATED' || error.status !== 403) return '';
    const time = error.moderationEnds && new Intl.DateTimeFormat('ar-YE-u-nu-latn',{dateStyle:'medium',timeStyle:'short',timeZone:'Asia/Aden'}).format(error.moderationEnds);
    const scope = restrictionScopeLabel(error.moderationScope);
    const message = scope && error.moderationScope !== 'account'
      ? 'يوجد قيد على '+scope+(time ? ' حتى '+time+' (بتوقيت اليمن).' : '.')
      : time ? 'حسابك موقوف مؤقتًا حتى '+time+' (بتوقيت اليمن).' : 'حسابك محظور بقرار من الدعم.';
    return message
      + (error.moderationReason ? ' السبب '+error.moderationReason : '');
  };

  const assets = new Map();
  const assetVersion = typeof document !== 'undefined' && document.currentScript?.src
    ? new URL(document.currentScript.src).searchParams.get('aqari_build') : '';
  function loadAsset(name) {
    if (!assets.has(name)) {
      const load = new Promise((resolve, reject) => {
        const css = name.endsWith('.css');
        const element = document.createElement(css ? 'link' : 'script');
        const source = new URL(name, document.baseURI);
        if (assetVersion) source.searchParams.set('aqari_build',assetVersion);
        if (css) {
          element.rel = 'stylesheet';
          element.href = source.href;
        } else {
          element.async = false;
          element.src = source.href;
        }
        element.onload = resolve;
        element.onerror = () => {
          element.remove();
          reject(new Error('Unable to load ' + name));
        };
        document.head.appendChild(element);
      }).catch(error => { assets.delete(name); throw error; });
      assets.set(name, load);
    }
    return assets.get(name);
  }

  function loadListingVideo() {
    if (window.AqariVideo) return Promise.resolve(window.AqariVideo);
    return loadAsset('web-listing-video.js').then(() => window.AqariVideo).catch(() => null);
  }

  window.AqerApi = Object.freeze({ baseUrl, webSession, privateAcceptance, apiFetch, publicPolicyUrl, publicListingUrl, loadAsset, loadListingVideo, mediaUrl, mediaAttributes, failure, validationText, retryMessage, restrictionMessage,
    moderationMessage, maskedNotice, restrictionScopeLabel });
})();
