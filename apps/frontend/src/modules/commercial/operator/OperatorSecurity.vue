<script setup lang="ts">
import { onBeforeUnmount, ref, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import AppRecoveryCodes from '@/shared/ui/surfaces/AppRecoveryCodes.vue';
import AppAuthenticatorSetup from '@/shared/ui/settings/AppAuthenticatorSetup.vue';
import AppPasskeys from '@/shared/ui/settings/AppPasskeys.vue';
import { createCommercialAuthApi } from '@/shared/api/commercial/auth';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import type { TotpSetup } from '@/shared/types';
import { operatorHttp, operatorEpoch } from './session';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppMfaFields from '@/shared/ui/fields/AppMfaFields.vue';
import AppPasswordInput from '@/shared/ui/fields/AppPasswordInput.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';

const { t } = useI18n();
defineProps<{ managePasskeys?: boolean }>();
const expanded = ref(false);
const passwordField = ref<InstanceType<typeof AppPasswordInput> | null>(null);
const passkeyRevision = ref(0);
const uid = useId();
const api = createCommercialAuthApi(operatorHttp);
const password = ref('');
const reauthCode = ref('');
const reauthRecoveryCode = ref('');
const setupCode = ref('');
const mode = ref<'totp' | 'recovery'>('totp');
const busy = ref(false);
const message = ref('');
const setup = ref<TotpSetup | null>(null);
const recoveryCodes = ref<string[]>([]);
let alive = true;
async function run(action: (current: () => boolean) => Promise<void>): Promise<void> {
  if (busy.value) return;
  busy.value = true;
  message.value = '';
  const epoch = operatorEpoch.value;
  const current = () => alive && epoch === operatorEpoch.value;
  try {
    await action(current);
    if (current()) message.value = t('workbench.completed');
  } catch (e) {
    if (current()) message.value = resolveErrorMessage(e);
  } finally {
    if (current()) {
      password.value = '';
      busy.value = false;
    }
  }
}
async function reauth(): Promise<void> {
  await run(async (current) => {
    const currentMode = mode.value;
    const submittedCode =
      (currentMode === 'totp' ? reauthCode.value : reauthRecoveryCode.value).trim() || undefined;
    reauthCode.value = '';
    reauthRecoveryCode.value = '';
    await api.reauthenticate({
      password: password.value,
      ...(currentMode === 'recovery' ? { recoveryCode: submittedCode } : { code: submittedCode }),
    });
    if (current()) passkeyRevision.value++;
  });
}
async function begin(): Promise<void> {
  await run(async (current) => {
    const result = await api.beginTotpSetup();
    if (!current()) return;
    setupCode.value = '';
    setup.value = result;
  });
}
async function confirm(): Promise<void> {
  if (!setup.value) return;
  const factor = setup.value.factor_id;
  await run(async (current) => {
    const submittedCode = setupCode.value;
    setupCode.value = '';
    const result = await api.confirmTotpSetup(factor, submittedCode);
    if (!current()) return;
    setup.value = null;
    recoveryCodes.value = result.recovery_codes;
  });
}
function clearEnrollment(): void {
  expanded.value = false;
  password.value = '';
  reauthCode.value = '';
  reauthRecoveryCode.value = '';
  mode.value = 'totp';
  setupCode.value = '';
  setup.value = null;
  recoveryCodes.value = [];
  busy.value = false;
  message.value = '';
}
watch(operatorEpoch, clearEnrollment, { flush: 'sync' });
onBeforeUnmount(() => {
  alive = false;
  clearEnrollment();
});
</script>
<template>
  <AppDisclosure
    v-model="expanded"
    class="operator-security"
    :label="t('operator.sessionSecurity')"
  >
    <div class="operator-security__body">
      <p>{{ t('operator.securityHint') }}</p>
      <AppFormPage
        width="full"
        :submitting="busy"
        :show-cancel="false"
        :submit-label="t('operator.reauthenticate')"
        @submit="reauth"
      >
        <AppPasswordInput
          ref="passwordField"
          :id="uid + 'operator-reauth-password'"
          v-model="password"
          :label="t('auth.password')"
          autocomplete="current-password"
          :disabled="busy"
        />
        <AppMfaFields
          v-model:mode="mode"
          v-model:code="reauthCode"
          v-model:recovery="reauthRecoveryCode"
          :totp-id="uid + 'operator-reauth-code'"
          :recovery-id="uid + 'operator-reauth-recovery'"
          :autofocus="false"
          :disabled="busy"
        />
      </AppFormPage>
      <AppButton
        variant="secondary"
        :disabled="busy"
        @click="begin"
      >
        {{ t('operator.enroll') }}
      </AppButton>
      <AppFormPage
        v-if="setup"
        width="full"
        :submitting="busy"
        :show-cancel="false"
        :submit-label="t('operator.confirmMfa')"
        @submit="confirm"
      >
        <AppAuthenticatorSetup
          :uri="setup.otpauth_uri"
          :secret="setup.secret"
        />
        <AppInput
          :id="uid + 'operator-setup-code'"
          v-model="setupCode"
          :label="t('security.codeLabel')"
          inputmode="numeric"
          autocomplete="one-time-code"
          :disabled="busy"
        />
      </AppFormPage>
      <AppRecoveryCodes
        v-if="recoveryCodes.length"
        :codes="recoveryCodes"
        :disabled="busy"
        @done="recoveryCodes = []"
      />
      <p
        v-if="message"
        role="status"
      >
        {{ message }}
      </p>
      <AppPasskeys
        v-if="managePasskeys && expanded"
        :key="`${operatorEpoch}-${passkeyRevision}`"
        :api="api"
        :epoch="operatorEpoch"
        show-title
        @confirm-identity="passwordField?.focus()"
      />
    </div>
  </AppDisclosure>
</template>
<style scoped>
.operator-security {
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-control-m);
  padding: var(--space-8) var(--space-12);
}
.operator-security__body {
  display: grid;
  gap: var(--space-12);
  min-width: 0;
}
.operator-security__body {
  margin-top: var(--space-8);
}
@media (max-width: 767px) {
  .operator-security {
    padding: 0 var(--space-12);
  }
  .operator-security__body {
    padding-bottom: var(--space-12);
  }
}
</style>
