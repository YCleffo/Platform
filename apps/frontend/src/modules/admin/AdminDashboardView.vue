<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { cachedAdminGet, peekAdminCache } from './adminCache';
import { useAdminOperation } from './useAdminOperation';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { ApiResponseError } from '@/shared/api/errors';
import { isRecord } from '@/shared/api/guards';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { vTooltip } from '@/shared/ui/overlays/tooltip';
import { organizationPagePath } from '@/shared/api/core/organizationPages';
import { organizationResource } from './workbench/catalog';
import AdminDashboardStatistics from './AdminDashboardStatistics.vue';
import PlatformHealthSection from './superadmin/PlatformHealthSection.vue';
import { usePlatformHealthAccess } from './superadmin/useSuperadminHealth';

const auth = useAdminAuthStore();
const canViewHealth = usePlatformHealthAccess();
const operationGuard = useAdminOperation();
const { t, n, te } = useI18n();
const toast = useToast();
const refreshing = ref(false);
const counts = ref<Record<string, number>>({});
const accountStatuses = ref<AccountStatusCount[]>([]);
const accountError = ref<string>();
const failed = ref<string[]>([]);

interface CountResource {
  key: string;
  permission: string;
  path: string;
  label: string;
  shortLabel?: string;
  to: RouteLocationRaw;
}

const resources: CountResource[] = [
  {
    key: 'organizations',
    permission: 'core.organizations.read',
    path: organizationResource.path,
    label: 'admin.organizations',
    to: { name: 'admin-organizations' },
  },
  {
    key: 'persons',
    permission: 'core.persons.read',
    path: '/core/persons',
    label: 'admin.persons',
    shortLabel: 'admin.metricCard.persons',
    to: { name: 'admin-persons' },
  },
  {
    key: 'accounts',
    permission: 'core.accounts.read',
    path: '/core/accounts',
    label: 'admin.accounts',
    shortLabel: 'admin.metricCard.accounts',
    to: { name: 'admin-accounts' },
  },
  {
    key: 'roles',
    permission: 'core.rbac.read',
    path: '/core/roles',
    label: 'admin.rbac',
    to: { name: 'admin-rbac' },
  },
  {
    key: 'modules',
    permission: 'core.modules.read',
    path: '/core/modules',
    label: 'admin.modules',
    to: { name: 'admin-modules' },
  },
  {
    key: 'flags',
    permission: 'core.feature_flags.read',
    path: '/core/feature-flags',
    label: 'admin.featureFlags',
    shortLabel: 'admin.metricCard.flags',
    to: { name: 'admin-settings', query: { tab: 'flags' } },
  },
  {
    key: 'privacy',
    permission: 'core.privacy.requests.read',
    path: '/core/privacy/requests',
    label: 'admin.privacyRequests',
    shortLabel: 'admin.metricCard.privacy',
    to: { name: 'admin-privacy' },
  },
  {
    key: 'legalHolds',
    permission: 'core.privacy.legal_holds.read',
    path: '/core/privacy/legal-holds',
    label: 'admin.legalHolds',
    shortLabel: 'admin.metricCard.legalHolds',
    to: { name: 'admin-privacy', query: { tab: 'holds' } },
  },
  {
    key: 'audit',
    permission: 'core.superadmin',
    path: '/core/audit-events',
    label: 'admin.audit',
    shortLabel: 'admin.metricCard.audit',
    to: { name: 'admin-audit' },
  },
];
const accessibleResources = computed(() =>
  resources.filter((resource) => auth.can(resource.permission)),
);

interface AccountStatusCount {
  status: string;
  count: number;
}

function countOf(data: unknown): number | null {
  if (Array.isArray(data)) return data.length;
  if (!isRecord(data)) return null;
  const total =
    typeof data.total === 'number'
      ? data.total
      : isRecord(data.pagination)
        ? data.pagination.total
        : undefined;
  const count =
    typeof total === 'number' ? total : Array.isArray(data.items) ? data.items.length : undefined;
  return count !== undefined && Number.isSafeInteger(count) && count >= 0 ? count : null;
}

function statusCountsOf(data: unknown, total: number): AccountStatusCount[] | null {
  if (!isRecord(data) || !Array.isArray(data.statusCounts)) return null;
  const rows: AccountStatusCount[] = [];
  const seen = new Set<string>();
  let sum = 0;
  for (const row of data.statusCounts) {
    if (
      !isRecord(row) ||
      typeof row.status !== 'string' ||
      !row.status ||
      seen.has(row.status) ||
      typeof row.count !== 'number' ||
      !Number.isSafeInteger(row.count) ||
      row.count <= 0
    )
      return null;
    seen.add(row.status);
    rows.push({ status: row.status, count: row.count });
    sum += row.count;
  }
  return sum === total ? rows : null;
}

function pathFor(resource: CountResource): string {
  if (resource.key === 'organizations')
    return organizationPagePath(resource.path, { limit: 1, offset: 0 });
  if (resource.key === 'accounts') return `${resource.path}?limit=1&offset=0&includeStatusCounts=1`;
  return resource.path.includes('/privacy/legal-holds')
    ? resource.path
    : `${resource.path}?limit=100&offset=0`;
}

