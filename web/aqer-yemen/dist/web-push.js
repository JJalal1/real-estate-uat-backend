(() => {
  'use strict';
  const auth = window.AqerAuth;
  const sdk = 'https://www.gstatic.com/firebasejs/11.10.0/';
  const worker = new URL('./aqer-push-sw.js', document.baseURI);
  const scopeURL = new URL('./', worker);
  const validId = id => /^[1-9]\d{0,11}$/.test(String(id));
  let messaging, modules, appCheckModule, appCheck, performanceModule, perf, analyticsModule, analytics, latestConfig,
    lastActor = null, lastEpoch = null, syncing = null;
  let bindingQueue = Promise.resolve(), badgeTimer, badgeRevision = 0, telemetryQueue = [], flushing = false;
  const consentPrefix = 'aqari.web.telemetry.1.';

  function supported() {
    return window.isSecureContext && 'Notification' in window && 'PushManager' in window &&
      'serviceWorker' in navigator && 'indexedDB' in window && worker.origin === location.origin;
  }

  function context() {
    return {actor: String(auth.accountId()), epoch: auth.scope()};
  }
  function current(session) {
    return validId(session.actor) && auth.scope() === session.epoch && String(auth.accountId()) === session.actor;
  }
  function api(session, path, method = 'GET', body) {
    if (!current(session)) throw new Error('Account scope changed');
    return auth.request(path,{method,body,authorized:true,scope:session.epoch}).then(result => result?.data);
  }

  async function command(registration, message) {
    if (!registration?.active) throw new Error('Push worker unavailable');
    return new Promise((resolve,reject) => {
      const channel = new MessageChannel();
      const finish = () => { clearTimeout(timer); channel.port1.close(); };
      const timer = setTimeout(() => { finish(); reject(new Error('Push worker timed out')); },3000);
      channel.port1.onmessage = event => {
        finish();
        if (event.data?.installation) resolve(event.data);
        else reject(new Error('Push worker unavailable'));
      };
      registration.active.postMessage(message,[channel.port2]);
    });
  }

  async function registration(create = false) {
    const found = await navigator.serviceWorker.getRegistration(scopeURL.href);
    if (found?.active?.scriptURL === worker.href) return found;
    if (!create || found) return null; // Preserve an existing unrelated worker.
    await navigator.serviceWorker.register(worker.href);
    const ready = await Promise.race([navigator.serviceWorker.ready,new Promise(resolve => setTimeout(() => resolve(null),6000))]);
    return ready?.active?.scriptURL === worker.href ? ready : null;
  }

  async function configuration(session) {
    if (!window.isSecureContext || !current(session)) return null;
    const data = await api(session,'/push/config');
    if (!current(session) || data?.web?.origin !== location.origin) return null;
    latestConfig = {session,config:data.web};
    return data.web;
  }

  function firebaseApp(appSDK, config) {
    const name = 'aqer-browser-push';
    const app = appSDK.getApps().find(item => item.name === name) || appSDK.initializeApp({
      apiKey:config.apiKey, appId:config.appId, projectId:config.projectId,
      messagingSenderId:config.messagingSenderId,
      ...(config.measurementId ? {measurementId:config.measurementId} : {}),
    },name);
    if (app.options.appId !== config.appId) throw new Error('Firebase app changed');
    return app;
  }

  async function proof(path) {
    if (!/^\/(?:push\/devices|app-check\/verify|broker\/listings\/availability|notifications\/[1-9]\d{0,11}\/open)$/.test(path)) return null;
    const profile = latestConfig;
    if (!profile?.config.appCheckSiteKey || !current(profile.session)) return null;
    try {
      appCheckModule ??= Promise.all([import(sdk+'firebase-app.js'),import(sdk+'firebase-app-check.js')]);
      const [apps,check] = await appCheckModule;
      if (!current(profile.session)) return null;
      appCheck ??= check.initializeAppCheck(firebaseApp(apps,profile.config),{
        provider:new check.ReCaptchaEnterpriseProvider(profile.config.appCheckSiteKey),
        isTokenAutoRefreshEnabled:false,
      });
      const proof = await check.getToken(appCheck);
      return current(profile.session) && typeof proof?.token === 'string' && proof.token.length<=8192 ? proof.token : null;
    } catch (_) { return null; }
  }

  const sanitizedPage = () => new URL('/',location.origin).href;
  const safeTelemetryPage = () => !location.search &&
    [scopeURL.pathname,scopeURL.pathname+'index.html'].includes(location.pathname) &&
    /^(?:#(?:home|notifications|notification-preferences|(?:platform\/)?account-alerts|broker-stock|broker-stock-due))?$/.test(location.hash);
  const consent = accepted => ({ analytics_storage:accepted ? 'granted' : 'denied',
    ad_storage:'denied', ad_user_data:'denied', ad_personalization:'denied' });

  function optedIn(session) {
    try { return current(session) && localStorage.getItem(consentPrefix + session.actor) === 'yes'; }
    catch { return false; }
  }

  function setTelemetryOptIn(enabled) {
    const session = context();
    if (!current(session)) return false;
    try {
      if (enabled) localStorage.setItem(consentPrefix + session.actor, 'yes');
      else localStorage.removeItem(consentPrefix + session.actor);
    } catch { return false; }
    if (!enabled) { telemetryQueue = []; stopTelemetry(); }
    return true;
  }

  function setBadge(count) {
    for (const badge of document.querySelectorAll('[data-notification-badge]')) {
      badge.hidden = !count;
      badge.textContent = count > 99 ? '٩٩+' : count ? new Intl.NumberFormat('ar-YE').format(count) : '';
      badge.parentElement.setAttribute('aria-label', count ? 'الإشعارات، غير المقروءة ' + count : 'الإشعارات');
    }
  }

  function refreshBadge() {
    clearTimeout(badgeTimer);
    const session = context();
    const revision = ++badgeRevision;
    if (!current(session)) return;
    badgeTimer = setTimeout(() => {
      void api(session,'/notifications/unread-count').then(result => {
        if (badgeRevision === revision && current(session) && Number.isInteger(result?.count) && result.count >= 0) setBadge(result.count);
      }).catch(() => {});
    },150);
  }

  function metric(method,path,elapsed,ok,scope) {
    const session = context();
    if (scope !== session.epoch || !current(session)) return;
    const opened = method==='POST' && /^\/notifications\/[1-9]\d{0,11}\/open$/.test(path);
    const updating = method==='POST' && path==='/broker/listings/availability';
    if (ok && method==='POST' && (opened || /^\/notifications\/(?:(?:history\/)?read-all|[1-9]\d{0,11}\/read)$/.test(path))) {
      refreshBadge();
    }
    if ((!opened && !updating) || !optedIn(session) || !Number.isFinite(elapsed)) return;
    telemetryQueue = [...telemetryQueue.slice(-9), {opened,elapsed,ok}];
    void flushTelemetry();
  }

  async function flushTelemetry() {
    const session = context();
    const safe = () => optedIn(session) && safeTelemetryPage();
    if (flushing || !telemetryQueue.length || !safe()) return;
    flushing = true;
    try {
      const config = latestConfig && current(latestConfig.session) ? latestConfig.config : await configuration(session);
      if (!safe()) return;
      if (!config?.manualPerformance && !config?.measurementId) { telemetryQueue = []; return; }
      let monitor, events;
      if (config.manualPerformance) {
        performanceModule ??= Promise.all([import(sdk+'firebase-app.js'),import(sdk+'firebase-performance.js')]);
        try {
          const [apps, sdk] = await performanceModule;
          if (!safe()) return;
          perf ??= sdk.initializePerformance(firebaseApp(apps,config),{instrumentationEnabled:false,dataCollectionEnabled:true});
          perf.dataCollectionEnabled = true;
          monitor = sdk;
        } catch { /* Performance is optional. */ }
      }
      const publicPage = {page_location:sanitizedPage(),page_referrer:'',page_title:'Aqari'};
      if (config.measurementId && telemetryQueue.some(signal => signal.ok && signal.opened)) {
        analyticsModule ??= Promise.all([import(sdk+'firebase-app.js'),import(sdk+'firebase-analytics.js')]);
        try {
          const [apps, sdk] = await analyticsModule;
          const available = await sdk.isSupported();
          if (!safe()) return;
          if (available) {
            sdk.setConsent(consent(true));
            analytics ??= sdk.initializeAnalytics(firebaseApp(apps,config),{config:{
              ...publicPage,send_page_view:false,allow_google_signals:false,allow_ad_personalization_signals:false,
            }});
            sdk.setAnalyticsCollectionEnabled(analytics,true);
            events = sdk;
          }
        } catch { /* Analytics is optional. */ }
      }
      if (!safe()) return;
      for (const { opened, elapsed, ok } of telemetryQueue.splice(0)) {
        if (monitor) {
          const trace = monitor.trace(perf,opened?'aqer_notification_opened':'aqer_availability_update');
          trace.start();
          trace.putMetric('elapsed_ms',Math.max(0,Math.min(120000,Math.round(elapsed))));
          trace.stop();
        }
        if (ok && opened && events) events.logEvent(analytics,'aqer_notification_opened',publicPage);
      }
    } catch (_) { /* Optional SDK telemetry does not affect the user request. */ }
    finally { flushing = false; }
  }

  async function bind(session, config, reg) {
    const state = await command(reg,{action:'inspect',actor:session.actor});
    modules ??= Promise.all([import(sdk+'firebase-app.js'),import(sdk+'firebase-messaging.js')]);
    const [appSDK, pushSDK] = await modules;
    if (!current(session) || !(await pushSDK.isSupported()) || Notification.permission !== 'granted') {
      throw new Error('Push not available for the current account');
    }
    if (!current(session)) throw new Error('Account scope changed');
    messaging = pushSDK.getMessaging(firebaseApp(appSDK,config));
    const token = await pushSDK.getToken(messaging,{vapidKey:config.vapidKey,serviceWorkerRegistration:reg});
    if (!current(session) || typeof token !== 'string' || token.length < 20 || token.length > 4096) {
      throw new Error('Push registration unavailable');
    }
    const result = await api(session,'/push/devices','POST',{
      platform:'web', token, installation_id:state.installation, protocol_version:2,
    });
    if (!current(session) || result?.registered !== true || String(result.user_id)!==session.actor) {
      throw new Error('Registration unconfirmed');
    }
    const digest = await crypto.subtle.digest('SHA-256',new TextEncoder().encode(token));
    if (!current(session)) throw new Error('Account scope changed');
    const hash = Array.from(new Uint8Array(digest),value => value.toString(16).padStart(2,'0')).join('');
    if (!(await command(reg,{action:'bind',actor:session.actor,hash})).active || !current(session)) {
      await command(reg,{action:'clear',actor:session.actor}).catch(() => {});
      throw new Error('Registration unconfirmed');
    }
  }

  function serialize(task) {
    const pending = bindingQueue.then(task);
    bindingQueue = pending.catch(() => {});
    return pending;
  }

  async function refresh(session) {
    if (!supported() || !current(session) || syncing?.epoch === session.epoch) return;
    const job = syncing = {epoch:session.epoch};
    try { await serialize(async () => {
      const reg = await registration();
      if (!reg || !current(session)) return;
      const state = await command(reg,{action:'clear-foreign',actor:session.actor});
      if (!state.active || !current(session)) return;
      const config = await configuration(session);
      if (config && Notification.permission === 'granted') {
        await bind(session,config,reg);
      } else {
        await command(reg,{action:'clear',actor:session.actor});
        await api(session,'/push/devices','DELETE',{installation_id:state.installation});
      }
    }); } finally { if (syncing === job) syncing = null; }
  }

  async function enable() {
    const session = context();
    if (!supported() || !current(session)) throw new Error('Push not supported');
    const permission = await Notification.requestPermission(); // Direct user gesture.
    if (permission !== 'granted' || !current(session)) throw new Error('Push permission unavailable');
    await serialize(async () => {
      const config = await configuration(session), reg = config && await registration(true);
      if (!reg || !current(session)) throw new Error('Push not configured');
      await bind(session,config,reg);
    });
  }

  async function disable() {
    const session = context();
    await serialize(async () => {
      const reg = supported() && await registration();
      if (!reg || !current(session)) return;
      const state = await command(reg,{action:'clear',actor:session.actor});
      await api(session,'/push/devices','DELETE',{installation_id:state.installation});
      if (current(session) && messaging && modules) {
        const [,pushSDK] = await modules;
        await pushSDK.deleteToken(messaging).catch(() => {});
      }
    });
  }

  auth.onChange(() => {
    const session = context();
    if (lastEpoch === session.epoch) return;
    const previous = lastActor;
    latestConfig = null;
    telemetryQueue = [];
    stopTelemetry();
    lastActor = session.actor; lastEpoch = session.epoch;
    setBadge(0);
    refreshBadge();
    if (!supported()) return;
    void (async () => {
      await serialize(async () => {
        const reg = await registration();
        if (reg && validId(previous)) await command(reg,{action:'clear',actor:previous});
      });
      await refresh(session);
    })().catch(() => {});
  });
  if (supported()) navigator.serviceWorker.addEventListener('message',event => {
    const session = context();
    if (event.source?.scriptURL !== worker.href || event.data?.actor !== session.actor || !current(session)) return;
    if (event.data.type === 'aqer-inbox-changed') {
      refreshBadge();
      document.dispatchEvent(new Event('aqer-notifications-changed'));
    } else if (event.data.type === 'aqer-push-open' && validId(event.data.id)) {
      window.aqUI.openWebRoute('platform/push-notice/' + event.data.id);
    }
  });
  function stopTelemetry() {
    if (perf) perf.dataCollectionEnabled = false;
    if (analytics && analyticsModule) {
      void analyticsModule.then(([,events]) => {
        if (safeTelemetryPage() && optedIn(context()) && latestConfig?.session.epoch === auth.scope()) return;
        events.setAnalyticsCollectionEnabled(analytics,false);
        events.setConsent(consent(false));
      }).catch(() => {});
    }
  }
  function routeChanged() {
    if (!safeTelemetryPage() || !optedIn(context())) stopTelemetry();
    else void flushTelemetry();
  }
  window.addEventListener('hashchange',routeChanged);
  window.addEventListener('popstate',routeChanged);
  window.addEventListener('storage',event => {
    if (event.key === null || event.key === consentPrefix + context().actor) {
      if (!optedIn(context())) telemetryQueue = [];
      routeChanged();
    }
  });
  window.addEventListener('focus',() => { refreshBadge(); void refresh(context()).catch(() => {}); });
  window.AqerWebPush = {
    enable,disable,proof,metric,routeChanged,setTelemetryOptIn,
    async settings() {
      const session = context();
      const config = await configuration(session).catch(() => null);
      if (!config || !current(session)) return {};
      return {push:supported(), telemetry:Boolean(config.measurementId || config.manualPerformance), optedIn:optedIn(session)};
    },
  };
})();
