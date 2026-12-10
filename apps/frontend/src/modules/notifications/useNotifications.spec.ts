import { createPinia, setActivePinia } from 'pinia';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { notificationsApi } from '@/shared/api/notificationsApi';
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
    vi.restoreAllMocks();
  });

  it('does not request the same scope again on the first connection', () => {
    vi.spyOn(notificationsApi, 'getPreferences').mockResolvedValue({ items: [] });
    const store = useNotifications();
    const scope = { organizationId: 'org-1', personId: person };
    store.setScope(scope, 'session');
    store.setScope({ ...scope }, 'session');
    vi.mocked(realtimeClient.onStatusChange).mock.lastCall?.[0]('connected');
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
