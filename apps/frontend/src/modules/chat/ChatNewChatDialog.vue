<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import { chatApi, type ChatContact } from './chatApi';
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
const selectedContactIds = ref<string[]>([]);
const contacts = ref<ChatContact[]>([]);
const contactsLoading = ref(false);
const contactsError = ref('');
const hasMoreContacts = ref(false);
const creatingRoom = ref(false);
let clientKey = '';
let contactsGeneration = 0;
let contactsController: AbortController | null = null;
let searchTimer: ReturnType<typeof setTimeout> | undefined;

const filteredContacts = computed(() => {
  const needle = contactQuery.value.trim().toLocaleLowerCase();
  if (!needle) return contacts.value;
  return contacts.value.filter(
    (contact) =>
      contact.name.toLocaleLowerCase().includes(needle) ||
      contact.role.toLocaleLowerCase().includes(needle) ||
      (contact.contextName ?? '').toLocaleLowerCase().includes(needle),
  );
});

const roomTypes = ['direct', 'group', 'organization', 'support'] as const;
const roomTypeTabs = computed<AppTabItem[]>(() =>
  roomTypes.map((roomType) => ({ value: roomType, label: roomTypeLabel(roomType) })),
);

function selectRoomType(value: string): void {
  newRoomType.value = value as (typeof roomTypes)[number];
}

function roomTypeLabel(type: (typeof roomTypes)[number]): string {
  if (type === 'direct') return chatT('roomTypeDirect');
  if (type === 'group') return chatT('roomTypeGroup');
  if (type === 'support') return chatT('roomTypeSupport');
  return chatT('roomTypeOrg');
}

function toggleContact(personId: string, selected: boolean): void {
  if (newRoomType.value === 'direct') {
    selectedContactIds.value = selected ? [personId] : [];
    return;
  }
  selectedContactIds.value = selected
    ? Array.from(new Set([...selectedContactIds.value, personId]))
    : selectedContactIds.value.filter((id) => id !== personId);
}

function cancelContactsLoad(): void {
  contactsController?.abort();
  contactsController = null;
  contactsGeneration += 1;
  contactsLoading.value = false;
}

async function loadContacts(
  options: { q?: string; offset?: number; append?: boolean } = {},
): Promise<void> {
  const organization = props.organizationId;
  if (!open.value || !organization) {
    cancelContactsLoad();
    contacts.value = [];
    contactsError.value = '';
    hasMoreContacts.value = false;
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
    hasMoreContacts.value = result.items.length >= CONTACT_PAGE_SIZE;
    if (
      !append &&
      props.initialRecipientId &&
      result.items.some((contact) => contact.personId === props.initialRecipientId)
    ) {
      selectedContactIds.value = [props.initialRecipientId];
    }
  } catch {
    if (controller.signal.aborted || generation !== contactsGeneration) return;
    contactsError.value = chatT('contactsUnavailable');
    if (!append) {
      contacts.value = [];
      hasMoreContacts.value = false;
    }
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
  const organization = props.organizationId;
  try {
    const onlyContact =
      selectedContactIds.value.length === 1
        ? contacts.value.find((contact) => contact.personId === selectedContactIds.value[0])
        : undefined;
    const targetContext =
      context.value ??
      (onlyContact?.role === 'parent' && onlyContact.contextType && onlyContact.contextId
        ? { type: onlyContact.contextType, id: onlyContact.contextId }
        : undefined);
    const created = await chatApi.createRoom(organization, {
      roomType: targetContext ? 'context' : newRoomType.value,
      title: newRoomTitle.value.trim() || undefined,
      memberPersonIds: newRoomType.value === 'organization' ? [] : selectedContactIds.value,
      includeAllOrgMembers: newRoomType.value === 'organization',
      contextType: targetContext?.type,
      contextId: targetContext?.id,
      body: newRoomFirstBody.value.trim() || undefined,
      clientKey,
    });
    if (organization !== props.organizationId) return;
    open.value = false;
    newRoomTitle.value = '';
    newRoomFirstBody.value = '';
    selectedContactIds.value = [];
    emit('created', created.id);
  } catch {
    emit('error', chatT('createUnavailable'));
  } finally {
    creatingRoom.value = false;
  }
}

watch(
  open,
  (value, previous) => {
    if (!value) {
      cancelContactsLoad();
      if (searchTimer !== undefined) {
        clearTimeout(searchTimer);
        searchTimer = undefined;
      }
      contacts.value = [];
      contactsError.value = '';
      hasMoreContacts.value = false;
      return;
    }
    if (!previous) clientKey = crypto.randomUUID();
    contactQuery.value = '';
    void loadContacts({ q: '' });
  },
  { immediate: true },
);

watch(contactQuery, scheduleContactSearch);

watch(
  () => props.organizationId,
  (organizationId) => {
    if (!open.value) return;
    if (searchTimer !== undefined) {
      clearTimeout(searchTimer);
      searchTimer = undefined;
    }
    contactQuery.value = '';
    selectedContactIds.value = [];
    if (organizationId) void loadContacts({ q: '' });
    else {
      cancelContactsLoad();
      contacts.value = [];
    }
  },
);

watch(
  () => [props.contextType, props.contextId],
  () => {
    if (open.value) void loadContacts({ q: contactQuery.value });
  },
);

onBeforeUnmount(() => {
  cancelContactsLoad();
  if (searchTimer !== undefined) clearTimeout(searchTimer);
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
        class="uchat__contact-list"
        :aria-busy="contactsLoading"
      >
        <p
          v-if="contactsLoading && contacts.length === 0"
          class="uchat__empty"
          role="status"
        >
          {{ chatT('contactsLoading') }}
        </p>
        <AppCheckbox
          v-for="contact in filteredContacts"
          :id="`chat-contact-${contact.personId}`"
          :key="contact.personId"
          :label="`${contact.name} (${contact.role})`"
          :model-value="selectedContactIds.includes(contact.personId)"
          @update:model-value="toggleContact(contact.personId, $event)"
        />
        <p
          v-if="contactsError"
          class="uchat__empty"
          role="alert"
        >
          {{ contactsError }}
        </p>
        <p
          v-else-if="filteredContacts.length === 0 && !contactsLoading"
          class="uchat__empty"
        >
          {{ contacts.length === 0 ? chatT('noContacts') : chatT('noSearchResults') }}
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
