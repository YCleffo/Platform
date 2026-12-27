import { flushPromises, mount } from '@vue/test-utils';
import { createPinia } from 'pinia';
import { beforeEach, expect, it, vi } from 'vitest';
import { i18n } from '@/shared/i18n';
import type { ChatMessage } from './chatApi';
import ChatComposer from './ChatComposer.vue';
import ChatMessageItem from './ChatMessageItem.vue';
import UniversalMessenger from './UniversalMessenger.vue';

const calls = vi.hoisted(() => ({
  subscribe: vi.fn(),
  listRooms: vi.fn(),
  getRoom: vi.fn(),
  listMessages: vi.fn(),
}));

vi.mock('@/shared/realtime/realtimeClient', () => ({
  realtimeClient: {
    getConnectionStatus: () => 'connected',
    onStatusChange: () => () => undefined,
    fetchPresences: vi.fn().mockResolvedValue([]),
    subscribe: calls.subscribe,
    sendTyping: vi.fn(),
  },
}));
vi.mock('./chatApi', () => ({
  chatApi: {
    listRooms: calls.listRooms,
    getRoom: calls.getRoom,
    listMessages: calls.listMessages,
    saveDraft: vi.fn().mockResolvedValue(undefined),
    markRead: vi.fn().mockResolvedValue(undefined),
    acknowledgeDelivery: vi.fn().mockResolvedValue(undefined),
  },
}));
vi.mock('@/modules/workspace/useOperationsCenter', () => ({
  useOperationsCenter: () => ({ registerUpload: vi.fn(), cancelUpload: vi.fn() }),
}));

const self = '01900000-0000-7000-abcd-000000000001';
const peer = '01900000-0000-7000-abcd-000000000002';

function message(seq: number, overrides: Partial<ChatMessage> = {}): ChatMessage {
  return {
    id: `message-${seq}`,
    roomId: 'direct',
    senderPersonId: peer,
    body: `Text ${seq}`,
    kind: 'text',
    mediaAssetId: null,
    replyToId: null,
    forwardedFromMessageId: null,
    forwardedFromRoomId: null,
    metadata: {},
    editedAt: null,
    deletedAt: null,
    deletedForAll: false,
    pinnedAt: null,
    createdAt: new Date(Date.UTC(2026, 10, 20, 10, seq)).toISOString(),
    seq,
    media: null,
    replyTo: null,
    isReadByPeer: false,
    reactions: [],
    ...overrides,
  };
}

beforeEach(() => {
  vi.clearAllMocks();
  calls.subscribe.mockReturnValue(() => undefined);
  const room = {
    id: 'direct',
    roomType: 'direct',
    title: 'Direct',
    memberCount: 2,
    canWrite: true,
    myRole: 'member',
    unreadCount: 0,
    peerPersonId: peer,
    peerPresence: null,
  };
  calls.listRooms.mockResolvedValue({ items: [room], offset: 0, hasMore: false });
  calls.getRoom.mockResolvedValue({ ...room, members: [] });
});

async function open(items: ChatMessage[], hasMore: boolean) {
  calls.listMessages.mockResolvedValue({ items: [...items].reverse(), hasMore, hasNewer: false });
  const wrapper = mount(UniversalMessenger, {
    props: { organizationId: 'school', currentPersonId: self, initialRoomId: 'direct' },
    global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
  });
  await flushPromises();
  const publish = async (
    channel: string,
    seq: number,
    eventType: string,
    aggregateId: string,
    payload: Record<string, unknown>,
    createdAt = message(seq).createdAt,
  ) => {
    for (const [name, handler] of calls.subscribe.mock.calls)
      if (name === channel)
        handler({ seq, eventType, aggregateId, payload, createdAt, organizationId: 'school' });
    await flushPromises();
  };
  const shown = () =>
    wrapper.findAllComponents(ChatMessageItem).map((item) => item.props('message') as ChatMessage);
  const draft = () => wrapper.getComponent(ChatComposer).props('modelValue') as string;
  return { wrapper, publish, shown, draft };
}
const room = 'room:direct';

