<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import { chatApi, type ChatContact } from './chatApi';
import { roomTypeLabel } from './chatLabels';
import { chatT } from './chatI18n';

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

const CONTACT_PAGE_SIZE = 100;
const context = computed(() =>
  props.contextType && props.contextId
    ? { type: props.contextType, id: props.contextId }
    : undefined,
);
const newRoomType = ref<'direct' | 'group' | 'organization' | 'support'>('direct');
const newRoomTitle = ref('');
const newRoomFirstBody = ref('');
const contactQuery = ref('');
const selectedContacts = ref<ChatContact[]>([]);
const contacts = ref<ChatContact[]>([]);
const contactsLoading = ref(false);
const contactsError = ref('');
const hasMoreContacts = ref(false);
const creatingRoom = ref(false);
let clientKey = '';
let dialogGeneration = 0;
let contactsGeneration = 0;
let contactsController: AbortController | null = null;
let createController: AbortController | null = null;
let searchTimer: ReturnType<typeof setTimeout> | undefined;
let resettingSearch = false;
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

function cancelContactsLoad(): void {
  contactsController?.abort();
  contactsController = null;
  contactsGeneration += 1;
  contactsLoading.value = false;
}

function clearContactResults(): void {
  contacts.value = [];
  contactsError.value = '';
  hasMoreContacts.value = false;
}

function resetDialogState(): void {
  if (searchTimer !== undefined) {
    clearTimeout(searchTimer);
    searchTimer = undefined;
  }
  cancelContactsLoad();
  clearContactResults();
  resettingSearch = true;
  contactQuery.value = '';
  resettingSearch = false;
  selectedContacts.value = [];
  newRoomType.value = 'direct';
  newRoomTitle.value = '';
  newRoomFirstBody.value = '';
  initialRecipientApplied = false;
}

async function loadContacts(
  options: { q?: string; offset?: number; append?: boolean } = {},
): Promise<void> {
  const organization = props.organizationId;
  if (!open.value || !organization) {
    cancelContactsLoad();
    clearContactResults();
    return;
  }
  cancelContactsLoad();
  const generation = contactsGeneration;
  const controller = new AbortController();
  contactsController = controller;
  const offset = options.offset ?? 0;
  const append = options.append === true && offset > 0;
  contactsLoading.value = true;
  contactsError.value = '';
  try {
    const result = await chatApi.listContacts(
      organization,
      options.q?.trim() || undefined,
      context.value,
      { limit: CONTACT_PAGE_SIZE, offset, signal: controller.signal },
    );
    if (
      controller.signal.aborted ||
      generation !== contactsGeneration ||
      organization !== props.organizationId ||
      !open.value
    )
      return;
    if (append) {
      const known = new Set(contacts.value.map((contact) => contact.personId));
      contacts.value = [
        ...contacts.value,
        ...result.items.filter((contact) => !known.has(contact.personId)),
      ];
    } else {
      contacts.value = result.items;
    }
    hasMoreContacts.value = result.hasMore ?? result.items.length >= CONTACT_PAGE_SIZE;
    if (!append && !initialRecipientApplied && !options.q && props.initialRecipientId) {
      initialRecipientApplied = true;
      const recipient = result.items.find(
        (contact) => contact.personId === props.initialRecipientId,
      );
      if (recipient && selectedContacts.value.length === 0) {
        selectedContacts.value = [recipient];
      }
    }
  } catch {
    if (controller.signal.aborted || generation !== contactsGeneration) return;
    contactsError.value = chatT('contactsUnavailable');
    if (!append) clearContactResults();
  } finally {
    if (generation === contactsGeneration) {
      contactsLoading.value = false;
      if (contactsController === controller) contactsController = null;
    }
  }
}

function scheduleContactSearch(): void {
  if (searchTimer !== undefined) clearTimeout(searchTimer);
  if (!open.value) return;
  cancelContactsLoad();
  clearContactResults();
  contactsLoading.value = true;
  searchTimer = setTimeout(() => {
    searchTimer = undefined;
    if (open.value) void loadContacts({ q: contactQuery.value });
  }, 250);
}

function loadMoreContacts(): void {
  if (contactsLoading.value || !hasMoreContacts.value) return;
  void loadContacts({ q: contactQuery.value, offset: contacts.value.length, append: true });
}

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
  open,
  (value, previous) => {
    if (!value) {
      dialogGeneration += 1;
      createController?.abort();
      createController = null;
      creatingRoom.value = false;
      resetDialogState();
      return;
    }
    dialogGeneration += 1;
    if (!previous) clientKey = crypto.randomUUID();
    resetDialogState();
    void loadContacts({ q: '' });
  },
  { immediate: true },
);

watch(
  contactQuery,
  () => {
    if (!resettingSearch) scheduleContactSearch();
  },
  { flush: 'sync' },
);

watch(
  () => props.organizationId,
  (organizationId) => {
    if (!open.value) return;
    dialogGeneration += 1;
    createController?.abort();
    createController = null;
    creatingRoom.value = false;
    resetDialogState();
    if (organizationId) void loadContacts({ q: '' });
  },
);

watch(
  () => [props.contextType, props.contextId],
  () => {
    if (!open.value) return;
    dialogGeneration += 1;
    createController?.abort();
    createController = null;
    creatingRoom.value = false;
    selectedContacts.value = [];
    if (searchTimer !== undefined) {
      clearTimeout(searchTimer);
      searchTimer = undefined;
    }
    void loadContacts({ q: contactQuery.value });
  },
);

onBeforeUnmount(() => {
  dialogGeneration += 1;
  createController?.abort();
  createController = null;
  resetDialogState();
});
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
      <div
        class="uchat__contact-list app-scroll-surface--compact"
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
          :label="`${contact.name} (${contact.role})`"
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
          @click="loadContacts({ q: contactQuery })"
        >
          {{ chatT('retry') }}
        </AppButton>
        <AppButton
          v-if="!contactsError && hasMoreContacts"
          variant="ghost"
          :disabled="contactsLoading"
          @click="loadMoreContacts"
        >
          {{ chatT('loadMoreContacts') }}
        </AppButton>
      </div>
    </div>
    <AppInput
      id="uchat-new-body"
      v-model="newRoomFirstBody"
      :label="chatT('firstMessage')"
    />
    <template #footer>
      <AppButton
        :disabled="
          creatingRoom ||
          (newRoomType !== 'organization' &&
            (selectedContactIds.length === 0 ||
              (newRoomType === 'direct' && selectedContactIds.length !== 1)))
        "
        variant="primary"
        @click="submit"
      >
        {{ chatT('createRoom') }}
      </AppButton>
      <AppButton
        variant="ghost"
        @click="open = false"
      >
        {{ chatT('cancelEdit') }}
      </AppButton>
    </template>
  </AppDialog>
</template>
