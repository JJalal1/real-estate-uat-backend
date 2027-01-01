(() => {
  'use strict';

  function wav(chunks, rate) {
    const length = chunks.reduce((count, chunk) => count + chunk.length, 0);
    if (!Number.isInteger(rate) || rate < 8000 || rate > 48000 || !length || length > rate * 30) return null;
    const view = new DataView(new ArrayBuffer(44 + length * 2));
    const label = (at, text) => [...text].forEach((letter, index) => view.setUint8(at + index, letter.charCodeAt(0)));
    label(0, 'RIFF');
    view.setUint32(4, view.byteLength - 8, true);
    label(8, 'WAVEfmt ');
    view.setUint32(16, 16, true);
    view.setUint16(20, 1, true);
    view.setUint16(22, 1, true);
    view.setUint32(24, rate, true);
    view.setUint32(28, rate * 2, true);
    view.setUint16(32, 2, true);
    view.setUint16(34, 16, true);
    label(36, 'data');
    view.setUint32(40, length * 2, true);
    let offset = 44;
    for (const chunk of chunks) for (const sample of chunk) {
      const bounded = Math.max(-1, Math.min(1, sample));
      view.setInt16(offset, Math.round(bounded * (bounded < 0 ? 32768 : 32767)), true);
      offset += 2;
    }
    return new Blob([view.buffer], { type: 'audio/wav' });
  }

  function markup({ iconOnly = false, label = 'الإدخال الصوتي', compact = iconOnly } = {}) {
    const safeLabel = window.aqUI.esc(label);
    return `<div data-web-voice data-voice-label="${safeLabel}" data-voice-compact="${compact}">
      <div class="web-actions voice-controls">
        <button type="button" class="secondary web-dictation-button" data-voice-check aria-label="${safeLabel}" title="${safeLabel}" aria-pressed="false">
          <span class="voice-level-ring" aria-hidden="true">${Array.from({length:18},(_,i)=>`<i style="--spoke:${i}"></i>`).join('')}</span>
          ${window.aqIcon('mic',22)}
        </button>${iconOnly ? '' : `<span class="voice-label">${safeLabel}</span>`}
        <output data-voice-timer dir="ltr" hidden aria-label="مدة التسجيل">00:00</output>
        <button type="button" data-voice-start hidden>سجّل وصفًا صوتيًا</button>
        <button type="button" data-voice-stop hidden>أوقف التسجيل</button>
        <button type="button" class="secondary" data-voice-send hidden>أرسل التسجيل لتفريغه</button>
        <button type="button" class="secondary" data-voice-reset hidden>ألغِ التسجيل أو الطلب</button>
      </div>
      <p class="web-status" role="status" data-voice-status></p>
      <div data-voice-review hidden>
        <label>راجع التفريغ الصوتي<textarea data-voice-text maxlength="5000" rows="3"></textarea></label>
        <button type="button" class="secondary" data-voice-apply>أضف النص إلى المدخلات</button>
        <div data-voice-report></div>
      </div>
    </div>`;
  }

  function bind(root, input, active = () => true) {
    const host = root.querySelector('[data-web-voice]');
    if (!host || host.dataset.bound) return;
    host.dataset.bound = '1';
    const auth = window.AqerAuth, epoch = auth.scope();
    const field = name => host.querySelector('[data-voice-' + name + ']');
    const status = field('status'), review = field('review'), output = field('text');
    const worklet = new URL('./web-voice-processor.js', document.baseURI);
    const capable = window.isSecureContext && typeof AudioWorkletNode === 'function'
      && typeof AudioContext === 'function' && navigator.mediaDevices?.getUserMedia && worklet.origin === location.origin;
    let allowed = false, clip, transcriptionBody, recording, transfer, disposed = false;
    const current = () => !disposed && host.isConnected && !host.closest('[hidden]') && active() && auth.scope() === epoch;
    const controls = () => {
      field('start').hidden = true;
      field('stop').hidden = true;
      field('send').hidden = !clip || Boolean(transfer);
      field('reset').hidden = !(recording || clip || transfer || !review.hidden);
      const listening = Boolean(recording?.node && !recording.stopping);
      const trigger = field('check');
      trigger.hidden = false;
      trigger.disabled = Boolean(transfer || clip);
      trigger.classList.toggle('is-listening',listening);
      trigger.setAttribute('aria-pressed',String(listening));
      trigger.setAttribute('aria-label',recording ? 'إيقاف الإملاء' : host.dataset.voiceLabel);
      trigger.title = trigger.getAttribute('aria-label');
      field('timer').hidden = !listening && !clip;
      if (!listening) trigger.style.setProperty('--voice-level','0');
    };
    const request = (path, signal, body) => auth.request(path, {
      authorized: true, scope: epoch, signal, ...(body && { method: 'POST', body }),
    });

    async function hasConsent(signal) {
      const { data } = await request('/ai/privacy', signal);
      if (!current() || signal.aborted) return false;
      if (data?.eligible !== true || !data.document) {
        status.textContent = 'الإدخال الصوتي غير متاح لهذا الحساب حاليًا. يمكنك الكتابة يدويًا.';
        return false;
      }
      if (!data.purposes?.some(row => row.key === 'voice' && row.accepted === true)) {
        if (!window.AqerAiPrivacy?.showRequired(status, 'voice', epoch)) {
          status.textContent = 'راجع موافقة إرسال الصوت إلى Gemini ثم أعد المحاولة.';
        }
        return false;
      }
      return true;
    }

    function stopCapture(keep = false) {
      const capture = recording;
      if (!capture) return;
      recording = null;
      clearTimeout(capture.timer);
      capture.stream?.getTracks().forEach(track => track.stop());
      if (capture.node) {
        capture.node.port.onmessage = null;
        capture.node.port.close();
        capture.node.disconnect();
      }
      if (keep) {
        clip = wav(capture.chunks, capture.context.sampleRate);
        transcriptionBody = null;
      }
      capture.chunks.length = 0;
      void capture.context.close().catch(() => {});
    }

    function reset() {
      stopCapture();
      transfer?.abort();
      transfer = null;
      clip = null;
      transcriptionBody = null;
      review.hidden = true;
      output.value = '';
      field('timer').textContent = '00:00';
      field('report').replaceChildren();
      status.textContent = '';
      controls();
    }

    const observer = new MutationObserver(() => { if (!current()) dispose(); });
    const unsubscribe = auth.onChange(() => { if (auth.scope() !== epoch) dispose(); });
    function pauseWhenHidden() {
      if (document.hidden && (recording || clip || transfer)) {
        reset();
        status.textContent = 'أُلغي التسجيل أو الإرسال عند مغادرة الصفحة.';
      }
    }
    function dispose() {
      if (disposed) return;
      disposed = true;
      reset();
      field('check').disabled = true;
      field('start').hidden = true;
      observer.disconnect();
      unsubscribe();
      window.removeEventListener('pagehide', dispose);
      document.removeEventListener('visibilitychange', pauseWhenHidden);
      delete host.dataset.bound;
    }
    observer.observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ['hidden', 'open'] });
    window.addEventListener('pagehide', dispose);
    document.addEventListener('visibilitychange', pauseWhenHidden);

    field('check').onclick = async () => {
      if (!current() || transfer) return;
      if (recording) {
        if (recording.node) field('stop').click();
        else reset();
        return;
      }
      if (clip) return;
      if (!capable || !auth.signedIn()) {
        status.textContent = !capable ? 'التسجيل غير متاح في هذا المتصفح. يمكنك الكتابة يدويًا.' : 'سجّل الدخول لاستخدام الإدخال الصوتي.';
        return;
      }
      const controller = transfer = new AbortController();
      let begin = false;
      controls();
      try {
        const accepted = await hasConsent(controller.signal);
        if (current() && transfer === controller && accepted) {
          allowed = true;
          begin = true;
        }
      } catch {
        if (current() && transfer === controller) status.textContent = 'تعذّر التحقق من موافقة الصوت. يمكنك الكتابة يدويًا.';
      } finally {
        if (transfer === controller) { transfer = null; controls(); }
        if (begin && current()) field('start').click();
      }
    };

    field('start').onclick = async () => {
      if (!allowed || !current() || recording || transfer) return;
      reset();
      let capture;
      try {
        const context = new AudioContext({ sampleRate: 16000 });
        capture = recording = { context, chunks: [], samples:0 };
        capture.timer = setTimeout(() => {
          if (!current() || recording !== capture) return;
          stopCapture();
          status.textContent = 'انتهت مهلة فتح الميكروفون. أعد المحاولة أو اكتب يدويًا.';
          controls();
        }, 20000);
        void context.resume().catch(() => {});
        controls();
        status.textContent = 'جارٍ فتح الميكروفون…';
        const stream = await navigator.mediaDevices.getUserMedia({ audio: { channelCount: 1 }, video: false });
        if (!current() || recording !== capture) { stream.getTracks().forEach(track => track.stop()); return; }
        capture.stream = stream;
        await context.audioWorklet.addModule(worklet.href);
        if (!current() || recording !== capture) return;
        const node = capture.node = new AudioWorkletNode(context, 'aqari-voice');
        node.port.onmessage = ({ data }) => {
          if (!current() || recording !== capture) return;
          if (data instanceof Float32Array) {
            capture.chunks.push(data); capture.samples += data.length;
            const elapsed = Math.min(30,Math.floor(capture.samples / context.sampleRate));
            field('timer').textContent = '00:' + String(elapsed).padStart(2,'0');
          }
          if (data?.type === 'level' && Number.isFinite(data.value)) {
            field('check').style.setProperty('--voice-level',String(Math.max(0,Math.min(1,data.value))));
          }
          if (data === 'done') {
            stopCapture(true);
            status.textContent = clip ? 'التسجيل جاهز. اختر إرساله للتفريغ أو احذفه.' : 'لم يُلتقط صوت قابل للتفريغ.';
            controls();
          }
        };
        context.createMediaStreamSource(stream).connect(node).connect(context.destination);
        clearTimeout(capture.timer);
        capture.timer = setTimeout(() => field('stop').click(), 30000);
        status.textContent = 'الميكروفون يسجّل الآن. اضغطه مرة أخرى أو توقّف عن الكلام 3 ثوانٍ. يبقى الصوت محليًا حتى تختار إرساله.';
        controls();
      } catch {
        if (current() && (!capture || recording === capture)) {
          stopCapture();
          status.textContent = 'تعذّر تسجيل الصوت. تحقّق من إذن الميكروفون أو اكتب يدويًا.';
          controls();
        }
      }
    };

    field('stop').onclick = () => {
      if (!recording?.node || !current() || recording.stopping) return;
      recording.stopping = true;
      clearTimeout(recording.timer);
      recording.node.port.postMessage('stop');
      recording.timer = setTimeout(() => {
        stopCapture(true);
        status.textContent = clip ? 'التسجيل جاهز للإرسال.' : 'لم يُلتقط صوت قابل للتفريغ.';
        controls();
      }, 500);
      controls();
    };

    field('send').onclick = async () => {
      if (!clip || !current() || transfer) return;
      const controller = transfer = new AbortController();
      controls();
      status.textContent = 'جارٍ التحقق من الموافقة وتفريغ التسجيل…';
      try {
        const accepted = await hasConsent(controller.signal);
        if (!current() || transfer !== controller) return;
        allowed = accepted;
        if (!allowed || !current() || transfer !== controller) return;
        if (!transcriptionBody) {
          transcriptionBody = new FormData();
          transcriptionBody.append('audio', clip, 'voice.wav');
        }
        const { data } = await request('/ai/transcribe', controller.signal, transcriptionBody);
        if (!current() || transfer !== controller) return;
        clip = null;
        transcriptionBody = null;
        if (data?.complete !== true || typeof data.transcript !== 'string' || data.transcript.length > 5000) {
          throw new Error('Invalid transcription');
        }
        output.value = data.transcript.trim();
        review.hidden = !output.value;
        const report = window.AqerAiPrivacy?.reportButton(data.ai_receipt);
        if (report && !review.hidden) field('report').insertAdjacentHTML('beforeend', report);
        status.textContent = review.hidden ? 'لم يتضمن التسجيل كلامًا واضحًا.' : 'راجع النص قبل إضافته.';
      } catch (error) {
        if (current() && transfer === controller
            && window.AqerAiPrivacy?.showRequired(status, error.consentPurpose, epoch)) return;
        if (current() && transfer === controller) status.textContent = window.AqerApi.moderationMessage(error)
          || (error.status === 429 ? window.AqerApi.retryMessage(error) : 'تعذّر تفريغ الصوت. يمكنك الكتابة يدويًا.');
      } finally {
        if (transfer === controller) { transfer = null; controls(); }
      }
    };

    field('apply').onclick = () => {
      if (!current() || !output.value.trim()) return;
      const combined = [input.value.trim(), output.value.trim()].filter(Boolean).join(' ');
      if (input.maxLength > 0 && combined.length > input.maxLength) {
        status.textContent = 'اختصر النص ليوافق الحد الأقصى للحقل.';
        return;
      }
      input.value = combined;
      input.dispatchEvent(new Event('input', { bubbles: true }));
      reset();
      input.focus();
    };
    field('reset').onclick = reset;
  }

  window.AqerWebVoice = Object.freeze({ markup, bind, wav });
})();
