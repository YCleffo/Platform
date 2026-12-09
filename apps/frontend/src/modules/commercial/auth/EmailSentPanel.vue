<script setup lang="ts">
import { RouterLink, type RouteLocationRaw } from 'vue-router';
import { MailCheck } from '@/shared/ui/icons';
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
      <span class="email-sent__icon">
        <MailCheck
          :size="28"
          aria-hidden="true"
        />
      </span>
    </template>
    <div class="email-sent__body">
      <p role="status">{{ message }}</p>
      <slot />
      <RouterLink :to="loginTo">{{ $t('nav.login') }}</RouterLink>
    </div>
  </AppFormShell>
</template>

<style scoped>
.email-sent__icon {
  display: grid;
  place-items: center;
  inline-size: var(--space-48);
  block-size: var(--space-48);
  border-radius: var(--radius-badge-module-tile);
  background: var(--success-soft);
  color: var(--success);
  transition: var(--theme-transition);
}

.email-sent__body {
  display: grid;
  gap: var(--space-12);
  text-align: center;
}

.email-sent__body p {
  margin: 0;
}
</style>
