<script setup lang="ts">
import { computed, onScopeDispose, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { useAccountStore } from '@/core/account/accountStore';
import { sessionEpoch } from '@/core/auth/session';
import { SupersededOperationError } from '@/shared/api/errors';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useToast } from '@/shared/composables/useToast';
import type { AccountRole, CommercialMembership } from '@/shared/types';
import { assignableRoles, canManageMembership, roleVariant } from './accountPresentation';
import { useAccountMemberships } from './useAccountMemberships';
import { useMembershipActions } from './useMembershipActions';
import MemberRoleDialog from './MemberRoleDialog.vue';
import type { RoleOption } from './accountPresentation';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppFormPage from '@/shared/ui/pages/AppFormPage.vue';
import ReauthenticateDialog from '@/modules/commercial/security/ReauthenticateDialog.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import { uuidPattern } from '@/modules/admin/workbench/form';

const route = useRoute();
const router = useRouter();
const store = useAccountStore();
const toast = useToast();
const { t } = useI18n();

const accountId = computed(() => String(route.params.accountId ?? ''));
const permissions = computed(() =>
  store.accountDetail?.id === accountId.value ? store.accountDetail.permissions : null,
);
const canView = computed(() => permissions.value?.view_members === true);
const canManageMembers = computed(() => permissions.value?.manage_members === true);
const canManageOwnership = computed(() => permissions.value?.manage_ownership === true);
const authority = [canView, canManageMembers, canManageOwnership];
let active = true;
onScopeDispose(() => {
  active = false;
});

const { memberships, total, limit, offset, loading, errorMessage, loadPage } =
  useAccountMemberships(accountId, canView);
const columns = computed<AppDataTableColumn<CommercialMembership>[]>(() => [
  { key: 'email', label: t('auth.email'), mobile: 'primary' },
  { key: 'role', label: t('invitations.role') },
  { key: 'created_at', label: t('account.memberSince'), format: 'datetime' },
]);

function canManageMember(member: CommercialMembership): boolean {
  return permissions.value !== null && canManageMembership(member.role, permissions.value);
}

const roleOpen = ref(false);
const roleTarget = ref<CommercialMembership | null>(null);
const removeOpen = ref(false);
const removeTarget = ref<CommercialMembership | null>(null);
const addOpen = ref(false);
const addUserId = ref('');
const addRole = ref('technical');
const addAck = ref(false);
const addValidation = ref('');
const addRoles = computed(() =>
  (permissions.value?.manage_ownership
    ? ['owner', 'admin', 'billing', 'technical']
    : ['admin', 'billing', 'technical']
  ).map((value) => ({ value, label: t('cabinet.role_' + value) })),
);
watch(
  [accountId, sessionEpoch, ...authority],
  () => {
    addOpen.value = false;
    addUserId.value = '';
    addRole.value = 'technical';
    addAck.value = false;
    addValidation.value = '';
    roleOpen.value = false;
    roleTarget.value = null;
    removeOpen.value = false;
    removeTarget.value = null;
  },
  { flush: 'sync' },
);

async function onChanged(assertCurrent: () => void): Promise<void> {
  const account = accountId.value;
  const epoch = sessionEpoch.value;
  await loadPage(offset.value);
  assertCurrent();
  if (memberships.value.length === 0 && total.value > 0 && offset.value > 0) {
    await loadPage(Math.max(0, offset.value - limit.value));
    assertCurrent();
  }
  try {
    await store.refreshAccount(account);
  } catch (failure) {
    if (store.detailError === null) throw failure;
  }
  if (!active || accountId.value !== account || sessionEpoch.value !== epoch) {
    throw new SupersededOperationError();
  }
  if (store.detailError !== null) {
    store.clearAccountContext();
    await router.push({ name: 'cabinet' });
    return;
  }
  if (store.accountDetail !== null && !store.accountDetail.permissions.view_members) {
    await router.push({ name: 'account-overview', params: { accountId: account } });
  }
}

const {
  changeRole,
  addMember,
  remove,
  resume,
  cancel,
  reauthOpen,
  busy,
  error: actionError,
  needsMfaEnrollment,
} = useMembershipActions(accountId, onChanged, authority);
async function confirmAdd(): Promise<void> {
  if (!canView.value || (!canManageMembers.value && !canManageOwnership.value)) return;
  if (
    !addAck.value ||
    !uuidPattern.test(addUserId.value) ||
    !addRoles.value.some((r) => r.value === addRole.value)
  ) {
    addValidation.value = t('workbench.invalidField');
    return;
  }
  addValidation.value = '';
  if (await addMember(addUserId.value, addRole.value as AccountRole)) {
    addOpen.value = false;
    addUserId.value = '';
    addAck.value = false;
    toast.show(t('workbench.completed'), 'success');
  }
}

const actionErrorText = computed(() =>
  actionError.value === null ? null : resolveErrorMessage(actionError.value),
);

const roleOptions = computed<RoleOption[]>(() => {
  const target = roleTarget.value;
  if (target === null || permissions.value === null) {
    return [];
  }
  return assignableRoles(target.role, permissions.value).map((role) => ({
    value: role,
    label: t(`cabinet.role_${role}`),
  }));
});

