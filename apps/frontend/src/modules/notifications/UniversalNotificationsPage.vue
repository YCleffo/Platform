<script setup lang="ts">
import { computed, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
import WorkspaceNavigation from '@/modules/workspace/WorkspaceNavigation.vue';
import { notificationsApi } from '@/shared/api/notificationsApi';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import NotificationsCenterView from './NotificationsCenterView.vue';
import { notificationTarget } from './notificationTarget';

const operations = useOperationsCenter();
const auth = useAdminAuthStore();
const route = useRoute();
const router = useRouter();
const personId = computed(() => auth.identity?.account.personId);
const canUse = computed(() => Boolean(personId.value) && auth.can('notifications.use'));
const activeOrg = computed({
  get: () => operations.organizationId ?? '',
  set: (id: string) => operations.setOrganizationId(id),
});

watch(
  [() => route.query.delivery, coreAdminSessionEpoch],
  async ([token], _, onCleanup) => {
    if (typeof token !== 'string') return;
    const request = new AbortController();
    onCleanup(() => request.abort());
    try {
      const result = await notificationsApi.resolvePushClick(token, request.signal);
      if (request.signal.aborted) return;
      operations.setOrganizationId(result.organizationId);
      const roles = auth.identity?.roles ?? [];
      const isStudentOnly =
        roles.includes('education.student') &&
        !roles.some((role) => role === 'core.admin' || role.startsWith('education.teacher'));
      const roomsPath = result.parentStudentId
        ? '/parent/messages'
        : isStudentOnly
          ? '/student/messages'
          : '/chat';
      const path = notificationTarget(result.item, router, roomsPath);
      if (path) {
        if (!result.item.readAt && !result.item.archivedAt) {
          void notificationsApi
            .markRead(result.organizationId, result.item.id, result.parentStudentId ?? undefined)
            .catch(() => undefined);
        }
        if (!request.signal.aborted) await router.replace(path);
        return;
      }
    } catch {
      // An expired or unavailable delivery opens the authenticated inbox.
    }
    if (!request.signal.aborted) await router.replace({ name: 'universal-notifications' });
  },
  { immediate: true },
);
</script>

<template>
  <AppPage
    width="wide"
    :contained-body="Boolean(activeOrg && personId && canUse)"
  >
    <template #navigation>
      <WorkspaceNavigation />
    </template>
    <NotificationsCenterView
      v-if="activeOrg && personId && canUse"
      :organization-id="activeOrg"
      :person-id="personId"
      :heading-level="1"
    >
      <template #context>
        <AppDropdown
          v-if="operations.organizations.length > 1"
          v-model="activeOrg"
          :label="$t('workspace.organizationLabel')"
          :options="operations.organizations.map((org) => ({ value: org.id, label: org.name }))"
          show-label
        />
      </template>
    </NotificationsCenterView>
    <template v-else>
      <AppPageHeader
        :title="$t('nav.notifications')"
        title-visually-hidden
      />
      <AppEmptyState :title="$t('workspace.notificationsNoScope')" />
    </template>
  </AppPage>
</template>
