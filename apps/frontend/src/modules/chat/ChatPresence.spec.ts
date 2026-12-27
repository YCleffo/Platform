import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import { ApiError } from '@/shared/api/errors';
import type { PresenceEntry } from '@/shared/realtime/presence';
import ChatRoomMembersDialog from './ChatRoomMembersDialog.vue';
import UniversalMessenger from './UniversalMessenger.vue';
import { createPinia } from 'pinia';

type Status = 'connected' | 'disconnected' | 'connecting';
const calls = vi.hoisted(() => ({
  status: vi.fn<(notify: (status: Status) => void) => () => void>(),
  subscribe: vi.fn(),
  presence: vi.fn<(org: string, ids: string[], signal: AbortSignal) => Promise<PresenceEntry[]>>(),
  listRooms: vi.fn(),
  getRoom: vi.fn(),
  listMessages: vi.fn(),
}));

vi.mock('@/shared/realtime/realtimeClient', () => ({
  realtimeClient: {
    getConnectionStatus: () => 'disconnected',
    onStatusChange: calls.status,
    fetchPresences: calls.presence,
    subscribe: calls.subscribe,
    sendTyping: vi.fn(),
  },
}));
vi.mock('./chatApi', () => ({
  chatApi: {
    listRooms: calls.listRooms,
    getRoom: calls.getRoom,
    listMessages: calls.listMessages,
    saveDraft: vi.fn(),
  },
}));
vi.mock('@/modules/workspace/useOperationsCenter', () => ({
  useOperationsCenter: () => ({ registerUpload: vi.fn(), cancelUpload: vi.fn() }),
}));

const self = '01900000-0000-7000-abcd-000000000001';
const peer = '01900000-0000-7000-abcd-000000000002';
const direct = '01900000-0000-7000-abcd-000000000003';
const online = (personId: string): PresenceEntry => ({
  personId,
  status: 'online',
  lastSeenAt: null,
});
const offline = (personId: string): PresenceEntry => ({
  personId,
  status: 'offline',
  lastSeenAt: null,
});

beforeEach(() => {
  vi.resetAllMocks();
  calls.status.mockImplementation((notify) => {
    notify('disconnected');
    return () => undefined;
  });
  calls.subscribe.mockReturnValue(() => undefined);
  const room = {
    id: 'group',
    roomType: 'group',
    title: 'Team',
    memberCount: 4,
    canWrite: true,
    myRole: 'member',
    unreadCount: 0,
  };
  calls.listRooms.mockResolvedValue({
    items: [
      room,
      {
        id: 'direct',
        roomType: 'direct',
        peerPersonId: direct,
        peerPresence: online(direct),
        title: 'Direct',
        unreadCount: 0,
      },
    ],
    offset: 0,
    hasMore: false,
  });
  calls.getRoom.mockImplementation(async () => ({
    ...room,
    members: [
      { personId: self, presence: online(self) },
      { personId: peer, presence: offline(peer) },
      { personId: direct, presence: offline(direct) },
      { personId: '01900000-0000-7000-abcd-000000000004' },
    ],
  }));
  calls.listMessages.mockResolvedValue({ items: [], offset: 0, hasMore: false });
  calls.presence.mockResolvedValue([online(peer)]);
});

async function open() {
  const wrapper = mount(UniversalMessenger, {
    props: { organizationId: 'school', currentPersonId: self, initialRoomId: 'group' },
    global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
  });
  await flushPromises();
  const members = () => wrapper.getComponent(ChatRoomMembersDialog).props('roomDetails').members;
  const status = calls.status.mock.calls[0]![0];
  status('connecting');
  status('connected');
  await flushPromises();
  const reconnect = async () => {
    status('disconnected');
    status('connecting');
    status('connected');
    await flushPromises();
  };
  return { wrapper, members, reconnect };
}

it('uses the shared connection and refreshes only non-hydrated peers on reconnect', async () => {
  const { wrapper, members, reconnect } = await open();
  try {
    expect(calls.listRooms).toHaveBeenCalledTimes(1);
    expect(calls.listMessages).toHaveBeenCalledTimes(1);
    expect(calls.presence).not.toHaveBeenCalled();
    await reconnect();
    expect(calls.presence).toHaveBeenCalledExactlyOnceWith(
      'school',
      [peer],
      expect.any(AbortSignal),
    );
    expect(members().map((m) => m.presence?.status)).toEqual([
      'online',
      'online',
      'online',
      undefined,
    ]);
  } finally {
    wrapper.unmount();
  }
});

