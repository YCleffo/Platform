<script setup lang="ts">
import { computed, ref } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import { useAuthStore } from '@/core/auth/authStore';
import { useAsyncAction } from '@/shared/composables/useAsyncAction';
import { useForm } from '@/shared/composables/useForm';
import { useToast } from '@/shared/composables/useToast';
import { i18n } from '@/shared/i18n';
import { email as emailRule } from '@/shared/validation/rules';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppFormShell from '@/shared/ui/surfaces/AppFormShell.vue';
import EmailSentPanel from './EmailSentPanel.vue';

const props = defineProps<{ purpose: 'registration' | 'verification' | 'password' }>();
const auth = useAuthStore();
const route = useRoute();
const toast = useToast();
const registration = props.purpose === 'registration';
const loginTo = computed(() =>
  registration && typeof route.query.redirect === 'string' && route.query.redirect
    ? { name: 'login', query: { redirect: route.query.redirect } }
    : { name: 'login' },
);
const sent = ref(false);
// Each purpose is its own named auth route and has its own form instance.
const flows = {
  registration: {
    fieldId: 'register-email',
    title: 'auth.signUp',
    label: 'auth.register',
    acknowledgement: 'auth.registerSuccess',
    send: (email: string) => auth.register(email, i18n.global.locale.value),
  },
  verification: {
    fieldId: 'resend-email',
    title: 'auth.resendPageTitle',
    label: 'auth.resendPageSubmit',
    acknowledgement: 'auth.resendPageSuccess',
    send: auth.resendVerification,
  },
  password: {
    fieldId: 'reset-request-email',
    title: 'auth.forgotTitle',
    label: 'auth.requestReset',
    acknowledgement: 'auth.resetRequestSuccess',
    send: auth.requestPasswordReset,
  },
} as const;
const flow = flows[props.purpose];
const form = useForm({
  initial: { email: '' },
  fields: { email: { id: flow.fieldId, rules: [emailRule] } },
});
const { submitting, message, run } = useAsyncAction(async () => {
  await flow.send(form.values.email.trim());
  sent.value = true;
});
const resending = useAsyncAction(() => auth.resendVerification(form.values.email.trim()));

async function resend(): Promise<void> {
  if (resending.submitting.value || !form.values.email.trim()) return;
  if (await resending.run()) {
    toast.show(i18n.global.t('auth.resendPageSuccess'), 'success');
  } else if (resending.message.value) {
    toast.show(resending.message.value, 'error');
  }
}

async function submit(): Promise<void> {
  if (form.validate()) await run();
}
</script>

<template>
  <EmailSentPanel
    v-if="sent"
    :message="$t(flow.acknowledgement)"
    :login-to="loginTo"
  >
    <div
      v-if="registration"
      class="register__resend"
    >
      <p class="register__hint">{{ $t('auth.resendTitle') }}</p>
      <AppButton
        leading-icon="mail"
        variant="secondary"
        :loading="resending.submitting.value"
        :disabled="form.values.email === ''"
        block
        @click="resend"
      >
        {{ $t('auth.resend') }}
      </AppButton>
    </div>
  </EmailSentPanel>
  <AppFormShell
    v-else
    :title="$t(flow.title)"
    :error="message"
    :submitting="submitting"
    @submit="submit"
  >
    <template #form>
      <AppInput
        :id="flow.fieldId"
        :disabled="registration && submitting"
        autofocus
        v-model="form.values.email"
        :label="$t('auth.email')"
        :error="form.errors.email ? $t(form.errors.email) : undefined"
        type="email"
        autocomplete="email"
        inputmode="email"
        required
      />
      <AppButton
        leading-icon="check"
        type="submit"
        :loading="submitting"
        block
      >
        {{ $t(flow.label) }}
      </AppButton>
    </template>
    <template #form-footer>
      <p>
        {{ registration ? $t('auth.haveAccount') : '' }}
        <RouterLink :to="loginTo">{{ $t('nav.login') }}</RouterLink>
      </p>
      <p v-if="registration">
        <RouterLink :to="{ name: 'resend-verification' }">{{ $t('auth.resendLink') }}</RouterLink>
      </p>
    </template>
  </AppFormShell>
</template>

<style scoped>
.register__resend {
  display: grid;
  gap: var(--space-12);
  width: 100%;
}

.register__hint {
  font-size: var(--type-body-medium-size);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-weight);
  color: var(--text-2);
  transition: var(--theme-transition);
}
</style>
