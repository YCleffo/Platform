<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import CoreSignInView from '@/modules/admin/CoreSignInView.vue';
import { platformRedirect } from '@/app/router/redirect';
import { useAuthStore } from '@/core/auth/authStore';
import { useAsyncAction } from '@/shared/composables/useAsyncAction';
import { useForm } from '@/shared/composables/useForm';
import { email as emailRule, required } from '@/shared/validation/rules';
import AppSignInForm from '@/shared/ui/surfaces/AppSignInForm.vue';

const auth = useAuthStore();
const router = useRouter();
const route = useRoute();
const redirectTarget = computed(() => platformRedirect(route.query.redirect, router));
let controller = new AbortController();
const usePasskey = ref(false);
const passkeySubmitted = ref(false);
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
  controller = new AbortController();
  if (usePasskey.value)
    await auth.loginWithPasskey(controller.signal, () => {
      passkeySubmitted.value = true;
    });
  else await auth.login(form.values.email, form.values.password, controller.signal);
  if (!active || controller.signal.aborted) {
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

async function onSubmit(passkey = false): Promise<void> {
  if (submitting.value || (!passkey && !form.validate())) return;
  usePasskey.value = passkey;
  passkeySubmitted.value = false;
  await run();
}
</script>

<template>
  <CoreSignInView v-if="route.name === 'admin-login'" />
  <AppSignInForm
    v-else
    v-model:email="form.values.email"
    v-model:password="form.values.password"
    :title="$t('auth.platformSignIn')"
    :error="message"
    email-id="login-email"
    password-id="login-password"
    :email-error="form.errors.email ? $t(form.errors.email) : undefined"
    :password-error="form.errors.password ? $t(form.errors.password) : undefined"
    passkey
    :submitting="submitting && !usePasskey"
    :disabled="submitting && usePasskey"
    :passkey-pending="submitting && usePasskey"
    :passkey-submitted="passkeySubmitted"
    @passkey="onSubmit(true)"
    @cancel-passkey="controller.abort()"
    @submit="onSubmit()"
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
      <RouterLink
        :to="{ name: 'admin-login', query: redirectTarget ? { redirect: redirectTarget } : {} }"
      >
        {{ $t('auth.organizationSignIn') }}
      </RouterLink>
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
  border: var(--control-stroke) solid var(--success);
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