function openRole(member: CommercialMembership): void {
  roleTarget.value = member;
  roleOpen.value = true;
}

function openRemove(member: CommercialMembership): void {
  removeTarget.value = member;
  removeOpen.value = true;
}

async function confirmRole(role: AccountRole): Promise<void> {
  const target = roleTarget.value;
  if (
    !canView.value ||
    target === null ||
    !roleOptions.value.some((option) => option.value === role)
  ) {
    return;
  }
  const completed = await changeRole(target.id, role);
  if (completed) {
    roleOpen.value = false;
    roleTarget.value = null;
    toast.show(t('account.roleUpdated'), 'success');
  }
}

async function confirmRemove(): Promise<void> {
  const target = removeTarget.value;
  if (!canView.value || target === null || !canManageMember(target)) {
    return;
  }
  const completed = await remove(target.id);
  if (completed) {
    removeOpen.value = false;
    removeTarget.value = null;
    toast.show(t('account.memberRemoved'), 'success');
  }
}
</script>

<template>
  <section class="members">
    <div
      v-if="needsMfaEnrollment"
      class="members__notice"
      role="alert"
    >
      <p>{{ $t('security.mfaRequired') }}</p>
      <RouterLink :to="{ name: 'security' }">{{ $t('security.goToSecurity') }}</RouterLink>
    </div>

    <AppPageSection :title="$t('account.membersTitle')">
      <AppErrorState
        v-if="!canView"
        :message="$t('account.accessDenied')"
      />
      <AppDataTable
        v-else
        :columns="columns"
        :rows="memberships"
        row-key="id"
        row-class="member"
        :label="t('account.membersTitle')"
        :pagination="
          total > limit ? { offset, limit, total, label: t('account.members') } : undefined
        "
        :loading="loading"
        :error="errorMessage"
        :empty="t('account.noMembers')"
        mobile-layout="accordion"
        @retry="loadPage(offset)"
        @update:offset="loadPage"
      >
        <template
          v-if="canManageMembers || canManageOwnership"
          #toolbar-actions
        >
          <AppButton
            leading-icon="plus"
            variant="secondary"
            @click="
              addOpen = true;
              addAck = false;
              addValidation = '';
            "
          >
            {{ t('operator.addExisting') }}
          </AppButton>
        </template>
        <template #cell-role="{ row }">
          <AppBadge :variant="roleVariant(row.role)">
            {{ t(`cabinet.role_${row.role}`) }}
          </AppBadge>
        </template>
        <template #actions="{ row }">
          <template v-if="canManageMember(row)">
            <AppButton
              icon="pencil"
              :label="t('account.changeRole')"
              @click="openRole(row)"
            />
            <AppButton
              icon="trash"
              :label="t('account.removeMember')"
              @click="openRemove(row)"
            />
          </template>
        </template>
      </AppDataTable>
    </AppPageSection>

    <AppDialog
      v-model="addOpen"
      :title="$t('operator.addExisting')"
      :persistent="busy"
    >
      <AppFormPage
        width="full"
        :submitting="busy"
        :submit-disabled="!addAck"
        :action-error="addValidation || actionErrorText"
        :submit-label="$t('workbench.add')"
        :show-cancel="false"
        submit-icon="plus"
        @submit="confirmAdd"
      >
        <p>{{ $t('operator.directMembershipHint') }}</p>
        <AppInput
          id="membership-existing-user"
          v-model="addUserId"
          :label="$t('workbench.fields.user_id')"
          required
          :disabled="busy"
        />
        <AppDropdown
          v-model="addRole"
          :label="$t('workbench.fields.role')"
          :options="addRoles"
          show-label
          :disabled="busy"
        />
        <AppCheckbox
          id="membership-direct-ack"
          v-model="addAck"
          :label="$t('workbench.confirmAction')"
          :disabled="busy"
        />
      </AppFormPage>
    </AppDialog>
    <MemberRoleDialog
      v-model="roleOpen"
      :member-email="roleTarget?.email ?? ''"
      :roles="roleOptions"
      :busy="busy"
      :error="roleOpen ? actionErrorText : null"
      @confirm="confirmRole"
    />
    <AppConfirmDialog
      v-model="removeOpen"
      :title="$t('account.removeDialogTitle')"
      :description="
        $t('account.removeDialogDescription', {
          email: removeTarget?.email ?? '',
          role: removeTarget ? $t(`cabinet.role_${removeTarget.role}`) : '',
        })
      "
      :confirm-label="$t('account.confirmRemove')"
      :busy="busy"
      :action-error="actionErrorText"
      danger
      @confirm="confirmRemove"
    />
    <ReauthenticateDialog
      v-model="reauthOpen"
      @authenticated="resume"
      @cancelled="cancel"
    />
  </section>
</template>

<style scoped>
.members {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-16);
  min-width: 0;
}

.members__notice {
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

.members__notice a {
  font-weight: var(--type-body-medium-emphasis-weight);
}
</style>
