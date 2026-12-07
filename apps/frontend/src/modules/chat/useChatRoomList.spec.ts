import { computed, ref } from 'vue';
import { flushPromises } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { chatApi } from './chatApi';
import { useChatRoomList } from './useChatRoomList';

vi.mock('./chatApi', () => ({
  chatApi: {
    listRooms: vi.fn(),
    searchMessages: vi.fn(),
  },
}));

const room = {
  id: 'room-1',
  roomType: 'group' as const,
  title: 'Group',
  description: '',
  contextType: null,
  contextId: null,
  pinnedMessageId: null,
  lastActivityAt: '2026-12-01T10:00:00Z',
  myRole: 'member',
  canWrite: true,
  mutedUntil: null,
  archivedAt: null,
  pinnedOrder: null,
  draftText: null,
  draftReplyToId: null,
  memberCount: 2,
  peerPersonId: null,
  peerName: null,
  peerPresence: null,
  lastMessageBody: null,
  lastMessageKind: null,
  lastMessageAt: null,
  lastMessageSenderId: null,
  unreadCount: 0,
};

const hit = {
  id: 'message-1',
  roomId: 'room-1',
  roomTitle: 'Group',
  senderName: 'Anna',
  body: 'hello',
  createdAt: '2026-12-01T10:00:00Z',
};

describe('useChatRoomList', () => {
  beforeEach(() => {
    vi.useFakeTimers();
    vi.mocked(chatApi.listRooms).mockResolvedValue({ items: [room], hasMore: false, offset: 0 });
    vi.mocked(chatApi.searchMessages).mockResolvedValue({
      items: [hit],
      hasMore: false,
      offset: 0,
    });
  });

  afterEach(() => {
    vi.useRealTimers();
    vi.clearAllMocks();
  });

  it('clears old search results as soon as the query changes', async () => {
    const list = useChatRoomList({
      organizationId: ref('org-1'),
      context: computed(() => undefined),
      onError: vi.fn(),
    });
    list.searchQuery.value = 'anna';
    await vi.advanceTimersByTimeAsync(300);
    await flushPromises();
    expect(list.searchResults.value).toEqual([hit]);

    list.searchQuery.value = 'anna maria';
    await flushPromises();
    expect(list.searchResults.value).toEqual([]);
    expect(list.searchLoading.value).toBe(true);

    list.cleanup();
  });

  it('ignores a stale message search response', async () => {
    let finishFirst: (value: Awaited<ReturnType<typeof chatApi.searchMessages>>) => void = () =>
      undefined;
    vi.mocked(chatApi.searchMessages).mockImplementation((_org, query) => {
      if (query === 'first query') {
        return new Promise((resolve) => {
          finishFirst = resolve;
        });
      }
      return Promise.resolve({
        items: [{ ...hit, id: 'message-2', body: 'second result' }],
        hasMore: false,
        offset: 0,
      });
    });
    const list = useChatRoomList({
      organizationId: ref('org-1'),
      context: computed(() => undefined),
      onError: vi.fn(),
    });

    list.searchQuery.value = 'first query';
    await vi.advanceTimersByTimeAsync(300);
    list.searchQuery.value = 'second query';
    await vi.advanceTimersByTimeAsync(300);
    await flushPromises();
    expect(list.searchResults.value.map((item) => item.id)).toEqual(['message-2']);

    finishFirst({ items: [{ ...hit, id: 'message-1' }], hasMore: false, offset: 0 });
    await flushPromises();
    expect(list.searchResults.value.map((item) => item.id)).toEqual(['message-2']);

    list.cleanup();
  });

  it('loads subsequent room pages without duplicates', async () => {
    vi.mocked(chatApi.listRooms)
      .mockResolvedValueOnce({ items: [room], hasMore: true, offset: 0 })
      .mockResolvedValueOnce({
        items: [room, { ...room, id: 'room-2', title: 'Second' }],
        hasMore: false,
        offset: 50,
      });
    const list = useChatRoomList({
      organizationId: ref('org-1'),
      context: computed(() => undefined),
      onError: vi.fn(),
    });
    await list.loadRooms();
    expect(list.hasMoreRooms.value).toBe(true);

    await list.loadMoreRooms();
    expect(list.rooms.value.map((item) => item.id)).toEqual(['room-1', 'room-2']);
    expect(chatApi.listRooms).toHaveBeenLastCalledWith(
      'org-1',
      expect.objectContaining({ offset: 1, limit: 50 }),
    );
    expect(list.hasMoreRooms.value).toBe(false);

    list.cleanup();
  });

  it('loads additional message search pages', async () => {
    vi.mocked(chatApi.searchMessages)
      .mockResolvedValueOnce({ items: [hit], hasMore: true, offset: 0 })
      .mockResolvedValueOnce({
        items: [{ ...hit, id: 'message-2' }],
        hasMore: false,
        offset: 1,
      });
    const list = useChatRoomList({
      organizationId: ref('org-1'),
      context: computed(() => undefined),
      onError: vi.fn(),
    });
    list.searchQuery.value = 'anna';
    await vi.advanceTimersByTimeAsync(300);
    await flushPromises();
    expect(list.searchHasMore.value).toBe(true);

    await list.loadMoreSearchResults();
    expect(list.searchResults.value.map((item) => item.id)).toEqual(['message-1', 'message-2']);
    expect(chatApi.searchMessages).toHaveBeenLastCalledWith(
      'org-1',
      'anna',
      undefined,
      undefined,
      expect.objectContaining({ limit: 50, offset: 1 }),
    );
    expect(list.searchHasMore.value).toBe(false);

    list.cleanup();
  });

  it('drops rooms and search state on reset', async () => {
    const list = useChatRoomList({
      organizationId: ref('org-1'),
      context: computed(() => undefined),
      onError: vi.fn(),
    });
    await list.loadRooms();
    list.searchResults.value = [hit];
    list.reset();
    expect(list.rooms.value).toEqual([]);
    expect(list.searchResults.value).toEqual([]);
    expect(list.searchHasMore.value).toBe(false);
    list.cleanup();
  });
});
