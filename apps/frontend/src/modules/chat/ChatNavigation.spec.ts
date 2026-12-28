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
async function flush() {
  await flushPromises();
  await new Promise((resolve) => setTimeout(resolve, 20));
}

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
        canCreate: true,
        searching: false,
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
      await list.setProps({ roomsError: '', searching: true });
      expect(list.text()).toContain(chatT('noRoomResults'));
      expect(list.text()).not.toContain(chatT('emptyRooms'));
      await list.setProps({ searching: false });
      expect(list.text()).toContain(chatT('emptyRooms'));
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
      await flush();
      expect(menuItem('pin-room')?.textContent).toContain(chatT('pinRoom'));
      menuItem('unpin-message')!.click();
      await flush();
      expect(header.emitted('unpin')).toHaveLength(1);
      expect(header.emitted('toggle-pin')).toBeUndefined();
      const menu = header.get('[data-context-trigger]');
      await menu.trigger('click');
      await flush();
      menuItem('leave')!.click();
      await flush();
      expect(header.emitted('leave')).toBeUndefined();
      expect(document.body.textContent).toContain(chatT('confirmLeave'));
      confirmButton(chatT('leaveRoom'))!.click();
      await flush();
      expect(header.emitted('leave')).toHaveLength(1);
      await header.setProps({ room: { ...room, roomType: 'direct' }, pinnedMessage: null });
      await menu.trigger('click');
      await flush();
      expect(menuItem('members')).not.toBeNull();
      expect(menuItem('leave')).toBeNull();
      expect(menuItem('unpin-message')).toBeNull();
    } finally {
      header.unmount();
    }
  });

  it('requires a last owner to choose a successor or confirm deleting an empty room', async () => {
    const owned = { ...room, myRole: 'owner' };
    const header = mount(ChatRoomHeader, {
      attachTo: document.body,
      global,
      props: {
        room: owned,
        headingLevel: 2,
        typingText: '',
        wsStatus: 'connected',
        showMobileSearch: false,
        canToggleSearch: false,
        pinnedMessage: null,
        membersBusy: false,
      },
    });
    try {
      const menu = header.get('[data-context-trigger]');
      await menu.trigger('click');
      await flush();
      expect(menuItem('leave')).toBeNull();
      expect(menuItem('delete-room')).toBeNull();
      menuItem('transfer')!.click();
      await flush();
      expect(header.emitted('open-members')).toHaveLength(1);
      await header.setProps({ room: { ...owned, memberCount: 1 } });
      await menu.trigger('click');
      await flush();
      menuItem('delete-room')!.click();
      await flush();
      expect(header.emitted('delete-room')).toBeUndefined();
      confirmButton(chatT('deleteRoom'))!.click();
      await flush();
      expect(header.emitted('delete-room')).toHaveLength(1);
    } finally {
      header.unmount();
    }
  });

  it('rechecks ownership while confirming an explicit transfer to a member', async () => {
    const owned = { ...room, myRole: 'owner' };
    const dialog = mount(ChatRoomMembersDialog, {
      attachTo: document.body,
      global,
      props: { modelValue: true, roomDetails: owned, currentPersonId: 'owner', contacts: [] },
    });
    const choose = async () => {
      await flush();
      document
        .querySelector<HTMLButtonElement>('[data-member-id="member"] [data-context-trigger]')!
        .click();
      await flush();
      menuItem('transfer')!.click();
      await flush();
    };
    try {
      await choose();
      expect(dialog.emitted('transfer')).toBeUndefined();
      await dialog.setProps({ roomDetails: room });
      await flush();
      expect(confirmButton(chatT('transferOwner'))).toBeUndefined();
      await dialog.setProps({ roomDetails: owned });
      await choose();
      confirmButton(chatT('transferOwner'))!.click();
      await flush();
      expect(dialog.emitted('transfer')).toEqual([['member']]);
    } finally {
      dialog.unmount();
    }
  });

  it.each(['admin', 'moderator'])(
    'binds %s recovery to the confirmed ownership version',
    async (role) => {
      const member = role === 'admin' ? 'member' : 'admin';
      const delegated = {
        ...room,
        myRole: role,
        ownershipRecoveryVersion: 'a'.repeat(64),
        members: room.members.filter((item) => item.role !== 'owner'),
      };
      const dialog = mount(ChatRoomMembersDialog, {
        attachTo: document.body,
        global,
        props: { modelValue: true, roomDetails: delegated, currentPersonId: role, contacts: [] },
      });
      const choose = async () => {
        await flush();
        expect(
          document.querySelector('[data-member-id="' + role + '"] [data-context-trigger]'),
        ).toBeNull();
        document
          .querySelector<HTMLButtonElement>(
            '[data-member-id="' + member + '"] [data-context-trigger]',
          )!
          .click();
        await flush();
        if (role === 'moderator') expect(menuItem('remove')).toBeNull();
        menuItem('transfer')!.click();
        await flush();
      };
      try {
        await choose();
        expect(document.body.textContent).toContain(chatT('recoveryEffect'));
        expect(document.body.textContent).not.toContain(chatT('transferEffect'));
        expect(dialog.emitted('transfer')).toBeUndefined();
        const changed = { ...delegated, ownershipRecoveryVersion: 'b'.repeat(64) };
        await dialog.setProps({ roomDetails: changed });
        await flush();
        expect(confirmButton(chatT('transferOwner'))).toBeUndefined();
        await choose();
        confirmButton(chatT('transferOwner'))!.click();
        await flush();
        expect(dialog.emitted('transfer')).toEqual([[member, changed.ownershipRecoveryVersion]]);
      } finally {
        dialog.unmount();
      }
    },
  );

  it('restricts moderation by hierarchy and rechecks access while confirming removal', async () => {
    const dialog = mount(ChatRoomMembersDialog, {
      attachTo: document.body,
      global,
      props: { modelValue: true, roomDetails: room, currentPersonId: 'moderator', contacts: [] },
    });
    try {
      await flush();
      const triggers = document.querySelectorAll<HTMLButtonElement>(
        '.uchat__member-row [data-context-trigger]',
      );
      expect(triggers).toHaveLength(1);
      expect(triggers[0]?.dataset.contextKey).toBe('member');
      triggers[0]!.click();
      await flush();
      expect(menuItem('readonly')).toBeNull();
      menuItem('remove')!.click();
      await flush();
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
      await flush();
      expect(confirmButton(chatT('removeMember'))).toBeUndefined();
      await dialog.setProps({ roomDetails: room });
      await flush();
      expect(confirmButton(chatT('removeMember'))).toBeUndefined();
      document
        .querySelector<HTMLButtonElement>('.uchat__member-row [data-context-trigger]')!
        .click();
      await flush();
      menuItem('remove')!.click();
      await flush();
      expect(confirmButton(chatT('removeMember'))).toBeDefined();
      await dialog.setProps({ roomDetails: { ...room, myRole: 'member' } });
      await flush();
      expect(document.querySelector('.uchat__member-row [data-context-trigger]')).toBeNull();
      expect(confirmButton(chatT('removeMember'))).toBeUndefined();
      expect(dialog.emitted('remove')).toBeUndefined();
    } finally {
      dialog.unmount();
    }
  });
});
