<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { useAccountStore } from '@/core/account/accountStore';
import { sessionEpoch } from '@/core/auth/session';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useToast } from '@/shared/composables/useToast';
import { useAccountInvitations } from './useAccountInvitations';
import { useInvitationActions } from './useInvitationActions';
import InvitationCreateDialog from './InvitationCreateDialog.vue';
import ReauthenticateDialog from '@/modules/commercial/security/ReauthenticateDialog.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import { roleVariant } from '@/modules/commercial/account/accountPresentation';
import type {
  AccountInvitation,
  CreateInvitationPayload,
  InvitationRole,
  InvitationStatus,
} from '@/shared/types';

const route = useRoute();
const store = useAccountStore();
const toast = useToast();
const { t } = useI18n();

const accountId = computed(() => String(route.params.accountId ?? ''));
const canManage = computed(
  () =>
    store.accountDetail?.id === accountId.value &&
    store.accountDetail.permissions.manage_members === true,
);

const { invitations, total, limit, offset, loading, errorMessage, loadPage } =
  useAccountInvitations(accountId, canManage);
const columns = computed<AppDataTableColumn<AccountInvitation>[]>(() => [
  { key: 'email', label: t('invitations.email'), mobile: 'primary' },
  { key: 'role', label: t('invitations.role') },
  { key: 'status', label: t('workbench.fields.status') },
  { key: 'inviter_email', label: t('invitations.invitedBy') },
  { key: 'expires_at', label: t('invitations.expiresAt'), format: 'datetime' },
]);
const statusVariants = {
  pending: 'primary',
  accepted: 'success',
  declined: 'neutral',
  revoked: 'danger',
  expired: 'warning',
} as const satisfies Record<InvitationStatus, string>;

const createOpen = ref(false);
const revokeOpen = ref(false);
const revokeTarget = ref<AccountInvitation | null>(null);
watch(
  [accountId, sessionEpoch, canManage],
  () => {
    createOpen.value = false;
    revokeOpen.value = false;
    revokeTarget.value = null;
  },
  { flush: 'sync' },
);

async function onChanged(): Promise<void> {
  await loadPage(offset.value);
}

const {
  create,
  resend,
  revoke,
  resume,
  cancel,
  reauthOpen,
  busy,
  error: actionError,
  needsMfaEnrollment,
} = useInvitationActions(accountId, onChanged, [canManage]);

const actionErrorText = computed(() =>
  actionError.value === null ? null : resolveErrorMessage(actionError.value),
);

async function onCreate(payload: {
  email: string;
  role: InvitationRole;
  idempotencyKey: string;
}): Promise<void> {
  if (!canManage.value) return;
  const body: CreateInvitationPayload = { email: payload.email, role: payload.role };
  const completed = await create(body, payload.idempotencyKey);
  if (completed) {
    createOpen.value = false;
    toast.show(t('invitations.queued'), 'success');
  }
}

async function onResend(invitation: AccountInvitation): Promise<void> {
  if (!canManage.value) return;
  const completed = await resend(invitation.id);
  if (completed) {
    toast.show(t('invitations.resent'), 'success');
  } else if (actionErrorText.value !== null) {
    toast.show(actionErrorText.value, 'error');
  }
}

function openRevoke(invitation: AccountInvitation): void {
  revokeTarget.value = invitation;
  revokeOpen.value = true;
}

async function confirmRevoke(): Promise<void> {
  const target = revokeTarget.value;
  if (!canManage.value || target === null) {
    return;
  }
  const completed = await revoke(target.id);
  if (completed) {
    revokeOpen.value = false;
    revokeTarget.value = null;
    toast.show(t('invitations.revoked'), 'success');
  }
}
</script>

<template>
  <section class="invitations">
    <div
      v-if="needsMfaEnrollment"
      class="invitations__notice"
      role="alert"
    >
      <p>{{ $t('security.mfaRequired') }}</p>
      <RouterLink :to="{ name: 'security' }">{{ $t('security.goToSecurity') }}</RouterLink>
    </div>

    <AppPageSection :title="t('invitations.title')">
      <AppErrorState
        v-if="!canManage"
        :message="t('invitations.accessDenied')"
      />
      <AppDataTable
        v-else
        :columns="columns"
        :rows="invitations"
        row-key="id"
        row-class="invitation"
        :label="t('invitations.title')"
        :pagination="
          total > limit ? { offset, limit, total, label: t('invitations.title') } : undefined
        "
        :loading="loading"
        :error="errorMessage"
        :empty="t('invitations.empty')"
        mobile-layout="accordion"
        @retry="loadPage(offset)"
        @update:offset="loadPage"
      >
        <template #toolbar-actions>
          <AppButton
            leading-icon="plus"
            @click="createOpen = true"
          >
            {{ t('invitations.invite') }}
          </AppButton>
        </template>
        <template #cell-email="{ row }">
          <span class="invitation__email">{{ row.email }}</span>
        </template>
        <template #cell-role="{ row }">
          <AppBadge :variant="roleVariant(row.role)">{{ t(`cabinet.role_${row.role}`) }}</AppBadge>
        </template>
        <template #cell-status="{ row }">
          <AppBadge :variant="statusVariants[row.status] ?? 'neutral'">
            {{ t(`invitations.status_${row.status}`) }}
          </AppBadge>
        </template>
        <template #actions="{ row }">
          <template v-if="row.status === 'pending'">
            <AppButton
              icon="restart"
              :label="t('invitations.resend')"
              :disabled="busy"
              @click="onResend(row)"
            />
            <AppButton
              icon="trash"
              :label="t('invitations.revoke')"
              :disabled="busy"
              @click="openRevoke(row)"
            />
          </template>
        </template>
      </AppDataTable>
    </AppPageSection>

    <InvitationCreateDialog
      v-model="createOpen"
      :busy="busy"
      :error="createOpen ? actionErrorText : null"
      @confirm="onCreate"
    />
    <AppConfirmDialog
      v-model="revokeOpen"
      :title="$t('invitations.revokeTitle')"
      :description="$t('invitations.revokeDescription', { email: revokeTarget?.email ?? '' })"
      :confirm-label="$t('invitations.revoke')"
      :busy="busy"
      :action-error="actionErrorText"
      danger
      @confirm="confirmRevoke"
    />
    <ReauthenticateDialog
      v-model="reauthOpen"
      @authenticated="resume"
      @cancelled="cancel"
    />
  </section>
</template>

<style scoped>
.invitations {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-16);
}

.invitations__notice {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
  padding: var(--space-12);
  border: 1px solid var(--border);
  border-radius: var(--radius-control-m);
  background: var(--warning-soft);
  color: var(--warning-text);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  transition: var(--theme-transition);
}
</style>
