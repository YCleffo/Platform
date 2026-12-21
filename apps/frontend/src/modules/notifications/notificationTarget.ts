import type { Router } from 'vue-router';
import type { NotificationItem } from '@/shared/api/notificationsApi';
import { chatLocation } from '@/modules/chat/chatLocation';

export function notificationTarget(
  item: NotificationItem,
  router: Router,
  scope?: {
    organizationId: string;
    parentStudentId?: string | null;
    student?: boolean;
    education?: boolean;
  },
): string | null {
  if (item.resourceAvailable === false) return null;
  if (item.parentStudentId && item.parentStudentId !== scope?.parentStudentId) return null;
  if (item.roomId) {
    const surface = scope?.parentStudentId
      ? { child: scope.parentStudentId, organization: scope.organizationId }
      : scope?.student && router.hasRoute('education-student-thread')
        ? 'student'
        : scope?.education && router.hasRoute('education-thread')
          ? 'teacher'
          : 'workspace';
    const target = chatLocation(surface, item.roomId, item.messageId);
    return router.hasRoute(target.name) ? router.resolve(target).fullPath : null;
  }
  const path = item.resourcePath;
  if (!path || !/^\/(?!\/)[^\\\s]*$/.test(path) || router.resolve(path).name === 'not-found')
    return null;
  return path;
}