it('keeps live presence over an older snapshot and aborts on context change', async () => {
  const { wrapper, members, reconnect } = await open();
  try {
    let resolve!: (entries: PresenceEntry[]) => void;
    calls.presence.mockImplementation(
      () =>
        new Promise((done) => {
          resolve = done;
        }),
    );
    await reconnect();
    const notify = calls.subscribe.mock.calls.find(([channel]) => channel === 'org:school')![1];
    notify({ eventType: 'presence.changed', organizationId: 'school', payload: online(peer) });
    resolve([offline(peer)]);
    await flushPromises();
    expect(members()[1]?.presence).toEqual(online(peer));
    await reconnect();
    const signal = calls.presence.mock.calls[1]![2];
    await wrapper.setProps({ organizationId: 'another-school' });
    expect(signal.aborted).toBe(true);
    resolve([online(peer)]);
    await flushPromises();
    expect(members()[1]?.presence).toEqual(offline(peer));
  } finally {
    wrapper.unmount();
  }
});

it('does not ask for presence after room access is revoked', async () => {
  const { wrapper, reconnect } = await open();
  try {
    calls.listMessages.mockRejectedValueOnce(new ApiError(403, 'access_denied', 'Forbidden'));
    await reconnect();
    expect(calls.presence).not.toHaveBeenCalled();
    expect(wrapper.findComponent(ChatRoomMembersDialog).exists()).toBe(false);
  } finally {
    wrapper.unmount();
  }
});

it.each([
  ['hidden', { status: 'hidden', lastSeenAt: null }],
  ['a value this version does not know', { status: 'away', lastSeenAt: '2026-11-20T10:00:00Z' }],
])('shows neither online nor offline for %s', async (_name, presence) => {
  const summary = {
    id: 'direct',
    roomType: 'direct',
    peerPersonId: direct,
    title: 'Direct',
    memberCount: 2,
    canWrite: true,
    myRole: 'member',
    unreadCount: 0,
  };
  const members = [
    { personId: self, name: 'Self', role: 'member', presence: online(self) },
    { personId: direct, name: 'Direct', role: 'member', presence: online(direct) },
  ];
  calls.listRooms.mockImplementation(async () => ({
    items: [{ ...summary, peerPresence: online(direct) }],
    offset: 0,
    hasMore: false,
  }));
  calls.getRoom.mockImplementation(async () => ({
    ...summary,
    peerPresence: online(direct),
    members,
  }));
  const wrapper = mount(UniversalMessenger, {
    props: { organizationId: 'school', currentPersonId: self, initialRoomId: 'direct' },
    global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
  });
  await flushPromises();
  try {
    const list = () => wrapper.get('.uchat__room-btn').findAll('.uchat__dot');
    const header = () => wrapper.findAll('.uchat__header-meta > span').map((item) => item.text());
    expect(list()).toHaveLength(1);
    expect(header()).toContain(i18n.global.t('chat.online'));

    const notify = calls.subscribe.mock.calls.find(([channel]) => channel === 'org:school')![1];
    notify({
      eventType: 'presence.changed',
      organizationId: 'school',
      payload: { personId: direct, ...presence },
    });
    await flushPromises();
    expect(list()).toHaveLength(0);
    expect(header()).not.toContain(i18n.global.t('chat.online'));
    expect(header()).not.toContain(i18n.global.t('chat.offline'));
    expect(wrapper.find('.uchat__header-meta .uchat__member-count').exists()).toBe(false);

    const dialog = wrapper.getComponent(ChatRoomMembersDialog);
    const details = dialog.props('roomDetails') as {
      members: { personId: string; presence: PresenceEntry }[];
    };
    expect(details.members[1]!.presence).toEqual({
      personId: direct,
      status: 'hidden',
      lastSeenAt: null,
    });
    await wrapper.unmount();
    const opened = mount(ChatRoomMembersDialog, {
      props: { ...dialog.props(), modelValue: true } as never,
      attachTo: document.body,
      global: { plugins: [i18n, createPinia()] },
    });
    await flushPromises();
    const row = (id: string) => document.querySelector(`[data-member-id="${id}"]`)!;
    expect(row(self).querySelector('.uchat__dot--online')).not.toBeNull();
    expect(row(direct).querySelector('.uchat__dot')).toBeNull();
    opened.unmount();
  } finally {
    wrapper.unmount();
  }
});
