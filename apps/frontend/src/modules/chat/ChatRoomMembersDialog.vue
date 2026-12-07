<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import type { ChatContact, ChatMember } from './chatApi';
import { chatT } from './chatI18n';
import type { ChatRoomDetails } from './useChatSession';

const open = defineModel<boolean>({ required: true });

const props = defineProps<{
  roomDetails: ChatRoomDetails;
  currentPersonId: string;
  contacts: ChatContact[];
}>();

const emit = defineEmits<{
  add: [personId: string];
  remove: [personId: string];
  'update-role': [member: ChatMember, role: 'member' | 'moderator' | 'readonly'];
  leave: [];
}>();

const selectedAddPersonId = ref('');

const canManageMembers = computed(() => {
  const role = props.roomDetails.myRole;
  return role === 'owner' || role === 'admin' || role === 'moderator';
});

const availableToAdd = computed(() => {
  const existing = new Set(props.roomDetails.members.map((member) => member.personId));
  return props.contacts.filter((contact) => !existing.has(contact.personId));
});

const addMemberOptions = computed(() => [
  { value: '', label: chatT('addMember') },
  ...availableToAdd.value.map((candidate) => ({
    value: candidate.personId,
    label: `${candidate.name} (${candidate.role})`,
  })),
]);

function memberRoleOptions(member: ChatMember): Array<{ value: string; label: string }> {
  const options: Array<{ value: string; label: string }> = [];
  if (member.role === 'admin') options.push({ value: 'admin', label: chatT('roleAdmin') });
  options.push(
    { value: 'member', label: chatT('roleMember') },
    { value: 'moderator', label: chatT('roleModerator') },
    { value: 'readonly', label: chatT('roleReadonly') },
  );
  return options;
}

function addMember(): void {
  if (!selectedAddPersonId.value) return;
  emit('add', selectedAddPersonId.value);
  selectedAddPersonId.value = '';
}

function changeRole(member: ChatMember, value: string | string[]): void {
  const role = Array.isArray(value) ? value[0] : value;
  if (role !== 'member' && role !== 'moderator' && role !== 'readonly') return;
  emit('update-role', member, role);
}

watch(open, (value) => {
  if (!value) selectedAddPersonId.value = '';
});
</script>

<template>
  <AppDialog
    v-model="open"
    :title="`${chatT('membersTitle')} (${roomDetails.members.length})`"
    size="l"
  >
    <div
      v-for="member in roomDetails.members"
      :key="member.personId"
      class="uchat__member-row"
    >
      <span>
        <span
          v-if="member.presence"
          class="uchat__dot"
          :class="{ 'uchat__dot--online': member.presence.status === 'online' }"
        />
        {{ member.name }} · {{ member.role }}
      </span>
      <AppDropdown
        v-if="
          roomDetails.myRole === 'owner' &&
          roomDetails.roomType !== 'direct' &&
          member.personId !== currentPersonId &&
          member.role !== 'owner'
        "
        :id="`chat-member-role-${member.personId}`"
        :label="chatT('memberRole') + ' ' + member.name"
        :model-value="member.role"
        :options="memberRoleOptions(member)"
        size="s"
        @update:model-value="changeRole(member, $event)"
      />
      <AppButton
        v-if="canManageMembers && member.personId !== currentPersonId && member.role !== 'owner'"
        type="button"
        @click="emit('remove', member.personId)"
        variant="secondary"
        size="s"
      >
        {{ chatT('removeMember') }}
      </AppButton>
    </div>

    <div
      v-if="canManageMembers && roomDetails.roomType !== 'direct' && availableToAdd.length > 0"
      class="uchat__composer-row"
    >
      <AppDropdown
        id="chat-add-member"
        v-model="selectedAddPersonId"
        class="uchat__member-picker"
        :label="chatT('addMember')"
        :options="addMemberOptions"
        size="s"
      />
      <AppButton
        size="s"
        variant="primary"
        :disabled="!selectedAddPersonId"
        @click="addMember"
      >
        {{ chatT('addMember') }}
      </AppButton>
    </div>

    <template #footer>
      <AppButton
        v-if="roomDetails.roomType !== 'direct'"
        variant="ghost"
        @click="emit('leave')"
      >
        {{ chatT('leaveRoom') }}
      </AppButton>
      <AppButton
        variant="ghost"
        @click="open = false"
      >
        {{ chatT('close') }}
      </AppButton>
    </template>
  </AppDialog>
</template>
