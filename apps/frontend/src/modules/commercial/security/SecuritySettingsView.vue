<script setup lang="ts">
import { isUuid } from '@/shared/api/guards';
import { computed, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute } from 'vue-router';
import { useAuthStore } from '@/core/auth/authStore';
import { sessionEpoch } from '@/core/auth/session';
import { useCommercialSessionRead } from '@/core/auth/useCommercialSessionRead';
import { commercialAuth } from '@/core/api';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import type { ControlSession } from '@/shared/types';
import { useSensitiveAction } from '@/shared/composables/useSensitiveAction';
import MfaSetupDialog from './MfaSetupDialog.vue';
import PasswordChangeDialog from './PasswordChangeDialog.vue';
import ReauthenticateDialog from './ReauthenticateDialog.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppMfaSettingsSection from '@/shared/ui/settings/AppMfaSettingsSection.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import type { AppSessionItem } from '@/shared/ui/settings/AppSessionList.vue';
import AppSessionSettingsSection from '@/shared/ui/settings/AppSessionSettingsSection.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppPasskeys from '@/shared/ui/settings/AppPasskeys.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppRecoveryCodes from '@/shared/ui/surfaces/AppRecoveryCodes.vue';

const auth = useAuthStore();
const route = useRoute();
const { t } = useI18n();
const toast = useToast();

const {
  data: status,
  loading: statusLoading,
  errorMessage: statusError,
  load: loadStatus,
} = useCommercialSessionRead((signal) => commercialAuth.mfaStatus(signal));
const {
  data: sessionList,
  loading: sessionsLoading,
  errorMessage: sessionsError,
  load: loadSessions,
} = useCommercialSessionRead((signal) => commercialAuth.sessions(signal));
const sessions = computed(() => sessionList.value?.items ?? []);

const setupOpen = ref(false);
const passwordOpen = ref(false);
const codesOpen = ref(false);
const recoveryCodes = ref<string[]>([]);
watch(codesOpen, (open) => {
  if (!open) recoveryCodes.value = [];
});

const confirmOpen = ref(false);
const confirmTitle = ref('');
const confirmDescription = ref('');
const confirmLabel = ref('');
type SensitiveAction = (assertCurrent: () => void) => Promise<void>;
const confirmAction = ref<SensitiveAction | null>(null);

watch(
  sessionEpoch,
  () => {
    codesOpen.value = false;
    recoveryCodes.value = [];
    setupOpen.value = false;
    passwordOpen.value = false;
    confirmOpen.value = false;
    confirmAction.value = null;
  },
  { flush: 'sync' },
);

const sensitive = useSensitiveAction([sessionEpoch]);
const confirmingPasskeys = ref(false);
const passkeyRevision = ref(0);
function confirmPasskeys(): void {
  confirmingPasskeys.value = true;
  sensitive.reauthOpen.value = true;
}
function cancelConfirmation(): void {
  confirmingPasskeys.value = false;
  sensitive.cancel();
}
watch(sessionEpoch, cancelConfirmation, { flush: 'sync' });
const { reauthOpen: sensitiveReauthOpen, run: runSensitive, busy: actionBusy } = sensitive;
watch(sensitive.error, (failure) => {
  if (!failure) return;
  if (sensitive.needsMfaEnrollment.value) {
    setupOpen.value = true;
    toast.show(t('security.mfaRequired'), 'error', 7000);
  } else {
    toast.show(resolveErrorMessage(failure), 'error', 7000);
  }
});

const canRevokeOtherSessions = computed(() =>
  sessions.value.some((session) => !session.current && session.revoked_at === null),
);
const sessionItems = computed<AppSessionItem[]>(() =>
  sessions.value.map((session) => ({
    id: session.id,
    device: deviceLabel(session),
    current: session.current,
    canRevoke: session.revoked_at === null,
    issuedAt: session.issued_at,
    lastUsedAt: session.last_used_at,
    expiresAt: session.expires_at,
    details: [
      {
        key: 'method',
        label: t('security.authenticationMethod'),
        value: methodLabel(session.authentication_method),
      },
    ],
  })),
);
const billingReturn = computed(() => {
  const id = route.query.billingAccount;
  return isUuid(id) ? { name: 'account-billing', params: { accountId: id } } : undefined;
});

onMounted(() => {
  void loadStatus();
  void loadSessions();
});

function methodLabel(method: string): string {
  return t(`security.method_${method}`);
}

function deviceLabel(session: ControlSession): string {
  return session.user_agent?.trim() || t('security.unknownDevice');
}

async function onSensitiveReauthenticated(): Promise<void> {
  if (confirmingPasskeys.value) {
    confirmingPasskeys.value = false;
    passkeyRevision.value++;
    return;
  }
  await sensitive.resume();
}

function onMfaEnabled(): void {
  toast.show(t('security.setupSuccess'), 'success');
  void loadStatus();
}

function askConfirm(
  title: string,
  description: string,
  label: string,
  action: SensitiveAction,
): void {
  confirmTitle.value = title;
  confirmDescription.value = description;
  confirmLabel.value = label;
  confirmAction.value = action;
  confirmOpen.value = true;
}

