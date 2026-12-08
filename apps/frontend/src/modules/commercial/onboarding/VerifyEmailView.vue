<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { CircleAlert, CircleCheck, LoaderCircle } from '@/shared/ui/icons';
import { useAuthStore } from '@/core/auth/authStore';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppFormShell from '@/shared/ui/surfaces/AppFormShell.vue';

const auth = useAuthStore();
const route = useRoute();
const router = useRouter();
const { t } = useI18n();

const state = ref<'loading' | 'success' | 'error'>('loading');
const errorMessage = ref('');

onMounted(async () => {
  const token = typeof route.query.token === 'string' ? route.query.token : '';
  if (token === '') {
    state.value = 'error';
    errorMessage.value = t('auth.verifyTokenMissing');
    return;
  }
  try {
    await auth.verifyEmail(token);
    state.value = 'success';
  } catch (err) {
    state.value = 'error';
    errorMessage.value = resolveErrorMessage(err);
  }
});
</script>

<template>
  <div class="verify-view">
    <AppFormShell
      v-if="state === 'loading'"
      :title="$t('auth.verifyTitle')"
      :subtitle="$t('auth.verifyIntro')"
      centered
      role="status"
      aria-live="polite"
    >
      <template #icon>
        <span class="verify-view__icon verify-view__icon--loading">
          <LoaderCircle
            :size="28"
            aria-hidden="true"
          />
        </span>
      </template>
    </AppFormShell>

    <AppFormShell
      v-else-if="state === 'success'"
      :title="$t('auth.verifySuccess')"
      :subtitle="$t('auth.verifySuccessText')"
      centered
    >
      <template #icon>
        <span class="verify-view__icon verify-view__icon--success">
          <CircleCheck
            :size="28"
            aria-hidden="true"
          />
        </span>
      </template>
      <AppButton
        block
        @click="router.push({ name: 'login' })"
      >
        {{ $t('nav.login') }}
      </AppButton>
    </AppFormShell>

    <AppFormShell
      v-else
      :title="$t('auth.verifyFailed')"
      :error="errorMessage"
      centered
    >
      <template #icon>
        <span class="verify-view__icon verify-view__icon--error">
          <CircleAlert
            :size="28"
            aria-hidden="true"
          />
        </span>
      </template>
      <div class="verify-view__actions">
        <RouterLink
          class="verify-view__link"
          :to="{ name: 'resend-verification' }"
        >
          {{ $t('auth.resend') }}
        </RouterLink>
        <RouterLink
          class="verify-view__link"
          :to="{ name: 'login' }"
        >
          {{ $t('nav.login') }}
        </RouterLink>
      </div>
    </AppFormShell>
  </div>
</template>

<style scoped>
.verify-view__icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 56px;
  height: 56px;
  border-radius: var(--radius-badge-module-tile);
}

.verify-view__icon--loading {
  background: var(--accent-soft);
  color: var(--accent-text);
  transition: var(--theme-transition);
}

.verify-view__icon--success {
  background: var(--success-soft);
  color: var(--success);
  transition: var(--theme-transition);
}

.verify-view__icon--error {
  background: var(--danger-soft);
  color: var(--danger);
  transition: var(--theme-transition);
}

.verify-view__actions {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: var(--space-16);
}

.verify-view__link {
  font-size: var(--type-body-medium-emphasis-size);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  line-height: var(--type-body-medium-emphasis-line);
  font-weight: var(--type-body-medium-emphasis-weight);
}
</style>
