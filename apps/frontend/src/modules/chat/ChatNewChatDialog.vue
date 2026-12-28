<script setup lang="ts">
import { ApiError } from '@/shared/api/errors';
import type { NewChatType } from './chatTypes';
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
    allowedTypes: readonly NewChatType[];
    contextType?: string;
    contextId?: string;
    initialRecipientId?: string;
  }>(),
  { contextType: '', contextId: '', initialRecipientId: '' },
);

const emit = defineEmits<{
  created: [roomId: string];
}>();

const context = computed(() =>
  props.contextType && props.contextId
    ? { type: props.contextType, id: props.contextId }
    : undefined,
);
const newRoomType = ref<NewChatType>('direct');
const failure = ref<'createDenied' | 'createUnavailable' | null>(null);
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

const roomTypeTabs = computed<AppTabItem[]>(() =>
  props.allowedTypes.map((roomType) => ({ value: roomType, label: roomTypeLabel(roomType) })),
);
const allowed = computed(() => props.allowedTypes.includes(newRoomType.value));
const canSubmit = computed(
  () =>
    allowed.value &&
    (newRoomType.value === 'organization' ||
      (newRoomType.value === 'direct'
        ? selectedContacts.value.length === 1
        : selectedContacts.value.length > 0)),
);
const targetContext = computed(() => {
  if (context.value) return context.value;
  const contact = selectedContacts.value[0];
  return newRoomType.value === 'direct' && contact?.contextType === 'student' && contact.contextId
    ? { type: contact.contextType, id: contact.contextId }
    : undefined;
});
const named = computed(() => newRoomType.value !== 'direct' || !!targetContext.value);

function selectRoomType(value: string): void {
  const selected = props.allowedTypes.find((type) => type === value);
  if (!selected || creatingRoom.value) return;
  failure.value = null;
  newRoomType.value = selected;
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
  failure.value = null;
  newRoomType.value = props.allowedTypes[0] ?? 'direct';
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
  if (!props.organizationId || creatingRoom.value || !canSubmit.value) return;
  failure.value = null;
  creatingRoom.value = true;
  const generation = dialogGeneration;
  const organization = props.organizationId;
  const controller = new AbortController();
  createController = controller;
  try {
    const created = await chatApi.createRoom(
      organization,
      {
        roomType: targetContext.value ? 'context' : newRoomType.value,
        title: named.value ? newRoomTitle.value.trim() || undefined : undefined,
        memberPersonIds:
          newRoomType.value === 'organization'
            ? []
            : selectedContacts.value.map((contact) => contact.personId),
        includeAllOrgMembers: newRoomType.value === 'organization',
        contextType: targetContext.value?.type,
        contextId: targetContext.value?.id,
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
  } catch (error) {
    if (generation !== dialogGeneration || controller.signal.aborted || !open.value) return;
    failure.value =
      error instanceof ApiError && error.status === 403 ? 'createDenied' : 'createUnavailable';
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
    :submit-disabled="!canSubmit"
    :action-error="!allowed ? chatT('createDenied') : failure ? chatT(failure) : null"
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
      v-if="!context && roomTypeTabs.length"
      :model-value="newRoomType"
      :items="roomTypeTabs"
      :label="chatT('newChat')"
      @update:model-value="selectRoomType"
    />
    <AppInput
      v-if="named"
      id="uchat-new-title"
      :maxlength="180"
      :disabled="creatingRoom"
      v-model="newRoomTitle"
      :label="chatT('roomTitleLabel')"
    />
    <p
      v-else
      class="app-secondary-text"
    >
      {{ chatT('directHint') }}
    </p>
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
            :disabled="creatingRoom"
            :model-value="selectedContactIds.includes(contactKey(contact))"
            @update:model-value="toggleContact(contact, $event)"
          />
          <AppContentState
            v-if="!contactsLoading || contactsError"
            :error="contactsError"
            :empty="
              visibleContacts.length === 0
                ? contactQuery.trim()
                  ? chatT('noContactResults')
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
      :disabled="creatingRoom"
      :maxlength="10000"
      v-model="newRoomFirstBody"
      :label="chatT('firstMessage')"
    />
  </AppFormDialog>
</template>
