(() => {
  'use strict';
  const uuid = /^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/i;
  const players = new Set(), editors = new Set();
  const mime = ['video/mp4', 'video/quicktime', 'video/webm'];
  function node(tag, label = '') {
    const el = document.createElement(tag); el.textContent = label; return el;
  }
  function button(label, handler) {
    const el = node('button', label); el.type = 'button'; el.className = 'secondary';
    el.addEventListener('click', handler); return el;
  }
  function safeUrl(value) {
    if (typeof value !== 'string') return '';
    try {
      const base = new URL(window.AqerApi.baseUrl), url = new URL(value, base.origin);
      const route = /^(?:\/api\/listing-videos\/[0-9a-f-]{36}|\/api\/admin\/workspace\/tasks\/\d+\/reports\/\d+\/listing\/video)\/(?:poster|economy|standard)$/i;
      return url.origin === base.origin && !url.search && !url.hash && !url.username && !url.password
        && route.test(url.pathname) ? url.href : '';
    } catch { return ''; }
  }
  function mount(root, data, credentials = false) {
    const poster = safeUrl(data?.poster_url);
    const streams = Array.isArray(data?.renditions) ? data.renditions
      .map(row => [row.quality, safeUrl(row.url)])
      .filter(([quality, url]) => url && ['economy','standard'].includes(quality)) : [];
    if (!root || !poster || !streams.length) return;
    const cookie = credentials && window.AqerAuth.cookieSession?.();
    const fileFallback = credentials && !cookie;
    const privateAcceptance = window.AqerApi.privateAcceptance;
    const image = node('img'); image.alt = 'معاينة فيديو العقار'; image.loading = 'lazy';
    image.style.maxWidth = '100%'; image.style.maxHeight = '220px';
    if (privateAcceptance) image.crossOrigin = 'anonymous';
    else if (cookie) image.crossOrigin = 'use-credentials';
    if (!fileFallback) image.src = poster;
    const stage = node('div'), controls = node('div'), status = node('p');
    controls.className = 'web-actions'; status.setAttribute('role','status');
    if (!fileFallback) stage.append(image);
    let media, transfer, objectUrl, generation = 0;
    const release = () => {
      generation++; transfer?.abort(); transfer = null;
      if (media) {
        media.pause(); media.removeAttribute('src'); media.load(); media.remove(); media = null;
      }
      if (objectUrl) { URL.revokeObjectURL(objectUrl); objectUrl = null; }
      if (!fileFallback && !image.isConnected) stage.append(image);
      status.textContent = '';
    };
    for (const [quality, url] of streams) controls.append(button(
      quality === 'economy' ? 'تشغيل بجودة اقتصادية' : 'تشغيل بجودة أعلى', async () => {
        release(); const current = generation;
        let source = url;
        if (fileFallback) {
          const controller = transfer = new AbortController();
          status.textContent = 'جارٍ تحميل النسخة المطلوبة للمعاينة الخاصة.';
          try {
            const bytes = await window.AqerAuth.file(new URL(url).pathname.slice(4),{
              scope:window.AqerAuth.scope(), signal:controller.signal, video:true,
            });
            if (generation !== current || !root.isConnected) return;
            source = objectUrl = URL.createObjectURL(bytes);
          } catch {
            if (generation === current) status.textContent = 'تعذّر تجهيز المعاينة. أعد المحاولة.';
            return;
          } finally { if (transfer === controller) transfer = null; }
        }
        image.remove(); media = node('video'); status.textContent = '';
        media.controls = true; media.playsInline = true; media.preload = 'none';
        media.style.width = '100%'; media.style.maxHeight = '70vh';
        if (privateAcceptance) media.crossOrigin = 'anonymous';
        else if (cookie) media.crossOrigin = 'use-credentials';
        media.addEventListener('error', () => {
          if (generation === current) status.textContent = 'توقف الفيديو. تحقق من الاتصال وأعد التشغيل.';
        });
        media.src = source; stage.append(media); media.play().catch(() => {});
      }));
    controls.append(button('أوقف الفيديو', release));
    root.replaceChildren(node('h3','فيديو العقار'), stage, status, controls);
    players.add({root, release});
  }

  function vault(mode, key, value) {
    return new Promise((resolve, reject) => {
      const open = indexedDB.open('aqari-video-drafts', 1);
      open.onupgradeneeded = () => open.result.createObjectStore('clips');
      open.onerror = () => reject(open.error);
      open.onsuccess = () => {
        const db = open.result, tx = db.transaction('clips', mode === 'get' ? 'readonly' : 'readwrite');
        const clips = tx.objectStore('clips');
        if (mode === 'erase-actor') {
          const request = clips.openKeyCursor(IDBKeyRange.bound(key + ':', key + ':\uffff'));
          request.onsuccess = () => {
            const cursor = request.result;
            if (cursor) { clips.delete(cursor.primaryKey); cursor.continue(); }
          };
          tx.oncomplete = () => { db.close(); resolve(); };
          tx.onabort = tx.onerror = () => { db.close(); reject(tx.error); };
          return;
        }
        const request = mode === 'get' ? clips.get(key) : mode === 'delete' ? clips.delete(key) : clips.put(value, key);
        tx.oncomplete = () => { db.close(); resolve(request.result); };
        tx.onabort = tx.onerror = () => { db.close(); reject(tx.error); };
      };
    });
  }
  const encoding = 'video/webm;codecs=vp8,opus';
  function canPrepare(video) {
    return typeof MediaRecorder !== 'undefined' && MediaRecorder.isTypeSupported(encoding)
      && typeof video?.captureStream === 'function' && typeof video.requestVideoFrameCallback === 'function'
      && typeof HTMLCanvasElement.prototype.captureStream === 'function';
  }
  function awaitMedia(media, event, signal) {
    return new Promise((resolve, reject) => {
      const done = error => {
        clearTimeout(timer);
        signal.removeEventListener('abort', abort);
        media.removeEventListener(event, ready);
        media.removeEventListener('error', abort);
        if (error) reject(error); else resolve();
      };
      const abort = () => done(new Error('Video preparation interrupted.'));
      const ready = () => done();
      const timer = setTimeout(abort, 5000);
      media.addEventListener(event,ready,{once:true});
      media.addEventListener('error',abort,{once:true});
      signal.addEventListener('abort',abort,{once:true});
      if (signal.aborted) abort();
    });
  }
  async function prepare(file, start, end, maxBytes, signal, progress) {
    const source = node('video'), canvas = node('canvas'), url = URL.createObjectURL(file);
    let input, output, recorder, callback, timer;
    try {
      if (!canPrepare(source)) throw new Error('Video encoder unavailable.');
      source.muted = true; source.playsInline = true;
      const metadata = awaitMedia(source,'loadedmetadata',signal);
      source.src = url;
      await metadata;
      if (!Number.isFinite(source.duration) || end > source.duration + .05 || end - start < .25
          || !source.videoWidth || !source.videoHeight) throw new Error('Invalid clip.');
      if (start > 0) {
        const seek = awaitMedia(source,'seeked',signal); source.currentTime = start; await seek;
      }
      const landscape = source.videoWidth >= source.videoHeight;
      const scale = Math.min(1,(landscape ? 1280 : 720)/source.videoWidth,(landscape ? 720 : 1280)/source.videoHeight);
      canvas.width = Math.max(2,Math.floor(source.videoWidth*scale/2)*2);
      canvas.height = Math.max(2,Math.floor(source.videoHeight*scale/2)*2);
      const image = canvas.getContext('2d',{alpha:false});
      if (!image) throw new Error('Video frame unavailable.');
      input = source.captureStream();
      output = canvas.captureStream(24);
      for (const track of input.getAudioTracks()) output.addTrack(track);
      recorder = new MediaRecorder(output,{mimeType:encoding,videoBitsPerSecond:1450000,audioBitsPerSecond:64000});
      const parts = []; let bytes = 0;
      return await new Promise((resolve, reject) => {
        const fail = () => {
          signal.removeEventListener('abort',fail);
          reject(new Error('Video preparation interrupted.'));
        };
        const frame = () => {
          if (source.currentTime >= end || source.ended) {
            if (recorder.state !== 'inactive') recorder.stop();
            return;
          }
          image.drawImage(source,0,0,canvas.width,canvas.height);
          progress(Math.max(0,Math.min(1,(source.currentTime-start)/(end-start))));
          callback = source.requestVideoFrameCallback(frame);
        };
        recorder.ondataavailable = event => {
          bytes += event.data.size;
          if (bytes > maxBytes) { fail(); return; }
          if (event.data.size) parts.push(event.data);
        };
        recorder.onerror = fail;
        recorder.onstop = () => {
          signal.removeEventListener('abort',fail);
          if (!bytes || bytes > maxBytes) { fail(); return; }
          resolve(new File(parts,'aqari-video.webm',{type:'video/webm'}));
        };
        signal.addEventListener('abort',fail,{once:true});
        timer = setTimeout(fail,Math.ceil((end-start+15)*1000));
        source.addEventListener('ended', () => { if (recorder.state !== 'inactive') recorder.stop(); }, {once:true});
        if (signal.aborted) { fail(); return; }
        recorder.start(500);
        source.play().then(frame,fail);
      });
    } finally {
      clearTimeout(timer);
      if (callback !== undefined) source.cancelVideoFrameCallback(callback);
      if (recorder && recorder.state !== 'inactive') recorder.stop();
      source.pause(); source.removeAttribute('src'); source.load(); URL.revokeObjectURL(url);
      for (const stream of [input,output]) stream?.getTracks().forEach(track => track.stop());
    }
  }
  function editor(root, row, ctx, block) {
    const actor = window.AqerAuth.accountId();
    if (!root || !row?.video_limits || !uuid.test(row.key) || !actor) return;
    const path = '/listing-editor-drafts/' + row.key + '/video', key = actor + ':' + row.key;
    const stage = node('div'), status = node('p'), input = node('input'), progress = node('progress');
    input.type = 'file'; input.accept = mime.join(','); input.hidden = true;
    input.setAttribute('aria-label','اختر فيديو الإعلان');
    const choices = node('div'); choices.className = 'web-actions listing-video-choices';
    choices.append(button('اختر فيديو', () => { input.removeAttribute('capture'); input.click(); }));
    if ('capture' in input) choices.append(button('صوّر فيديو', () => { input.setAttribute('capture','environment'); input.click(); }));
    const limits = node('p', `مقطع واحد حتى ${row.video_limits.max_seconds} ثانية و${Math.round(row.video_limits.max_bytes / 1048576)} MiB بعد التجهيز.`);
    limits.className = 'web-meta';
    progress.hidden = true; progress.max = 1; status.setAttribute('role','status');
    let clip, remote = row.video, objectUrl, transfer, preparation, disposed, recovering = true;
    const trim = [node('input'),node('input')], trimControls = node('div');
    for (const [index, field] of trim.entries()) {
      field.type = 'number'; field.min = '0'; field.step = '0.1';
      const label = node('label',index ? 'نهاية المقطع بالثواني' : 'بداية المقطع بالثواني');
      label.append(field); trimControls.append(label);
    }
    trimControls.hidden = true;
    const current = () => !disposed && ctx.active() && root.isConnected && window.AqerAuth.accountId() === actor;
    const guard = () => block(Boolean(recovering || clip || remote && remote.state !== 'ready'));
    const say = text => { if (current()) status.textContent = text; };
    function release() {
      for (const video of stage.querySelectorAll('video')) {
        video.pause(); video.removeAttribute('src'); video.load();
      }
      stage.replaceChildren(); if (objectUrl) URL.revokeObjectURL(objectUrl); objectUrl = null;
    }
    function preview() {
      release();
      trimControls.hidden = true;
      if (!clip) {
        if (remote?.state === 'ready') mount(stage, remote, true);
        return;
      }
      const selected = clip, video = node('video'); objectUrl = URL.createObjectURL(selected.file);
      video.controls = true; video.playsInline = true; video.preload = 'metadata'; video.src = objectUrl;
      video.style.maxWidth = '100%'; video.style.maxHeight = '300px'; stage.append(video);
      video.onloadedmetadata = () => {
        if (!current() || clip !== selected) return;
        clip.duration = Number.isFinite(video.duration) ? Math.ceil(video.duration * 1000) : clip.preparedDuration;
        if (!Number.isFinite(clip.duration)) { say('تعذّرت قراءة المدة. اختر نسخة MP4 صالحة.'); return; }
        const seconds = clip.duration/1000;
        say(seconds.toFixed(1) + ' ث · ' + (clip.file.size/1048576).toFixed(2) + ' MiB');
        trimControls.hidden = !canPrepare(video);
        trim[0].value = '0'; trim[1].value = Math.min(seconds,row.video_limits.max_seconds).toString();
        vault('put', key, clip).catch(() => say('المساحة المحلية غير متاحة. قد تحتاج إعادة اختيار الملف عند الاستئناف.'));
      };
    }
    async function refresh() {
      const result = await ctx.api(path); if (!current()) return;
      remote = result.video; guard(); preview();
      if (!clip) say(({received:'استُلم الفيديو. في انتظار المعالجة.',processing:'تجري معالجة الفيديو.',
        ready:'الفيديو جاهز للمراجعة.',failed:'تعذّرت المعالجة. أعد المحاولة أو استبدل الفيديو.',expired:'انتهت جلسة رفع الفيديو.'})[remote?.state] || '');
    }
    async function upload() {
      if (!clip || transfer || preparation || !current()) return;
      const selected = clip;
      if (remote?.state === 'expired' && remote.file_key === selected.fileKey) {
        selected.fileKey = crypto.randomUUID();
        await vault('put', key, selected).catch(() => {});
        if (!current() || clip !== selected || transfer || preparation) return;
      }
      if (!(selected.duration >= 250 && selected.duration <= row.video_limits.max_seconds * 1000)
          || selected.file.size > row.video_limits.max_bytes) {
        say('اختر ملفًا ضمن حد المدة والحجم، أو قصّه واضغطه في التطبيق. بقي الملف محفوظًا.'); return;
      }
      const controller = new AbortController(); transfer = controller; progress.hidden = false;
      try {
        const digest = Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', await selected.file.arrayBuffer())))
          .map(byte => byte.toString(16).padStart(2,'0')).join('');
        if (!current() || controller.signal.aborted) return;
        const issued = await ctx.api(path + '/files/' + selected.fileKey, {method:'PUT',body:{
          mime:selected.file.type, bytes:selected.file.size, duration_ms:selected.duration, sha256:digest,
        }});
        if (!current() || controller.signal.aborted) return;
        remote = issued;
        if (issued.upload_url) {
          await window.AqerListingDrafts.sendResumable(issued.upload_url, selected.file, controller.signal,
            count => { progress.value = count/selected.file.size; }, async () =>
              (await ctx.api(path + '/' + issued.id + '/offset', {method:'POST',body:{}})).offset, undefined, 75000);
          if (!current() || controller.signal.aborted) return;
          remote = await ctx.api(path + '/' + issued.id + '/complete', {method:'POST',body:{}});
        }
        if (current() && ['received','processing','ready'].includes(remote.state)) {
          clip = null; await vault('delete', key).catch(() => {});
        }
        if (current()) await refresh();
      } catch (_) {
        say(controller.signal.aborted ? 'أُوقف الرفع ويمكن استئنافه.' : 'تعذّر الرفع. بقي الملف للمحاولة التالية.');
      } finally {
        if (controller === transfer) transfer = null;
        progress.hidden = true; if (current()) guard();
      }
    }
    input.addEventListener('change', () => {
      const file = input.files[0];
      if (!file || !current() || transfer || preparation || !mime.includes(file.type)) return;
      if (file.size > 100 * 1024 * 1024) { say('اختر نسخة مضغوطة من الفيديو قبل اختياره هنا.'); return; }
      clip = {file, fileKey:crypto.randomUUID(), duration:null};
      preview(); guard();
    });
    const safeRefresh = () => refresh().catch(() => say('تعذّر تحديث حالة الفيديو.'));
    trimControls.append(button('قص المقطع أو جهّز نسخة أخف', async () => {
      if (!clip || transfer || preparation || !current()) return;
      const start = Number(trim[0].value), end = Number(trim[1].value), selected = clip;
      if (!(start >= 0 && end - start >= .25 && end <= clip.duration/1000
          && end - start <= row.video_limits.max_seconds)) {
        say('اختر بداية ونهاية ضمن المدة المسموحة.'); return;
      }
      const controller = preparation = new AbortController();
      progress.hidden = false; progress.value = 0; say('جارٍ تجهيز الفيديو على الجهاز.');
      try {
        const file = await prepare(selected.file,start,end,row.video_limits.max_bytes,controller.signal,value => { progress.value = value; });
        if (!current() || controller.signal.aborted || clip !== selected) return;
        if (selected.file.size <= row.video_limits.max_bytes && start === 0 && end === selected.duration/1000 && file.size >= selected.file.size) {
          say('الأصل أصغر ويمكن رفعه بالحجم الموضّح.'); return;
        }
        clip = {file, fileKey:crypto.randomUUID(), preparedDuration:Math.round((end-start)*1000)};
        preview(); guard();
      } catch { say('بقي الأصل في المسودة. تعذّر تجهيز النسخة؛ أعد المحاولة أو اختر ملفًا مناسبًا.'); }
      finally { if (controller === preparation) preparation = null; progress.hidden = true; }
    }));
    root.replaceChildren(node('h3','فيديو الإعلان'), limits, choices, input, stage, trimControls, progress, status,
      button('رفع أو استئناف', upload), button('إيقاف الرفع أو التجهيز', () => { transfer?.abort(); preparation?.abort(); }),
      button('تحديث الحالة', safeRefresh), button('إعادة المعالجة', async () => {
        if (!remote || remote.state !== 'failed' || !current()) return;
        try { await ctx.api(path + '/' + remote.id + '/retry', {method:'POST',body:{}}); await refresh(); }
        catch { say('تعذّرت إعادة المعالجة. يمكنك استبدال الفيديو.'); }
      }), button('إزالة الفيديو', async () => {
        transfer?.abort(); preparation?.abort();
        try {
          if (remote) await ctx.api(path + '/' + remote.id, {method:'DELETE'});
          if (!current()) return;
          remote = null; clip = null; await vault('delete', key).catch(() => {});
          preview(); guard(); say('أزيل الفيديو.');
        } catch { say('تعذّرت إزالة الفيديو. أعد المحاولة.'); }
      }));
    const dispose = () => { disposed = true; transfer?.abort(); preparation?.abort(); release(); };
    editors.add({root, dispose}); guard();
    vault('get', key).then(saved => {
      if (!current()) return;
      recovering = false;
      if (!clip && saved?.file && uuid.test(saved.fileKey)) clip = saved;
      preview(); guard();
      if (!clip && remote && remote.state !== 'ready') safeRefresh();
    }).catch(() => {
      if (!current()) return;
      recovering = false; preview(); guard();
    });
  }
  function close() {
    for (const player of players) player.release();
    for (const entry of editors) entry.dispose();
    players.clear(); editors.clear();
  }
  function eraseActor(actor) {
    if (Number.isSafeInteger(actor) && actor > 0) return vault('erase-actor', actor).catch(() => {});
  }
  let actor = window.AqerAuth?.accountId();
  window.AqerAuth?.onChange?.(event => {
    close();
    if (event.reason === 'account-deleted' && actor) void eraseActor(actor);
    actor = event.accountId;
  });
  document.querySelector('#panel')?.addEventListener('close', event => {
    for (const player of players) if (event.target.contains(player.root)) {
      player.release(); players.delete(player);
    }
  });
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) for (const player of players) player.release();
  });
  window.addEventListener('pagehide', close);
  new MutationObserver(() => {
    for (const player of players) if (!player.root.isConnected || player.root.closest('[hidden]')) {
      player.release(); players.delete(player);
    }
    for (const entry of editors) if (!entry.root.isConnected || entry.root.closest('[hidden]')) {
      entry.dispose(); editors.delete(entry);
    }
  }).observe(document.documentElement, {childList:true, subtree:true, attributes:true, attributeFilter:['hidden']});
  window.AqariVideo = {mount, editor, safeUrl, eraseActor};
})();
