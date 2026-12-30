<script setup lang="ts">
import { computed, inject, onBeforeUnmount, ref, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import AppRecoveryCodes from '@/shared/ui/surfaces/AppRecoveryCodes.vue';
import AppMfaCodeForm from '@/shared/ui/settings/AppMfaCodeForm.vue';
import AppPasskeys from '@/shared/ui/settings/AppPasskeys.vue';
import { createCommercialAuthApi } from '@/shared/api/commercial/auth';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import type { TotpSetup } from '@/shared/types';
import { operatorHttp, operatorEpoch } from './session';
import { workspaceAccountKey } from './useOperatorPreference';
import AppMfaFields from '@/shared/ui/fields/AppMfaFields.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIdentityConfirmationForm from '@/shared/ui/settings/AppIdentityConfirmationForm.vue';

const { t } = useI18n();
defineProps<{ managePasskeys?: boolean }>();
const expanded = ref(false);
// Keep the reauthentication form out of the initial workspace. Once opened,
// retain its state through the disclosure's closing animation and on reopen.
const opened = computed<boolean>((previous) => expanded.value || previous === true);
const passwordField = ref<InstanceType<typeof AppIdentityConfirmationForm> | null>(null);
const passkeyRevision = ref(0);
const uid = useId();
const api = inject(workspaceAccountKey, null) ?? createCommercialAuthApi(operatorHttp);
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
    <div
      v-if="opened"
      class="operator-security__body"
    >
      <p>{{ t('operator.securityHint') }}</p>
      <AppIdentityConfirmationForm
        ref="passwordField"
        v-model:password="password"
        :password-id="uid + 'operator-reauth-password'"
        :submitting="busy"
        :show-cancel="false"
        :autofocus="false"
        :submit-label="t('operator.reauthenticate')"
        @submit="reauth"
      >
        <AppMfaFields
          v-model:mode="mode"
          v-model:code="reauthCode"
          v-model:recovery="reauthRecoveryCode"
          :totp-id="uid + 'operator-reauth-code'"
          :recovery-id="uid + 'operator-reauth-recovery'"
          :autofocus="false"
          :disabled="busy"
        />
      </AppIdentityConfirmationForm>
      <AppButton
        variant="secondary"
        :disabled="busy"
        @click="begin"
      >
        {{ t('operator.enroll') }}
      </AppButton>
      <AppMfaCodeForm
        v-if="setup"
        v-model="setupCode"
        :code-id="uid + 'operator-setup-code'"
        :setup="{ uri: setup.otpauth_uri, secret: setup.secret }"
        :submitting="busy"
        :submit-label="t('operator.confirmMfa')"
        @submit="confirm"
      />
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