async function confirm(): Promise<void> {
  const action = confirmAction.value;
  if (!confirmOpen.value || action === null) return;
  confirmAction.value = null;
  confirmOpen.value = false;
  await runSensitive(action);
}

function ensureMfa(): boolean {
  if (status.value !== null && !status.value.enabled) {
    setupOpen.value = true;
    toast.show(t('security.mfaRequired'), 'error', 7000);
    return false;
  }
  return true;
}

function openPasswordChange(): void {
  if (!ensureMfa()) return;
  passwordOpen.value = true;
}

function onPasswordChanged(): void {
  toast.show(t('security.passwordChanged'), 'success');
}

async function regenerateCodes(): Promise<void> {
  await runSensitive(async (assertCurrent) => {
    const result = await auth.regenerateRecoveryCodes();
    assertCurrent();
    recoveryCodes.value = result.recovery_codes;
    codesOpen.value = true;
    await loadStatus();
  });
}

function disableMfa(): void {
  askConfirm(
    t('security.disableMfaTitle'),
    t('security.disableMfaText'),
    t('security.disableMfa'),
    async (assertCurrent) => {
      await auth.disableMfa();
      assertCurrent();
      toast.show(t('security.mfaDisabledToast'), 'success');
      await Promise.all([loadStatus(), loadSessions()]);
    },
  );
}

function revokeSession(id: string): void {
  const session = sessions.value.find((item) => item.id === id);
  if (!session || session.current || session.revoked_at !== null || !ensureMfa()) return;
  askConfirm(
    t('security.revokeSessionTitle'),
    t('security.revokeSessionText', { device: deviceLabel(session) }),
    t('security.revokeSession'),
    async (assertCurrent) => {
      await auth.revokeSession(session.id);
      assertCurrent();
      toast.show(t('security.sessionRevoked'), 'success');
      await loadSessions();
    },
  );
}

function revokeOtherSessions(): void {
  if (!ensureMfa()) return;
  askConfirm(
    t('security.revokeOthersTitle'),
    t('security.revokeOthersText'),
    t('security.revokeOthers'),
    async (assertCurrent) => {
      await auth.revokeOtherSessions();
      assertCurrent();
      toast.show(t('security.sessionsRevoked'), 'success');
      await loadSessions();
    },
  );
}
</script>

<template>
  <AppPage
    class="security-view"
    embedded
    as="div"
  >
    <AppMfaSettingsSection
      id="commercial-mfa"
      :enabled="status?.enabled ?? null"
      :recovery-remaining="status?.recovery_codes_remaining"
      :loading="statusLoading"
      :error="statusError"
      :busy="actionBusy"
      @retry="loadStatus"
      @setup="setupOpen = true"
      @regenerate="regenerateCodes"
      @disable="disableMfa"
    >
      <template
        v-if="billingReturn"
        #actions
      >
        <AppButton
          :to="billingReturn"
          variant="secondary"
        >
          {{ $t('billing.returnToBilling') }}
        </AppButton>
      </template>
    </AppMfaSettingsSection>
    <AppPasskeys
      :key="`${sessionEpoch}-${passkeyRevision}`"
      :epoch="sessionEpoch"
      :api="commercialAuth"
      show-title
      @confirm-identity="confirmPasskeys"
    />

    <AppSettingsSection :title="$t('security.passwordTitle')">
      <template #actions>
        <AppButton
          variant="secondary"
          @click="openPasswordChange"
        >
          {{ $t('security.changePassword') }}
        </AppButton>
      </template>
    </AppSettingsSection>

    <AppSessionSettingsSection
      id="commercial-sessions"
      :title="$t('security.sessionsTitle')"
      :sessions="sessionItems"
      :loading="sessionsLoading"
      :error="sessionsError"
      :busy="actionBusy"
      :can-revoke-others="canRevokeOtherSessions"
      @refresh="loadSessions"
      @revoke="revokeSession"
      @revoke-others="revokeOtherSessions"
    />

    <template #overlays>
      <MfaSetupDialog
        v-model="setupOpen"
        @enabled="onMfaEnabled"
      />
      <PasswordChangeDialog
        v-model="passwordOpen"
        @completed="onPasswordChanged"
        @enrollment-required="setupOpen = true"
      />
      <ReauthenticateDialog
        v-model="sensitiveReauthOpen"
        @authenticated="onSensitiveReauthenticated"
        @cancelled="cancelConfirmation"
      />
      <AppConfirmDialog
        v-model="confirmOpen"
        :title="confirmTitle"
        :description="confirmDescription"
        :confirm-label="confirmLabel"
        :busy="actionBusy"
        @confirm="confirm"
      />
      <AppDialog
        v-model="codesOpen"
        confirm-close="sensitive"
        :title="$t('security.recoveryCodesTitle')"
      >
        <AppRecoveryCodes
          :codes="recoveryCodes"
          @done="codesOpen = false"
        />
      </AppDialog>
    </template>
  </AppPage>
</template>
