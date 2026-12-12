import { i18n } from '@/shared/i18n';
import { flushPromises, mount } from '@vue/test-utils';
import { nextTick } from 'vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import UniversalMessenger from './UniversalMessenger.vue';
import { chatApi } from './chatApi';
import { chatT } from './chatI18n';
import { realtimeClient } from '@/shared/realtime/realtimeClient';

vi.mock('./chatApi', () => ({
  chatApi: {
    listRooms: vi.fn(),
    getRoom: vi.fn(),
    listMessages: vi.fn(),
    sendMessage: vi.fn(),
    editMessage: vi.fn(),
    deleteMessage: vi.fn(),
    toggleReaction: vi.fn(),
    markRead: vi.fn().mockResolvedValue({ read: true }),
    acknowledgeDelivery: vi.fn().mockResolvedValue({ acknowledged: true }),
    updateMember: vi.fn(),
    pinMessage: vi.fn(),
    saveDraft: vi.fn(),
    updatePreferences: vi.fn(),
    searchMessages: vi.fn(),
    listContacts: vi.fn(),
    createRoom: vi.fn(),
    addMember: vi.fn(),
    removeMember: vi.fn(),
    leaveRoom: vi.fn(),
  },
}));

vi.mock('@/shared/realtime/realtimeClient', () => ({
  realtimeClient: {
    getConnectionStatus: () => 'connected',
    onStatusChange: (cb: (st: 'connected') => void) => {
      cb('connected');
      return () => undefined;
    },
    connect: vi.fn().mockResolvedValue(undefined),
    subscribe: vi.fn().mockReturnValue(() => undefined),
    sendTyping: vi.fn(),
  },
}));

vi.mock('@/modules/workspace/useOperationsCenter', () => ({
  useOperationsCenter: () => ({
    registerUpload: vi.fn(),
    cancelUpload: vi.fn(),
  }),
}));

function mockScrollGeometry(element: HTMLElement, scrollHeight = 2000, clientHeight = 500) {
  let height = scrollHeight;
  let top = 0;
  const max = () => Math.max(0, height - clientHeight);
  Object.defineProperty(element, 'scrollHeight', {
    configurable: true,
    get: () => height,
  });
  Object.defineProperty(element, 'clientHeight', {
    configurable: true,
    get: () => clientHeight,
  });
  Object.defineProperty(element, 'scrollTop', {
    configurable: true,
    get: () => top,
    set: (value: number) => {
      top = Math.max(0, Math.min(Number(value) || 0, max()));
    },
  });
  Object.defineProperty(element, 'scrollTo', {
    configurable: true,
    value: (options: ScrollToOptions | number, y?: number) => {
      top = Math.max(
        0,
        Math.min(options && typeof options === 'object' ? (options.top ?? 0) : (y ?? 0), max()),
      );
    },
  });
  return {
    setHeight(value: number) {
      height = value;
    },
    setTop(value: number) {
      top = value;
    },
    getTop() {
      return top;
    },
    bottom() {
      return max();
    },
  };
}

function roomEventHandler() {
  return vi
    .mocked(realtimeClient.subscribe)
    .mock.calls.find(([topic]) => topic === 'room:room-1')?.[1] as
    ((event: { eventType: string; payload: Record<string, unknown> }) => void) | undefined;
}

