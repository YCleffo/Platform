<script setup lang="ts">
import { computed, onMounted, onScopeDispose, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useRoute } from 'vue-router';
import { useAuthStore } from '@/core/auth/authStore';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { formatDateTime } from '@/shared/formatting/date';
import type { ControlSession } from '@/shared/types';
import { useMfaStatus } from './useMfaStatus';
import { useSessions } from './useSessions';
import { useSensitiveAction } from '@/shared/composables/useSensitiveAction';
import MfaSetupDialog from './MfaSetupDialog.vue';
import PasswordChangeDialog from './PasswordChangeDialog.vue';
import ReauthenticateDialog from './ReauthenticateDialog.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppSettingsSection from '@/shared/ui/settings/AppSettingsSection.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';

const auth = useAuthStore();
const route = useRoute();
const { t, locale } = useI18n();
const toast = useToast();

const {
  status,
  loading: statusLoading,
  errorMessage: statusError,
  load: loadStatus,
} = useMfaStatus();
const {
  sessions,
  loading: sessionsLoading,
  errorMessage: sessionsError,
  load: loadSessions,
} = useSessions();

const setupOpen = ref(false);
const passwordOpen = ref(false);
const codesOpen = ref(false);
const recoveryCodes = ref<string[]>([]);
const actionBusy = ref(false);

const confirmOpen = ref(false);
const confirmTitle = ref('');
const confirmDescription = ref('');
const confirmLabel = ref('');
const confirmAction = ref<null | (() => Promise<void>)>(null);

const sensitive = useSensitiveAction();
const { reauthOpen: sensitiveReauthOpen, run: runSensitive } = sensitive;
watch(sensitive.error, (failure) => {
  if (!failure) return;
  if (sensitive.needsMfaEnrollment.value) {
    setupOpen.value = true;
    toast.show(t('security.mfaRequired'), 'error', 7000);
  } else {
    toast.show(resolveErrorMessage(failure), 'error', 7000);
  }
});
onScopeDispose(sensitive.reset);

