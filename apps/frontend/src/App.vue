<script setup lang="ts">
import { computed, nextTick, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AuthLayout from '@/app/layouts/AuthLayout.vue';
import { useAuthStore } from '@/core/auth/authStore';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppToast from '@/shared/ui/feedback/AppToast.vue';
import WorkspaceShellOverlays from '@/modules/workspace/WorkspaceShellOverlays.vue';
import UndoToastHost from '@/modules/workspace/UndoToastHost.vue';

const auth = useAuthStore();
const route = useRoute();
const router = useRouter();
const retrying = ref(false);
const restoreFailed = computed(
  () =>
    route.meta.requiresAuth === true &&
    !auth.isAuthenticated &&
    (auth.restoreUnavailable || retrying.value),
);

async function retrySession(): Promise<void> {
  if (retrying.value) return;
  const destination = route.fullPath;
  retrying.value = true;
  try {
    await auth.restoreBrowserSession(true);
    if (!auth.isAuthenticated && !auth.restoreUnavailable && route.fullPath === destination) {
      await router.replace({ name: 'login', query: { redirect: destination } });
    } else if (auth.isAuthenticated && route.fullPath === destination) {
      await nextTick();
      document.querySelector<HTMLElement>('main[data-route-focus]')?.focus({ preventScroll: true });
    }
  } finally {
    retrying.value = false;
  }
}
</script>

<template>
  <AuthLayout v-if="restoreFailed">
    <AppErrorState
      kind="recoverable"
      :heading-level="1"
      :title="$t('auth.sessionRestoreTitle')"
      :message="$t('auth.sessionRestoreFailed')"
    >
      <AppButton
        variant="secondary"
        :loading="retrying"
        @click="retrySession"
      >
        {{ $t('auth.retrySessionRestore') }}
      </AppButton>
    </AppErrorState>
  </AuthLayout>
  <RouterView v-else />
  <WorkspaceShellOverlays />
  <AppToast>
    <UndoToastHost />
  </AppToast>
</template>
