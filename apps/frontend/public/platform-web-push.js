self.addEventListener('push', (event) => {
  const russian = self.navigator.language.toLowerCase().startsWith('ru');
  event.waitUntil(self.registration.showNotification('Platform', {
    body: russian ? 'У вас новое уведомление' : 'You have a new notification',
    tag: 'platform-inbox',
  }));
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  event.waitUntil((async () => {
    const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    const platform = windows.find(({ url }) => new URL(url).origin === self.location.origin);
    if (platform) await platform.focus();
    else await self.clients.openWindow('/');
  })());
});
