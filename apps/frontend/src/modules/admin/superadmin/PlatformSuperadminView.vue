<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppInput from '@/shared/ui/fields/AppInput.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppTabs, { type AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import SuperadminAccountsTable from './SuperadminAccountsTable.vue';
import SuperadminHealthGrid from './SuperadminHealthGrid.vue';
import SuperadminOrganizationsTable from './SuperadminOrganizationsTable.vue';
import SuperadminSessionsTable from './SuperadminSessionsTable.vue';
import type { SuperadminTab } from './types';
import { useSuperadminAccounts } from './useSuperadminAccounts';
import { useSuperadminHealth } from './useSuperadminHealth';
import { useSuperadminOrganizations } from './useSuperadminOrganizations';
import { useSuperadminSessions } from './useSuperadminSessions';
import './superadmin.css';

const { t } = useI18n();
const activeTab = ref<SuperadminTab>('organizations');
const tabItems = computed<AppTabItem[]>(() => [
  { value: 'organizations', label: t('platformAdmin.organizations') },
  { value: 'accounts', label: t('platformAdmin.moderation') },
  { value: 'sessions', label: t('platformAdmin.suspiciousSessions') },
  { value: 'health', label: t('platformAdmin.healthStatus') },
]);

const {
  organizations,
  loading: organizationsLoading,
  error: organizationsError,
  saving: organizationsSaving,
  showCreateModal: showCreateOrgModal,
  newOrg,
  showStatusModal,
  editingOrg,
  selectedStatus,
  statusOptions,
  load: loadOrganizations,
  createOrganization: handleCreateOrg,
  openStatusModal,
  updateStatus: handleUpdateOrgStatus,
} = useSuperadminOrganizations();

const {
  accounts,
  loading: accountsLoading,
  error: accountsError,
  saving: accountsSaving,
  showModerateModal,
  moderatingAccount,
  moderationReason,
  load: loadAccounts,
  openModerationModal,
  moderateAccount: handleModerateAccount,
} = useSuperadminAccounts();

const {
  sessions,
  loading: sessionsLoading,
  error: sessionsError,
  saving: sessionsSaving,
  load: loadSessions,
  revoke: handleRevokeSession,
} = useSuperadminSessions();

const { healthItems, refreshingHealth, load: loadHealth } = useSuperadminHealth();

function handleTabChange(tab: SuperadminTab): void {
  activeTab.value = tab;
  if (tab === 'organizations') void loadOrganizations();
  else if (tab === 'accounts') void loadAccounts();
  else if (tab === 'sessions') void loadSessions();
  else if (tab === 'health') void loadHealth();
}

function selectTab(value: string): void {
  handleTabChange(value as SuperadminTab);
}

onMounted(() => {
  void loadOrganizations();
});
</script>

