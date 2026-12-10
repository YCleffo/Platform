<script setup lang="ts">
import { useRoute, useRouter } from 'vue-router';
import CoreSignInView from '@/modules/admin/CoreSignInView.vue';
import { safeEducationRedirect } from './contexts';
import { useEducationI18n } from './i18n';

const route = useRoute();
const router = useRouter();
const { t } = useEducationI18n();
async function openEducation(): Promise<void> {
  const target = typeof route.query.redirect === 'string' ? route.query.redirect : '';
  // The destination owns its context read. Do not fetch it on the sign-in form as well.
  await router.replace(safeEducationRedirect(target) ?? { name: 'education-contexts' });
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
