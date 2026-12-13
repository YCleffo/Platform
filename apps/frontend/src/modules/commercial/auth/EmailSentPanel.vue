<script setup lang="ts">
import { RouterLink, type RouteLocationRaw } from 'vue-router';
import { MailCheck } from '@/shared/ui/icons';
import AppStatusIcon from '@/shared/ui/feedback/AppStatusIcon.vue';
import AppFormShell from '@/shared/ui/surfaces/AppFormShell.vue';

withDefaults(defineProps<{ message: string; loginTo?: RouteLocationRaw }>(), {
  loginTo: () => ({ name: 'login' }),
});
</script>

<template>
  <AppFormShell
    :title="$t('auth.checkEmail')"
    centered
  >
    <template #icon>
      <AppStatusIcon
        state="success"
        :icon="MailCheck"
      />
    </template>
    <div class="email-sent__body">
      <p role="status">{{ message }}</p>
      <slot />
      <RouterLink :to="loginTo">{{ $t('nav.login') }}</RouterLink>
    </div>
  </AppFormShell>
</template>

<style scoped>
.email-sent__body {
  display: grid;
  gap: var(--space-12);
  text-align: center;
}

.email-sent__body p {
  margin: 0;
}
</style>
