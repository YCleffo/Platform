import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { notificationsApi } from '@/shared/api/notificationsApi';
import { clearToasts, useToast } from '@/shared/composables/useToast';
import { i18n } from '@/shared/i18n';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { useNotifications } from './useNotifications';

vi.mock('@/shared/realtime/realtimeClient', () => ({
  realtimeClient: {
    subscribe: vi.fn(() => () => undefined),
    onStatusChange: vi.fn(() => () => undefined),
  },
}));

const delivery = {
  timezone: 'UTC',
  quietStart: null,
  quietEnd: null,
  displayToasts: true,
  vibrate: false,
} as Awaited<ReturnType<typeof notificationsApi.deliverySettings>>;
const person = 'person-1';
const preference = {
  category: 'chat',
  inApp: true,
  realtime: true,
  webPush: true,
  email: false,
  sound: true,
};

describe('the workspace notification settings owner', () => {
  beforeEach(() => {
    setActivePinia(createPinia());
    vi.spyOn(notificationsApi, 'summary').mockResolvedValue({ unreadCount: 0 });
    vi.spyOn(notificationsApi, 'deliverySettings').mockResolvedValue(delivery);
  });

  afterEach(() => {
    useNotifications().setScope(null, undefined);
    clearToasts();
    vi.useRealTimers();
    vi.restoreAllMocks();
  });

  async function mediaEvents() {
    vi.useFakeTimers();
    vi.spyOn(document, 'hasFocus').mockReturnValue(true);
    vi.spyOn(notificationsApi, 'getPreferences').mockResolvedValue({ items: [] });
    const store = useNotifications();
    store.setScope({ organizationId: 'org-1', personId: person }, 'session');
    await store.readSettings('org-1', person, new AbortController().signal);
    const receive = vi.mocked(realtimeClient.subscribe).mock.lastCall![1];
    let seq = 0;
    return (payload: Record<string, unknown>) =>
      receive({
        seq: ++seq,
        eventId: String(seq),
        eventType: 'notification.created',
        organizationId: 'org-1',
        channel: 'user:' + person,
        aggregateType: 'notification',
        aggregateId: String(seq),
        actorAccountId: null,
        actorPersonId: null,
        targetPersonIds: [person],
        createdAt: new Date().toISOString(),
        payload: { category: 'media', priority: 'normal', title: 'private.png', ...payload },
      });
  }

  it('observes overnight quiet hours up to the exclusive end in the configured timezone', async () => {
    vi.mocked(notificationsApi.deliverySettings).mockResolvedValue({
      ...delivery,
      timezone: 'Asia/Yekaterinburg',
      quietStart: '22:00',
      quietEnd: '06:00',
    });
    const receive = await mediaEvents();
    vi.setSystemTime(new Date('2040-08-01T17:00:00Z'));
    receive({});
    vi.setSystemTime(new Date('2040-08-01T19:00:00Z'));
    receive({});
    expect(useToast().toasts.value).toHaveLength(0);
    vi.setSystemTime(new Date('2040-08-02T01:00:00Z'));
    receive({});
    expect(useToast().toasts.value).toHaveLength(1);
  });

  it('refreshes the inbox once for seven silent media completions without seven more toasts', async () => {
    const receive = await mediaEvents();
    vi.mocked(notificationsApi.summary).mockResolvedValue({ unreadCount: 7 });
    for (let i = 0; i < 7; i++) receive({ present: false });
    await vi.advanceTimersByTimeAsync(200);
    expect(notificationsApi.summary).toHaveBeenCalledTimes(2);
    expect(useNotifications().unreadCount).toBe(7);
    expect(useToast().toasts.value).toHaveLength(0);
  });

  it('groups processing updates, keeps actual failures separate, and clears the old scope', async () => {
    const receive = await mediaEvents();
    for (let i = 0; i < 7; i++) receive({});
    receive({ kind: 'media_processing_failed', priority: 'high' });
    expect(useToast().toasts.value[1]?.message).toBe(
      i18n.global.t('workspace.notificationMediaFailed'),
    );
    receive({ kind: 'media_processing_failed' });
    const { toasts } = useToast();
    expect(toasts.value).toMatchObject([
      { kind: 'info', message: i18n.global.t('workspace.mediaUpdates', { count: 7 }) },
      { kind: 'error', message: i18n.global.t('workspace.mediaProcessingFailures', { count: 2 }) },
    ]);
    useNotifications().setScope(null, undefined);
    await vi.advanceTimersByTimeAsync(200);
    expect(notificationsApi.summary).toHaveBeenCalledOnce();
    expect(toasts.value).toHaveLength(0);
  });

  it('ignores media hints on other categories and does not relay private titles', async () => {
    const receive = await mediaEvents();
    receive({ category: 'security', kind: 'media_processing_failed', priority: 'high' });
    expect(useToast().toasts.value).toMatchObject([
      { kind: 'warning', message: i18n.global.t('workspace.notificationsReceived') },
    ]);
  });

  it('re-reads settings and summary only when the same scope reconnects', async () => {
    await mediaEvents();
    const connection = vi.mocked(realtimeClient.onStatusChange).mock.lastCall![0];
    connection('connected', 'org-1');
    connection('disconnected', 'org-1');
    connection('connected', 'org-2');
    expect(notificationsApi.summary).toHaveBeenCalledOnce();
    connection('connected', 'org-1');
    await vi.advanceTimersByTimeAsync(200);
    expect(notificationsApi.summary).toHaveBeenCalledTimes(2);
    expect(notificationsApi.deliverySettings).toHaveBeenCalledTimes(2);
    useNotifications().setScope(null, undefined);
    connection('connected', 'org-1');
    await vi.advanceTimersByTimeAsync(200);
    expect(notificationsApi.summary).toHaveBeenCalledTimes(2);
    expect(notificationsApi.deliverySettings).toHaveBeenCalledTimes(2);
  });

  it('does not request the same scope again on the first connection', () => {
    vi.spyOn(notificationsApi, 'getPreferences').mockResolvedValue({ items: [] });
    const store = useNotifications();
    const scope = { organizationId: 'org-1', personId: person };
    store.setScope(scope, 'session');
    store.setScope({ ...scope }, 'session');
    vi.mocked(realtimeClient.onStatusChange).mock.lastCall![0]('connected', scope.organizationId);
    expect(notificationsApi.summary).toHaveBeenCalledOnce();
    expect(notificationsApi.deliverySettings).toHaveBeenCalledOnce();
  });

  it('shares the foreground read with the editor and uses write responses without another GET', async () => {
    const fetch = vi
      .spyOn(notificationsApi, 'getPreferences')
      .mockResolvedValue({ items: [preference] });
    const store = useNotifications();
    store.setScope({ organizationId: 'org-1', personId: person }, 'session');
    const signal = new AbortController().signal;
    await expect(store.readSettings('org-1', person, signal)).resolves.toEqual({
      delivery,
      preferences: [preference],
    });
    store.acceptSettings('org-1', person, { preferences: [{ ...preference, sound: false }] });
    expect((await store.readSettings('org-1', person, signal)).preferences[0]?.sound).toBe(false);
    expect(fetch).toHaveBeenCalledOnce();
    expect(notificationsApi.deliverySettings).toHaveBeenCalledOnce();
  });

  it('aborts the old transport and does not let a late old response replace new settings', async () => {
    let resolveOld!: (value: { items: [typeof preference] }) => void;
    const oldResponse = new Promise<{ items: [typeof preference] }>((resolve) => {
      resolveOld = resolve;
    });
    const fetch = vi
      .spyOn(notificationsApi, 'getPreferences')
      .mockReturnValueOnce(oldResponse)
      .mockResolvedValueOnce({ items: [{ ...preference, sound: false }] });
    const store = useNotifications();
    store.setScope({ organizationId: 'org-1', personId: person }, 'session');
    const signal = new AbortController().signal;
    const obsolete = store.readSettings('org-1', person, signal);
    store.setScope({ organizationId: 'org-2', personId: person }, 'session');
    expect(fetch.mock.calls[0]?.[1]?.aborted).toBe(true);
    const expected = (await store.readSettings('org-2', person, signal)).preferences;
    resolveOld({ items: [preference] });
    await expect(obsolete).rejects.toMatchObject({ name: 'AbortError' });
    expect((await store.readSettings('org-2', person, signal)).preferences).toEqual(expected);
    expect(expected[0]?.sound).toBe(false);
    expect(fetch).toHaveBeenCalledTimes(2);
  });
});
