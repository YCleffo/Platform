<script setup lang="ts">
import { onBeforeUnmount } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import CoreSignInView from '@/modules/admin/CoreSignInView.vue';
import { educationApi } from './api';
import { educationLanding, isEducationActivationTarget, safeEducationRedirect } from './contexts';
import { useEducationI18n } from './i18n';

const route = useRoute();
const router = useRouter();
const { t } = useEducationI18n();
const controller = new AbortController();
onBeforeUnmount(() => controller.abort());

async function openEducation(): Promise<void> {
  const target = typeof route.query.redirect === 'string' ? route.query.redirect : '';
  // Existing Core accounts gain Education permissions after accepting an invitation.
  if (isEducationActivationTarget(target)) {
    await router.replace(target);
    return;
  }
  const context = await educationApi.context(controller.signal);
  if (!controller.signal.aborted) {
    await router.replace(safeEducationRedirect(target) ?? educationLanding(context));
  }
}
</script>

<template>
  <CoreSignInView
    :title="t('education.loginTitle')"
    field-prefix="education"
    :additional-methods="false"
    :on-signed-in="openEducation"
  />
</template>