describe('UniversalMessenger', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  beforeEach(() => {
    vi.clearAllMocks();
    vi.mocked(chatApi.listRooms).mockResolvedValue({
      items: [
        {
          id: 'room-1',
          roomType: 'group',
          title: 'Math Group',
          description: '',
          contextType: null,
          contextId: null,
          pinnedMessageId: null,
          lastActivityAt: '2026-11-27T10:00:00Z',
          myRole: 'owner',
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
          lastMessageBody: 'Hello',
          lastMessageKind: 'text',
          lastMessageAt: '2026-11-27T10:00:00Z',
          lastMessageSenderId: 'person-2',
          unreadCount: 1,
        },
      ],
      hasMore: false,
      offset: 0,
    });
    vi.mocked(chatApi.getRoom).mockResolvedValue({
      id: 'room-1',
      roomType: 'group',
      title: 'Math Group',
      description: '',
      contextType: null,
      contextId: null,
      pinnedMessageId: null,
      lastActivityAt: '2026-11-27T10:00:00Z',
      myRole: 'owner',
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
      lastMessageBody: 'Hello',
      lastMessageKind: 'text',
      lastMessageAt: '2026-11-27T10:00:00Z',
      lastMessageSenderId: 'person-2',
      unreadCount: 0,
      members: [
        {
          personId: 'person-1',
          name: 'Teacher One',
          role: 'owner',
          canWrite: true,
          lastReadAt: null,
          joinedAt: '2026-11-27T09:00:00Z',
        },
        {
          personId: 'person-2',
          name: 'Student One',
          role: 'member',
          canWrite: true,
          lastReadAt: null,
          joinedAt: '2026-11-27T09:00:00Z',
        },
      ],
      pinnedMessage: null,
    });
    vi.mocked(chatApi.listMessages).mockResolvedValue({
      items: [
        {
          id: 'msg-1',
          roomId: 'room-1',
          seq: 10,
          senderPersonId: 'person-2',
          senderName: 'Student One',
          body: 'Hello teacher',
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
          createdAt: '2026-11-27T10:00:00Z',
          media: null,
          replyTo: null,
          isReadByPeer: false,
          reactions: [],
        },
      ],
      hasMore: true,
      hasNewer: false,
      offset: 0,
    });
    vi.mocked(chatApi.markRead).mockResolvedValue({ read: true });
    vi.mocked(chatApi.listContacts).mockResolvedValue({
      items: [{ id: 'c-3', personId: 'person-3', name: 'Student Two', role: 'student' }],
      hasMore: false,
      offset: 0,
    });
  });

  it.each([
    { name: 'desktop standalone', mobile: false, level: 1, title: chatT('title') },
    { name: 'mobile room', mobile: true, level: 1, title: 'Math Group' },
    { name: 'embedded in a page', mobile: true, level: 2, title: null },
  ] as const)(
    'uses the correct reachable route heading in $name',
    async ({ mobile, level, title }) => {
      vi.stubGlobal('matchMedia', (media: string) => ({
        media,
        matches: mobile,
        addEventListener() {},
        removeEventListener() {},
      }));
      const wrapper = mount(UniversalMessenger, {
        props: {
          organizationId: 'org-1',
          currentPersonId: 'person-1',
          initialRoomId: 'room-1',
          headingLevel: level,
        },
        global: { plugins: [i18n], stubs: { RouterLink: true } },
      });

      try {
        await flushPromises();
        expect(wrapper.findAll('h1').map((heading) => heading.text())).toEqual(
          title ? [title] : [],
        );
        expect(wrapper.find('main').exists()).toBe(false);
        const room = wrapper.get('section.uchat__main');
        const label = room.attributes('aria-labelledby');
        expect(room.get(`[id="${label}"]`).text()).toBe('Math Group');
      } finally {
        wrapper.unmount();
      }
    },
  );

  it('loads rooms, opens a room, supports pagination and member management', async () => {
    const wrapper = mount(UniversalMessenger, {
      props: {
        organizationId: 'org-1',
        currentPersonId: 'person-1',
        initialRoomId: 'room-1',
      },
      global: {
        plugins: [i18n],
        stubs: { RouterLink: true },
      },
    });

    await flushPromises();

    expect(chatApi.listRooms).toHaveBeenCalledWith(
      'org-1',
      expect.objectContaining({ tab: 'all' }),
    );
    expect(chatApi.getRoom).toHaveBeenCalledWith(
      'org-1',
      'room-1',
      undefined,
      expect.any(AbortSignal),
    );
    expect(wrapper.text()).toContain('Math Group');
    expect(wrapper.text()).toContain('Hello teacher');
    expect(wrapper.find('.uchat__load-older').exists()).toBe(true);

    // Open participants modal
    const membersBtn = wrapper.get(
      'button:is([aria-label="Participants"], [aria-label="Участники"])',
    );
    await membersBtn.trigger('click');
    await flushPromises();

    expect(document.body.textContent).toContain('Teacher One');
    expect(document.body.textContent).toContain('Student One');
    wrapper.unmount();
  });

  it('moves the one search field and message results between mobile chats and an open room', async () => {
    vi.stubGlobal('matchMedia', (media: string) => ({
      media,
      matches: true,
      addEventListener() {},
      removeEventListener() {},
    }));
    vi.mocked(chatApi.searchMessages).mockResolvedValue({
      items: [{
        id: 'message-result',
        roomId: 'room-1',
        roomTitle: 'Math Group',
        senderName: 'Teacher One',
        body: 'Message from shared search',
        createdAt: '2026-11-27T10:00:00Z',
      }],
      hasMore: false,
      offset: 0,
    });
    const wrapper = mount(UniversalMessenger, {
      attachTo: document.body,
      props: { organizationId: 'org-1', currentPersonId: 'person-1', initialRoomId: 'room-1' },
      global: { plugins: [i18n], stubs: { RouterLink: true } },
    });

    try {
      await flushPromises();
      const room = wrapper.get('.uchat__main');
      await room.get(`button[aria-label="${chatT('search')}"]`).trigger('click');
      const field = room.get<HTMLInputElement>('#uchat-search');
      expect(wrapper.findAll('input#uchat-search')).toHaveLength(1);
      await field.setValue('message');
      await vi.waitFor(() => expect(room.text()).toContain('Message from shared search'));
      await room.get(`button[aria-label="${chatT('backToChats')}"]`).trigger('click');
      await flushPromises();
      const sidebar = wrapper.get('.uchat__sidebar');
      expect(sidebar.get('#uchat-search').element).toBe(field.element);
      expect(sidebar.text()).toContain('Message from shared search');
      expect(wrapper.findAll('input#uchat-search')).toHaveLength(1);
    } finally {
      wrapper.unmount();
    }
  });

  it('opens the message actions from the keyboard and replies to the focused message', async () => {
    const wrapper = mount(UniversalMessenger, {
      attachTo: document.body,
      props: { organizationId: 'org-1', currentPersonId: 'person-1', initialRoomId: 'room-1' },
      global: { plugins: [i18n], stubs: { RouterLink: true } },
    });

    try {
      await flushPromises();
      const trigger = wrapper.get<HTMLButtonElement>('[data-message-id="msg-1"] [data-context-trigger]');
      trigger.element.focus();
      await trigger.trigger('keydown', { key: 'ArrowDown' });
      await flushPromises();
      expect(trigger.attributes('aria-expanded')).toBe('true');
      const reply = document.querySelector<HTMLButtonElement>('[data-menu-id="reply"]');
      expect(reply).not.toBeNull();
      expect(document.activeElement).toBe(reply);
      reply!.click();
      await flushPromises();
      expect(wrapper.get('.uchat__composer .uchat__pin-bar').text()).toContain('Hello teacher');
      expect(trigger.attributes('aria-expanded')).toBe('false');
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps a sent message when the initial history response arrives late', async () => {
    const history = await chatApi.listMessages('org-1', 'room-1');
    let finishHistory!: (value: typeof history) => void;
    vi.mocked(chatApi.listMessages).mockReturnValue(
      new Promise((resolve) => {
        finishHistory = resolve;
      }),
    );
    vi.mocked(chatApi.sendMessage).mockResolvedValue({
      ...history.items[0]!,
      id: 'msg-2',
      seq: 11,
      senderPersonId: 'person-1',
      senderName: 'Teacher One',
      body: 'Reply sent before history loads',
      isReadByPeer: true,
    });
    const wrapper = mount(UniversalMessenger, {
      props: { organizationId: 'org-1', currentPersonId: 'person-1', initialRoomId: 'room-1' },
      global: { plugins: [i18n], stubs: { RouterLink: true } },
    });

    try {
      await flushPromises();
      const composer = wrapper.get('.uchat__composer textarea');
      await composer.setValue('Reply sent before history loads');
      await composer.trigger('keydown.enter');
      await flushPromises();
      const sent = wrapper.get('[data-message-id="msg-2"]');
      expect(sent.text()).toContain('Reply sent before history loads');
      const delivery = sent.get('.uchat__read');
      expect(delivery.attributes('aria-label')).toMatch(/^(Read|Прочитано)$/);
      expect(delivery.get('use').attributes('href')).toMatch(/#read-all$/);
      const reactionIcons = sent
        .findAll('.uchat__msg-actions use')
        .map((icon) => icon.attributes('href') ?? '');
      expect(reactionIcons.some((href) => href.endsWith('#like'))).toBe(true);
      expect(reactionIcons.some((href) => href.endsWith('#heart'))).toBe(true);

      finishHistory(history);
      await flushPromises();
      expect(wrapper.get('[data-message-id="msg-1"]').text()).toContain('Hello teacher');
      expect(wrapper.get('[data-message-id="msg-2"]').text()).toContain(
        'Reply sent before history loads',
      );
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps the timeline pinned to the newest message when media changes height', async () => {
    const observed = new Map<Element, () => void>();
    vi.stubGlobal(
      'ResizeObserver',
      class {
        private readonly targets = new Set<Element>();

        constructor(private readonly callback: ResizeObserverCallback) {}

        observe(target: Element) {
          this.targets.add(target);
          observed.set(target, () => this.callback([], this));
        }

        unobserve(target: Element) {
          this.targets.delete(target);
          observed.delete(target);
        }

        disconnect() {
          for (const target of this.targets) this.unobserve(target);
        }
      },
    );
    vi.mocked(chatApi.listMessages).mockResolvedValue({
      items: [],
      hasMore: false,
      hasNewer: false,
      offset: 0,
    });
    const wrapper = mount(UniversalMessenger, {
      props: { organizationId: 'org-1', currentPersonId: 'person-1', initialRoomId: 'room-1' },
      global: { plugins: [i18n], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      const timeline = wrapper.get('.uchat__messages').element as HTMLElement;
      const geometry = mockScrollGeometry(timeline, 1000, 500);
      timeline.scrollTop = geometry.bottom();
      await wrapper.get('.uchat__messages').trigger('scroll');
      expect(wrapper.find('.uchat__jump').exists()).toBe(false);

      geometry.setHeight(1400);
      const notifyContentResize = observed.get(wrapper.get('.uchat__message-list').element);
      expect(notifyContentResize).toBeTypeOf('function');
      notifyContentResize?.();
      await nextTick();
      await flushPromises();

      expect(timeline.scrollTop).toBe(geometry.bottom());
      expect(timeline.scrollTop).toBe(900);
    } finally {
      wrapper.unmount();
    }
  });

  it('does not pull a reader to the bottom and offers an explicit jump control', async () => {
    vi.mocked(chatApi.listMessages).mockResolvedValue({
      items: [
        {
          id: 'msg-1',
          roomId: 'room-1',
          seq: 10,
          senderPersonId: 'person-2',
          senderName: 'Student One',
          body: 'Hello teacher',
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
          createdAt: '2026-11-27T10:00:00Z',
          media: null,
          replyTo: null,
          isReadByPeer: false,
          reactions: [],
        },
      ],
      hasMore: false,
      hasNewer: false,
      offset: 0,
    });
    const wrapper = mount(UniversalMessenger, {
      props: { organizationId: 'org-1', currentPersonId: 'person-1', initialRoomId: 'room-1' },
      global: { plugins: [i18n], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      const timeline = wrapper.get('.uchat__messages').element as HTMLElement;
      const geometry = mockScrollGeometry(timeline, 2000, 500);
      geometry.setTop(0);
      await wrapper.get('.uchat__messages').trigger('scroll');

      const event = {
        eventType: 'chat.message.created',
        payload: {
          message: {
            id: 'msg-2',
            roomId: 'room-1',
            seq: 11,
            senderPersonId: 'person-2',
            senderName: 'Student One',
            body: 'New while reading history',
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
            createdAt: '2026-11-27T10:01:00Z',
            media: null,
            replyTo: null,
            isReadByPeer: false,
            reactions: [],
          },
        },
      };
      roomEventHandler()?.(event);
      await flushPromises();
      await nextTick();

      expect(wrapper.text()).toContain('New while reading history');
      expect(timeline.scrollTop).toBe(0);
      expect(wrapper.get('.uchat__jump').text()).toContain('1');
      expect(wrapper.get('.uchat__jump').element.closest('.uchat__messages')).toBeNull();
      await wrapper.get('.uchat__jump').trigger('click');
      await nextTick();
      expect(timeline.scrollTop).toBe(geometry.bottom());
      expect(wrapper.find('.uchat__jump').exists()).toBe(false);
    } finally {
      wrapper.unmount();
    }
  });

  it('keeps the jump control mounted until a smooth scroll settles', async () => {
    vi.mocked(chatApi.listMessages).mockResolvedValue({
      items: [
        {
          id: 'msg-1',
          roomId: 'room-1',
          seq: 10,
          senderPersonId: 'person-2',
          senderName: 'Student One',
          body: 'Hello teacher',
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
          createdAt: '2026-11-27T10:00:00Z',
          media: null,
          replyTo: null,
          isReadByPeer: false,
          reactions: [],
        },
      ],
      hasMore: false,
      hasNewer: false,
      offset: 0,
    });
    const wrapper = mount(UniversalMessenger, {
      props: { organizationId: 'org-1', currentPersonId: 'person-1', initialRoomId: 'room-1' },
      global: { plugins: [i18n], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      const timeline = wrapper.get('.uchat__messages').element as HTMLElement;
      const geometry = mockScrollGeometry(timeline, 2000, 500);
      geometry.setTop(0);
      await wrapper.get('.uchat__messages').trigger('scroll');

      roomEventHandler()?.({
        eventType: 'chat.message.created',
        payload: {
          message: {
            id: 'msg-2',
            roomId: 'room-1',
            seq: 11,
            senderPersonId: 'person-2',
            senderName: 'Student One',
            body: 'Another message',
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
            createdAt: '2026-11-27T10:01:00Z',
            media: null,
            replyTo: null,
            isReadByPeer: false,
            reactions: [],
          },
        },
      });
      await flushPromises();
      await nextTick();

      const jump = wrapper.get('.uchat__jump');
      let pendingTop = 0;
      Object.defineProperty(timeline, 'scrollTo', {
        configurable: true,
        value: (options: ScrollToOptions) => {
          pendingTop = options.top ?? 0;
        },
      });
      await jump.trigger('click');
      await nextTick();

      expect(wrapper.find('.uchat__jump').exists()).toBe(true);

      geometry.setTop(pendingTop);
      await wrapper.get('.uchat__messages').trigger('scroll');
      await nextTick();

      expect(wrapper.find('.uchat__jump').exists()).toBe(false);
    } finally {
      wrapper.unmount();
    }
  });

  it('marks the room read only when the reader returns to the latest position', async () => {
    vi.mocked(chatApi.listMessages).mockResolvedValue({
      items: [
        {
          id: 'msg-1',
          roomId: 'room-1',
          seq: 10,
          senderPersonId: 'person-2',
          senderName: 'Student One',
          body: 'Hello teacher',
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
          createdAt: '2026-11-27T10:00:00Z',
          media: null,
          replyTo: null,
          isReadByPeer: false,
          reactions: [],
        },
      ],
      hasMore: false,
      hasNewer: false,
      offset: 0,
    });
    const wrapper = mount(UniversalMessenger, {
      props: { organizationId: 'org-1', currentPersonId: 'person-1', initialRoomId: 'room-1' },
      global: { plugins: [i18n], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      await new Promise((resolve) => setTimeout(resolve, 180));
      vi.mocked(chatApi.markRead).mockClear();

      const timeline = wrapper.get('.uchat__messages').element as HTMLElement;
      const geometry = mockScrollGeometry(timeline, 2000, 500);
      geometry.setTop(0);
      await wrapper.get('.uchat__messages').trigger('scroll');

      roomEventHandler()?.({
        eventType: 'chat.message.created',
        payload: {
          message: {
            id: 'msg-2',
            roomId: 'room-1',
            seq: 11,
            senderPersonId: 'person-2',
            senderName: 'Student One',
            body: 'New while reading history',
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
            createdAt: '2026-11-27T10:01:00Z',
            media: null,
            replyTo: null,
            isReadByPeer: false,
            reactions: [],
          },
        },
      });
      await flushPromises();
      await new Promise((resolve) => setTimeout(resolve, 180));
      expect(chatApi.markRead).not.toHaveBeenCalled();

      geometry.setTop(geometry.bottom());
      await wrapper.get('.uchat__messages').trigger('scroll');
      await new Promise((resolve) => setTimeout(resolve, 180));
      expect(chatApi.markRead).toHaveBeenCalledWith('org-1', 'room-1', 'msg-2');
    } finally {
      wrapper.unmount();
    }
  });

  it('throttles typing pulses while the composer changes rapidly', async () => {
    const wrapper = mount(UniversalMessenger, {
      props: { organizationId: 'org-1', currentPersonId: 'person-1', initialRoomId: 'room-1' },
      global: { plugins: [i18n], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      vi.mocked(realtimeClient.sendTyping).mockClear();
      const composer = wrapper.get('.uchat__composer textarea');
      await composer.setValue('a');
      await composer.setValue('ab');
      await composer.setValue('abc');
      expect(realtimeClient.sendTyping).toHaveBeenCalledTimes(1);
      expect(realtimeClient.sendTyping).toHaveBeenCalledWith('room-1', true);
    } finally {
      wrapper.unmount();
    }
  });

  it('orders out-of-order realtime events by sequence and ignores duplicates', async () => {
    const base = {
      id: 'msg-1',
      roomId: 'room-1',
      seq: 10,
      senderPersonId: 'person-2',
      senderName: 'Student One',
      body: 'Base',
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
      createdAt: '2026-11-27T10:00:00Z',
      media: null,
      replyTo: null,
      isReadByPeer: false,
      reactions: [],
    };
    vi.mocked(chatApi.listMessages).mockResolvedValue({
      items: [base],
      hasMore: false,
      hasNewer: false,
      offset: 0,
    });
    const wrapper = mount(UniversalMessenger, {
      props: { organizationId: 'org-1', currentPersonId: 'person-1', initialRoomId: 'room-1' },
      global: { plugins: [i18n], stubs: { RouterLink: true } },
    });
    const emitCreated = (seq: number, body: string) => {
      roomEventHandler()?.({
        eventType: 'chat.message.created',
        payload: {
          message: {
            ...base,
            id: `msg-${seq}`,
            seq,
            body,
            createdAt: `2026-11-27T10:${String(seq).padStart(2, '0')}:00Z`,
          },
        },
      });
    };
    try {
      await flushPromises();
      emitCreated(12, 'Later');
      emitCreated(11, 'Earlier');
      emitCreated(12, 'Later');
      await flushPromises();
      await nextTick();
      expect(wrapper.findAll('.uchat__msg-body').map((node) => node.text().trim())).toEqual([
        'Base',
        'Earlier',
        'Later',
      ]);
    } finally {
      wrapper.unmount();
    }
  });

  it('reloads the latest page from a historical message window', async () => {
    const aroundMessage = {
      id: 'msg-history',
      roomId: 'room-1',
      seq: 100,
      senderPersonId: 'person-2',
      senderName: 'Student One',
      body: 'Historical',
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
      createdAt: '2026-11-27T10:00:00Z',
      media: null,
      replyTo: null,
      isReadByPeer: false,
      reactions: [],
    };
    const latestMessage = { ...aroundMessage, id: 'msg-latest', seq: 2400, body: 'Latest' };
    vi.mocked(chatApi.listMessages)
      .mockResolvedValueOnce({
        items: [aroundMessage],
        hasMore: true,
        hasNewer: true,
        offset: 0,
      })
      .mockResolvedValueOnce({
        items: [latestMessage],
        hasMore: false,
        hasNewer: false,
        offset: 0,
      });
    const wrapper = mount(UniversalMessenger, {
      props: {
        organizationId: 'org-1',
        currentPersonId: 'person-1',
        initialRoomId: 'room-1',
        initialMessageId: 'msg-history',
      },
      global: { plugins: [i18n], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      await nextTick();
      expect(wrapper.find('.uchat__jump').exists()).toBe(true);
      await wrapper.get('.uchat__jump').trigger('click');
      await flushPromises();
      await nextTick();
      expect(chatApi.listMessages).toHaveBeenCalledTimes(2);
      const secondCall = vi.mocked(chatApi.listMessages).mock.calls[1];
      expect(secondCall?.[2]?.aroundMessageId).toBeUndefined();
      expect(wrapper.findAll('.uchat__msg-body').map((node) => node.text().trim())).toEqual([
        'Latest',
      ]);
      expect(wrapper.find('.uchat__jump').exists()).toBe(false);
    } finally {
      wrapper.unmount();
    }
  });

  it('preserves the visible anchor when older history is prepended', async () => {
    const first = {
      id: 'msg-1',
      roomId: 'room-1',
      seq: 10,
      senderPersonId: 'person-2',
      senderName: 'Student One',
      body: 'Hello teacher',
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
      createdAt: '2026-11-27T10:00:00Z',
      media: null,
      replyTo: null,
      isReadByPeer: false,
      reactions: [],
    };
    let finishOlder!: (value: {
      items: (typeof first)[];
      hasMore: boolean;
      hasNewer: boolean;
      offset: number;
    }) => void;
    vi.mocked(chatApi.listMessages).mockImplementation((_org, _room, params) => {
      if (params?.beforeSeq) {
        return new Promise((resolve) => {
          finishOlder = resolve;
        });
      }
      return Promise.resolve({ items: [first], hasMore: true, hasNewer: false, offset: 0 });
    });
    const wrapper = mount(UniversalMessenger, {
      props: { organizationId: 'org-1', currentPersonId: 'person-1', initialRoomId: 'room-1' },
      global: { plugins: [i18n], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      const timeline = wrapper.get('.uchat__messages').element as HTMLElement;
      const geometry = mockScrollGeometry(timeline, 1000, 400);
      geometry.setTop(0);
      await wrapper.get('.uchat__load-older').trigger('click');

      geometry.setHeight(1600);
      finishOlder({
        items: [{ ...first, id: 'msg-0', seq: 9, body: 'Earlier message' }],
        hasMore: false,
        hasNewer: false,
        offset: 0,
      });
      await flushPromises();
      await nextTick();

      expect(wrapper.get('[data-message-id="msg-0"]').text()).toContain('Earlier message');
      expect(timeline.scrollTop).toBe(600);
    } finally {
      wrapper.unmount();
    }
  });

  it('scrolls to the newest message after the reader sends a reply', async () => {
    const history = await chatApi.listMessages('org-1', 'room-1');
    vi.mocked(chatApi.listMessages).mockResolvedValue({
      ...history,
      hasMore: false,
      hasNewer: false,
    });
    vi.mocked(chatApi.sendMessage).mockResolvedValue({
      ...history.items[0]!,
      id: 'msg-sent',
      seq: 11,
      senderPersonId: 'person-1',
      senderName: 'Teacher One',
      body: 'Own message',
      isReadByPeer: true,
    });
    const wrapper = mount(UniversalMessenger, {
      props: { organizationId: 'org-1', currentPersonId: 'person-1', initialRoomId: 'room-1' },
      global: { plugins: [i18n], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      const timeline = wrapper.get('.uchat__messages').element as HTMLElement;
      const geometry = mockScrollGeometry(timeline, 2000, 500);
      geometry.setTop(0);
      await wrapper.get('.uchat__messages').trigger('scroll');

      const composer = wrapper.get('.uchat__composer textarea');
      await composer.setValue('Own message');
      await composer.trigger('keydown.enter');
      await flushPromises();
      await nextTick();

      expect(wrapper.text()).toContain('Own message');
      expect(timeline.scrollTop).toBe(geometry.bottom());
    } finally {
      wrapper.unmount();
    }
  });
});
