<script setup lang="ts">
import { computed, onMounted, onUnmounted, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { mediaController } from '@/shared/media/mediaController';
import GlobalMediaHost from '@/shared/media/GlobalMediaHost.vue';
import GlobalMiniPlayer from '@/shared/media/GlobalMiniPlayer.vue';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { useOperationsCenter } from './useOperationsCenter';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import NotificationsCenterView from '@/modules/notifications/NotificationsCenterView.vue';
import { useNotifications } from '@/modules/notifications/useNotifications';
import { useParentWorkspace } from '@/modules/education/parent/workspace';
import CommandPalette from './CommandPalette.vue';
import OperationsCenterDrawer from './OperationsCenterDrawer.vue';
import UndoToastHost from './UndoToastHost.vue';

const adminAuth = useAdminAuthStore();
const operations = useOperationsCenter();
const notifications = useNotifications();
const route = useRoute();
const router = useRouter();
const family = useParentWorkspace();
const parentMode = computed(() => route.path.startsWith('/parent/'));
const studentMode = computed(() => route.path.startsWith('/student/'));
const isEducation = computed(
  () => studentMode.value || route.matched.some(({ meta }) => meta.requiresEducationAuth),
);
const parentStudentId = computed(() => (parentMode.value ? family.child?.id : undefined));
const historyPath = computed(() =>
  parentMode.value
    ? {
        path: '/parent/notifications',
        query: { child: family.child?.id, organization: family.child?.organizationId },
      }
    : studentMode.value
      ? '/student/notifications'
      : '/notifications-center',
);

watch(
  [
    () => operations.organizationId,
    () => adminAuth.identity?.account.personId,
    coreAdminSessionEpoch,
    parentMode,
    parentStudentId,
    () => adminAuth.isAuthenticated && adminAuth.can('notifications.use'),
  ],
  ([organizationId, personId, , parent, studentId, canUse]) => {
    const scope =
      organizationId && personId && canUse && (!parent || studentId)
        ? { organizationId, personId, studentId }
        : null;
    notifications.setScope(scope, coreAdminSession.sessionId());
  },
  { immediate: true },
);

function onPushClick(event: MessageEvent): void {
  if (event.data?.type !== 'platform-notification-click') return;
  const rawToken: unknown = event.data.token;
  const token =
    typeof rawToken === 'string' && /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i.test(rawToken)
      ? rawToken
      : undefined;
  void router.push({ name: 'universal-notifications', query: { delivery: token } });
}

onMounted(() => navigator.serviceWorker?.addEventListener('message', onPushClick));
onUnmounted(() => {
  navigator.serviceWorker?.removeEventListener('message', onPushClick);
  notifications.setScope(null, undefined);
});

watch(
  () => route.fullPath,
  () => {
    notifications.panelOpen = false;
  },
);

watch(
  [() => adminAuth.isAuthenticated, coreAdminSessionEpoch],
  async ([authed], _previous, onCleanup) => {
    if (authed) {
      const unsubscribe = operations.initRealtime();
      let active = true;
      onCleanup(() => {
        active = false;
        unsubscribe();
      });
      await operations.ensureOrganization();
      if (!active) return;
      void operations.syncOperations().catch(() => undefined);
    } else {
      operations.reset();
    }
  },
  { immediate: true },
);

watch(
  () => operations.organizationId,
  (nextOrg, prevOrg) => {
    if (nextOrg && coreAdminSession.accessToken()) {
      void realtimeClient.connect(nextOrg);
    } else {
      realtimeClient.disconnect(false);
    }
    if (nextOrg && prevOrg && nextOrg !== prevOrg) {
      mediaController.reset();
    }
  },
  { flush: 'sync', immediate: true },
);
</script>

<template>
  <CommandPalette />
  <OperationsCenterDrawer />
  <AppDialog
    v-if="notifications.scope"
    v-model="notifications.panelOpen"
    :title="$t('nav.notifications')"
    size="l"
  >
    <NotificationsCenterView
      :organization-id="notifications.scope.organizationId"
      :person-id="notifications.scope.personId"
      :parent-student-id="notifications.scope.studentId"
      :education="isEducation"
      :student="studentMode"
    />
    <template #footer>
      <AppButton
        :to="historyPath"
        variant="secondary"
        @click="notifications.panelOpen = false"
      >
        {{ $t('workspace.notificationsHistory') }}
      </AppButton>
    </template>
  </AppDialog>
  <UndoToastHost />
  <GlobalMediaHost />
  <GlobalMiniPlayer />
</template>
