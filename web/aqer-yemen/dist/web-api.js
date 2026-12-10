(() => {
  'use strict';

  // Deployment configuration only. Never place IAM or user credentials here.
  // A local test harness may set AQER_API_BASE before this script loads.
  const fallback = 'https://aqer-api-982331876719.me-central1.run.app/api';
  const requested = window.AQER_API_BASE ?? document.querySelector('meta[name="aqer-api-base"]')?.content ?? fallback;
  const endpoint = new URL(requested);
  const loopback = host => ['localhost', '127.0.0.1', '[::1]'].includes(host);
  const localHttp = endpoint.protocol === 'http:' && loopback(endpoint.hostname) && loopback(window.location.hostname);
  if ((endpoint.protocol !== 'https:' && !localHttp) || endpoint.username || endpoint.password
      || endpoint.search || endpoint.hash || endpoint.pathname.replace(/\/$/, '') !== '/api') {
    throw new Error('Invalid Aqer API configuration');
  }
  const baseUrl = endpoint.href.replace(/\/$/, '');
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
      if (url.protocol === 'https:' && url.hostname.endsWith('.supabase.co')) return url.href;
    } catch { /* Invalid media is represented by the existing placeholder. */ }
    return '';
  }

  function failure(response, payload = {}) {
    const error = Object.assign(new Error('API request failed'), { status: response.status });
    error.code = ['ACCOUNT_SUSPENDED','ACCOUNT_BANNED','ACCOUNT_MODERATED','ACCOUNT_PAYMENT_ONLY','WEB_SESSION_DISABLED',
      'WEB_SESSION_CSRF_INVALID','WEB_SESSION_HTTPS_REQUIRED','WEB_SESSION_ORIGIN_REJECTED','draft_revision_conflict','ai_unavailable'].includes(payload?.code) ? payload.code : '';
    const requestId = response.headers.get('X-Request-ID');
    if (/^[a-zA-Z0-9._:-]{1,128}$/.test(requestId ?? '')) error.requestId = requestId;
    if (error.code === 'ACCOUNT_MODERATED' && response.status === 403) {
      error.moderationReason = typeof payload.reason === 'string' ? payload.reason.trim().slice(0,2000) : '';
      const expires = Date.parse(payload.expires_at);
      if (Number.isFinite(expires)) error.moderationEnds = expires;
    }
    if (response.status === 422 && payload?.errors && typeof payload.errors === 'object') {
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
    ? 'طلبات كثيرة. أعد المحاولة بعد ' + new Intl.NumberFormat('ar-YE').format(error.retryAfterSeconds) + ' ثانية.'
    : 'طلبات كثيرة خلال وقت قصير. انتظر قليلًا ثم حاول مرة أخرى.';
  const restrictionMessage = error => {
    if (error.code === 'ACCOUNT_PAYMENT_ONLY') return 'حسابك مقيّد بالإجراءات المتعلقة بسداد المستحق المسموح.';
    if (error.code !== 'ACCOUNT_MODERATED' || error.status !== 403) return '';
    const time = error.moderationEnds && new Intl.DateTimeFormat('ar-YE',{dateStyle:'medium',timeStyle:'short',timeZone:'Asia/Aden'}).format(error.moderationEnds);
    return (time ? 'حسابك موقوف مؤقتًا حتى '+time+' (بتوقيت اليمن).' : 'حسابك محظور بقرار من الدعم.')
      + (error.moderationReason ? ' السبب '+error.moderationReason : '');
  };

  window.AqerApi = Object.freeze({ baseUrl, webSession, mediaUrl, failure, validationText, retryMessage, restrictionMessage });
})();
