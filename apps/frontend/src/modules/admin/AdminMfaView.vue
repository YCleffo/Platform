<script setup lang="ts">
import { inject, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppAuthenticatorSetup from '@/shared/ui/settings/AppAuthenticatorSetup.vue';
import { coreSecurity, type CoreMfaStatus, type CoreTotpSetup } from '@/shared/api/core/security';
import { ApiError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { formatDateTime } from '@/shared/formatting/date';
import { useAdminOperation } from './useAdminOperation';
import { requestSecurityConfirmation } from './securityConfirmation';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppRecoveryCodes from '@/shared/ui/surfaces/AppRecoveryCodes.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';

const { t, locale } = useI18n();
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
  <section class="core-mfa">
    <AppSkeleton
      v-if="loading"
      variant="card"
      :lines="4"
    />
    <AppErrorState
      v-else-if="error"
      :message="error"
    >
      <AppButton
        leading-icon="restart"
        variant="secondary"
        @click="load"
      >
        {{ $t('common.retry') }}
      </AppButton>
    </AppErrorState>
    <AppCard
      v-else-if="status"
      stacked
    >
      <AppPageHeader
        :title="$t('security.mfaTitle')"
        :heading-level="2"
        title-visually-hidden
        size="m"
      >
        <template
          v-if="!status.totpEnabled"
          #description
        >
          {{ $t('security.mfaDescription') }}
        </template>
        <template #status>
          <AppBadge :variant="status.totpEnabled ? 'success' : 'warning'">
            {{ $t(status.totpEnabled ? 'security.mfaEnabled' : 'security.mfaDisabled') }}
          </AppBadge>
        </template>
      </AppPageHeader>
      <p v-if="status.totpEnabled">
        {{ $t('security.recoveryRemaining', { count: status.recoveryCodesRemaining }) }}
      </p>
      <p v-if="status.verifiedAt">
        {{ $t('security.mfaAt') }}: {{ formatDateTime(status.verifiedAt, locale) }}
      </p>
      <div class="app-inline-actions">
        <AppButton
          v-if="!status.totpEnabled"
          :loading="busy"
          @click="startSetup"
        >
          {{ $t('security.connectMfa') }}
        </AppButton>
        <template v-else>
          <AppButton
            variant="secondary"
            :disabled="busy"
            @click="open('regenerate')"
          >
            {{ $t('security.regenerateCodes') }}
          </AppButton>
          <AppButton
            variant="danger"
            :disabled="busy"
            @click="open('disable')"
          >
            {{ $t('security.disableMfa') }}
          </AppButton>
        </template>
      </div>
      <p
        v-if="success"
        role="status"
      >
        {{ success }}
      </p>
    </AppCard>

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
        <form
          v-else
          class="core-mfa__content"
          @submit.prevent="submit"
        >
          <AppAuthenticatorSetup
            v-if="mode === 'setup' && setup"
            :uri="setup.provisioningUri"
            :secret="setup.secret"
            :expires-at="setup.expiresAt"
          />
          <p v-if="mode === 'disable'">{{ $t('coreSecurity.disableWarning') }}</p>
          <p v-if="mode === 'regenerate'">{{ $t('coreSecurity.regenerateWarning') }}</p>
          <template v-if="mode !== 'setup' || setup">
            <AppInput
              id="core-mfa-code"
              v-model="code"
              :label="$t('security.codeLabel')"
              inputmode="numeric"
              autocomplete="one-time-code"
              pattern="[0-9]{6}"
              maxlength="6"
              required
            />
            <AppButton
              leading-icon="check"
              type="submit"
              :variant="mode === 'disable' ? 'danger' : 'primary'"
              :loading="busy"
            >
              {{ $t(mode === 'disable' ? 'security.disableMfa' : 'security.confirm') }}
            </AppButton>
          </template>
          <AppSkeleton
            v-else-if="busy"
            :lines="3"
          />
          <AppButton
            leading-icon="restart"
            v-else-if="!recentRequired"
            variant="secondary"
            @click="startSetup"
          >
            {{ $t('common.retry') }}
          </AppButton>
          <p
            v-if="formError"
            role="alert"
          >
            {{ formError }}
          </p>
          <AppButton
            v-if="recentRequired"
            variant="secondary"
            @click="confirmIdentityAgain"
          >
            {{ $t('coreSecurity.confirmIdentityTitle') }}
          </AppButton>
        </form>
      </template>
    </AppDialog>
  </section>
</template>

<style scoped>
.core-mfa,
.core-mfa__content {
  display: grid;
  gap: var(--space-16);
}
.core-mfa p {
  color: var(--text-2);
}
</style>
