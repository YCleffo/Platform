<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, watch } from 'vue';
import { RouterLink, RouterView, useRoute, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { useAccountStore } from '@/core/account/accountStore';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { ApiError } from '@/shared/api/errors';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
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
const errorText = computed(() => {
  const error = store.detailError;
  if (error instanceof ApiError) {
    if (error.status === 404) {
      return t('account.notFoundOrNoAccess');
    }
    if (error.status === 403) {
      return t('errors.accessDenied');
    }
  }
  return store.detailErrorMessage ?? t('common.unexpectedError');
});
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
  <section class="account-layout">
    <nav
      class="account-layout__breadcrumbs"
      :aria-label="$t('account.sections')"
    >
      <RouterLink :to="{ name: 'cabinet' }">{{ $t('account.backToCabinet') }}</RouterLink>
      <span
        v-if="detail"
        class="account-layout__crumb-current"
      >
        {{ detail.display_name }}
      </span>
      <RouterLink
        v-if="detail && adminAuth.isAuthenticated"
        :to="{ name: 'universal-chat' }"
      >
        {{ $t('navigation.chat') }}
      </RouterLink>
      <RouterLink
        v-if="detail && adminAuth.isAuthenticated"
        :to="{ name: 'universal-notifications' }"
      >
        {{ $t('nav.notifications') }}
      </RouterLink>
    </nav>

    <AppSkeleton
      v-if="store.detailLoading || (detail === null && store.detailError === null)"
      variant="card"
      :lines="3"
    />

    <AppErrorState
      v-else-if="store.detailError"
      :message="errorText"
    >
      <AppButton
        variant="secondary"
        @click="store.loadAccount(accountId)"
      >
        {{ $t('common.retry') }}
      </AppButton>
    </AppErrorState>

    <template v-else-if="detail">
      <header class="account-layout__header">
        <div class="account-layout__identity">
          <h1 class="account-layout__name">{{ detail.display_name }}</h1>
          <p class="account-layout__code">{{ detail.code }}</p>
          <div class="account-layout__badges">
            <AccountStatus
              :status="detail.status"
              :onboarding-state="detail.onboarding_state"
            />
            <AppBadge variant="primary">{{ $t(`cabinet.role_${detail.role}`) }}</AppBadge>
          </div>
        </div>
        <AccountSwitcher
          v-if="store.total > 1"
          :current-id="detail.id"
          :current-name="detail.display_name"
          @select="switchAccount"
        />
      </header>

      <AppTabs
        :model-value="activeTab"
        :items="tabItems"
        :label="$t('account.sections')"
      />

      <RouterView />
    </template>
  </section>
</template>

<style scoped>
.account-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--space-16);
  max-width: 1120px;
  margin: 0 auto;
}

.account-layout__breadcrumbs {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-8);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  color: var(--text-3);
  transition: var(--theme-transition);
}

.account-layout__crumb-current {
  color: var(--text-2);
  transition: var(--theme-transition);
}

.account-layout__header {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
  padding: var(--space-20);
  background: var(--card);
  border: 1px solid var(--border);
  border-radius: var(--radius-card-m);
  transition: var(--theme-transition);
}

.account-layout__identity {
  display: grid;
  gap: var(--space-4);
  min-width: 0;
}

.account-layout__name {
  font-size: var(--type-h1-size);
  line-height: var(--type-h1-line);
  font-weight: var(--type-h1-weight);
  letter-spacing: var(--type-h1-tracking);
  color: var(--text-1);
  overflow-wrap: anywhere;
  transition: var(--theme-transition);
}

.account-layout__code {
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  color: var(--text-3);
  font-family: var(--font-mono);
  transition: var(--theme-transition);
}

.account-layout__badges {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
  margin-top: var(--space-4);
}

@media (min-width: 768px) {
  .account-layout {
    gap: var(--space-20);
  }

  .account-layout__header {
    flex-direction: row;
    align-items: flex-start;
    justify-content: space-between;
    padding: var(--space-24);
  }
}
</style>
