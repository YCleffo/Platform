import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { i18n } from '@/shared/i18n';
import ChatConversationList from './ChatConversationList.vue';
import ChatRoomHeader from './ChatRoomHeader.vue';
import ChatRoomMembersDialog from './ChatRoomMembersDialog.vue';
import { chatT } from './chatI18n';
import type { ChatRoomDetails } from './useChatSession';

const room: ChatRoomDetails = {
  id: 'room',
  roomType: 'group',
  title: 'Math',
  description: '',
  contextType: null,
  contextId: null,
  pinnedMessageId: 'pinned',
  pinnedMessage: { id: 'pinned', kind: 'image' },
  lastActivityAt: '2026-11-27T10:00:00Z',
  myRole: 'moderator',
  canWrite: true,
  mutedUntil: null,
  archivedAt: null,
  pinnedOrder: null,
  draftText: null,
  draftReplyToId: null,
  memberCount: 4,
  peerPersonId: null,
  peerName: null,
  peerPresence: null,
  lastMessageBody: null,
  lastMessageKind: null,
  lastMessageAt: null,
  lastMessageSenderId: null,
  unreadCount: 0,
  members: ['owner', 'admin', 'moderator', 'member'].map((role) => ({
    personId: role,
    name: role,
    role,
    canWrite: true,
    lastReadAt: null,
    joinedAt: '2026-11-27T10:00:00Z',
  })),
};
const global = { plugins: [i18n] };

function menuItem(id: string) {
  return document.querySelector<HTMLButtonElement>(`[data-menu-id="${id}"]`);
}

function confirmButton(label: string) {
  return Array.from(document.querySelectorAll<HTMLButtonElement>('[role="dialog"] button')).find(
    (button) => button.textContent?.trim() === label,
  );
}

describe('Chat navigation', () => {
  it('provides accessible icon actions even when the first request fails', async () => {
    const list = mount(ChatConversationList, {
      global,
      props: {
        rooms: [],
        activeRoomId: '',
        roomsLoading: false,
        roomsError: 'Offline',
        hasMoreRooms: false,
        loadingMoreRooms: false,
        tab: 'all',
        wsStatus: 'disconnected',
        formatTime: () => '',
        headingLevel: 1,
      },
    });
    try {
      expect(list.get('[role="alert"]').text()).toBe('Offline');
      await list.get(`button[aria-label="${chatT('retry')}"]`).trigger('click');
      expect(list.emitted('retry-rooms')).toHaveLength(1);
      const create = list.get(`button[aria-label="${chatT('newChat')}"]`);
      expect(create.text()).toBe('');
      await create.trigger('click');
      expect(list.emitted('new-chat')).toHaveLength(1);
      await list.setProps({ rooms: [room], roomsError: '', hasMoreRooms: true });
      await list.get(`button[aria-label="${chatT('loadMoreRooms')}"]`).trigger('click');
      expect(list.emitted('load-more-rooms')).toHaveLength(1);
    } finally {
      list.unmount();
    }
  });

  it('separates jumping to a pinned message, unpinning it and leaving a group', async () => {
    const header = mount(ChatRoomHeader, {
      attachTo: document.body,
      global,
      props: {
        room,
        headingLevel: 2,
        typingText: '',
        wsStatus: 'connected',
        showMobileSearch: false,
        canToggleSearch: false,
        pinnedMessage: room.pinnedMessage,
        membersBusy: false,
      },
    });
    try {
      const pinned = header.get('.uchat__pin-bar button');
      expect(pinned.text()).toContain(chatT('kindImage'));
      await pinned.trigger('click');
      expect(header.emitted('jump')).toEqual([['room', 'pinned']]);
      await header.get('.uchat__header').trigger('contextmenu');
      await flushPromises();
      expect(menuItem('pin-room')?.textContent).toContain(chatT('pinRoom'));
      menuItem('unpin-message')!.click();
      await flushPromises();
      expect(header.emitted('unpin')).toHaveLength(1);
      expect(header.emitted('toggle-pin')).toBeUndefined();
      const menu = header.get('[data-context-trigger]');
      await menu.trigger('click');
      await flushPromises();
      menuItem('leave')!.click();
      await flushPromises();
      expect(header.emitted('leave')).toBeUndefined();
      expect(document.body.textContent).toContain(chatT('confirmLeave'));
      confirmButton(chatT('leaveRoom'))!.click();
      await flushPromises();
      expect(header.emitted('leave')).toHaveLength(1);
      await header.setProps({ room: { ...room, roomType: 'direct' }, pinnedMessage: null });
      await menu.trigger('click');
      await flushPromises();
      expect(menuItem('members')).not.toBeNull();
      expect(menuItem('leave')).toBeNull();
      expect(menuItem('unpin-message')).toBeNull();
    } finally {
      header.unmount();
    }
  });

  it('restricts moderation by hierarchy and rechecks access while confirming removal', async () => {
    const dialog = mount(ChatRoomMembersDialog, {
      attachTo: document.body,
      global,
      props: { modelValue: true, roomDetails: room, currentPersonId: 'moderator', contacts: [] },
    });
    try {
      await flushPromises();
      const triggers = document.querySelectorAll<HTMLButtonElement>(
        '.uchat__member-row [data-context-trigger]',
      );
      expect(triggers).toHaveLength(1);
      expect(triggers[0]?.dataset.contextKey).toBe('member');
      triggers[0]!.click();
      await flushPromises();
      expect(menuItem('readonly')).toBeNull();
      menuItem('remove')!.click();
      await flushPromises();
      expect(dialog.emitted('remove')).toBeUndefined();
      expect(confirmButton(chatT('removeMember'))).toBeDefined();
      await dialog.setProps({
        roomDetails: {
          ...room,
          members: room.members.map((member) =>
            member.personId === 'member' ? { ...member, role: 'admin' } : member,
          ),
        },
      });
      await flushPromises();
      expect(confirmButton(chatT('removeMember'))).toBeUndefined();
      await dialog.setProps({ roomDetails: room });
      await flushPromises();
      expect(confirmButton(chatT('removeMember'))).toBeUndefined();
      document
        .querySelector<HTMLButtonElement>('.uchat__member-row [data-context-trigger]')!
        .click();
      await flushPromises();
      menuItem('remove')!.click();
      await flushPromises();
      expect(confirmButton(chatT('removeMember'))).toBeDefined();
      await dialog.setProps({ roomDetails: { ...room, myRole: 'member' } });
      await flushPromises();
      expect(document.querySelector('.uchat__member-row [data-context-trigger]')).toBeNull();
      expect(confirmButton(chatT('removeMember'))).toBeUndefined();
      expect(dialog.emitted('remove')).toBeUndefined();
    } finally {
      dialog.unmount();
    }
  });
});
