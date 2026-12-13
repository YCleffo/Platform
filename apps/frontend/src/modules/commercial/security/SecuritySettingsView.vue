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
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppSessionList, { type AppSessionItem } from '@/shared/ui/settings/AppSessionList.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppPasskeys from '@/shared/ui/settings/AppPasskeys.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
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
  <div class="security-view">
    <AppSettingsSection
      id="commercial-mfa"
      :title="$t('security.mfaTitle')"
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
      <AppContentState
        :loading="statusLoading"
        :error="statusError"
        loading-variant="text"
        :loading-lines="2"
        compact
        retry
        @retry="loadStatus"
      >
        <div
          v-if="status"
          class="security-view__status"
        >
          <AppBadge
            :variant="status.enabled ? 'success' : 'warning'"
            dot
          >
            {{ status.enabled ? $t('security.mfaEnabled') : $t('security.mfaDisabled') }}
          </AppBadge>
          <p class="security-view__muted">{{ $t('security.mfaDescription') }}</p>
          <p
            v-if="status.enabled"
            class="security-view__muted"
          >
            {{ $t('security.recoveryRemaining', { count: status.recovery_codes_remaining }) }}
          </p>
          <div class="security-view__actions">
            <AppButton
              v-if="!status.enabled"
              @click="setupOpen = true"
            >
              {{ $t('security.connectMfa') }}
            </AppButton>
            <template v-else>
              <AppButton
                variant="secondary"
                :loading="actionBusy"
                @click="regenerateCodes"
              >
                {{ $t('security.regenerateCodes') }}
              </AppButton>
              <AppButton
                variant="danger"
                :loading="actionBusy"
                @click="disableMfa"
              >
                {{ $t('security.disableMfa') }}
              </AppButton>
            </template>
          </div>
        </div>
      </AppContentState>
    </AppSettingsSection>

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

    <AppSettingsSection
      id="commercial-sessions"
      :title="$t('security.sessionsTitle')"
    >
      <template
        v-if="canRevokeOtherSessions"
        #actions
      >
        <AppButton
          size="s"
          variant="danger"
          :loading="actionBusy"
          @click="revokeOtherSessions"
        >
          {{ $t('security.revokeOthers') }}
        </AppButton>
      </template>
      <AppContentState
        :loading="sessionsLoading"
        :error="sessionsError"
        :empty="sessionItems.length === 0 ? $t('security.noSession') : null"
        loading-variant="text"
        :loading-lines="3"
        compact
        retry
        @retry="loadSessions"
      >
        <AppSessionList
          :sessions="sessionItems"
          :busy="actionBusy"
          @revoke="revokeSession"
        />
      </AppContentState>
    </AppSettingsSection>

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
  </div>
</template>

<style scoped>
.security-view {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-16);
  min-width: 0;
}

.security-view__muted {
  margin: 0;
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  color: var(--text-2);
  transition: var(--theme-transition);
}

.security-view__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}

.security-view__status {
  display: grid;
  justify-items: start;
  gap: var(--space-12);
}
</style>
