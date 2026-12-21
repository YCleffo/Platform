<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { sessionEpoch } from '@/core/auth/session';
import { useMfaEnrollment } from './useMfaEnrollment';
import { useSensitiveAction } from '@/shared/composables/useSensitiveAction';
import ReauthenticateDialog from './ReauthenticateDialog.vue';
import AppRecoveryCodes from '@/shared/ui/surfaces/AppRecoveryCodes.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppMfaCodeForm from '@/shared/ui/settings/AppMfaCodeForm.vue';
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
    :title="$t(recoveryCodes.length ? 'security.recoveryTitle' : 'security.mfaSetupTitle')"
    :confirm-close="recoveryCodes.length ? 'sensitive' : false"
    :persistent="busy || enrollmentLoading"
  >
    <AppRecoveryCodes
      v-if="recoveryCodes.length"
      :codes="recoveryCodes"
      @done="done"
    />
    <AppMfaCodeForm
      v-else-if="setup"
      v-model="code"
      code-id="totp-code"
      :setup="{ uri: setup.otpauth_uri, secret: setup.secret }"
      :submitting="busy"
      :action-error="errorText"
      @submit="confirm"
    />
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
