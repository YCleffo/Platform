import type { Router } from 'vue-router';
import type { NotificationItem } from '@/shared/api/notificationsApi';

export function notificationTarget(
  item: NotificationItem,
  router: Router,
  roomsPath = '/chat',
): string | null {
  if (item.resourceAvailable === false) return null;
  let path = item.resourcePath;
  if (item.roomId) {
    path = roomsPath + '/' + encodeURIComponent(item.roomId);
    if (item.messageId) path += '?messageId=' + encodeURIComponent(item.messageId);
  }
  if (!path || !/^\/(?!\/)[^\\\s]*$/.test(path) || router.resolve(path).name === 'not-found')
    return null;
  return path;
}