function apply(resource: CountResource, data: unknown): boolean {
  const count = countOf(data);
  if (count === null) return false;
  if (resource.key === 'accounts') {
    const statuses = statusCountsOf(data, count);
    if (!statuses) return false;
    accountStatuses.value = statuses;
  }
  counts.value = { ...counts.value, [resource.key]: count };
  return true;
}

async function load(): Promise<void> {
  const operation = operationGuard.begin();
  failed.value = [];
  accountError.value = undefined;
  const accessible = accessibleResources.value;
  for (const resource of accessible) {
    apply(resource, peekAdminCache<unknown>(pathFor(resource)));
  }
  refreshing.value = accessible.length > 0;
  for (const resource of accessible) {
    const path = pathFor(resource);
    try {
      if (!operationGuard.current(operation)) return;
      const data = await cachedAdminGet<unknown>(path, peekAdminCache(path) !== undefined);
      if (!operationGuard.current(operation)) return;
      if (!apply(resource, data)) throw new ApiResponseError(path);
    } catch (error) {
      if (!operationGuard.current(operation)) return;
      const next = { ...counts.value };
      delete next[resource.key];
      counts.value = next;
      const message = resolveErrorMessage(error);
      if (resource.key === 'accounts') {
        accountStatuses.value = [];
        accountError.value = message;
      }
      failed.value.push(`${t(resource.label)} · ${message}`);
    }
  }
  if (!operationGuard.current(operation)) return;
  refreshing.value = false;
  if (failed.value.length > 0) {
    toast.show(t('admin.partialDashboard'), 'error', 5000);
  }
}

const cards = computed(() =>
  accessibleResources.value.map(({ key, label, shortLabel, to }) => {
    const fullLabel = t(label);
    const caption = shortLabel ? t(shortLabel) : fullLabel;
    const value = counts.value[key];
    return {
      key,
      label: fullLabel,
      caption,
      to,
      value,
      count: value === undefined ? (refreshing.value ? '…' : '—') : n(value),
      description: caption === fullLabel ? undefined : fullLabel,
    };
  }),
);
const statusRows = computed(() =>
  accountStatuses.value.map(({ status: key, count: value }) => {
    const message = `admin.dashboardAccountStatus.${key}`;
    return { key, value, label: t(te(message) ? message : 'admin.dashboardAccountStatus.unknown') };
  }),
);

onMounted(load);
</script>

<template>
  <AppPage
    class="admin-dashboard"
    width="wide"
    header-visually-hidden
  >
    <template #header>
      <AppPageHeader :title="$t('admin.dashboardTitle')" />
    </template>

    <PlatformHealthSection v-if="canViewHealth" />
    <AppEmptyState
      v-if="!cards.length && !canViewHealth"
      :title="$t('admin.emptyText')"
    />

    <template v-if="cards.length">
      <section
        class="admin-dashboard__cards"
        :aria-label="$t('admin.metricCard.title')"
        :aria-busy="refreshing"
      >
        <AppCard
          v-for="card in cards"
          :key="card.key"
          v-tooltip.delayed="card.description"
          :to="card.to"
          :aria-description="card.description"
          class="admin-dashboard__card"
          padding="compact"
        >
          <span>{{ card.caption }}</span>
          <strong>{{ card.count }}</strong>
        </AppCard>
      </section>

      <AdminDashboardStatistics
        :records="cards"
        :account-statuses="auth.can('core.accounts.read') ? statusRows : undefined"
        :account-error="accountError"
        :loading="refreshing"
      />

      <AppCard v-if="failed.length > 0">
        <h3>{{ $t('admin.partialDashboard') }}</h3>
        <ul class="admin-dashboard__failed">
          <li
            v-for="item in failed"
            :key="item"
          >
            {{ item }}
          </li>
        </ul>
      </AppCard>
    </template>
  </AppPage>
</template>

<style scoped>
.admin-dashboard {
  container: admin-overview / inline-size;
}
.admin-dashboard__cards {
  --metric-columns: 2;
  --metric-gap: var(--space-12);
  display: flex;
  flex-wrap: wrap;
  gap: var(--metric-gap);
}
.admin-dashboard__card {
  flex: 1 1 calc((100% - (var(--metric-columns) - 1) * var(--metric-gap)) / var(--metric-columns));
  min-inline-size: 0;
  display: flex;
  flex-direction: column;
  gap: var(--space-4);
  overflow-wrap: anywhere;
}
.admin-dashboard__card span {
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  color: var(--text-2);
}
.admin-dashboard__card strong {
  margin-block-start: auto;
  font-size: var(--type-metric-number-size);
  letter-spacing: var(--type-metric-number-tracking);
  line-height: var(--type-metric-number-line);
  font-weight: var(--type-metric-number-weight);
  font-variant-numeric: tabular-nums;
}
@container admin-overview (min-width: 30rem) {
  .admin-dashboard__cards {
    --metric-columns: 3;
  }
}
@container admin-overview (min-width: 49rem) {
  .admin-dashboard__cards {
    --metric-columns: 5;
  }
}
.admin-dashboard__failed {
  display: grid;
  gap: var(--space-4);
  padding-left: var(--space-20);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
  color: var(--text-2);
}
</style>
