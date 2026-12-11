(() => {
  'use strict';
  const auth = window.AqerAuth;
  const sdk = 'https://www.gstatic.com/firebasejs/11.10.0/';
  const worker = new URL('./aqer-push-sw.js', document.baseURI);
  const scopeURL = new URL('./', worker);
  const validId = id => /^[1-9]\d{0,11}$/.test(String(id));
  let messaging, modules, appCheckModule, appCheck, performanceModule, perf, analyticsModule, analytics, latestConfig,
    lastActor = null, lastEpoch = null, syncing = null;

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
    if (!supported() || !current(session)) return null;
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
    /^(?:#(?:home|notifications|platform\/(?:account-alerts|broker-stock|broker-stock-due)))?$/.test(location.hash);

  async function metric(method,path,elapsed,ok) {
    const profile = latestConfig;
    if (!profile || !current(profile.session) || !safeTelemetryPage()) return;
    const opened = method==='POST' && /^\/notifications\/[1-9]\d{0,11}\/open$/.test(path);
    const updating = method==='POST' && path==='/broker/listings/availability';
    if (!opened && !updating) return;
    const {config} = profile;
    try {
      if (config.manualPerformance) {
        performanceModule ??= Promise.all([import(sdk+'firebase-app.js'),import(sdk+'firebase-performance.js')]);
        const [apps,monitor] = await performanceModule;
        if (!current(profile.session) || !safeTelemetryPage()) return;
        perf ??= monitor.initializePerformance(firebaseApp(apps,config),{instrumentationEnabled:false,dataCollectionEnabled:true});
        perf.dataCollectionEnabled = true;
        const trace = monitor.trace(perf,opened?'aqer_notification_opened':'aqer_availability_update');
        trace.start();
        trace.putMetric('elapsed_ms',Math.max(0,Math.min(120000,Math.round(elapsed))));
        trace.stop();
      }
      if (ok && opened && config.measurementId) {
        analyticsModule ??= Promise.all([import(sdk+'firebase-app.js'),import(sdk+'firebase-analytics.js')]);
        const [apps,events] = await analyticsModule;
        if (!await events.isSupported() || !current(profile.session) || !safeTelemetryPage()) return;
        const publicPage = {page_location:sanitizedPage(),page_referrer:'',page_title:'Aqer Yemen'};
        analytics ??= events.initializeAnalytics(firebaseApp(apps,config),{config:{
          ...publicPage,send_page_view:false,allow_google_signals:false,allow_ad_personalization_signals:false,
        }});
        events.setAnalyticsCollectionEnabled(analytics,true);
        events.logEvent(analytics,'aqer_notification_opened',publicPage);
      }
    } catch (_) { /* Optional SDK telemetry does not affect the user request. */ }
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

  async function refresh(session) {
    if (!supported() || !current(session) || syncing) return;
    syncing = (async () => {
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
    })();
    try { await syncing; } finally { syncing = null; }
  }

  async function enable() {
    if (!supported()) throw new Error('Push not supported');
    const session = context();
    const permission = await Notification.requestPermission(); // Direct user gesture.
    if (permission !== 'granted' || !current(session)) throw new Error('Push permission unavailable');
    const config = await configuration(session), reg = config && await registration(true);
    if (!reg) throw new Error('Push not configured');
    await bind(session,config,reg);
  }

  async function disable() {
    const session = context(), reg = supported() && await registration();
    if (!reg) return;
    const state = await command(reg,{action:'clear',actor:session.actor});
    await api(session,'/push/devices','DELETE',{installation_id:state.installation});
    if (current(session) && messaging && modules) {
      const [,pushSDK] = await modules;
      await pushSDK.deleteToken(messaging).catch(() => {});
    }
  }

  auth.onChange(() => {
    const session = context();
    if (lastEpoch === session.epoch || !supported()) return;
    const previous = lastActor;
    latestConfig = null;
    lastActor = session.actor; lastEpoch = session.epoch;
    void (async () => {
      const reg = await registration();
      if (reg && validId(previous)) await command(reg,{action:'clear',actor:previous});
      await refresh(session);
    })().catch(() => {});
  });
  if (supported()) navigator.serviceWorker.addEventListener('message',event => {
    if (event.source?.scriptURL === worker.href && event.data?.type === 'aqer-push-open' &&
        String(auth.accountId()) === event.data.actor && validId(event.data.id)) {
      window.aqUI.openWebRoute('platform/push-notice/' + event.data.id);
    }
  });
  function stopTelemetry() {
    if (perf) perf.dataCollectionEnabled = false;
    if (analytics && analyticsModule) {
      void analyticsModule.then(([,events]) => events.setAnalyticsCollectionEnabled(analytics,false)).catch(() => {});
    }
  }
  auth.onChange(stopTelemetry);
  window.addEventListener?.('hashchange',() => { if (!safeTelemetryPage()) stopTelemetry(); });
  window.addEventListener?.('focus',() => void refresh(context()).catch(() => {}));
  window.AqerWebPush = {
    enable,disable,proof,metric,
    ready: () => configuration(context()).then(Boolean).catch(() => false),
  };
})();
