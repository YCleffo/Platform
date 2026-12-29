<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import { useOrganizationResource } from '@/shared/composables/useOrganizationResource';
import { resolveErrorMessage, resolvePageErrorKind } from '@/shared/errors/humanize';
import { ApiResponseError } from '@/shared/api/errors';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import UniversalMessenger from './UniversalMessenger.vue';
import ChatOwnershipRecovery from './ChatOwnershipRecovery.vue';
import { chatApi } from './chatApi';
import { chatT } from './chatI18n';
import { chatLocation, type ChatSurface } from './chatLocation';

const props = withDefaults(
  defineProps<{
    surface?: ChatSurface;
    context?: { organizationId: string; personId?: string; timezone?: string };
    startNew?: boolean;
  }>(),
  { surface: 'workspace' },
);

const route = useRoute();
const router = useRouter();
const auth = useAdminAuthStore();
const operations = useOperationsCenter();
const allowed = computed(() => auth.isAuthenticated && auth.can('chat.use'));
const initialRoomId = computed(() => (typeof route.params.id === 'string' ? route.params.id : ''));
const personId = computed(() =>
  allowed.value && props.surface === 'workspace' ? (auth.identity?.account.personId ?? '') : '',
);
const { data, loading, error, refresh } = useOrganizationResource(
  () => personId.value,
  async (person, signal) => {
    const result = await chatApi.listOrganizations(initialRoomId.value, signal);
    if (result.personId !== person) throw new ApiResponseError('/chat/organizations');
    return result.items;
  },
);
const organizations = computed(() => data.value ?? []);
const selectedOrgId = computed(
  () => organizations.value.find(({ id }) => id === operations.organizationId)?.id ?? '',
);
const recovery = ref<InstanceType<typeof ChatOwnershipRecovery> | null>(null);
const canRecover = computed(
  () =>
    !!personId.value &&
    !!selectedOrgId.value &&
    auth.roles.some((role) => role === 'core.admin' || role === 'core.superadmin'),
);
watch(data, (items) => {
  if (!items?.length || (!initialRoomId.value && selectedOrgId.value)) return;
  operations.setOrganizationId(items[0]!.id);
});
const workspace = computed(() => {
  if (props.surface !== 'workspace') return props.context;
  return {
    organizationId: selectedOrgId.value,
    personId: personId.value,
    timezone: auth.identity?.timezone || undefined,
  };
});

const initialMessageId = computed(() =>
  typeof route.query.messageId === 'string' ? route.query.messageId : '',
);
const initialRecipientId = computed(() =>
  typeof route.query.recipient === 'string' ? route.query.recipient : '',
);

let selectingRoom = '';
async function onSelectRoom(id: string): Promise<void> {
  if (initialRoomId.value === id) return;
  selectingRoom = id;
  try {
    await router.push(chatLocation(props.surface, id));
  } finally {
    if (selectingRoom === id) selectingRoom = '';
  }
}

function onCloseRoom(): void {
  const inbox = chatLocation(props.surface);
  if (route.name !== inbox.name) void router.push(inbox);
}

async function selectOrganization(id: string | string[]): Promise<void> {
  if (typeof id !== 'string') return;
  if (id === selectedOrgId.value || !id) return;
  if (initialRoomId.value || initialRecipientId.value) {
    if (await router.push(chatLocation('workspace'))) return;
  }
  if (organizations.value.some((entry) => entry.id === id)) operations.setOrganizationId(id);
}

// An external link or history navigation can target a different organization.
// A room already opened by this messenger was checked in the selected one.
watch(initialRoomId, (room) => {
  if (!personId.value || (room ? room === selectingRoom : data.value)) return;
  void refresh();
});
</script>

<template>
  <AppPage
    class="uchat-page"
    width="full"
    contained-body
  >
    <UniversalMessenger
      v-if="
        allowed &&
        workspace?.organizationId &&
        workspace.personId &&
        workspace.personId === auth.identity?.account.personId
      "
      :heading-level="1"
      :can-recover="canRecover"
      @recover="recovery?.show()"
      :organization-id="workspace.organizationId"
      :current-person-id="workspace.personId"
      :initial-room-id="initialRoomId"
      :initial-message-id="initialMessageId"
      :initial-recipient-id="initialRecipientId"
      :start-new="startNew"
      :timezone="workspace.timezone"
      @select-room="onSelectRoom"
      @close-room="onCloseRoom"
    >
      <template
        v-if="organizations.length > 1"
        #organizations
      >
        <AppDropdown
          :model-value="selectedOrgId"
          :label="chatT('organization')"
          @update:model-value="selectOrganization"
          :options="organizations.map(({ id, name }) => ({ value: id, label: name }))"
        />
      </template>
    </UniversalMessenger>
    <template v-else>
      <AppPageHeader :title="chatT('title')" />
      <AppContentState
        :loading="loading"
        loading-variant="list"
        :error-kind="allowed ? resolvePageErrorKind(error) : 'access-denied'"
        :error="error ? resolveErrorMessage(error, chatT('roomsUnavailable')) : null"
        :empty="chatT('roomUnavailable')"
        retry
        @retry="refresh"
      />
    </template>
    <ChatOwnershipRecovery
      v-if="canRecover"
      ref="recovery"
      :key="[auth.identity?.account.id, personId, selectedOrgId].join(':')"
      :organization-id="selectedOrgId"
      :person-id="personId"
    />
  </AppPage>
</template>
