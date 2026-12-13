<script setup lang="ts">
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { useEducationFeedback } from './resources';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { onMounted, onScopeDispose, ref, shallowRef } from 'vue';
import { useRouter } from 'vue-router';
import { useEducationI18n } from './i18n';
import { educationApi } from './api';
import { educationContexts, educationLanding } from './contexts';
import type { EducationContext } from './educationTypes';
import { coreAdminSession } from '@/core/admin/session';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
const { stateError } = useEducationFeedback();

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
  <AppPage width="narrow">
    <template #header>
      <AppPageHeader :title="t('education.chooseContext')" />
    </template>
    <AppContentState
      :loading="loading"
      v-bind="stateError(error)"
      retry
      @retry="refresh"
    />
    <nav
      v-if="data"
      class="app-field-stack"
      :aria-label="t('education.chooseContext')"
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
    <AppButton
      variant="ghost"
      @click="auth.logout().then(() => router.replace('/education/login'))"
    >
      {{ t('education.signOut') }}
    </AppButton>
  </AppPage>
</template>
