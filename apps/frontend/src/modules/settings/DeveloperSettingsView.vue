<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import type { ServiceCredentialSummary } from '@/shared/api/core/serviceCredentials';
import { useAuthStore } from '@/core/auth/authStore';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useToast } from '@/shared/composables/useToast';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import ServiceCredentialsTable from './ServiceCredentialsTable.vue';
import IssueCredentialDialog from './IssueCredentialDialog.vue';
import RotateCredentialDialog from './RotateCredentialDialog.vue';
import OneTimeSecretDialog from './OneTimeSecretDialog.vue';
import { useServiceCredentials, type IssueCredentialInput } from './useServiceCredentials';

const { t } = useI18n();
const toast = useToast();
const auth = useAuthStore();
const adminAuth = useAdminAuthStore();

const currentAccountId = computed(
  () => auth.currentUser?.id || adminAuth.identity?.account.id || '',
);
const {
  credentials,
  loading,
  error,
  saving,
  newlyIssuedSecret,
  load,
  issue,
  rotate,
  revoke,
  clearSecret,
} = useServiceCredentials(currentAccountId);

const showIssueModal = ref(false);
const issueResetToken = ref(0);
const showRotateModal = ref(false);
const rotatingCredential = ref<ServiceCredentialSummary | null>(null);
const showRevokeModal = ref(false);
const revokingCredential = ref<ServiceCredentialSummary | null>(null);
const showSecretModal = ref(false);

async function handleIssueKey(input: IssueCredentialInput): Promise<void> {
  try {
    await issue(input);
    showIssueModal.value = false;
    issueResetToken.value += 1;
    showSecretModal.value = true;
    toast.success(t('developer.keyCreated'));
  } catch (caught) {
    toast.error(resolveErrorMessage(caught));
  }
}

function openRotateModal(credential: ServiceCredentialSummary): void {
  rotatingCredential.value = credential;
  showRotateModal.value = true;
}

async function handleRotateKey(gracePeriodHours: number): Promise<void> {
  const credential = rotatingCredential.value;
  if (!credential) return;
  try {
    await rotate(credential, gracePeriodHours);
    showRotateModal.value = false;
    showSecretModal.value = true;
    toast.success(t('developer.keyRotated'));
  } catch (caught) {
    toast.error(resolveErrorMessage(caught));
  }
}

function openRevokeModal(credential: ServiceCredentialSummary): void {
  revokingCredential.value = credential;
  showRevokeModal.value = true;
}

async function handleRevokeKey(): Promise<void> {
  const credential = revokingCredential.value;
  if (!credential) return;
  try {
    await revoke(credential);
    showRevokeModal.value = false;
    toast.success(t('developer.keyRevoked'));
  } catch (caught) {
    toast.error(resolveErrorMessage(caught));
  }
}

async function copyToClipboard(textToCopy: string): Promise<void> {
  try {
    await navigator.clipboard.writeText(textToCopy);
    toast.success(t('developer.secretCopied'));
  } catch {
    toast.info(t('developer.copied'));
  }
}

watch(showSecretModal, (value) => {
  if (!value) clearSecret();
});
</script>

<template>
  <div class="dev-settings">
    <header class="dev-settings__header">
      <div>
        <h1 class="dev-settings__title">
          {{ t('developer.title') }}
        </h1>
        <p class="dev-settings__subtitle">
          {{ t('developer.subtitle') }}
        </p>
      </div>
    </header>

    <div class="dev-settings__pane">
      <div class="dev-settings__actions">
        <AppButton
          variant="primary"
          size="m"
          @click="showIssueModal = true"
        >
          {{ t('developer.createKey') }}
        </AppButton>
      </div>

      <ServiceCredentialsTable
        :credentials="credentials"
        :loading="loading"
        :error="error"
        @retry="load"
        @rotate="openRotateModal"
        @revoke="openRevokeModal"
      />
    </div>

    <IssueCredentialDialog
      v-model="showIssueModal"
      :busy="saving"
      :reset-token="issueResetToken"
      @submit="handleIssueKey"
    />

    <RotateCredentialDialog
      v-model="showRotateModal"
      :busy="saving"
      :credential="rotatingCredential"
      @submit="handleRotateKey"
    />

    <AppConfirmDialog
      v-model="showRevokeModal"
      :title="t('developer.revokeKey')"
      :confirm-label="t('developer.revokeKey')"
      :busy="saving"
      danger
      @confirm="handleRevokeKey"
    >
      <p class="dev-settings__danger-text">
        {{ t('developer.revokeConfirmation') }}
      </p>
      <p v-if="revokingCredential">
        <strong>{{ t('developer.issuedKey') }}</strong>
        {{ revokingCredential.name }} ({{ revokingCredential.prefix }}••••)
      </p>
    </AppConfirmDialog>

    <OneTimeSecretDialog
      v-if="newlyIssuedSecret"
      v-model="showSecretModal"
      :secret="newlyIssuedSecret"
      @copy="copyToClipboard"
    />
  </div>
</template>

<style scoped>
.dev-settings {
  display: grid;
  gap: var(--space-20);
  min-width: 0;
  max-width: 100%;
}

.dev-settings__header {
  display: flex;
  justify-content: space-between;
  align-items: flex-end;
  flex-wrap: wrap;
  gap: var(--space-16);
  border-bottom: 1px solid var(--border);
  padding-bottom: var(--space-16);
  min-width: 0;
}

.dev-settings__title {
  font-size: var(--type-h2-size);
  letter-spacing: var(--type-h2-tracking);
  line-height: var(--type-h2-line);
  font-weight: var(--type-h2-weight);
  color: var(--text-1);
  margin: 0;
  overflow-wrap: break-word;
}

.dev-settings__subtitle {
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  color: var(--text-2);
  margin: var(--space-4) 0 0 0;
  overflow-wrap: break-word;
}

.dev-settings__pane {
  display: grid;
  gap: var(--space-16);
}

.dev-settings__actions {
  display: flex;
  justify-content: flex-end;
}

.dev-settings__danger-text {
  color: var(--danger);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  margin: 0;
}
</style>
