<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { sessionEpoch } from '@/core/auth/session';
import { useMfaEnrollment } from './useMfaEnrollment';
import { useSensitiveAction } from '@/shared/composables/useSensitiveAction';
import ReauthenticateDialog from './ReauthenticateDialog.vue';
import AppRecoveryCodes from '@/shared/ui/surfaces/AppRecoveryCodes.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppAuthenticatorSetup from '@/shared/ui/settings/AppAuthenticatorSetup.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';

const open = defineModel<boolean>({ default: false });

const emit = defineEmits<{
  enabled: [];
}>();

const {
  setup,
  recoveryCodes,
  loading: enrollmentLoading,
  error: enrollmentError,
  begin,
  confirm: confirmCode,
  reset,
} = useMfaEnrollment();

const {
  run,
  resume,
  cancel,
  reauthOpen,
  busy,
  error: actionError,
} = useSensitiveAction([open, sessionEpoch]);

const code = ref('');

const errorText = computed(() => {
  const failure = actionError.value ?? enrollmentError.value;
  return failure === null || failure === undefined ? null : resolveErrorMessage(failure);
});

watch(
  open,
  (value) => {
    if (value) {
      reset();
      code.value = '';
      void start();
    } else {
      reset();
    }
  },
  { immediate: true },
);

async function start(): Promise<void> {
  await run(async () => {
    await begin();
  });
}

function cancelReauthentication(): void {
  cancel();
  if (setup.value === null) open.value = false;
}

async function confirm(): Promise<void> {
  if (code.value.trim() === '' || busy.value) {
    return;
  }
  const completed = await run(async () => {
    await confirmCode(code.value.trim());
  });
  if (completed && recoveryCodes.value.length > 0) {
    emit('enabled');
  }
}

function done(): void {
  open.value = false;
}
</script>

<template>
  <AppDialog
    v-model="open"
    :title="$t('security.mfaSetupTitle')"
    :persistent="busy || enrollmentLoading"
  >
    <div
      v-if="recoveryCodes.length > 0"
      class="mfa-setup"
    >
      <h3 class="mfa-setup__title">{{ $t('security.recoveryTitle') }}</h3>
      <AppRecoveryCodes
        :codes="recoveryCodes"
        @done="done"
      />
    </div>

    <AppFormPage
      v-else-if="setup"
      width="full"
      :native-validation="false"
      :submitting="busy"
      :submit-disabled="!code.trim()"
      :action-error="errorText"
      :submit-label="$t('security.confirm')"
      :show-cancel="false"
      @submit="confirm"
    >
      <AppAuthenticatorSetup
        :uri="setup.otpauth_uri"
        :secret="setup.secret"
      />
      <AppInput
        id="totp-code"
        v-model="code"
        :label="$t('security.codeLabel')"
        inputmode="numeric"
        autocomplete="one-time-code"
        :disabled="busy"
      />
    </AppFormPage>

    <AppContentState
      v-else
      :loading="errorText === null"
      :error="errorText"
      :loading-lines="3"
      loading-variant="text"
      compact
      retry
      @retry="start"
    />

    <ReauthenticateDialog
      v-model="reauthOpen"
      @authenticated="resume"
      @cancelled="cancelReauthentication"
    />
  </AppDialog>
</template>

<style scoped>
.mfa-setup {
  display: flex;
  flex-direction: column;
  gap: var(--space-16);
}

.mfa-setup__title {
  font-size: var(--type-h3-size);
  letter-spacing: var(--type-h3-tracking);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  color: var(--text-1);
  transition: var(--theme-transition);
}
</style>