<template>
  <AppPage
    class="superadmin"
    width="wide"
  >
    <template #header>
      <AppPageHeader
        :title="$t('platformAdmin.title')"
        :description="$t('platformAdmin.subtitle')"
      />
    </template>

    <template #toolbar>
      <AppTabs
        :model-value="activeTab"
        :items="tabItems"
        :label="t('platformAdmin.title')"
        @update:model-value="selectTab"
      />
    </template>

    <div
      v-if="activeTab === 'organizations'"
      class="superadmin__pane"
    >
      <div class="superadmin__actions">
        <AppButton
          variant="primary"
          size="m"
          @click="showCreateOrgModal = true"
        >
          {{ $t('platformAdmin.createOrg') }}
        </AppButton>
      </div>

      <AppErrorState
        v-if="organizationsError"
        :message="organizationsError"
        :action-label="$t('common.retry')"
        @action="loadOrganizations"
      />

      <AppCard
        v-else-if="organizationsLoading"
        class="superadmin__card"
      >
        <AppSkeleton
          variant="table"
          :rows="5"
          :columns="6"
        />
      </AppCard>

      <SuperadminOrganizationsTable
        v-else-if="organizations.length > 0"
        :organizations="organizations"
        @change-status="openStatusModal"
      />

      <AppEmptyState
        v-else
        :title="$t('common.empty')"
        :description="$t('platformAdmin.subtitle')"
      />
    </div>

    <div
      v-else-if="activeTab === 'accounts'"
      class="superadmin__pane"
    >
      <AppErrorState
        v-if="accountsError"
        :message="accountsError"
        :action-label="$t('common.retry')"
        @action="loadAccounts"
      />

      <AppCard
        v-else-if="accountsLoading"
        class="superadmin__card"
      >
        <AppSkeleton
          variant="table"
          :rows="5"
          :columns="6"
        />
      </AppCard>

      <SuperadminAccountsTable
        v-else-if="accounts.length > 0"
        :accounts="accounts"
        @moderate="openModerationModal"
      />

      <AppEmptyState
        v-else
        :title="$t('common.empty')"
        :description="$t('platformAdmin.subtitle')"
      />
    </div>

    <div
      v-else-if="activeTab === 'sessions'"
      class="superadmin__pane"
    >
      <AppErrorState
        v-if="sessionsError"
        :message="sessionsError"
        :action-label="$t('common.retry')"
        @action="loadSessions"
      />

      <AppCard
        v-else-if="sessionsLoading"
        class="superadmin__card"
      >
        <AppSkeleton
          variant="table"
          :rows="5"
          :columns="6"
        />
      </AppCard>

      <SuperadminSessionsTable
        v-else-if="sessions.length > 0"
        :sessions="sessions"
        :saving="sessionsSaving"
        @revoke="handleRevokeSession"
      />

      <AppEmptyState
        v-else
        :title="$t('platformAdmin.noSuspiciousSessions')"
        :description="$t('platformAdmin.subtitle')"
      />
    </div>

    <div
      v-else-if="activeTab === 'health'"
      class="superadmin__pane"
    >
      <div class="superadmin__actions">
        <AppButton
          variant="secondary"
          size="m"
          :loading="refreshingHealth"
          @click="loadHealth"
        >
          {{ $t('platformAdmin.refreshHealth') }}
        </AppButton>
      </div>

      <SuperadminHealthGrid :items="healthItems" />
    </div>

    <AppDialog
      v-model="showCreateOrgModal"
      :title="$t('platformAdmin.createOrg')"
    >
      <form
        class="superadmin__dialog-form"
        @submit.prevent="handleCreateOrg"
      >
        <AppInput
          id="superadmin-new-org-name"
          v-model="newOrg.name"
          :label="$t('platformAdmin.orgName')"
          :placeholder="$t('platformAdmin.orgNameExample')"
          required
        />
        <AppInput
          id="superadmin-new-org-slug"
          v-model="newOrg.slug"
          :label="$t('platformAdmin.orgSlug')"
          placeholder="acme-global"
          required
        />
        <div class="superadmin__form-actions">
          <AppButton
            variant="secondary"
            @click="showCreateOrgModal = false"
          >
            {{ $t('common.cancel') }}
          </AppButton>
          <AppButton
            variant="primary"
            type="submit"
            :loading="organizationsSaving"
            :disabled="!newOrg.name.trim() || !newOrg.slug.trim()"
          >
            {{ $t('admin.create') }}
          </AppButton>
        </div>
      </form>
    </AppDialog>

    <AppDialog
      v-model="showStatusModal"
      :title="$t('platformAdmin.changeStatus')"
    >
      <div
        v-if="editingOrg"
        class="superadmin__dialog-form"
      >
        <p>
          <strong>{{ $t('platformAdmin.organization') }}</strong>
          {{ editingOrg.name }}
        </p>
        <AppDropdown
          id="superadmin-organization-status"
          v-model="selectedStatus"
          class="superadmin__select"
          :label="$t('developer.status')"
          :options="statusOptions"
          show-label
        />
        <div class="superadmin__form-actions">
          <AppButton
            variant="secondary"
            @click="showStatusModal = false"
          >
            {{ $t('common.cancel') }}
          </AppButton>
          <AppButton
            variant="primary"
            :loading="organizationsSaving"
            @click="handleUpdateOrgStatus"
          >
            {{ $t('common.save') }}
          </AppButton>
        </div>
      </div>
    </AppDialog>

    <AppDialog
      v-model="showModerateModal"
      :title="$t('platformAdmin.moderation')"
    >
      <div
        v-if="moderatingAccount"
        class="superadmin__dialog-form"
      >
        <p>
          <strong>{{ $t('platformAdmin.accountEmail') }}</strong>
          {{ moderatingAccount.email }}
        </p>
        <AppInput
          id="superadmin-moderate-reason"
          v-model="moderationReason"
          :label="$t('platformAdmin.reasonPrompt')"
          :placeholder="$t('platformAdmin.reasonExample')"
        />
        <div class="superadmin__form-actions">
          <AppButton
            variant="secondary"
            @click="showModerateModal = false"
          >
            {{ $t('common.cancel') }}
          </AppButton>
          <AppButton
            variant="primary"
            :loading="accountsSaving"
            @click="handleModerateAccount"
          >
            {{ $t('common.submit') }}
          </AppButton>
        </div>
      </div>
    </AppDialog>
  </AppPage>
</template>
