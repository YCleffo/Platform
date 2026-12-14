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
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { useNotifications } from '@/modules/notifications/useNotifications';
import { useParentWorkspace } from '@/modules/education/parent/workspace';
import CommandPalette from './CommandPalette.vue';
import OperationsCenterDrawer from './OperationsCenterDrawer.vue';

const adminAuth = useAdminAuthStore();
const operations = useOperationsCenter();
const notifications = useNotifications();
const { t } = useI18n();
const NotificationsCenterView = defineAsyncComponent({
  loader: () => import('@/modules/notifications/NotificationsCenterView.vue'),
  loadingComponent: () =>
    h(AppContentState, { loading: true, loadingVariant: 'list', compact: true }),
  errorComponent: () => h(AppContentState, { error: t('errors.network'), compact: true }),
});
const notificationPreview =
  useTemplateRef<InstanceType<typeof NotificationsCenterView>>('notification-preview');
const route = useRoute();
const family = useParentWorkspace();
const parentMode = computed(() => route.path.startsWith('/parent/'));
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
const parentStudentId = computed(() => (parentMode.value ? family.child?.id : undefined));
const historyPath = computed(() =>
  parentMode.value
    ? {
        path: '/parent/notifications',
        query: { child: family.child?.id, organization: family.child?.organizationId },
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
    () => operations.notificationsAvailable,
    () => adminAuth.isAuthenticated && adminAuth.can('notifications.use'),
  ],
  ([organizationId, personId, , parent, studentId, available, canUse]) => {
    const scope =
      organizationId && personId && canUse && available === true && (!parent || studentId)
        ? { organizationId, personId, studentId }
        : null;
    notifications.setScope(scope, coreAdminSession.sessionId());
  },
  { immediate: true },
);

onUnmounted(() => {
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
  async ([authed, , layoutSelects], _previous, onCleanup) => {
    if (authed) {
      const unsubscribe = operations.initRealtime();
      let active = true;
      onCleanup(() => {
        active = false;
        unsubscribe();
      });
      try {
        await operations.ensureOrganization();
      } catch {
        // The destination or operations drawer owns the visible retry state.
        return;
      }
      // Layout selections already synchronize operations through setOrganizationId.
      if (!active || layoutSelects) return;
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
</template>
