<script setup lang="ts">
import { ref } from 'vue';
import { RouterLink } from 'vue-router';
import { useAuthStore } from '@/core/auth/authStore';
import { useAsyncAction } from '@/shared/composables/useAsyncAction';
import { useForm } from '@/shared/composables/useForm';
import { email as emailRule } from '@/shared/validation/rules';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppFormShell from '@/shared/ui/surfaces/AppFormShell.vue';
import EmailSentPanel from './EmailSentPanel.vue';

const props = defineProps<{ purpose: 'verification' | 'password' }>();
const auth = useAuthStore();
const sent = ref(false);
// Each purpose is its own named auth route and has its own form instance.
const flows = {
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

async function submit(): Promise<void> {
  if (form.validate()) await run();
}
</script>

<template>
  <EmailSentPanel
    v-if="sent"
    :message="$t(flow.acknowledgement)"
  />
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
      <RouterLink :to="{ name: 'login' }">{{ $t('nav.login') }}</RouterLink>
    </template>
  </AppFormShell>
</template>
