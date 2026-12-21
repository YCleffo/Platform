<script setup lang="ts">
import { useRoute, useRouter } from 'vue-router';
import CoreSignInView from '@/modules/admin/CoreSignInView.vue';
import { safeEducationRedirect } from './contexts';

const route = useRoute();
const router = useRouter();
async function openEducation(): Promise<void> {
  const target = typeof route.query.redirect === 'string' ? route.query.redirect : '';
  // The destination owns its context read. Do not fetch it on the sign-in form as well.
  await router.replace(safeEducationRedirect(target) ?? { name: 'education-contexts' });
}
</script>

<template>
  <CoreSignInView
    field-prefix="education"
    :external-providers="false"
    :on-signed-in="openEducation"
  />
</template>