it('removes the detached file from a forwarded message and keeps the other participant’s caption', async () => {
  const copy = message(3, {
    body: 'Peer caption',
    mediaAssetId: 'private',
    kind: 'image',
    media: {
      id: 'private',
      name: 'private.png',
      kind: 'image',
      mime: 'image/png',
      size: 10,
      duration: null,
      status: 'READY',
    },
  });
  const { wrapper, publish, shown } = await open([copy], false);
  try {
    await publish(room, 71, 'chat.message.updated', copy.id, {
      messageId: copy.id,
      attachmentErased: true,
    });
    expect(shown()[0]).toMatchObject({
      media: null,
      mediaAssetId: null,
      body: 'Peer caption',
      senderPersonId: peer,
      kind: 'text',
    });
  } finally {
    wrapper.unmount();
  }
});

it('removes erased identities and quoted copies without losing peer replies or restoring them on replay', async () => {
  const original = message(1, {
    senderName: 'Old name',
    body: 'Original',
    metadata: { name: 'Old name' },
  });
  const reply = message(2, {
    senderPersonId: self,
    body: 'Keep this',
    replyToId: original.id,
    replyTo: { id: original.id, body: 'Original', senderPersonId: peer },
  });
  const { wrapper, publish, shown } = await open([original, reply], false);
  try {
    await publish(room, 60, 'chat.message.deleted', original.id, {
      messageId: original.id,
      mode: 'for_all',
      authorErased: true,
    });
    await publish(room, 32, 'chat.message.updated', original.id, {
      message: message(1, { body: 'Old copy' }),
    });
    expect(shown()[0]).toMatchObject({
      body: null,
      senderPersonId: null,
      senderName: '',
      metadata: {},
      deletedForAll: true,
    });
    expect(shown()[1]).toMatchObject({ body: 'Keep this', replyTo: null });
  } finally {
    wrapper.unmount();
  }
});

it('keeps the loaded copy of a message when its creation is repeated', async () => {
  const loaded = message(5, { body: 'Corrected', isReadByPeer: true, senderPersonId: self });
  const { wrapper, publish, shown } = await open([loaded], false);
  try {
    await publish(room, 50, 'chat.message.created', loaded.id, {
      message: message(5, { body: 'Original', senderPersonId: self }),
    });
    expect(shown()).toEqual([loaded]);
  } finally {
    wrapper.unmount();
  }
});

it('leaves an earlier message to the history page but shows a late one in its place', async () => {
  const { wrapper, publish, shown } = await open([message(10), message(12)], true);
  try {
    await publish(room, 50, 'chat.message.created', 'message-3', { message: message(3) });
    expect(shown().map((item) => item.seq)).toEqual([10, 12]);
    await publish(room, 49, 'chat.message.created', 'message-11', { message: message(11) });
    expect(shown().map((item) => item.seq)).toEqual([10, 11, 12]);
  } finally {
    wrapper.unmount();
  }
});

it('does not return a message to an earlier edit or reaction', async () => {
  const { wrapper, publish, shown } = await open([message(10)], false);
  const reactions = (emoji: string) => ({
    messageId: 'message-10',
    reactions: [{ emoji, count: 1, reacted: false }],
  });
  const edited = (body: string) => ({ message: message(10, { body }) });
  try {
    await publish(room, 60, 'chat.message.updated', 'message-10', edited('Second edit'));
    await publish(room, 61, 'chat.reaction.updated', 'message-10', reactions('🎉'));
    await publish(room, 58, 'chat.message.updated', 'message-10', edited('First edit'));
    await publish(room, 59, 'chat.reaction.updated', 'message-10', reactions('👍'));
    expect(shown()[0]!.body).toBe('Second edit');
    expect(shown()[0]!.reactions.map((reaction) => reaction.emoji)).toEqual(['🎉']);
  } finally {
    wrapper.unmount();
  }
});

it('does not bring back a draft that was already sent or erased', async () => {
  const sent = message(20, { senderPersonId: self });
  const { wrapper, publish, draft } = await open([sent], false);
  const user = `user:${self}`;
  const save = (seq: number, draftText: string | null) =>
    publish(user, seq, 'chat.draft.updated', 'direct', { roomId: 'direct', draftText });
  try {
    await save(18, 'Text of the sent message');
    expect(draft()).toBe('');
    await save(30, 'New');
    await save(31, 'New thought');
    expect(draft()).toBe('New thought');
    await save(32, null);
    expect(draft()).toBe('');
  } finally {
    wrapper.unmount();
  }
});
