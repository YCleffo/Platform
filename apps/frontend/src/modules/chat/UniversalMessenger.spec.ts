import { mockContentWidth } from '@/test/contentWidth';
import { i18n } from '@/shared/i18n';
import { createPinia } from 'pinia';
import { flushPromises, mount } from '@vue/test-utils';
import { h, nextTick } from 'vue';
import { provideHeaderSearch } from '@/shared/navigation/headerSearch';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import UniversalMessenger from './UniversalMessenger.vue';
import ChatRoomMembersDialog from './ChatRoomMembersDialog.vue';
import { chatApi } from './chatApi';
import { chatContactLabel, chatT } from './chatI18n';
import { mediaApi } from '@/shared/api/mediaApi';
import { mediaController } from '@/shared/media/mediaController';
import { CONTEXT_MENU_LONG_PRESS_MS } from '@/shared/ui/menus/types';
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
    transferOwnership: vi.fn(),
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
      mockContentWidth('.uchat', mobile ? 520 : 1024);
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
        global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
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

  it('labels unnamed contacts and message authors without exposing their identifiers', async () => {
    const history = await chatApi.listMessages('org-1', 'room-1');
    const unnamed = { ...history.items[0]!, senderName: '' };
    vi.mocked(chatApi.listMessages).mockResolvedValue({ ...history, items: [unnamed] });
    const wrapper = mount(UniversalMessenger, {
      attachTo: document.body,
      props: { organizationId: 'org-1', currentPersonId: 'person-1', initialRoomId: 'room-1' },
      global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      const missing = i18n.global.t('common.nameMissing');
      expect(wrapper.get('.uchat__msg-sender').text()).toBe(missing);
      expect(chatContactLabel({ name: '', role: 'member' })).toBe(
        `${missing} (${chatT('roleMember')})`,
      );
      expect(wrapper.text()).not.toContain(unnamed.senderPersonId);
    } finally {
      wrapper.unmount();
    }
  });

  it('submits only the active delegation and handles a stale ownership confirmation', async () => {
    const room = await chatApi.getRoom('org-1', 'room-1');
    const version = 'a'.repeat(64);
    vi.mocked(chatApi.getRoom).mockResolvedValue({
      ...room,
      myRole: 'moderator',
      ownershipRecoveryVersion: version,
      members: room.members.map((member) =>
        member.personId === 'person-1' ? { ...member, role: 'moderator' } : member,
      ),
    });
    vi.mocked(chatApi.transferOwnership).mockRejectedValueOnce(new Error('room_ownership_changed'));
    const wrapper = mount(UniversalMessenger, {
      props: { organizationId: 'org-1', currentPersonId: 'person-1', initialRoomId: 'room-1' },
      global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      const members = wrapper.getComponent(ChatRoomMembersDialog);
      members.vm.$emit('transfer', 'person-1', version);
      members.vm.$emit('transfer', 'person-2');
      members.vm.$emit('transfer', 'person-2', 'b'.repeat(64));
      expect(chatApi.transferOwnership).not.toHaveBeenCalled();
      vi.mocked(chatApi.getRoom).mockResolvedValueOnce(room);
      members.vm.$emit('transfer', 'person-2', version);
      members.vm.$emit('transfer', 'person-2', version);
      await flushPromises();
      expect(chatApi.transferOwnership).toHaveBeenCalledExactlyOnceWith(
        'org-1',
        'room-1',
        'person-2',
        version,
      );
      expect(members.props('roomDetails').ownershipRecoveryVersion).toBeUndefined();
    } finally {
      wrapper.unmount();
    }
  });

  it('loads rooms, opens a room, supports pagination and member management', async () => {
    const wrapper = mount(UniversalMessenger, {
      attachTo: document.body,
      props: {
        organizationId: 'org-1',
        currentPersonId: 'person-1',
        initialRoomId: 'room-1',
      },
      global: {
        plugins: [i18n, createPinia()],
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
    expect(chatApi.listContacts).not.toHaveBeenCalled();
    vi.mocked(chatApi.listContacts).mockResolvedValueOnce({
      items: [{ id: 'c-4', personId: 'person-4', name: 'Student Three', role: 'student' }],
      hasMore: true,
      offset: 0,
    });
    const menu = wrapper.get<HTMLButtonElement>('.uchat__header [data-context-trigger]');
    expect(menu.attributes('aria-label')).toBe(chatT('roomActions'));
    menu.element.focus();
    await menu.trigger('keydown', { key: 'ArrowDown' });
    await flushPromises();
    const membersBtn = document.querySelector<HTMLButtonElement>('[data-menu-id="members"]');
    expect(document.activeElement).toBe(membersBtn);
    expect(membersBtn?.textContent).toContain(chatT('membersTitle'));
    membersBtn!.click();
    await flushPromises();

    expect(document.body.textContent).toContain(`Teacher One · ${chatT('roleOwner')}`);
    expect(document.body.textContent).toContain(`Student One · ${chatT('roleMember')}`);
    const members = wrapper.getComponent(ChatRoomMembersDialog);
    expect(members.props('more')?.label).toBe(chatT('loadMoreContacts'));
    members.vm.$emit('more');
    members.vm.$emit('more');
    await flushPromises();
    expect(chatApi.listContacts).toHaveBeenCalledTimes(2);
    expect(chatApi.listContacts).toHaveBeenLastCalledWith(
      'org-1',
      undefined,
      undefined,
      expect.objectContaining({ offset: 1, limit: 100 }),
    );
    expect(members.props('contacts').map((candidate) => candidate.personId)).toEqual([
      'person-4',
      'person-3',
    ]);
    expect(members.props('more')).toBeUndefined();
    const student = members.props('roomDetails').members[1]!;
    vi.mocked(chatApi.updateMember).mockResolvedValueOnce({
      personId: student.personId,
      role: 'readonly',
      canWrite: false,
    });
    const memberActions = document.querySelectorAll<HTMLButtonElement>(
      '.uchat__member-row [data-context-trigger]',
    );
    expect(memberActions).toHaveLength(1);
    expect(memberActions[0]?.getAttribute('aria-label')).toContain(student.name);
    memberActions[0]!.click();
    await flushPromises();
    expect(document.querySelector('[data-menu-id="member"]')?.getAttribute('aria-checked')).toBe(
      'true',
    );
    document.querySelector<HTMLButtonElement>('[data-menu-id="readonly"]')!.click();
    members.vm.$emit('update-role', student, 'moderator');
    await flushPromises();
    expect(chatApi.updateMember).toHaveBeenCalledExactlyOnceWith(
      'org-1',
      'room-1',
      student.personId,
      'readonly',
    );
    expect(student.role).toBe('readonly');
    expect(student.canWrite).toBe(false);
    expect(chatApi.getRoom).toHaveBeenCalledTimes(1);
    wrapper.unmount();
  });

  function setupMobileSearch() {
    mockContentWidth('.uchat', 390);
    vi.stubGlobal('matchMedia', (media: string) => ({
      media,
      matches: true,
      addEventListener() {},
      removeEventListener() {},
    }));
    vi.mocked(chatApi.searchMessages).mockResolvedValue({
      items: [
        {
          id: 'msg-1',
          roomId: 'room-1',
          roomTitle: 'Math Group',
          senderName: 'Teacher One',
          body: 'Message from shared search',
          createdAt: '2026-11-27T10:00:00Z',
        },
      ],
      hasMore: false,
      offset: 0,
    });
  }

  it('keeps the room, draft, caret and scroll nodes when the host is resized', async () => {
    const resize = mockContentWidth('.uchat', 980);
    const wrapper = mount(UniversalMessenger, {
      attachTo: document.body,
      props: { organizationId: 'org-1', currentPersonId: 'person-1', initialRoomId: 'room-1' },
      global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      const field = wrapper.get<HTMLTextAreaElement>('#uchat-composer');
      const timeline = wrapper.get('.uchat__messages').element;
      await field.setValue('Draft during rotation');
      field.element.focus();
      field.element.setSelectionRange(4, 8);
      for (const width of [520, 840, 500]) {
        await resize(width);
        await flushPromises();
        expect(wrapper.classes().includes('uchat--compact')).toBe(width < 700);
        expect(wrapper.get('.uchat__messages').element).toBe(timeline);
        expect(document.activeElement).toBe(field.element);
        expect(field.element.value).toBe('Draft during rotation');
        expect([field.element.selectionStart, field.element.selectionEnd]).toEqual([4, 8]);
      }
      expect(chatApi.getRoom).toHaveBeenCalledTimes(1);
    } finally {
      wrapper.unmount();
    }
  });

  it('closes the shared mobile search panel when a hit is in the current room', async () => {
    setupMobileSearch();
    let panel!: ReturnType<typeof provideHeaderSearch>;
    const wrapper = mount(
      {
        setup() {
          panel = provideHeaderSearch(
            { name: 'chat', path: '/chat/room-1' },
            () => true,
            () => true,
          );
          return () =>
            h('div', [
              h('header', [
                h('button', { 'data-header-search-trigger': '' }, chatT('search')),
                h('div', { ref: panel.target }),
              ]),
              h(UniversalMessenger, {
                organizationId: 'org-1',
                currentPersonId: 'person-1',
                initialRoomId: 'room-1',
              }),
            ]);
        },
      },
      {
        attachTo: document.body,
        global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
      },
    );
    try {
      await flushPromises();
      const trigger = wrapper.get<HTMLButtonElement>('[data-header-search-trigger]').element;
      wrapper.getComponent(AppSearchField).vm.focus();
      await nextTick();
      const field = wrapper.get<HTMLInputElement>('#uchat-search');
      expect(panel.opened.value).toBe(true);
      await field.setValue('message');
      await vi.waitFor(() =>
        expect(wrapper.get('.uchat__main').text()).toContain('Message from shared search'),
      );
      await wrapper.get('.uchat__main .chat-message-search-results button').trigger('click');
      await flushPromises();
      expect(panel.opened.value).toBe(false);
      expect(field.element.value).toBe('');
      expect(document.activeElement).toBe(trigger);
      expect(wrapper.get('.uchat__msg--highlighted').text()).toContain('Hello teacher');
    } finally {
      wrapper.unmount();
    }
  });

  it('moves the one search field and message results between mobile chats and an open room', async () => {
    const resetPlayer = vi.spyOn(mediaController, 'reset');
    setupMobileSearch();
    const wrapper = mount(UniversalMessenger, {
      attachTo: document.body,
      props: { organizationId: 'org-1', currentPersonId: 'person-1', initialRoomId: 'room-1' },
      global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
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
      expect(resetPlayer).not.toHaveBeenCalled();
      await wrapper.setProps({ organizationId: 'other-org', initialRoomId: '' });
      expect(resetPlayer).toHaveBeenCalledOnce();
    } finally {
      wrapper.unmount();
      resetPlayer.mockRestore();
    }
  });

  it('opens the message actions from the keyboard and replies to the focused message', async () => {
    const wrapper = mount(UniversalMessenger, {
      attachTo: document.body,
      props: { organizationId: 'org-1', currentPersonId: 'person-1', initialRoomId: 'room-1' },
      global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
    });

    try {
      await flushPromises();
      const trigger = wrapper.get<HTMLButtonElement>(
        '[data-message-id="msg-1"] [data-context-trigger]',
      );
      trigger.element.focus();
      await trigger.trigger('keydown', { key: 'ArrowDown' });
      await flushPromises();
      expect(trigger.attributes('aria-expanded')).toBe('true');
      const reply = document.querySelector<HTMLButtonElement>('[data-menu-id="reply"]');
      expect(reply).not.toBeNull();
      expect(document.activeElement).toBe(reply);
      expect(document.querySelector('[data-menu-id="edit"]')).toBeNull();
      expect(document.querySelector('[data-menu-id="delete-all"]')).toBeNull();
      reply!.dispatchEvent(
        new KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, bubbles: true }),
      );
      const heart = document.querySelector<HTMLButtonElement>('[data-menu-action="react-heart"]');
      expect(heart).not.toBeNull();
      expect(document.activeElement).toBe(heart);
      heart!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab', bubbles: true }));
      expect(document.activeElement).toBe(reply);
      reply!.click();
      await flushPromises();
      expect(wrapper.get('.uchat__composer .uchat__pin-bar').text()).toContain('Hello teacher');
      expect(trigger.attributes('aria-expanded')).toBe('false');
    } finally {
      wrapper.unmount();
    }
  });

  it('reacts by long press and edits by the same menu in an embedded mobile room', async () => {
    vi.stubGlobal('matchMedia', (media: string) => ({
      media,
      matches: true,
      addEventListener() {},
      removeEventListener() {},
    }));
    const history = await chatApi.listMessages('org-1', 'room-1');
    const own = { ...history.items[0]!, senderPersonId: 'person-1', senderName: 'Teacher One' };
    vi.mocked(chatApi.listMessages).mockResolvedValue({ ...history, items: [own] });
    vi.mocked(chatApi.toggleReaction).mockResolvedValue({
      reacted: true,
      reactions: [{ emoji: '❤️', count: 1, reacted: true }],
    });
    vi.mocked(chatApi.editMessage).mockResolvedValue({ ...own, body: 'Updated text' });
    const wrapper = mount(UniversalMessenger, {
      attachTo: document.body,
      props: {
        organizationId: 'org-1',
        currentPersonId: 'person-1',
        initialRoomId: 'room-1',
        headingLevel: 2,
      },
      global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      const message = wrapper.get('[data-message-id="msg-1"]');
      const trigger = message.get('[data-context-trigger]');
      expect(trigger.attributes('aria-haspopup')).toBe('dialog');
      vi.useFakeTimers();
      message
        .get('.uchat__msg-body')
        .element.dispatchEvent(
          new PointerEvent('pointerdown', { bubbles: true, pointerType: 'touch', pointerId: 1 }),
        );
      // The click must follow the instant when Vue attached the new menu's listeners.
      await vi.advanceTimersByTimeAsync(CONTEXT_MENU_LONG_PRESS_MS + 1);
      await nextTick();
      const action = document.querySelector<HTMLButtonElement>(
        '[role="dialog"] [data-menu-action="react-heart"]',
      );
      expect(action?.getAttribute('aria-label')).toBe(chatT('reactionHeart'));
      action!.click();
      await vi.advanceTimersByTimeAsync(0);
      expect(chatApi.toggleReaction).toHaveBeenCalledWith('org-1', 'room-1', 'msg-1', '❤️');

      await trigger.trigger('click');
      await vi.advanceTimersByTimeAsync(1);
      const edit = document.querySelector<HTMLButtonElement>(
        '[role="dialog"] [data-menu-id="edit"]',
      );
      expect(edit).not.toBeNull();
      edit!.click();
      await vi.advanceTimersByTimeAsync(1);
      const composer = wrapper.get<HTMLTextAreaElement>('.uchat__composer textarea');
      expect(composer.element.value).toBe(own.body);
      await composer.setValue('Updated text');
      await wrapper.get(`button[aria-label="${chatT('saveEdit')}"]`).trigger('click');
      await vi.advanceTimersByTimeAsync(0);
      expect(chatApi.editMessage).toHaveBeenCalledWith('org-1', 'room-1', 'msg-1', 'Updated text');
      expect(message.get('.uchat__msg-body').text()).toBe('Updated text');
      expect(chatApi.sendMessage).not.toHaveBeenCalled();
    } finally {
      vi.useRealTimers();
      wrapper.unmount();
    }
  });

  it('keeps preview on the attachment name and routes downloads through the message menu', async () => {
    const room = await chatApi.getRoom('org-1', 'room-1');
    const history = await chatApi.listMessages('org-1', 'room-1');
    vi.mocked(chatApi.getRoom).mockResolvedValue({ ...room, myRole: 'readonly', canWrite: false });
    vi.mocked(chatApi.listMessages).mockResolvedValue({
      ...history,
      items: [
        {
          ...history.items[0]!,
          kind: 'file',
          mediaAssetId: 'asset-1',
          media: {
            id: 'asset-1',
            name: 'report.pdf',
            mime: 'application/pdf',
            size: 120,
            duration: null,
            status: 'READY',
            kind: 'file',
          },
        },
      ],
    });
    const playback = vi.spyOn(mediaApi, 'getPlaybackUrl').mockResolvedValue({
      url: '/api/media/stream/asset-1',
      mime: 'application/pdf',
      durationSeconds: null,
      expiresAt: new Date(Date.now() + 300_000).toISOString(),
    });
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
    const wrapper = mount(UniversalMessenger, {
      attachTo: document.body,
      props: { organizationId: 'org-1', currentPersonId: 'person-1', initialRoomId: 'room-1' },
      global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      const message = wrapper.get('[data-message-id="msg-1"]');
      const name = message.get('button[data-context-long-press]');
      expect(name.text()).toContain('report.pdf');
      expect(message.findAll('button')).toHaveLength(2);
      await name.trigger('contextmenu');
      await flushPromises();
      expect(document.querySelector('[data-menu-id="reply"]')).toBeNull();
      expect(document.querySelector('[data-menu-id="edit"]')).toBeNull();
      expect(document.querySelector('[data-menu-id="delete-all"]')).toBeNull();
      document.querySelector<HTMLButtonElement>('[data-menu-id="download"]')!.click();
      await flushPromises();
      expect(playback).toHaveBeenCalledWith(
        'org-1',
        'asset-1',
        undefined,
        expect.any(AbortSignal),
        true,
      );
      expect(click).toHaveBeenCalledOnce();
      expect(click.mock.contexts[0]).toMatchObject({
        download: 'report.pdf',
        search: '?download=1',
      });
    } finally {
      wrapper.unmount();
      playback.mockRestore();
      click.mockRestore();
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
    vi.mocked(chatApi.toggleReaction).mockResolvedValue({
      reacted: true,
      reactions: [{ emoji: '👍', count: 1, reacted: true }],
    });
    const wrapper = mount(UniversalMessenger, {
      attachTo: document.body,
      props: { organizationId: 'org-1', currentPersonId: 'person-1', initialRoomId: 'room-1' },
      global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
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
      expect(sent.findAll('button')).toHaveLength(1);
      await sent.get('[data-context-trigger]').trigger('click');
      await flushPromises();
      const like = document.querySelector<HTMLButtonElement>('[data-menu-action="react-like"]')!;
      expect(like.querySelector('use')?.getAttribute('href')).toMatch(/#like$/);
      expect(
        document.querySelector('[data-menu-action="react-heart"] use')?.getAttribute('href'),
      ).toMatch(/#heart$/);
      expect(like.getAttribute('aria-pressed')).toBe('false');
      expect(document.querySelector('[data-menu-id="edit"]')).not.toBeNull();
      expect(document.querySelector('[data-menu-id="delete-all"]')).not.toBeNull();
      like.click();
      await flushPromises();
      expect(chatApi.toggleReaction).toHaveBeenCalledWith('org-1', 'room-1', 'msg-2', '👍');
      expect(sent.get('.uchat__reactions [aria-pressed="true"]').text()).toBe('1');
      await sent.get('.uchat__msg-body').trigger('contextmenu');
      await flushPromises();
      expect(
        document.querySelector('[data-menu-action="react-like"]')?.getAttribute('aria-pressed'),
      ).toBe('true');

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
      global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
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
      global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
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
      global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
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
      expect(jump.attributes('aria-label')).toBeTruthy();
      expect(jump.text()).toMatch(/^\d*$/);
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
      global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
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
      global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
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
      global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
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
      global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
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
      global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
    });
    try {
      await flushPromises();
      const timeline = wrapper.get('.uchat__messages').element as HTMLElement;
      const geometry = mockScrollGeometry(timeline, 1000, 400);
      geometry.setTop(0);
      const previous = wrapper.get('.uchat__load-older');
      expect(previous.attributes('aria-label')).toBeTruthy();
      expect(previous.text()).toBe('');
      await previous.trigger('click');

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
      global: { plugins: [i18n, createPinia()], stubs: { RouterLink: true } },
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