const otherSessions = computed(() => sessions.value.filter((session) => !session.current));
const billingReturn = computed(() => {
  const id = route.query.billingAccount;
  return typeof id === 'string' && /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i.test(id)
    ? { name: 'account-billing', params: { accountId: id } }
    : undefined;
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
  await sensitive.resume();
  await Promise.all([loadStatus(), loadSessions()]);
}

function onMfaEnabled(): void {
  toast.show(t('security.setupSuccess'), 'success');
  void loadStatus();
}

function askConfirm(
  title: string,
  description: string,
  label: string,
  action: () => Promise<void>,
): void {
  confirmTitle.value = title;
  confirmDescription.value = description;
  confirmLabel.value = label;
  confirmAction.value = action;
  confirmOpen.value = true;
}

async function confirm(): Promise<void> {
  const action = confirmAction.value;
  if (action === null) {
    return;
  }
  confirmOpen.value = false;
  actionBusy.value = true;
  try {
    await action();
  } catch (error) {
    toast.show(resolveErrorMessage(error), 'error', 7000);
  } finally {
    actionBusy.value = false;
  }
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
  actionBusy.value = true;
  try {
    await runSensitive(async () => {
      const result = await auth.regenerateRecoveryCodes();
      recoveryCodes.value = result.recovery_codes;
      codesOpen.value = true;
      await loadStatus();
    });
  } finally {
    actionBusy.value = false;
  }
}

function disableMfa(): void {
  askConfirm(
    t('security.disableMfaTitle'),
    t('security.disableMfaText'),
    t('security.disableMfa'),
    async () => {
      await runSensitive(async () => {
        await auth.disableMfa();
        toast.show(t('security.mfaDisabledToast'), 'success');
        await Promise.all([loadStatus(), loadSessions()]);
      });
    },
  );
}

function revokeSession(session: ControlSession): void {
  if (!ensureMfa()) return;
  askConfirm(
    t('security.revokeSessionTitle'),
    t('security.revokeSessionText', { device: deviceLabel(session) }),
    t('security.revokeSession'),
    async () => {
      await runSensitive(async () => {
        await auth.revokeSession(session.id);
        toast.show(t('security.sessionRevoked'), 'success');
        await loadSessions();
      });
    },
  );
}

function revokeOtherSessions(): void {
  if (!ensureMfa()) return;
  askConfirm(
    t('security.revokeOthersTitle'),
    t('security.revokeOthersText'),
    t('security.revokeOthers'),
    async () => {
      await runSensitive(async () => {
        await auth.revokeOtherSessions();
        toast.show(t('security.sessionsRevoked'), 'success');
        await loadSessions();
      });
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
      <AppButton
        v-if="billingReturn"
        :to="billingReturn"
        variant="secondary"
      >
        {{ $t('billing.returnToBilling') }}
      </AppButton>
      <AppSkeleton
        v-if="statusLoading"
        variant="text"
        :lines="2"
      />
      <AppErrorState
        v-else-if="statusError"
        :message="statusError"
      >
        <AppButton
          leading-icon="restart"
          variant="secondary"
          @click="loadStatus"
        >
          {{ $t('common.retry') }}
        </AppButton>
      </AppErrorState>
      <template v-else-if="status">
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
      </template>
    </AppSettingsSection>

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

    <AppSettingsSection :title="$t('security.sessionsTitle')">
      <template
        v-if="otherSessions.length > 0"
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
      <AppSkeleton
        v-if="sessionsLoading"
        variant="text"
        :lines="3"
      />
      <AppErrorState
        v-else-if="sessionsError"
        :message="sessionsError"
      >
        <AppButton
          leading-icon="restart"
          variant="secondary"
          @click="loadSessions"
        >
          {{ $t('common.retry') }}
        </AppButton>
      </AppErrorState>
      <div
        v-else-if="sessions.length > 0"
        class="security-view__session-list"
      >
        <div
          v-for="session in sessions"
          :key="session.id"
          class="security-view__session-row"
        >
          <div class="security-view__session-main">
            <div class="security-view__session-title">
              <strong>{{ deviceLabel(session) }}</strong>
              <AppBadge
                v-if="session.current"
                variant="success"
              >
                {{ $t('security.currentSession') }}
              </AppBadge>
            </div>
            <p class="security-view__muted">
              {{ methodLabel(session.authentication_method) }} · {{ $t('security.issuedAt') }}
              {{ formatDateTime(session.issued_at, locale) }}
            </p>
            <p class="security-view__muted">
              {{ $t('security.lastUsedAt') }}:
              {{ session.last_used_at ? formatDateTime(session.last_used_at, locale) : '—' }}
              · {{ $t('security.expiresAt') }}:
              {{ formatDateTime(session.expires_at, locale) }}
            </p>
          </div>
          <AppButton
            v-if="!session.current && session.revoked_at === null"
            size="s"
            variant="danger"
            :loading="actionBusy"
            @click="revokeSession(session)"
          >
            {{ $t('security.revokeSession') }}
          </AppButton>
        </div>
      </div>
      <p
        v-else
        class="security-view__muted"
      >
        {{ $t('security.noSession') }}
      </p>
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
      @cancelled="sensitive.cancel"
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
      :description="$t('security.recoveryCodesDescription')"
    >
      <ol class="security-view__codes">
        <li
          v-for="code in recoveryCodes"
          :key="code"
        >
          <code>{{ code }}</code>
        </li>
      </ol>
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

.security-view__session-list {
  display: grid;
  gap: var(--space-8);
  width: 100%;
}

.security-view__session-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-12);
  padding: var(--space-12);
  border: 1px solid var(--border);
  border-radius: var(--radius-control-m);
  transition: var(--theme-transition);
}

.security-view__session-main {
  display: grid;
  gap: var(--space-4);
  min-width: 0;
}

.security-view__session-title {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
  color: var(--text-1);
  overflow-wrap: anywhere;
}

.security-view__codes {
  display: grid;
  gap: var(--space-8);
  margin-bottom: var(--space-16);
  padding-left: var(--space-20);
}

.security-view__codes code {
  font-family: var(--font-mono);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  color: var(--text-1);
}
</style>
