<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, watch } from 'vue';
import { RouterView, useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { useAccountStore } from '@/core/account/accountStore';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { ApiError } from '@/shared/api/errors';
import { Inbox, Message } from '@/shared/ui/icons';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppEntityPage from '@/shared/ui/pages/AppEntityPage.vue';
import type { AppTabItem } from '@/shared/ui/navigation/AppTabs.vue';
import AccountStatus from './AccountStatus.vue';
import AccountSwitcher from './AccountSwitcher.vue';

const store = useAccountStore();
const adminAuth = useAdminAuthStore();
const route = useRoute();
const router = useRouter();
const { t } = useI18n();

const accountId = computed(() => String(route.params.accountId ?? ''));
const detail = computed(() => store.accountDetail);
const notFound = computed(
  () => store.detailError instanceof ApiError && store.detailError.status === 404,
);
const accessDenied = computed(
  () => store.detailError instanceof ApiError && store.detailError.status === 403,
);
const errorText = computed(() =>
  store.detailError === null || notFound.value || accessDenied.value
    ? null
    : (store.detailErrorMessage ?? t('common.unexpectedError')),
);
const canViewMembers = computed(() => detail.value?.permissions.view_members === true);
const canManageInvitations = computed(() => detail.value?.permissions.manage_members === true);
const canManageBilling = computed(() => detail.value?.permissions.manage_billing === true);
const canReadAccount = computed(() => detail.value?.permissions.read_account === true);
const canViewAudit = computed(() => detail.value?.permissions.manage_members === true);
const activeTab = computed(() => String(route.name ?? 'account-overview'));
const tabItems = computed<AppTabItem[]>(() => {
  if (!detail.value) return [];
  const accountIdParam = detail.value.id;
  const items: AppTabItem[] = [
    {
      value: 'account-overview',
      label: t('account.overview'),
      to: { name: 'account-overview', params: { accountId: accountIdParam } },
    },
  ];
  if (canViewMembers.value) {
    items.push({
      value: 'account-members',
      label: t('account.members'),
      to: { name: 'account-members', params: { accountId: accountIdParam } },
    });
  }
  if (canManageInvitations.value) {
    items.push({
      value: 'account-invitations',
      label: t('invitations.title'),
      to: { name: 'account-invitations', params: { accountId: accountIdParam } },
    });
  }
  if (canManageBilling.value) {
    items.push({
      value: 'account-billing',
      label: t('billing.title'),
      to: { name: 'account-billing', params: { accountId: accountIdParam } },
    });
  }
  if (canReadAccount.value) {
    items.push(
      {
        value: 'account-usage',
        label: t('usage.title'),
        to: { name: 'account-usage', params: { accountId: accountIdParam } },
      },
      {
        value: 'account-analytics',
        label: t('analytics.title'),
        to: { name: 'account-analytics', params: { accountId: accountIdParam } },
      },
    );
  }
  if (canViewAudit.value) {
    items.push({
      value: 'account-audit',
      label: t('audit.title'),
      to: { name: 'account-audit', params: { accountId: accountIdParam } },
    });
  }
  return items;
});

watch(
  accountId,
  (id) => {
    if (id !== '') {
      void store.loadAccount(id);
    }
  },
  { immediate: true },
);

onMounted(() => {
  if (store.accounts.length === 0 && !store.loading) {
    void store.loadPage(0);
  }
});

onBeforeUnmount(() => {
  store.invalidateAccount();
});

function switchAccount(id: string): void {
  void router.push({ name: 'account-overview', params: { accountId: id } });
}
</script>

<template>
  <AppEntityPage
    class="account-layout"
    :title="detail?.display_name ?? $t('account.details')"
    :loading="store.detailLoading || (detail === null && store.detailError === null)"
    :error="errorText"
    :not-found="notFound"
    :not-found-message="$t('account.notFoundOrNoAccess')"
    :access-denied="accessDenied"
    :access-denied-message="$t('account.accessDenied')"
    :back-to="{ name: 'cabinet' }"
    :back-label="$t('account.backToCabinet')"
    :tabs="detail ? tabItems : []"
    :active-tab="activeTab"
    :tabs-label="$t('account.sections')"
    :title-class="detail ? 'account-layout__name' : undefined"
    @retry="store.loadAccount(accountId)"
  >
    <template #status>
      <template v-if="detail">
        <AccountStatus
          :status="detail.status"
          :onboarding-state="detail.onboarding_state"
        />
        <AppBadge variant="primary">{{ $t(`cabinet.role_${detail.role}`) }}</AppBadge>
      </template>
    </template>
    <template #meta>
      <p
        v-if="detail"
        class="account-layout__code"
      >
        {{ detail.code }}
      </p>
    </template>
    <template #actions>
      <AccountSwitcher
        v-if="detail && store.total > 1"
        :current-id="detail.id"
        :current-name="detail.display_name"
        @select="switchAccount"
      />
      <template v-if="detail && adminAuth.isAuthenticated">
        <AppIconButton
          :label="$t('navigation.chat')"
          :to="{ name: 'universal-chat' }"
        >
          <Message
            :size="18"
            aria-hidden="true"
          />
        </AppIconButton>
        <AppIconButton
          :label="$t('nav.notifications')"
          :to="{ name: 'universal-notifications' }"
        >
          <Inbox
            :size="18"
            aria-hidden="true"
          />
        </AppIconButton>
      </template>
    </template>
    <RouterView />
  </AppEntityPage>
</template>

<style scoped>
.account-layout__code {
  margin: 0;
  color: var(--text-3);
  font-family: var(--font-mono);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  overflow-wrap: anywhere;
}
</style>
