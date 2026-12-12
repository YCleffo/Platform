<script setup lang="ts">
import { computed, onScopeDispose, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { commercialAuth } from '@/core/api';
import { sessionEpoch } from '@/core/auth/session';
import { useCommercialSessionRead } from '@/core/auth/useCommercialSessionRead';
import { ApiError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppMfaFields from '@/shared/ui/fields/AppMfaFields.vue';
import AppPasswordInput from '@/shared/ui/fields/AppPasswordInput.vue';

const open = defineModel<boolean>({ default: false });

const emit = defineEmits<{
  authenticated: [];
  cancelled: [];
}>();

const { t } = useI18n();

const status = useCommercialSessionRead((signal) => commercialAuth.mfaStatus(signal));
const mfaOverride = ref<boolean | null>(null);
const mfaEnabled = computed(() => mfaOverride.value ?? status.data.value?.enabled ?? false);
const password = ref('');
const mode = ref<'totp' | 'recovery'>('totp');
const code = ref('');
const recoveryCode = ref('');
const submitting = ref(false);
const formError = ref<string | null>(null);
const passwordError = ref<string | null>(null);
const codeError = ref<string | null>(null);
let succeeded = false;
let generation = 0;
onScopeDispose(() => {
  generation += 1;
});

watch(
  open,
  (value, previous) => {
    generation += 1;
    password.value = '';
    code.value = '';
    recoveryCode.value = '';
    status.clear();
    if (value) {
      succeeded = false;
      mode.value = 'totp';
      submitting.value = false;
      formError.value = null;
      passwordError.value = null;
      codeError.value = null;
      mfaOverride.value = null;
      // A failed status probe still permits a password attempt; the API can request MFA.
      void status.load();
      return;
    }
    if (previous && !succeeded) {
      emit('cancelled');
    }
  },
  { immediate: true, flush: 'sync' },
);

watch(
  sessionEpoch,
  () => {
    open.value = false;
  },
  { flush: 'sync' },
);

async function submit(): Promise<void> {
  if (submitting.value) {
    return;
  }
  formError.value = null;
  passwordError.value = null;
  codeError.value = null;
  if (password.value === '') {
    passwordError.value = t('validation.required');
    return;
  }
  const hasCode = mode.value === 'totp' && code.value.trim() !== '';
  const hasRecovery = mode.value === 'recovery' && recoveryCode.value.trim() !== '';
  if (mfaEnabled.value && !hasCode && !hasRecovery) {
    codeError.value = t('auth.mfaInvalid');
    return;
  }
  submitting.value = true;
  const request = generation;
  try {
    await commercialAuth.reauthenticate({
      password: password.value,
      code: hasCode ? code.value.trim() : undefined,
      recoveryCode: hasRecovery ? recoveryCode.value.trim() : undefined,
    });
    if (request !== generation || !open.value) return;
    succeeded = true;
    open.value = false;
    emit('authenticated');
  } catch (failure) {
    if (request !== generation || !open.value) return;
    if (failure instanceof ApiError) {
      if (failure.code === 'invalid_credentials' || failure.code === 'current_password_invalid') {
        passwordError.value = t('auth.invalidCredentials');
      } else if (failure.code === 'mfa_code_invalid') {
        codeError.value = t('auth.mfaInvalid');
      } else if (failure.code === 'mfa_method_required') {
        // The status probe may have failed while MFA is actually enabled; reveal the code field.
        mfaOverride.value = true;
        codeError.value = t('auth.mfaInvalid');
      } else if (failure.code === 'mfa_not_enabled') {
        mfaOverride.value = false;
        formError.value = resolveErrorMessage(failure);
      } else {
        formError.value = resolveErrorMessage(failure);
      }
    } else {
      formError.value = resolveErrorMessage(failure);
    }
  } finally {
    if (request === generation) submitting.value = false;
  }
}
</script>

<template>
  <AppDialog
    v-model="open"
    :title="$t('security.reauthTitle')"
    :description="$t('security.reauthDescription')"
    :persistent="submitting"
  >
    <AppFormPage
      width="full"
      :native-validation="false"
      :submitting="submitting"
      :action-error="formError ?? codeError"
      :submit-label="$t('security.reauthButton')"
      @submit="submit"
      @cancel="open = false"
    >
      <AppPasswordInput
        id="reauth-password"
        v-model="password"
        :label="$t('auth.password')"
        :error="passwordError ?? undefined"
        autocomplete="current-password"
        autofocus
        required
      />

      <AppMfaFields
        v-if="mfaEnabled"
        v-model:mode="mode"
        v-model:code="code"
        v-model:recovery="recoveryCode"
        totp-id="reauth-code"
        recovery-id="reauth-recovery"
        :autofocus="false"
        :disabled="submitting"
        :invalid="Boolean(codeError)"
        @edit="codeError = null"
      />
    </AppFormPage>
  </AppDialog>
</template>
