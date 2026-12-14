// Public deployment settings; private access credentials never belong here.
(() => {
  'use strict';
  const origin = window.location.origin;
  if (!origin.startsWith('https://')) throw new Error('Private acceptance requires HTTPS');
  window.AQER_API_BASE = new URL('/api', origin).href;
  window.AQARI_PRIVATE_IAP_ORIGIN = origin;
  window.AQER_WEB_SESSION = { enabled: true, siteOrigin: origin, apiOrigin: origin };
})();
