<script setup lang="ts">
import { computed, defineAsyncComponent, h, onUnmounted, useTemplateRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute } from 'vue-router';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSession, coreAdminSessionEpoch } from '@/core/admin/session';
import { mediaController } from '@/shared/media/mediaController';
import GlobalMediaHost from '@/shared/media/GlobalMediaHost.vue';
import GlobalMiniPlayer from '@/shared/media/GlobalMiniPlayer.vue';
import { realtimeClient } from '@/shared/realtime/realtimeClient';
import { useOperationsCenter } from './useOperationsCenter';
import { canOpenWorkspacePage, workspaceNotificationAccess } from './workspaceAccess';
import { useCalls } from '@/modules/chat/calls/useCalls';
import { useWorkspaceAccess } from './workspaceNavigation';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { useNotifications } from '@/modules/notifications/useNotifications';
import CommandPalette from './CommandPalette.vue';
import OperationsCenterDrawer from './OperationsCenterDrawer.vue';

const adminAuth = useAdminAuthStore();
const operations = useOperationsCenter();
const access = useWorkspaceAccess();
const notifications = useNotifications();
const calls = useCalls();
const { t } = useI18n();
const CallOverlay = defineAsyncComponent(() => import('@/modules/chat/calls/CallOverlay.vue'));
const NotificationsCenterView = defineAsyncComponent({
  loader: () => import('@/modules/notifications/NotificationsCenterView.vue'),
  loadingComponent: () =>
    h(AppContentState, { loading: true, loadingVariant: 'list', compact: true }),
  errorComponent: () => h(AppContentState, { error: t('errors.network'), compact: true }),
});
const notificationPreview =
  useTemplateRef<InstanceType<typeof NotificationsCenterView>>('notification-preview');
const route = useRoute();
const parentMode = computed(() => Boolean(route.meta.notificationStudent));
const parentStudent = computed(() => {
  const child = route.meta.notificationStudent?.();
  return child && child.organizationId === operations.organizationId ? child : null;
});
const realtimeAllowed = computed(
  () => operations.availableModules.includes('realtime') && adminAuth.can('realtime.connect'),
);
const studentMode = computed(() => route.path.startsWith('/student/'));
const isEducation = computed(
  () => studentMode.value || route.matched.some(({ meta }) => meta.requiresEducationAuth),
);
// The login form authenticates before routing to the selected school or child.
const layoutSelectsOrganization = computed(
  () => isEducation.value || parentMode.value || route.name === 'education-login',
);
watch(layoutSelectsOrganization, (active) => operations.setLayoutSelection(active), {
  immediate: true,
  flush: 'sync',
});
const parentStudentId = computed(() => parentStudent.value?.id);
const historyPath = computed(() =>
  parentMode.value
    ? {
        path: '/parent/notifications',
        query: {
          child: parentStudent.value?.id,
          organization: parentStudent.value?.organizationId,
        },
      }
    : studentMode.value
      ? '/student/notifications'
      : isEducation.value
        ? '/notifications'
        : '/notifications-center',
);

watch(
  [
    () => operations.organizationId,
    () => adminAuth.identity?.account.personId,
    coreAdminSessionEpoch,
    parentMode,
    parentStudentId,
    () => workspaceNotificationAccess(access.value),
  ],
  ([organizationId, personId, , parent, studentId, availability]) => {
    const scope =
      organizationId && personId && availability === 'available' && (!parent || studentId)
        ? { organizationId, personId, studentId }
        : null;
    notifications.setScope(scope, coreAdminSession.sessionId());
  },
  { immediate: true },
);

watch(
  [
    () => operations.organizationId,
    () => adminAuth.identity?.account.personId,
    coreAdminSessionEpoch,
    parentMode,
    parentStudentId,
    () => canOpenWorkspacePage('universal-chat', access.value) && realtimeAllowed.value,
    () => operations.capabilities?.features['chat.calls.audio'] === true,
    () => operations.capabilities?.features['chat.calls.video'] === true,
  ],
  ([organizationId, personId, epoch, parent, studentId, allowed, audio, video]) => {
    const scope =
      organizationId && personId && allowed && (!parent || studentId)
        ? {
            organizationId,
            personId,
            context: studentId ? { type: 'student', id: studentId } : undefined,
          }
        : null;
    calls.setScope(scope, epoch, { audio, video });
  },
  { immediate: true, flush: 'sync' },
);

onUnmounted(() => {
  calls.setScope(null, coreAdminSessionEpoch.value);
  notifications.setScope(null, undefined);
});

watch(
  () => route.fullPath,
  () => {
    notifications.panelAnchor = null;
  },
);

watch(
  [() => adminAuth.isAuthenticated, coreAdminSessionEpoch, layoutSelectsOrganization],
  async ([authed]) => {
    if (authed) {
      // Selection and permission changes are synchronized by the operations store.
      await operations.ensureOrganization().catch(() => undefined);
    } else {
      operations.reset();
    }
  },
  { immediate: true },
);

watch(
  [() => operations.organizationId, realtimeAllowed, coreAdminSessionEpoch],
  ([nextOrg, allowed], [prevOrg]) => {
    if (nextOrg && allowed && coreAdminSession.accessToken()) {
      void realtimeClient.connect(nextOrg);
    } else {
      realtimeClient.disconnect(false);
    }
    if (prevOrg && nextOrg !== prevOrg) {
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
    :model-value="!!notifications.panelAnchor"
    :anchor="notifications.panelAnchor"
    anchor-align="end"
    :title="$t('nav.notifications')"
    size="s"
    @update:model-value="notifications.panelAnchor = null"
  >
    <NotificationsCenterView
      ref="notification-preview"
      preview
      :organization-id="notifications.scope.organizationId"
      :person-id="notifications.scope.personId"
      :parent-student-id="notifications.scope.studentId"
      :timezone="adminAuth.identity?.timezone || undefined"
      :education="isEducation"
      :student="studentMode"
    />
    <template #footer>
      <AppButton
        :to="historyPath"
        variant="secondary"
        @click="notifications.panelAnchor = null"
      >
        {{ $t('workspace.notificationsViewAll') }}
      </AppButton>
      <AppButton
        :loading="notificationPreview?.markingAllRead"
        :disabled="!notificationPreview?.unreadCount"
        data-testid="notif-preview-mark-all-read"
        @click="notificationPreview?.markAllRead()"
      >
        {{ $t('workspace.notificationsMarkAllRead') }}
      </AppButton>
    </template>
  </AppDialog>
  <GlobalMediaHost />
  <GlobalMiniPlayer />
  <CallOverlay v-if="calls.visible" />
</template>
