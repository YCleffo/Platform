import { computed, onBeforeUnmount, ref, watch, type Ref } from 'vue';
import { chatApi, type ChatMember } from './chatApi';
import { chatT } from './chatI18n';
import type { ChatRoomDetails } from './useChatSession';
import type { ChatContext } from './chatTypes';
import { useChatContacts } from './useChatContacts';

export function canManageMembersIn(room: ChatRoomDetails): boolean {
  return room.roomType !== 'direct' && ['owner', 'admin', 'moderator'].includes(room.myRole);
}

export function canManageMember(
  room: ChatRoomDetails,
  member: ChatMember,
  currentPersonId: string,
): boolean {
  return (
    canManageMembersIn(room) &&
    member.personId !== currentPersonId &&
    member.role !== 'owner' &&
    !(room.myRole === 'moderator' && member.role === 'admin')
  );
}

export function canTransferTo(room: ChatRoomDetails, member: ChatMember, currentPersonId: string) {
  return (
    canManageMembersIn(room) &&
    (room.myRole === 'owner' || !!room.ownershipRecoveryVersion) &&
    member.personId !== currentPersonId &&
    member.role !== 'owner'
  );
}

export function useChatRoomMembers(options: {
  organizationId: Readonly<Ref<string>>;
  currentPersonId: Readonly<Ref<string>>;
  activeRoomId: Readonly<Ref<string>>;
  roomDetails: Readonly<Ref<ChatRoomDetails | null>>;
  context: Readonly<Ref<ChatContext | undefined>>;
  refreshRoom: () => Promise<void>;
  loadRooms: () => Promise<void>;
  onLeave: () => void;
  onError: (message: string) => void;
}) {
  const { organizationId, currentPersonId, activeRoomId, roomDetails, context } = options;
  const isMembersOpen = ref(false);
  const busy = ref(false);
  let revision = 0;
  function reset() {
    ++revision;
    isMembersOpen.value = false;
    busy.value = false;
  }
  watch([organizationId, currentPersonId, activeRoomId, context], reset, { flush: 'sync' });
  onBeforeUnmount(reset);

  const { contacts, contactsError, contactsLoading, hasMoreContacts, contactQuery, loadContacts } =
    useChatContacts({
      enabled: () =>
        isMembersOpen.value && !!roomDetails.value && canManageMembersIn(roomDetails.value),
      organization: () => organizationId.value,
      context: () => context.value,
    });
  const more = computed(() => {
    if (contactsLoading.value) return { label: chatT('contactsLoading'), disabled: true };
    if (contactsError.value) return { label: chatT('retry'), description: contactsError.value };
    if (hasMoreContacts.value) return { label: chatT('loadMoreContacts') };
    return undefined;
  });
  async function update<T>(
    run: (org: string, room: string) => Promise<T>,
    action: 'member' | 'recovery' | 'leave' | ((result: T) => void),
  ) {
    const room = activeRoomId.value;
    if (!room || roomDetails.value?.id !== room || !organizationId.value || busy.value) return;
    if (action !== 'leave' && !canManageMembersIn(roomDetails.value)) return;
    const token = revision;
    busy.value = true;
    try {
      const result = await run(organizationId.value, room);
      if (revision !== token) return;
      if (typeof action === 'function') {
        action(result);
        return;
      }
      if (action === 'leave') {
        options.onLeave();
        await options.loadRooms();
        return;
      }
      await options.refreshRoom();
      if (revision === token) await options.loadRooms();
    } catch {
      if (revision === token && action === 'recovery') {
        options.onError(chatT('recoveryFailed'));
        await options.refreshRoom();
        return;
      }
      if (revision === token)
        options.onError(chatT(action === 'leave' ? 'roomUpdateFailed' : 'memberUpdateFailed'));
    } finally {
      if (revision === token) busy.value = false;
    }
  }
  function addRoomMember(personId: string) {
    if (!personId) return;
    return update((org, room) => chatApi.addMember(org, room, personId), 'member');
  }
  function removeRoomMember(personId: string) {
    const room = roomDetails.value;
    const member = room?.members.find((candidate) => candidate.personId === personId);
    if (!room || !member || !canManageMember(room, member, currentPersonId.value)) return;
    return update((org, room) => chatApi.removeMember(org, room, personId), 'member');
  }
  function changeMemberRole(member: ChatMember, role: 'member' | 'moderator' | 'readonly') {
    const room = roomDetails.value;
    if (
      room?.myRole !== 'owner' ||
      !canManageMember(room, member, currentPersonId.value) ||
      member.role === role
    )
      return;
    return update(
      (org, room) => chatApi.updateMember(org, room, member.personId, role),
      (updated) => {
        const current = roomDetails.value?.members.find(
          (item) => item.personId === member.personId,
        );
        if (current && current.personId === updated.personId) Object.assign(current, updated);
      },
    );
  }
  function leaveCurrentRoom() {
    if (roomDetails.value?.roomType === 'direct') return;
    return update((org, room) => chatApi.leaveRoom(org, room), 'leave');
  }
  function transferOwnership(personId: string, version?: string) {
    const room = roomDetails.value;
    const member = room?.members.find((candidate) => candidate.personId === personId);
    if (
      !room ||
      !member ||
      !canTransferTo(room, member, currentPersonId.value) ||
      (room.myRole === 'owner'
        ? version !== undefined
        : !version || room.ownershipRecoveryVersion !== version)
    )
      return;
    return update(
      (org, id) => chatApi.transferOwnership(org, id, personId, version),
      version ? 'recovery' : 'member',
    );
  }
  function deleteCurrentRoom() {
    const room = roomDetails.value;
    if (room?.myRole !== 'owner' || room.roomType === 'direct' || room.members.length !== 1) return;
    return update((org, id) => chatApi.deleteRoom(org, id), 'leave');
  }
  return {
    isMembersOpen,
    busy,
    contacts,
    contactQuery,
    more,
    loadContacts,
    addRoomMember,
    removeRoomMember,
    changeMemberRole,
    leaveCurrentRoom,
    transferOwnership,
    deleteCurrentRoom,
  };
}
