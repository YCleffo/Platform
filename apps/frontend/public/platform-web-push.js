// Canonical Platform Service Worker: Web Push, notification click routing and PWA lifecycle.
// It deliberately does not cache application or API responses so private data never outlives a session.
const SW_VERSION = 'platform-sw-v2';
const PAYLOAD_VERSION = 1;
const deliveryToken = /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i;

// BEGIN generated device locale
// src/shared/i18n/device.ts · npm run check:i18n -- --write-worker
// This module also runs in the classic Web Push worker, without Vue or browser storage.
const fallbackLocale = 'en';
const notificationReceived = {
  en: 'You have a new notification',
  ru: 'У вас новое уведомление',
};
function supportedLocale(value) {
  if (!value) return;
  try {
    const language = new Intl.Locale(value).language;
    if (language === 'en' || language === 'ru') return language;
  } catch {
    // Unsupported or invalid locale tags fall through to the next source.
  }
}
function readDeviceLocale() {
  const navigator = globalThis.navigator;
  for (const value of [navigator?.language, ...(navigator?.languages ?? [])]) {
    const locale = supportedLocale(value);
    if (locale) return locale;
  }
  return fallbackLocale;
}
// END generated device locale

function safeText(value, limit) {
  return typeof value === 'string' ? value.slice(0, limit) : '';
}

self.addEventListener('install', (event) => {
  event.waitUntil(self.skipWaiting());
});

self.addEventListener('activate', (event) => {
  event.waitUntil((async () => {
    if (self.caches) {
      const keys = await self.caches.keys();
      await Promise.all(
        keys
          .filter((key) => key.startsWith('platform-notification-cache:'))
          .map((key) => self.caches.delete(key)),
      );
    }
    await self.clients.claim();
    const clients = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const client of clients) client.postMessage({ type: 'platform-sw-ready', version: SW_VERSION });
  })());
});

self.addEventListener('message', (event) => {
  if (event.data?.type === 'SKIP_WAITING') {
    void self.skipWaiting();
    return;
  }
  if (event.data?.type === 'platform-push-subscription-changed') {
    // Handled by the application, which owns the authenticated registration call.
  }
});

self.addEventListener('push', (event) => {
  event.waitUntil((async () => {
    let data = null;
    try {
      data = event.data?.json();
    } catch {
      data = null;
    }
    const token = typeof data?.token === 'string' && deliveryToken.test(data.token) ? data.token : null;
    if (!token) return;
    const groupTag = typeof data?.tag === 'string' && /^[a-z0-9-]{1,64}$/.test(data.tag) ? data.tag : null;
    const tag = groupTag || 'platform-' + token;
    if (!groupTag && typeof self.registration.getNotifications === 'function'
        && (await self.registration.getNotifications({ tag })).length) return;
    const payloadVersion = Number(data?.v);
    const title = payloadVersion === PAYLOAD_VERSION ? safeText(data.title, 120) : '';
    const body = payloadVersion === PAYLOAD_VERSION ? safeText(data.body, 240) : '';
    await self.registration.showNotification(title || 'Platform', {
      body: body || notificationReceived[readDeviceLocale()],
      tag,
      icon: '/platform-icon-192.png',
      badge: '/platform-badge.png',
      data: { token },
      ...(data?.silent === true ? { silent: true } : data?.vibrate === true ? { vibrate: [100] } : {}),
    });
  })());
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  event.waitUntil((async () => {
    const token = event.notification.data?.token;
    const present = typeof token === 'string' && deliveryToken.test(token);
    const url = new URL('/notifications-center', self.location.origin);
    if (present) url.searchParams.set('delivery', token);
    const windows = (await self.clients.matchAll({ type: 'window', includeUncontrolled: true }))
      .filter((client) => new URL(client.url).origin === self.location.origin);
    const platform = windows.find(({ focused }) => focused) ?? windows[0];
    if (platform) {
      platform.postMessage({
        type: 'platform-notification-click',
        token: present ? token : null,
      });
      await platform.focus();
    } else {
      await self.clients.openWindow(url.href);
    }
  })());
});

self.addEventListener('notificationclose', () => {
  // No analytics or delivery receipts are derived from closing an OS notification.
});

self.addEventListener('pushsubscriptionchange', (event) => {
  event.waitUntil((async () => {
    const clients = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const client of clients) client.postMessage({ type: 'platform-push-subscription-changed' });
  })());
});
