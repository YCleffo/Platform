<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';

import { useAuthStore } from '@/core/auth/authStore';
import { ApiError } from '@/shared/api/errors';
import { useAsyncAction } from '@/shared/composables/useAsyncAction';
import { useForm } from '@/shared/composables/useForm';
import { password as passwordRule, required } from '@/shared/validation/rules';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppStatusIcon from '@/shared/ui/feedback/AppStatusIcon.vue';
import AppFormShell from '@/shared/ui/surfaces/AppFormShell.vue';
import AppPasswordInput from '@/shared/ui/fields/AppPasswordInput.vue';

const props = defineProps<{ purpose: 'verification' | 'password' }>();
const verification = computed(() => props.purpose === 'verification');
const auth = useAuthStore();
const route = useRoute();
const router = useRouter();
const token = computed(() => (typeof route.query.token === 'string' ? route.query.token : ''));
const verified = ref(false);
const passwordId = verification.value ? 'verify-password' : 'reset-password';
const confirmationId = passwordId + '-confirm';
let request: AbortController | undefined;

const form = useForm({
  initial: { password: '', confirmation: '' },
  fields: {
    password: { id: passwordId, rules: [passwordRule] },
    confirmation: { id: confirmationId, rules: [required] },
  },
});

const { submitting, error, message, run, clearError } = useAsyncAction(async () => {
  const controller = new AbortController();
  request = controller;
  try {
    if (verification.value) {
      await auth.verifyEmail(token.value, form.values.password, controller.signal);
    } else {
      await auth.confirmPasswordReset(token.value, form.values.password, controller.signal);
    }
    if (controller.signal.aborted) return;
    form.reset();
    if (verification.value) {
      verified.value = true;
      const query = { ...route.query };
      delete query.token;
      await router.replace({ query });
    } else {
      await router.replace({ name: 'login', query: { reset: 'success' } });
    }
  } finally {
    request = undefined;
  }
});

const invalidVerification = computed(
  () =>
    verification.value &&
    error.value instanceof ApiError &&
    ['verification_invalid', 'verification_used', 'verification_expired'].includes(
      error.value.code,
    ),
);
const newLink = computed(() =>
  verification.value ? 'resend-verification' : 'password-reset-request',
);

function clearForm(): void {
  request?.abort();
  form.reset();
  clearError();
}

watch([() => props.purpose, token], () => {
  if (verified.value && verification.value && !token.value) return;
  verified.value = false;
  clearForm();
});
onBeforeUnmount(clearForm);

async function onSubmit(): Promise<void> {
  if (!token.value || submitting.value || !form.validate()) {
    return;
  }
  if (form.values.password !== form.values.confirmation) {
    form.errors.confirmation = 'validation.passwordMismatch';
    document.getElementById(confirmationId)?.focus();
    return;
  }
  await run();
}
</script>

<template>
  <AppFormShell
    v-if="verified"
    :title="$t('auth.verifySuccess')"
    centered
  >
    <template #icon>
      <AppStatusIcon state="success" />
    </template>
    <AppButton
      leading-icon="login"
      block
      @click="router.push({ name: 'login' })"
    >
      {{ $t('nav.login') }}
    </AppButton>
  </AppFormShell>

  <AppFormShell
    v-else-if="!token || invalidVerification"
    :title="$t(verification ? 'auth.verifyFailed' : 'auth.resetFailed')"
    :error="
      invalidVerification
        ? message
        : $t(verification ? 'auth.verifyTokenMissing' : 'auth.resetTokenMissing')
    "
    centered
  >
    <template #icon>
      <AppStatusIcon state="error" />
    </template>
    <div class="reset-view__actions">
      <RouterLink
        class="reset-view__link"
        :to="{ name: newLink }"
      >
        {{ $t(verification ? 'auth.resendLink' : 'auth.requestNewLink') }}
      </RouterLink>
      <RouterLink
        class="reset-view__link"
        :to="{ name: 'login' }"
      >
        {{ $t('nav.login') }}
      </RouterLink>
    </div>
  </AppFormShell>

  <AppFormShell
    v-else
    :title="$t(verification ? 'auth.verifyTitle' : 'auth.resetTitle')"
    :error="message"
    :submitting="submitting"
    @submit="onSubmit"
  >
    <template #form>
      <p v-if="verification">{{ $t('auth.verifyIntro') }}</p>
      <AppPasswordInput
        :id="passwordId"
        :disabled="submitting"
        autofocus
        v-model="form.values.password"
        :label="$t('auth.newPassword')"
        :error="form.errors.password ? $t(form.errors.password) : undefined"
        autocomplete="new-password"
        required
      />
      <AppPasswordInput
        :id="confirmationId"
        :disabled="submitting"
        v-model="form.values.confirmation"
        :label="$t('auth.confirmPassword')"
        :error="form.errors.confirmation ? $t(form.errors.confirmation) : undefined"
        autocomplete="new-password"
        required
      />
      <AppButton
        leading-icon="check"
        type="submit"
        :loading="submitting"
        block
      >
        {{ $t(verification ? 'common.confirm' : 'auth.resetSubmit') }}
      </AppButton>
    </template>
    <template #form-footer>
      <RouterLink :to="{ name: newLink }">
        {{ $t(verification ? 'auth.resendLink' : 'auth.requestNewLink') }}
      </RouterLink>
    </template>
  </AppFormShell>
</template>

<style scoped>
.reset-view__link {
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  color: var(--text-2);
  text-align: center;
  transition: var(--theme-transition);
}

.reset-view__actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: var(--space-16);
}
</style>
