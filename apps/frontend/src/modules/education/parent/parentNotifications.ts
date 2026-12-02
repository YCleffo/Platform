import type { ScopedNotificationsApi } from '@/shared/api/notificationsApi';
import { parentApi, type ParentChild } from './api';

export function parentNotifications(child: ParentChild, label: (kind: string) => string): ScopedNotificationsApi {
  return {
    async list(options, signal) {
      const response = await parentApi.notifications(child, options.offset, signal, options);
      return {
        items: response.items.map((item) => ({
          id: item.id,
          category: item.category ?? 'family',
          kind: item.kind ?? '',
          title: label(item.kind ?? ''),
          body: '',
          roomId: null,
          messageId: null,
          resourceType: null,
          resourceId: item.resourceId ?? null,
          resourcePath: item.resourcePath ?? null,
          parentStudentId: child.id,
          priority: 'normal',
          payload: {},
          createdAt: item.createdAt,
          readAt: item.readAt,
        })),
        offset: response.offset,
        hasMore: response.nextOffset !== null,
        unreadCount: response.unreadCount ?? 0,
      };
    },
    async markRead(id, signal) {
      const result = await parentApi.readNotification(child, id, signal);
      return { unreadCount: typeof result.unreadCount === 'number' ? result.unreadCount : 0 };
    },
    markAllRead: (category) => parentApi.mutateNotifications(child, { action: 'read_all', category }),
    bulkRead: ({ ids, category }) => parentApi.mutateNotifications(child, { action: 'read', ids, category }),
    bulkArchive: ({ ids, category, readOnly }) => parentApi.mutateNotifications(child, {
      action: readOnly ? 'archive_read' : 'archive', ids, category,
    }),
  };
}
