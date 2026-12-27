<script setup lang="ts">
import { personLabel } from '@/shared/formatting/person';
import { computed, ref, watch } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import { Eye, ShieldCheck, ShieldStar, UserId, UserMinus } from '@/shared/ui/icons';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import AppContextMenuTrigger from '@/shared/ui/menus/AppContextMenuTrigger.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import { visiblePresence } from '@/shared/realtime/presence';
import type { ChatContact, ChatMember } from './chatApi';
import { chatContactLabel, chatRoleLabel, chatT } from './chatI18n';
import type { ChatRoomDetails } from './useChatSession';
import { canManageMember, canManageMembersIn } from './useChatRoomMembers';

const open = defineModel<boolean>({ required: true });

const props = defineProps<{
  roomDetails: ChatRoomDetails;
  currentPersonId: string;
  contacts: ChatContact[];
  busy?: boolean;
  more?: { label: string; description?: string; disabled?: boolean };
}>();

const emit = defineEmits<{
  add: [personId: string];
  remove: [personId: string];
  'update-role': [member: ChatMember, role: 'member' | 'moderator' | 'readonly'];
  search: [query: string];
  more: [];
}>();

const selectedAddPersonId = ref('');
const pendingRemoval = ref('');
const canManageMembers = computed(() => canManageMembersIn(props.roomDetails));

const availableToAdd = computed(() => {
  const existing = new Set(props.roomDetails.members.map((member) => member.personId));
  const room = props.roomDetails;
  return props.contacts.filter(
    (contact) =>
      !existing.has(contact.personId) &&
      (room.contextType === 'student'
        ? contact.contextType === 'student' && contact.contextId === room.contextId
        : contact.contextType !== 'student'),
  );
});

const addMemberOptions = computed(() => [
  { value: '', label: chatT('addMember') },
  ...availableToAdd.value.map((candidate) => ({
    value: candidate.personId,
    label: chatContactLabel(candidate),
  })),
]);

function addMember(): void {
  if (!selectedAddPersonId.value || props.busy || !canManageMembers.value) return;
  if (props.roomDetails.members.some((member) => member.personId === selectedAddPersonId.value))
    return;
  emit('add', selectedAddPersonId.value);
  selectedAddPersonId.value = '';
}

function editableMember(id?: string) {
  if (!id) return;
  return props.roomDetails.members.find(
    (member) =>
      member.personId === id && canManageMember(props.roomDetails, member, props.currentPersonId),
  );
}

function memberAt(target: HTMLElement | null) {
  return editableMember(target?.closest<HTMLElement>('[data-member-id]')?.dataset.memberId);
}

const roleIcons = { admin: ShieldStar, member: UserId, moderator: ShieldCheck, readonly: Eye };

function memberActions(target: HTMLElement): ContextMenuItem[] {
  const member = memberAt(target);
  if (!member || props.busy) return [];
  const items: ContextMenuItem[] = [];
  if (props.roomDetails.myRole === 'owner') {
    items.push({ id: 'roles', kind: 'group', label: chatT('memberRole') });
    for (const [id, icon] of Object.entries(roleIcons)) {
      if (id === 'admin' && member.role !== id) continue;
      items.push({
        id,
        icon,
        label: chatRoleLabel(id),
        checked: member.role === id,
        checkType: 'radio',
        disabled: member.role === id,
      });
    }
    items.push({ id: 'divider', kind: 'separator', label: '' });
  }
  items.push({ id: 'remove', label: chatT('removeMember'), icon: UserMinus, danger: true });
  return items;
}

function chooseMemberAction({ id }: MenuItem, target: HTMLElement | null): void {
  const member = memberAt(target);
  if (!member || props.busy) return;
  if (id === 'remove') pendingRemoval.value = member.personId;
  else if (
    props.roomDetails.myRole === 'owner' &&
    member.role !== id &&
    (id === 'member' || id === 'moderator' || id === 'readonly')
  )
    emit('update-role', member, id);
}

const removalTarget = computed(() => editableMember(pendingRemoval.value));
watch(removalTarget, (member) => {
  if (!member) pendingRemoval.value = '';
});

function removeMember() {
  if (removalTarget.value && !props.busy) emit('remove', removalTarget.value.personId);
  pendingRemoval.value = '';
}

watch([open, canManageMembers, () => props.roomDetails.id], () => {
  selectedAddPersonId.value = '';
  pendingRemoval.value = '';
});
</script>

<template>
  <AppDialog
    v-model="open"
    :title="`${chatT('membersTitle')} (${roomDetails.members.length})`"
    size="m"
  >
    <div
      v-if="canManageMembers"
      class="uchat__member-add"
    >
      <AppDropdown
        id="chat-add-member"
        v-model="selectedAddPersonId"
        :label="chatT('addMember')"
        :options="addMemberOptions"
        :more="more"
        :disabled="busy"
        searchable="remote"
        @search="emit('search', $event)"
        @more="emit('more')"
        size="s"
      />
      <AppButton
        icon="user-plus"
        :label="chatT('addMember')"
        size="s"
        variant="primary"
        :disabled="busy || !selectedAddPersonId"
        @click="addMember"
      />
    </div>

    <AppContextMenu
      v-slot="{ triggerAttrs }"
      :key="roomDetails.id"
      :label="chatT('moreActions')"
      :items-for="memberActions"
      :disabled="busy || !canManageMembers"
      @select="chooseMemberAction"
    >
      <ul class="uchat__member-list">
        <li
          v-for="member in roomDetails.members"
          :key="member.personId"
          :data-member-id="member.personId"
          class="uchat__member-row"
        >
          <span>
            <span
              v-if="visiblePresence(member.presence)"
              class="uchat__dot"
              :class="{ 'uchat__dot--online': visiblePresence(member.presence) === 'online' }"
            />
            {{ personLabel(member.name) }} · {{ chatRoleLabel(member.role) }}
          </span>
          <AppContextMenuTrigger
            v-if="canManageMember(roomDetails, member, currentPersonId)"
            v-bind="triggerAttrs(member.personId)"
            :label="`${chatT('moreActions')} · ${personLabel(member.name)}`"
            :disabled="busy"
            size="s"
          />
        </li>
      </ul>
    </AppContextMenu>
  </AppDialog>

  <AppConfirmDialog
    :model-value="Boolean(removalTarget)"
    :title="chatT('confirmRemove')"
    :description="removalTarget ? personLabel(removalTarget.name) : undefined"
    :confirm-label="chatT('removeMember')"
    :confirm-disabled="busy"
    danger
    @update:model-value="pendingRemoval = ''"
    @confirm="removeMember"
  />
</template>
