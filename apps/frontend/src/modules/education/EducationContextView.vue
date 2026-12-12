<script setup lang="ts">
import AppCenteredPage from '@/shared/ui/pages/AppCenteredPage.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppFormShell from '@/shared/ui/surfaces/AppFormShell.vue';
import { onMounted, onScopeDispose, ref, shallowRef } from 'vue';
import { useRouter } from 'vue-router';
import { useEducationI18n } from './i18n';
import { educationApi } from './api';
import { educationContexts, educationLanding } from './contexts';
import type { EducationContext } from './api';
import { coreAdminSession } from '@/core/admin/session';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import EducationState from './EducationState.vue';
const { t } = useEducationI18n();
const router = useRouter();
const auth = useAdminAuthStore();
const data = shallowRef<EducationContext | null>(null);
const error = shallowRef<unknown>(null);
const loading = ref(false);
let controller: AbortController | null = null;
async function refresh(): Promise<void> {
  controller?.abort();
  const request = new AbortController();
  controller = request;
  const epoch = coreAdminSession.epoch();
  data.value = null;
  error.value = null;
  loading.value = true;
  try {
    const context = await educationApi.context(request.signal);
    if (request.signal.aborted || epoch !== coreAdminSession.epoch()) return;
    data.value = context;
    const landing = educationLanding(context);
    if (landing !== '/education/contexts') await router.replace(landing);
  } catch (failure) {
    if (!request.signal.aborted && epoch === coreAdminSession.epoch()) error.value = failure;
  } finally {
    if (!request.signal.aborted && epoch === coreAdminSession.epoch()) loading.value = false;
  }
}
onMounted(() => {
  void refresh();
});
onScopeDispose(() => {
  controller?.abort();
  data.value = null;
});
</script>
<template>
  <AppCenteredPage>
    <AppCard
      as="section"
      class="edu-login-card"
      padding="large"
    >
      <p class="app-brand-title">{{ $t('moduleNames.education') }}</p>
      <AppFormShell :title="t('education.chooseContext')">
        <EducationState
          :loading="loading"
          :error="error"
          @retry="refresh"
        />
        <nav
          v-if="data"
          class="app-field-stack"
        >
          <AppButton
            v-for="choice in educationContexts(data)"
            :key="choice.kind"
            :to="choice.path"
            variant="soft"
          >
            {{ t(`education.context${choice.kind}`) }}
          </AppButton>
          <RouterLink
            to="/parent/activate"
            class="app-compact-link"
          >
            {{ t('education.activateParentInvitation') }}
          </RouterLink>
        </nav>
      </AppFormShell>
      <p>
        <button
          type="button"
          class="app-compact-link"
          @click="auth.logout().then(() => router.replace('/education/login'))"
        >
          {{ t('education.signOut') }}
        </button>
      </p>
    </AppCard>
  </AppCenteredPage>
</template>

<style scoped>
.edu-login-card {
  width: min(100%, 440px);
  display: grid;
  gap: var(--gap-xl);
}
</style>
