const deliveryToken = /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i;

self.addEventListener('push', (event) => {
  event.waitUntil((async () => {
    let data;
    try {
      data = event.data?.json();
    } catch {
      data = null;
    }
    const token = typeof data?.token === 'string' && deliveryToken.test(data.token) ? data.token : null;
    const tag = token ? 'platform-' + token : 'platform-inbox';
    if ((await self.registration.getNotifications({ tag })).length) return;
    const russian = self.navigator.language.toLowerCase().startsWith('ru');
    await self.registration.showNotification('Platform', {
      body: russian ? 'У вас новое уведомление' : 'You have a new notification',
      tag,
      data: { token },
      ...(data?.silent === true ? { silent: true } : data?.vibrate === true ? { vibrate: [100] } : {}),
    });
  })());
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  event.waitUntil((async () => {
    const token = event.notification.data?.token;
    const url = new URL('/notifications-center', self.location.origin);
    if (typeof token === 'string' && deliveryToken.test(token)) url.searchParams.set('delivery', token);
    const windows = (await self.clients.matchAll({ type: 'window', includeUncontrolled: true }))
      .filter((client) => new URL(client.url).origin === self.location.origin);
    const platform = windows.find(({ focused }) => focused) ?? windows[0];
    if (platform) {
      platform.postMessage({ type: 'platform-notification-click', token });
      await platform.focus();
    } else {
      await self.clients.openWindow(url.href);
    }
  })());
});
