(() => { 'use strict';
  const origin='https://aqariye.com';
  if (location.origin!==origin) throw new Error('Invalid AQARI website origin');
  window.AQER_API_BASE=origin+'/api';
  window.AQER_WEB_SESSION={enabled:true,siteOrigin:origin,apiOrigin:origin};
  if (location.pathname==='/admin.html' && (!location.hash || location.hash==='#platform/admin-infrastructure')) {
    history.replaceState(history.state,'','#admin-infrastructure');
  }
})();
