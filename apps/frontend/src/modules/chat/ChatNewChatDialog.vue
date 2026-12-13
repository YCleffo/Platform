<script setup lang="ts">
import AppScrollArea from '@/shared/ui/surfaces/AppScrollArea.vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import { chatApi, type ChatContact } from './chatApi';
import { useChatContacts } from './useChatContacts';
import { roomTypeLabel } from './chatLabels';
import { chatContactLabel, chatT } from './chatI18n';

const open = defineModel<boolean>({ required: true });

const props = withDefaults(
  defineProps<{
    organizationId: string;
    contextType?: string;
    contextId?: string;
    initialRecipientId?: string;
  }>(),
  { contextType: '', contextId: '', initialRecipientId: '' },
);

const emit = defineEmits<{
  created: [roomId: string];
  error: [message: string];
}>();

const context = computed(() =>
  props.contextType && props.contextId
    ? { type: props.contextType, id: props.contextId }
    : undefined,
);
const newRoomType = ref<'direct' | 'group' | 'organization' | 'support'>('direct');
const newRoomTitle = ref('');
const newRoomFirstBody = ref('');
const selectedContacts = ref<ChatContact[]>([]);
const { contacts, contactQuery, contactsLoading, contactsError, hasMoreContacts, loadContacts } =
  useChatContacts({
    enabled: () => open.value,
    organization: () => props.organizationId,
    context: () => context.value,
  });
const creatingRoom = ref(false);
let clientKey = '';
let dialogGeneration = 0;
let createController: AbortController | null = null;
let initialRecipientApplied = false;

const selectedContactIds = computed(() =>
  selectedContacts.value.map((contact) => contact.personId),
);
const visibleContacts = computed(() => {
  const present = new Set(contacts.value.map((contact) => contact.personId));
  return [
    ...contacts.value,
    ...selectedContacts.value.filter((item) => !present.has(item.personId)),
  ];
});

const roomTypes = ['direct', 'group', 'organization', 'support'] as const;
const roomTypeTabs = computed<AppTabItem[]>(() =>
  roomTypes.map((roomType) => ({ value: roomType, label: roomTypeLabel(roomType) })),
);

function selectRoomType(value: string): void {
  newRoomType.value = value as (typeof roomTypes)[number];
  if (newRoomType.value === 'direct' && selectedContacts.value.length > 1) {
    selectedContacts.value = [selectedContacts.value[0]!];
  } else if (newRoomType.value === 'organization') {
    selectedContacts.value = [];
  }
}

function toggleContact(contact: ChatContact, selected: boolean): void {
  if (newRoomType.value === 'direct') {
    selectedContacts.value = selected ? [contact] : [];
    return;
  }
  if (selected) {
    if (!selectedContactIds.value.includes(contact.personId)) {
      selectedContacts.value = [...selectedContacts.value, contact];
    }
    return;
  }
  selectedContacts.value = selectedContacts.value.filter(
    (item) => item.personId !== contact.personId,
  );
}

function resetDialogState(): void {
  dialogGeneration += 1;
  createController?.abort();
  createController = null;
  creatingRoom.value = false;
  selectedContacts.value = [];
  newRoomType.value = 'direct';
  newRoomTitle.value = '';
  newRoomFirstBody.value = '';
  initialRecipientApplied = false;
}

watch(contacts, (items) => {
  if (initialRecipientApplied || !props.initialRecipientId || contactQuery.value.trim()) return;
  const recipient = items.find((item) => item.personId === props.initialRecipientId);
  if (!recipient) return;
  initialRecipientApplied = true;
  if (!selectedContacts.value.length) selectedContacts.value = [recipient];
});

