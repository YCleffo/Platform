<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppScrollArea from '@/shared/ui/surfaces/AppScrollArea.vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppFormDialog from '@/shared/ui/overlays/AppFormDialog.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import { chatApi, type ChatContact } from './chatApi';
import { contactKey, useChatContacts } from './useChatContacts';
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

const selectedContactIds = computed(() => selectedContacts.value.map(contactKey));
const visibleContacts = computed(() => {
  const present = new Set(contacts.value.map(contactKey));
  return [
    ...contacts.value,
    ...selectedContacts.value.filter((item) => !present.has(contactKey(item))),
  ].filter(
    (item) =>
      item.contextType !== 'student' ||
      newRoomType.value === 'direct' ||
      context.value?.type === 'student',
  );
});

const roomTypes = ['direct', 'group', 'organization', 'support'] as const;
const roomTypeTabs = computed<AppTabItem[]>(() =>
  roomTypes.map((roomType) => ({ value: roomType, label: roomTypeLabel(roomType) })),
);

function selectRoomType(value: string): void {
  newRoomType.value = value as (typeof roomTypes)[number];
  if (newRoomType.value !== 'direct' && context.value?.type !== 'student') {
    selectedContacts.value = selectedContacts.value.filter(
      (contact) => contact.contextType !== 'student',
    );
  }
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
    if (!selectedContactIds.value.includes(contactKey(contact))) {
      selectedContacts.value = [...selectedContacts.value, contact];
    }
    return;
  }
  selectedContacts.value = selectedContacts.value.filter(
    (item) => contactKey(item) !== contactKey(contact),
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
  const recipient = items.find(
    (item) =>
      item.personId === props.initialRecipientId &&
      (item.contextType !== 'student' || item.contextId === context.value?.id),
  );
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
      (newRoomType.value === 'direct' &&
      onlyContact?.contextType === 'student' &&
      onlyContact.contextId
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
  <AppFormDialog
    v-model="open"
    :persistent="false"
    :submitting="creatingRoom"
    :submit-disabled="
      newRoomType !== 'organization' &&
      (selectedContactIds.length === 0 ||
        (newRoomType === 'direct' && selectedContactIds.length !== 1))
    "
    :confirm-close="
      !creatingRoom && Boolean(newRoomTitle || newRoomFirstBody || selectedContactIds.length)
    "
    :submit-label="chatT('createRoom')"
    :show-cancel="false"
    @submit="submit"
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
        @keydown.enter.prevent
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
          <AppContentState
            v-if="contactsLoading && visibleContacts.length === 0"
            loading
            loading-variant="list"
            :loading-lines="3"
          />
          <AppCheckbox
            v-for="contact in visibleContacts"
            :id="`chat-contact-${contactKey(contact)}`"
            :key="contactKey(contact)"
            :label="chatContactLabel(contact)"
            :model-value="selectedContactIds.includes(contactKey(contact))"
            @update:model-value="toggleContact(contact, $event)"
          />
          <AppContentState
            v-if="!contactsLoading || contactsError"
            :error="contactsError"
            :empty="
              visibleContacts.length === 0
                ? contactQuery.trim()
                  ? chatT('noSearchResults')
                  : chatT('noContacts')
                : null
            "
            :retry="Boolean(contactsError)"
            compact
            @retry="loadContacts"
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
  </AppFormDialog>
</template>
