import { describe, expect, it, vi } from 'vitest';
import type { Router } from 'vue-router';
import type { NotificationItem } from '@/shared/api/notificationsApi';
import { notificationTarget } from './notificationTarget';

function router(found = true): Router {
  return {
    resolve: vi.fn(() => ({ name: found ? 'target' : 'not-found' })),
  } as unknown as Router;
}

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
  it('opens a message in the requested cabinet route', () => {
    expect(
      notificationTarget(
        item({ roomId: 'room-1', messageId: 'message-1' }),
        router(),
        '/parent/messages',
      ),
    ).toBe('/parent/messages/room-1?messageId=message-1');
  });

  it('uses the stored resource path outside Messenger', () => {
    expect(notificationTarget(item({ resourcePath: '/student/homework/42' }), router())).toBe(
      '/student/homework/42',
    );
  });

  it('rejects unavailable resources and unresolvable routes', () => {
    expect(
      notificationTarget(item({ resourceAvailable: false, resourcePath: '/x' }), router()),
    ).toBeNull();
    expect(notificationTarget(item({ resourcePath: '/missing' }), router(false))).toBeNull();
  });

  it('rejects absolute, protocol-relative and backslash paths', () => {
    expect(notificationTarget(item({ resourcePath: 'https://evil.test' }), router())).toBeNull();
    expect(notificationTarget(item({ resourcePath: '//evil.test' }), router())).toBeNull();
    expect(notificationTarget(item({ resourcePath: '/\\evil' }), router())).toBeNull();
  });
});
