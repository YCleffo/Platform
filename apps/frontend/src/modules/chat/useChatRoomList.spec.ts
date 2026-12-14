import { computed, ref, watch } from 'vue';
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

  it('clears the previous folder and discards a response after switching again', async () => {
    let finishUnread!: (result: Awaited<ReturnType<typeof chatApi.listRooms>>) => void;
    const unreadPage = new Promise<Awaited<ReturnType<typeof chatApi.listRooms>>>((resolve) => {
      finishUnread = resolve;
    });
    const groups = [{ ...room, id: 'group-room' }];
    vi.mocked(chatApi.listRooms)
      .mockResolvedValueOnce({ items: [room], hasMore: false, offset: 0 })
      .mockReturnValueOnce(unreadPage)
      .mockResolvedValueOnce({ items: groups, hasMore: false, offset: 0 });
    const list = useChatRoomList({
      organizationId: ref('org-1'),
      context: computed(() => undefined),
      onError: vi.fn(),
    });
    await list.loadRooms();
    list.tab.value = 'unread';
    const unreadSignal = vi.mocked(chatApi.listRooms).mock.lastCall?.[1]?.signal;
    expect(list.rooms.value).toEqual([]);
    expect(list.roomsLoading.value).toBe(true);

    list.tab.value = 'group';
    expect(unreadSignal?.aborted).toBe(true);
    finishUnread({ items: [room], hasMore: false, offset: 0 });
    await flushPromises();
    expect(list.rooms.value).toEqual(groups);
    expect(list.roomsLoading.value).toBe(false);
    list.cleanup();
  });

  it('loads subsequent room pages without duplicates', async () => {
    vi.mocked(chatApi.listRooms)
      .mockResolvedValueOnce({ items: [room], hasMore: true, offset: 0 })
      .mockResolvedValueOnce({
        items: [room, { ...room, id: 'room-2', title: 'Second' }],
        hasMore: true,
        offset: 1,
      })
      .mockResolvedValueOnce({
        items: [{ ...room, id: 'room-3', title: 'Third' }],
        hasMore: false,
        offset: 3,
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
    await list.loadMoreRooms();
    expect(chatApi.listRooms).toHaveBeenLastCalledWith(
      'org-1',
      expect.objectContaining({ offset: 3, limit: 50 }),
    );
    expect(list.rooms.value.map((item) => item.id)).toEqual(['room-1', 'room-2', 'room-3']);
    expect(list.hasMoreRooms.value).toBe(false);

    list.cleanup();
  });

  it('cancels an overlapping page on refresh and lets the reader fetch another page', async () => {
    const firstPage = { items: [room], hasMore: true, offset: 0 };
    const newerRoom = { ...room, id: 'room-2' };
    let finishStalePage!: (result: Awaited<ReturnType<typeof chatApi.listRooms>>) => void;
    const stalePage = new Promise<Awaited<ReturnType<typeof chatApi.listRooms>>>((resolve) => {
      finishStalePage = resolve;
    });
    vi.mocked(chatApi.listRooms)
      .mockResolvedValueOnce(firstPage)
      .mockReturnValueOnce(stalePage)
      .mockResolvedValueOnce(firstPage)
      .mockResolvedValueOnce({ items: [newerRoom], hasMore: false, offset: 1 });
    const list = useChatRoomList({
      organizationId: ref('org-1'),
      context: computed(() => undefined),
      onError: vi.fn(),
    });

    await list.loadRooms();
    const pending = list.loadMoreRooms();
    const staleSignal = vi.mocked(chatApi.listRooms).mock.lastCall?.[1]?.signal;
    expect(list.loadingMoreRooms.value).toBe(true);
    await list.loadRooms();
    expect(staleSignal?.aborted).toBe(true);
    expect(list.loadingMoreRooms.value).toBe(false);
    await list.loadMoreRooms();
    finishStalePage({ items: [{ ...room, id: 'old' }], hasMore: false, offset: 1 });
    await pending;
    expect(list.rooms.value.map((item) => item.id)).toEqual(['room-1', 'room-2']);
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
    list.searchQuery.value = ' anna ';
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
    list.searchQuery.value = 'anna';
    await vi.advanceTimersByTimeAsync(300);
    expect(chatApi.searchMessages).toHaveBeenCalledTimes(2);
    expect(list.searchResults.value.map((item) => item.id)).toEqual(['message-1', 'message-2']);

    list.cleanup();
  });

  it('reflects row updates from realtime events', async () => {
    const list = useChatRoomList({
      organizationId: ref('org-1'),
      context: computed(() => undefined),
      onError: vi.fn(),
    });
    await list.loadRooms();
    const changed = vi.fn();
    const stop = watch(() => list.rooms.value[0]?.unreadCount, changed, { flush: 'sync' });
    list.rooms.value[0]!.unreadCount = 2;
    expect(changed).toHaveBeenCalledWith(2, 0, expect.any(Function));
    stop();
    list.cleanup();
    room.unreadCount = 0;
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
