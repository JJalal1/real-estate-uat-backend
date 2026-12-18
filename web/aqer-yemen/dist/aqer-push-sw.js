'use strict';

// Own only push and notification clicks. Never cache or proxy an API response.
const validId = id => typeof id === 'string' && /^[1-9][0-9]{0,11}$/.test(id);
const validHash = hash => typeof hash === 'string' && /^[a-f0-9]{64}$/.test(hash);
const DATA = 'state';

function withState(update) {
  return new Promise((resolve, reject) => {
    const request = indexedDB.open('aqer-web-push', 1);
    request.onupgradeneeded = () => request.result.createObjectStore(DATA);
    request.onerror = () => reject(new Error('Push storage unavailable'));
    request.onsuccess = () => {
      const db = request.result;
      const tx = db.transaction(DATA, 'readwrite');
      const store = tx.objectStore(DATA);
      const read = store.get(DATA);
      let result;
      tx.oncomplete = () => { db.close(); resolve(result); };
      tx.onabort = () => { db.close(); reject(new Error('Push storage unavailable')); };
      read.onsuccess = () => {
        const state = read.result || {installation: crypto.randomUUID(), binding: null};
        result = update(state);
        store.put(state, DATA);
      };
    };
  });
}

async function clearAlerts() {
  for (const notification of await self.registration.getNotifications()) {
    if (notification.tag.startsWith('aqer-push-')) notification.close();
  }
}

self.addEventListener('activate', event => event.waitUntil(self.clients.claim()));

self.addEventListener('message', event => {
  const source = event.source, input = event.data, port = event.ports[0];
  if (!source?.url || new URL(source.url).origin !== self.location.origin || !port) return;
  event.waitUntil((async () => {
    try {
      const info = await withState(state => {
        const before = state.binding;
        if (input?.action === 'bind' && validId(input.actor) && validHash(input.hash)) {
          if (before?.actor !== input.actor || before?.hash !== input.hash) {
            state.binding = {actor: input.actor, hash: input.hash, revision: crypto.randomUUID(), seen: []};
          }
        } else if ((input?.action === 'clear' && before?.actor === input.actor) ||
            (input?.action === 'clear-foreign' && before?.actor !== input.actor)) {
          state.binding = null;
        }
        return {installation: state.installation, active: state.binding?.actor === input?.actor,
          cleared: Boolean(before && state.binding !== before)};
      });
      if (info.cleared) await clearAlerts();
      port.postMessage(info);
    } catch (_) {
      port.postMessage(null);
    }
  })());
});

self.addEventListener('push', event => {
  event.waitUntil((async () => {
    let data;
    try { data = event.data?.json()?.data; } catch (_) { return; }
    if (!validId(data?.notification_id) || !validId(data?.recipient_id) || !validHash(data?.registration_hash)) return;
    const notificationId = data.notification_id;
    const revision = await withState(state => {
      const binding = state.binding;
      if (!binding || binding.actor !== data.recipient_id || binding.hash !== data.registration_hash ||
          binding.seen.includes(notificationId)) return null;
      binding.seen = [...binding.seen.slice(-127), notificationId];
      return binding.revision;
    });
    if (!revision) return;
    const tag = 'aqer-push-' + notificationId;
    await self.registration.showNotification('عقاري', {
      body: 'لديك تحديث في حسابك.',
      tag, renotify: false, data: {id: notificationId, revision},
    });
    // Logout may finish while showNotification is in flight.
    if (!(await withState(state => state.binding?.revision === revision))) {
      for (const notice of await self.registration.getNotifications({tag})) notice.close();
      return;
    }
    for (const client of await self.clients.matchAll({type:'window', includeUncontrolled:true})) {
      if (client.url.startsWith(self.registration.scope)) {
        client.postMessage({type:'aqer-inbox-changed', actor:data.recipient_id});
      }
    }
  })().catch(() => {}));
});

self.addEventListener('notificationclick', event => {
  event.notification.close();
  event.waitUntil((async () => {
    const {id, revision} = event.notification.data || {};
    if (!validId(id)) return;
    const actor = await withState(state => state.binding?.revision === revision ? state.binding.actor : null);
    if (!actor) return;
    const target = new URL(self.registration.scope);
    target.hash = 'platform/push-notice/' + id;
    const windows = await self.clients.matchAll({type: 'window', includeUncontrolled: true});
    const current = windows.find(client => client.url.startsWith(self.registration.scope));
    if (current) {
      await current.focus();
      current.postMessage({type: 'aqer-push-open', id, actor});
      return;
    }
    await self.clients.openWindow(target.href);
  })().catch(() => {}));
});
