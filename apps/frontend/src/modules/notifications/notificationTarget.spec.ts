import { describe, expect, it } from 'vitest';
import { createMemoryHistory } from 'vue-router';
import { createAppRouter } from '@/app/router';
import { educationRoutes } from '@/modules/education/routes';
import type { NotificationItem } from '@/shared/api/notificationsApi';
import { notificationTarget } from './notificationTarget';

const router = createAppRouter(createMemoryHistory(), educationRoutes);
const core = createAppRouter(createMemoryHistory(), []);

function item(overrides: Partial<NotificationItem> = {}): NotificationItem {
  return {
    id: 'n1',
    category: 'message',
    kind: 'message',
    title: 'Title',
    body: '',
    roomId: null,
    messageId: null,
    resourceType: null,
    resourceId: null,
    resourcePath: null,
    resourceAvailable: true,
    parentStudentId: null,
    priority: 'normal',
    payload: {},
    groupKey: null,
    createdAt: '2026-01-01T00:00:00Z',
    readAt: null,
    archivedAt: null,
    ...overrides,
  };
}

describe('notificationTarget', () => {
  it('opens a real family conversation with child, organization and exact message', () => {
    const notice = item({ roomId: 'room-1', messageId: 'msg-1', parentStudentId: 'pupil' });
    const scope = { parentStudentId: 'pupil', organizationId: 'org' };
    const path = notificationTarget(notice, router, scope);
    expect(path).not.toBeNull();
    const route = router.resolve(path!);
    expect(route.name).toBe('education-parent-messages');
    expect(route.query).toEqual({
      child: 'pupil',
      organization: 'org',
      thread: 'room-1',
      messageId: 'msg-1',
    });
    expect(notificationTarget(notice, router, { ...scope, parentStudentId: 'another' })).toBeNull();
    expect(notificationTarget(notice, core, scope)).toBeNull();
    expect(notificationTarget(notice, router)).toBeNull();
  });

  it('uses the active chat route and leaves the shared messenger usable without Education', () => {
    const notice = item({ roomId: 'room-1', messageId: 'msg-1' });
    const student = { student: true, organizationId: 'org' };
    const teacher = { education: true, organizationId: 'org' };
    expect(notificationTarget(notice, router, student)).toBe(
      '/student/messages/room-1?messageId=msg-1',
    );
    expect(notificationTarget(notice, router, teacher)).toBe('/messages/room-1?messageId=msg-1');
    expect(notificationTarget(notice, router)).toBe('/chat/room-1?messageId=msg-1');
    expect(notificationTarget(notice, core, student)).toBe('/chat/room-1?messageId=msg-1');
    expect(notificationTarget(notice, core, teacher)).toBe('/chat/room-1?messageId=msg-1');
  });

  it('uses the stored resource path outside Messenger', () => {
    expect(notificationTarget(item({ resourcePath: '/student/homework/42' }), router)).toBe(
      '/student/homework/42',
    );
  });

  it('rejects unavailable resources and unresolvable routes', () => {
    expect(
      notificationTarget(item({ resourceAvailable: false, resourcePath: '/x' }), router),
    ).toBeNull();
    expect(notificationTarget(item({ resourcePath: '/missing' }), core)).toBeNull();
  });

  it('rejects absolute, protocol-relative and backslash paths', () => {
    expect(notificationTarget(item({ resourcePath: 'https://evil.test' }), router)).toBeNull();
    expect(notificationTarget(item({ resourcePath: '//evil.test' }), router)).toBeNull();
    expect(notificationTarget(item({ resourcePath: '/\\evil' }), router)).toBeNull();
  });
});
