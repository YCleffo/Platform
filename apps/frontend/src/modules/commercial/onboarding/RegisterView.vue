<script setup lang="ts">
import { computed, ref } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import { useAuthStore } from '@/core/auth/authStore';
import { useAsyncAction } from '@/shared/composables/useAsyncAction';
import { useForm } from '@/shared/composables/useForm';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { email as emailRule } from '@/shared/validation/rules';
import { i18n } from '@/shared/i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppFormShell from '@/shared/ui/surfaces/AppFormShell.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import EmailSentPanel from '../auth/EmailSentPanel.vue';

const auth = useAuthStore();
const route = useRoute();
const redirectTarget = computed(() =>
  typeof route.query.redirect === 'string' ? route.query.redirect : null,
);
const toast = useToast();
const { t, locale } = i18n.global;

const registered = ref(false);
const resending = ref(false);

const form = useForm({
  initial: { email: '' },
  fields: {
    email: { id: 'register-email', rules: [emailRule] },
  },
});

const { submitting, message, run } = useAsyncAction(async () => {
  await auth.register(form.values.email.trim(), locale.value);
  registered.value = true;
});

async function onSubmit(): Promise<void> {
  if (!form.validate()) {
    return;
  }
  await run();
}

async function resend(): Promise<void> {
  if (resending.value || form.values.email === '') {
    return;
  }
  resending.value = true;
  try {
    await auth.resendVerification(form.values.email.trim());
    toast.show(t('auth.resendPageSuccess'), 'success');
  } catch (err) {
    const text = resolveErrorMessage(err);
    if (text !== '') {
      toast.show(text, 'error');
    }
  } finally {
    resending.value = false;
  }
}
</script>

<template>
  <EmailSentPanel
    v-if="registered"
    :message="$t('auth.registerSuccess')"
    :login-to="{ name: 'login', query: redirectTarget ? { redirect: redirectTarget } : {} }"
  >
    <div class="register__resend">
      <p class="register__hint">{{ $t('auth.resendTitle') }}</p>
      <AppButton
        leading-icon="mail"
        variant="secondary"
        :loading="resending"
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
    :title="$t('auth.signUp')"
    :error="message"
    :submitting="submitting"
    @submit="onSubmit"
  >
    <template #form>
      <AppInput
        id="register-email"
        :disabled="submitting"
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
        {{ $t('auth.register') }}
      </AppButton>
    </template>
    <template #form-footer>
      <p>
        {{ $t('auth.haveAccount') }}
        <RouterLink
          :to="{ name: 'login', query: redirectTarget ? { redirect: redirectTarget } : {} }"
        >
          {{ $t('nav.login') }}
        </RouterLink>
      </p>
      <p>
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