async function submit(): Promise<void> {
  if (!props.organizationId || creatingRoom.value) return;
  creatingRoom.value = true;
  const generation = dialogGeneration;
  const organization = props.organizationId;
  const controller = new AbortController();
  createController = controller;
  try {
    const onlyContact = selectedContacts.value.length === 1 ? selectedContacts.value[0] : undefined;
    const targetContext =
      context.value ??
      (onlyContact?.role === 'parent' && onlyContact.contextType && onlyContact.contextId
        ? { type: onlyContact.contextType, id: onlyContact.contextId }
        : undefined);
    const created = await chatApi.createRoom(
      organization,
      {
        roomType: targetContext ? 'context' : newRoomType.value,
        title: newRoomTitle.value.trim() || undefined,
        memberPersonIds:
          newRoomType.value === 'organization'
            ? []
            : selectedContacts.value.map((contact) => contact.personId),
        includeAllOrgMembers: newRoomType.value === 'organization',
        contextType: targetContext?.type,
        contextId: targetContext?.id,
        body: newRoomFirstBody.value.trim() || undefined,
        clientKey,
      },
      { signal: controller.signal },
    );
    if (
      generation !== dialogGeneration ||
      organization !== props.organizationId ||
      !open.value ||
      controller.signal.aborted
    )
      return;
    createController = null;
    creatingRoom.value = false;
    open.value = false;
    emit('created', created.id);
  } catch {
    if (generation !== dialogGeneration || controller.signal.aborted || !open.value) return;
    emit('error', chatT('createUnavailable'));
  } finally {
    if (createController === controller) createController = null;
    if (generation === dialogGeneration) creatingRoom.value = false;
  }
}

watch(
  [open, () => props.organizationId, context],
  () => {
    resetDialogState();
    if (open.value) clientKey = crypto.randomUUID();
  },
  { immediate: true },
);
onBeforeUnmount(resetDialogState);
</script>

<template>
  <AppDialog
    v-model="open"
    :title="chatT('newChat')"
    size="m"
  >
    <AppTabs
      v-if="!context"
      :model-value="newRoomType"
      :items="roomTypeTabs"
      :label="chatT('newChat')"
      @update:model-value="selectRoomType"
    />
    <AppInput
      id="uchat-new-title"
      v-model="newRoomTitle"
      :label="chatT('roomTitleLabel')"
    />
    <div
      v-if="newRoomType !== 'organization'"
      class="uchat__contact-block"
    >
      <div class="uchat__header-meta">{{ chatT('selectParticipants') }}</div>
      <AppInput
        id="uchat-contact-search"
        v-model="contactQuery"
        :label="chatT('searchContacts')"
        :placeholder="chatT('searchContacts')"
        hide-label
      />
      <AppScrollArea
        v-slot="{ viewport }"
        overlay
        :label="chatT('selectParticipants')"
      >
        <div
          v-bind="viewport"
          class="uchat__contact-list"
          :aria-busy="contactsLoading"
        >
          <p
            v-if="contactsLoading && visibleContacts.length === 0"
            class="uchat__empty"
            role="status"
          >
            {{ contactQuery.trim() ? chatT('searchingContacts') : chatT('contactsLoading') }}
          </p>
          <AppCheckbox
            v-for="contact in visibleContacts"
            :id="`chat-contact-${contact.personId}`"
            :key="contact.personId"
            :label="chatContactLabel(contact)"
            :model-value="selectedContactIds.includes(contact.personId)"
            @update:model-value="toggleContact(contact, $event)"
          />
          <p
            v-if="contactsError"
            class="uchat__empty"
            role="alert"
          >
            {{ contactsError }}
          </p>
          <p
            v-else-if="visibleContacts.length === 0 && !contactsLoading"
            class="uchat__empty"
          >
            {{ contactQuery.trim() ? chatT('noSearchResults') : chatT('noContacts') }}
          </p>
          <AppButton
            v-if="contactsError"
            variant="ghost"
            icon="restart"
            class="uchat__list-action"
            :label="chatT('retry')"
            @click="loadContacts"
          />
          <AppButton
            v-if="!contactsError && hasMoreContacts"
            variant="ghost"
            icon="chevron-down"
            class="uchat__list-action"
            :label="chatT('loadMoreContacts')"
            :loading="contactsLoading"
            @click="loadContacts"
          />
        </div>
      </AppScrollArea>
    </div>
    <AppInput
      id="uchat-new-body"
      v-model="newRoomFirstBody"
      :label="chatT('firstMessage')"
    />
    <template #footer>
      <AppButton
        :loading="creatingRoom"
        leading-icon="check"
        :disabled="
          newRoomType !== 'organization' &&
          (selectedContactIds.length === 0 ||
            (newRoomType === 'direct' && selectedContactIds.length !== 1))
        "
        variant="primary"
        @click="submit"
      >
        {{ chatT('createRoom') }}
      </AppButton>
    </template>
  </AppDialog>
</template>
