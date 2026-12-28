<script setup lang="ts">
import { computed, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { useOperationsCenter } from '@/modules/workspace/useOperationsCenter';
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
  [() => route.query.delivery, coreAdminSessionEpoch, canUse],
  async ([token, , authorized], _, onCleanup) => {
    if (typeof token !== 'string' || !authorized) return;
    const request = new AbortController();
    onCleanup(() => request.abort());
    try {
      const result = await notificationsApi.resolvePushClick(token, request.signal);
      if (request.signal.aborted) return;
      operations.setOrganizationId(result.organizationId);
      const path = notificationTarget(result.item, router, {
        organizationId: result.organizationId,
        parentStudentId: result.parentStudentId,
        student: auth.can('education.student.use') && !auth.can('education.schedule.manage'),
      });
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
  <NotificationsCenterView
    v-if="activeOrg && personId && canUse"
    :organization-id="activeOrg"
    :person-id="personId"
    :timezone="auth.identity?.timezone || undefined"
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
  <AppPage
    v-else
    width="wide"
  >
    <template #header>
      <AppPageHeader :title="$t('nav.notifications')" />
    </template>
    <AppEmptyState :title="$t('workspace.notificationsNoScope')" />
  </AppPage>
</template>
