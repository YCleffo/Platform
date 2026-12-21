<script setup lang="ts">
import { inject, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppMfaCodeForm from '@/shared/ui/settings/AppMfaCodeForm.vue';
import AppMfaSettingsSection from '@/shared/ui/settings/AppMfaSettingsSection.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { coreSecurity, type CoreMfaStatus, type CoreTotpSetup } from '@/shared/api/core/security';
import { ApiError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useAdminOperation } from './useAdminOperation';
import { requestSecurityConfirmation } from './securityConfirmation';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppRecoveryCodes from '@/shared/ui/surfaces/AppRecoveryCodes.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';

const { t } = useI18n();
const confirmAgain = inject(requestSecurityConfirmation);
const reads = useAdminOperation();
const actions = useAdminOperation();
const status = ref<CoreMfaStatus | null>(null);
const loading = ref(true);
const error = ref('');
const mode = ref<'setup' | 'regenerate' | 'disable' | 'codes' | null>(null);
const setup = ref<CoreTotpSetup | null>(null);
const codes = ref<string[]>([]);
const code = ref('');
const busy = ref(false);
const formError = ref('');
const recentRequired = ref(false);
const success = ref('');

async function load(): Promise<void> {
  const request = reads.begin();
  loading.value = true;
  error.value = '';
  try {
    const result = await coreSecurity.status();
    if (reads.current(request)) status.value = result;
  } catch (caught) {
    if (reads.current(request)) error.value = resolveErrorMessage(caught);
  } finally {
    if (reads.current(request)) loading.value = false;
  }
}
function close(): void {
  actions.begin();
  mode.value = null;
  setup.value = null;
  codes.value = [];
  code.value = '';
  formError.value = '';
  recentRequired.value = false;
}
onBeforeUnmount(close);
function fail(caught: unknown): void {
  recentRequired.value = caught instanceof ApiError && caught.code === 'auth.recent_required';
  formError.value = recentRequired.value
    ? t('coreSecurity.recentRequired')
    : resolveErrorMessage(caught);
}
async function startSetup(): Promise<void> {
  if (busy.value) return;
  close();
  mode.value = 'setup';
  busy.value = true;
  const request = actions.begin();
  try {
    const result = await coreSecurity.setup();
    if (actions.current(request)) setup.value = result;
  } catch (caught) {
    if (actions.current(request)) fail(caught);
  } finally {
    if (actions.current(request)) busy.value = false;
  }
}
function open(next: 'regenerate' | 'disable'): void {
  close();
  mode.value = next;
}
async function submit(): Promise<void> {
  if (busy.value || mode.value === null || mode.value === 'codes') return;
  if (!/^\d{6}$/.test(code.value)) {
    formError.value = t('auth.mfaInvalid');
    return;
  }
  if (
    mode.value === 'setup' &&
    (setup.value === null || Date.parse(setup.value.expiresAt) <= Date.now())
  ) {
    formError.value = t('coreSecurity.setupExpired');
    return;
  }
  const request = actions.begin();
  const action = mode.value;
  const enteredCode = code.value;
  busy.value = true;
  code.value = '';
  formError.value = '';
  recentRequired.value = false;
  try {
    const result =
      action === 'setup'
        ? await coreSecurity.confirm(setup.value!.setupId, enteredCode)
        : action === 'regenerate'
          ? await coreSecurity.regenerate(enteredCode)
          : await coreSecurity.disable(null, enteredCode);
    if (!actions.current(request)) return;
    setup.value = null;
    if (result) {
      codes.value = result;
      mode.value = 'codes';
    } else {
      mode.value = null;
      success.value = t('security.mfaDisabledToast');
    }
    // Refresh the status independently so the recovery-code dialog becomes interactive
    // as soon as the write succeeds, even if the following status read is slow.
    void load();
  } catch (caught) {
    if (actions.current(request)) fail(caught);
  } finally {
    if (actions.current(request)) busy.value = false;
  }
}
function confirmIdentityAgain(): void {
  if (busy.value) return;
  close();
  void confirmAgain?.();
}
onMounted(load);
</script>

<template>
  <AppMfaSettingsSection
    class="core-mfa"
    :enabled="status?.totpEnabled ?? null"
    :recovery-remaining="status?.recoveryCodesRemaining"
    :verified-at="status?.verifiedAt"
    :loading="loading"
    :error="error"
    :busy="busy"
    title-visually-hidden
    @retry="load"
    @setup="startSetup"
    @regenerate="open('regenerate')"
    @disable="open('disable')"
  >
    <template
      v-if="success"
      #feedback
    >
      <p
        class="app-notice app-notice--success app-notice--flush"
        role="status"
      >
        {{ success }}
      </p>
    </template>
  </AppMfaSettingsSection>
  <AppDialog
    :model-value="mode !== null"
    :title="
      $t(
        mode === 'codes'
          ? 'security.recoveryTitle'
          : mode === 'disable'
            ? 'security.disableMfaTitle'
            : mode === 'regenerate'
              ? 'security.recoveryCodesTitle'
              : 'security.mfaSetupTitle',
      )
    "
    :persistent="busy"
    :confirm-close="mode === 'codes' ? 'sensitive' : false"
    @update:model-value="
      (value) => {
        if (!value) close();
      }
    "
  >
    <template #default>
      <AppRecoveryCodes
        v-if="mode === 'codes'"
        :codes="codes"
        :disabled="busy"
        @done="close"
      />
      <AppMfaCodeForm
        v-else-if="mode !== 'setup' || setup"
        v-model="code"
        code-id="core-mfa-code"
        :setup="
          setup
            ? { uri: setup.provisioningUri, secret: setup.secret, expiresAt: setup.expiresAt }
            : null
        "
        :submitting="busy"
        :action-error="formError"
        :submit-label="$t(mode === 'disable' ? 'security.disableMfa' : 'security.confirm')"
        :submit-variant="mode === 'disable' ? 'danger' : 'primary'"
        native-validation
        @submit="submit"
      >
        <p v-if="mode === 'disable'">{{ $t('coreSecurity.disableWarning') }}</p>
        <p v-if="mode === 'regenerate'">{{ $t('coreSecurity.regenerateWarning') }}</p>
      </AppMfaCodeForm>
      <AppContentState
        v-else
        :loading="busy"
        :error="formError"
        loading-variant="text"
        :loading-lines="3"
        :retry="!recentRequired"
        @retry="startSetup"
      />
      <AppButton
        v-if="recentRequired"
        variant="secondary"
        @click="confirmIdentityAgain"
      >
        {{ $t('coreSecurity.confirmIdentityTitle') }}
      </AppButton>
    </template>
  </AppDialog>
</template>
