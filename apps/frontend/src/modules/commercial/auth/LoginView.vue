<script setup lang="ts">
import { computed, onBeforeUnmount } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { useAuthStore } from '@/core/auth/authStore';
import { useAsyncAction } from '@/shared/composables/useAsyncAction';
import { useForm } from '@/shared/composables/useForm';
import { email as emailRule, required } from '@/shared/validation/rules';
import AppSignInForm from '@/shared/ui/surfaces/AppSignInForm.vue';

const auth = useAuthStore();
const router = useRouter();
const route = useRoute();
const redirectTarget = computed(() =>
  typeof route.query.redirect === 'string' ? route.query.redirect : null,
);
const controller = new AbortController();
let active = true;

onBeforeUnmount(() => {
  active = false;
  controller.abort();
});

const form = useForm({
  initial: { email: '', password: '' },
  fields: {
    email: { id: 'login-email', rules: [emailRule] },
    password: { id: 'login-password', rules: [required] },
  },
});

const { submitting, message, run } = useAsyncAction(async () => {
  await auth.login(form.values.email, form.values.password, controller.signal);
  if (!active) {
    return;
  }
  if (auth.mfaChallenge !== null) {
    await router.push({
      name: 'mfa',
      query: redirectTarget.value !== null ? { redirect: redirectTarget.value } : {},
    });
    return;
  }
  await router.push(redirectTarget.value !== null ? redirectTarget.value : { name: 'cabinet' });
});

async function onSubmit(): Promise<void> {
  if (!form.validate()) {
    return;
  }
  await run();
}
</script>

<template>
  <AppSignInForm
    v-model:email="form.values.email"
    v-model:password="form.values.password"
    :title="$t('auth.signIn')"
    :error="message"
    email-id="login-email"
    password-id="login-password"
    :email-error="form.errors.email ? $t(form.errors.email) : undefined"
    :password-error="form.errors.password ? $t(form.errors.password) : undefined"
    :submitting="submitting"
    @submit="onSubmit"
  >
    <template #notice>
      <p
        v-if="route.query.reset === 'success'"
        class="auth-form__notice"
        role="status"
      >
        {{ $t('auth.resetSuccess') }}
      </p>
    </template>
    <template #footer>
      <RouterLink :to="{ name: 'password-reset-request' }">
        {{ $t('auth.forgotPassword') }}
      </RouterLink>
      <p>
        {{ $t('auth.noAccount') }}
        <RouterLink
          :to="{ name: 'register', query: redirectTarget ? { redirect: redirectTarget } : {} }"
        >
          {{ $t('nav.register') }}
        </RouterLink>
      </p>
    </template>
  </AppSignInForm>
</template>

<style scoped>
.auth-form__notice {
  padding: var(--space-12);
  border: 1px solid var(--success);
  border-radius: var(--radius-control-m);
  background: var(--success-soft);
  color: var(--success-text);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  transition: var(--theme-transition);
}
</style>
