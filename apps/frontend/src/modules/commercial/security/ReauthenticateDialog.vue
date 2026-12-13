<script setup lang="ts">
import { computed, nextTick, onScopeDispose, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { commercialAuth } from '@/core/api';
import { sessionEpoch } from '@/core/auth/session';
import { useCommercialSessionRead } from '@/core/auth/useCommercialSessionRead';
import { ApiError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppIdentityConfirmationDialog from '@/shared/ui/overlays/AppIdentityConfirmationDialog.vue';
import AppMfaFields from '@/shared/ui/fields/AppMfaFields.vue';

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
const mfaFields = ref<InstanceType<typeof AppMfaFields> | null>(null);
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

function rejectCode(): void {
  codeError.value = t('auth.mfaInvalid');
  const request = generation;
  // The server can reveal the challenge for the first time. Wait for enabled inputs.
  void nextTick(() => {
    if (request === generation && open.value && codeError.value) mfaFields.value?.focus();
  });
}

async function submit(): Promise<void> {
  if (submitting.value) {
    return;
  }
  formError.value = null;
  passwordError.value = null;
  codeError.value = null;
  const hasCode = mode.value === 'totp' && code.value.trim() !== '';
  const hasRecovery = mode.value === 'recovery' && recoveryCode.value.trim() !== '';
  if (mfaEnabled.value && !hasCode && !hasRecovery) {
    rejectCode();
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
      } else if (failure.code === 'mfa_code_invalid' || failure.code === 'mfa_method_required') {
        // The status probe may have failed while MFA is actually enabled; reveal the code field.
        if (failure.code === 'mfa_method_required') mfaOverride.value = true;
        rejectCode();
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
  <AppIdentityConfirmationDialog
    v-model="open"
    v-model:password="password"
    password-id="reauth-password"
    :recovery-to="{ name: 'password-reset-request' }"
    :description="$t('security.reauthDescription')"
    :persistent="submitting"
    :submitting="submitting"
    :password-error="passwordError"
    :action-error="formError ?? codeError"
    :submit-label="$t('security.reauthButton')"
    @submit="submit"
  >
    <AppMfaFields
      v-if="mfaEnabled"
      ref="mfaFields"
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
  </AppIdentityConfirmationDialog>
</template>
