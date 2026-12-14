<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { useEducationWorkspace } from '@/modules/education/workspace';
import { studentSession } from '@/modules/education/student/session';
import UniversalMessenger from './UniversalMessenger.vue';
import { chatApi } from './chatApi';
import { chatT } from './chatI18n';

const props = withDefaults(
  defineProps<{
    surface?: 'workspace' | 'teacher' | 'student';
    startNew?: boolean;
  }>(),
  { surface: 'workspace' },
);

const route = useRoute();
const router = useRouter();
const operations = useOperationsCenter();
const education = props.surface === 'teacher' ? useEducationWorkspace() : null;
const organizations = ref<Array<{ id: string; name: string }>>([]);
const selectedOrgId = ref('');
const personId = ref('');
const unavailable = ref(false);
const workspace = computed(() => {
  if (education)
    return {
      organizationId: education.organizationId,
      personId: education.header?.personId,
      timezone: education.header?.timezone,
    };
  if (props.surface === 'student') return studentSession;
  return { organizationId: selectedOrgId.value, personId: personId.value, timezone: undefined };
});

const path = computed(() =>
  props.surface === 'teacher'
    ? '/messages'
    : props.surface === 'student'
      ? '/student/messages'
      : '/chat',
);
const initialRoomId = computed(() => (typeof route.params.id === 'string' ? route.params.id : ''));
const initialMessageId = computed(() =>
  typeof route.query.messageId === 'string' ? route.query.messageId : '',
);
const initialRecipientId = computed(() =>
  typeof route.query.recipient === 'string' ? route.query.recipient : '',
);

function onSelectRoom(id: string): void {
  if (route.params.id !== id) void router.push(`${path.value}/${id}`);
}

function onCloseRoom(): void {
  if (route.path !== path.value) void router.push(path.value);
}

watch(
  selectedOrgId,
  (org) => {
    if (props.surface === 'workspace' && org) operations.setOrganizationId(org);
  },
  { flush: 'sync' },
);

onMounted(async () => {
  if (props.surface !== 'workspace') return;
  try {
    const result = await chatApi.listOrganizations(initialRoomId.value);
    organizations.value = result.items;
    personId.value = result.personId;
    selectedOrgId.value =
      !initialRoomId.value && result.items.some(({ id }) => id === operations.organizationId)
        ? (operations.organizationId ?? '')
        : (result.items[0]?.id ?? '');
    unavailable.value = !selectedOrgId.value;
  } catch {
    unavailable.value = true;
  }
});
</script>

<template>
  <AppPage
    class="uchat-page"
    width="full"
    contained-body
  >
    <template
      v-if="organizations.length > 1"
      #toolbar
    >
      <AppDropdown
        class="uchat-page__org-bar"
        v-model="selectedOrgId"
        :label="chatT('organization')"
        :options="
          organizations.map((organization) => ({
            value: organization.id,
            label: organization.name,
          }))
        "
      />
    </template>
    <UniversalMessenger
      v-if="workspace.organizationId && workspace.personId"
      :heading-level="1"
      :organization-id="workspace.organizationId"
      :current-person-id="workspace.personId"
      :initial-room-id="initialRoomId"
      :initial-message-id="initialMessageId"
      :initial-recipient-id="initialRecipientId"
      :start-new="startNew"
      :timezone="workspace.timezone"
      @select-room="onSelectRoom"
      @close-room="onCloseRoom"
    />
    <template v-else>
      <AppPageHeader :title="chatT('title')" />
      <AppEmptyState
        v-if="unavailable"
        :title="chatT('roomUnavailable')"
      />
    </template>
  </AppPage>
</template>
