<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import PublicLayout from '@/app/layouts/PublicLayout.vue';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { usePlatformSession } from '@/core/auth/platformSession';
import { useAuthStore } from '@/core/auth/authStore';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppToast from '@/shared/ui/feedback/AppToast.vue';
import WorkspaceShellOverlays from '@/modules/workspace/WorkspaceShellOverlays.vue';
import UndoToastHost from '@/modules/workspace/UndoToastHost.vue';
import SiteAnalyticsConsent from '@/modules/commercial/analytics/SiteAnalyticsConsent.vue';

const auth = useAuthStore();
const core = useAdminAuthStore();
const session = usePlatformSession();
const route = useRoute();
const router = useRouter();
const retrying = ref(false);
const analyticsPage = computed(() => {
  if (session.hasPersonalAccount || core.isAuthenticated) return '';
  if (route.name === 'catalog') return '/';
  if (route.name === 'plans') return '/plans';
  if (route.name === 'plan-detail' && /^[a-zA-Z0-9._-]{1,120}$/.test(String(route.params.code))) {
    return `/plans/${String(route.params.code)}`;
  }
  return '';
});
const needsWorkspace = computed(
  () => route.meta.requiresAdminAuth || route.meta.requiresEducationAuth,
);
const restoreFailed = computed(
  () =>
    (session.restoreBlocked && route.meta.workspaceShell === true) ||
    (route.meta.requiresAuth === true && !session.hasPersonalAccount && auth.restoreUnavailable) ||
    (needsWorkspace.value && !core.isAuthenticated && session.workspaceRestoreUnavailable) ||
    retrying.value,
);

async function retrySession(): Promise<void> {
  if (retrying.value) return;
  const destination = route.fullPath;
  retrying.value = true;
  try {
    await session.restore(true, true);
    if (route.fullPath !== destination) return;
    if (session.restoreBlocked) return;
    if (needsWorkspace.value ? core.isAuthenticated : session.hasPersonalAccount) {
      retrying.value = false;
      await nextTick();
      document.querySelector<HTMLElement>('main[data-route-focus]')?.focus({ preventScroll: true });
    } else if (
      needsWorkspace.value ? !session.workspaceRestoreUnavailable : !auth.restoreUnavailable
    ) {
      const name = session.hasChallenge ? 'admin-login' : 'login';
      await router.replace({ name, query: { redirect: destination } });
    }
  } finally {
    retrying.value = false;
  }
}
</script>

<template>
  <PublicLayout v-if="restoreFailed">
    <AppErrorState
      kind="recoverable"
      :heading-level="1"
      :title="$t('auth.sessionRestoreTitle')"
      :message="
        $t(
          session.workspaceFailure === 'rate-limited'
            ? 'errors.rate_limited'
            : 'auth.sessionRestoreFailed',
        )
      "
    >
      <AppButton
        variant="secondary"
        :loading="retrying"
        @click="retrySession"
      >
        {{ $t('auth.retrySessionRestore') }}
      </AppButton>
      <AppButton
        v-if="needsWorkspace && session.hasPersonalAccount"
        variant="ghost"
        :to="{ name: 'cabinet' }"
      >
        {{ $t('nav.cabinet') }}
      </AppButton>
      <AppButton
        v-else-if="needsWorkspace && !core.isAuthenticated"
        variant="ghost"
        :to="{ name: 'admin-login', query: { redirect: route.fullPath } }"
      >
        {{ $t('auth.organizationSignIn') }}
      </AppButton>
    </AppErrorState>
  </PublicLayout>
  <RouterView v-else />
  <SiteAnalyticsConsent
    v-if="analyticsPage && !restoreFailed"
    :page="analyticsPage"
  />
  <WorkspaceShellOverlays v-if="!session.restoreBlocked" />
  <AppToast>
    <UndoToastHost />
  </AppToast>
</template>
