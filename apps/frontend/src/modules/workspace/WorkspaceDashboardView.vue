<script setup lang="ts">
import AppMetricCard from '@/shared/ui/data/AppMetricCard.vue';
import AppMetricGrid from '@/shared/ui/data/AppMetricGrid.vue';

import { computed, onBeforeUnmount, onMounted, ref, useId, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { workspaceDestination, switchLinkedOrganization } from './workspaceLinks';
import { useI18n } from 'vue-i18n';
import { codeLabel, moduleLabel } from '@/shared/i18n/codeLabel';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { Layers, RotateCw } from '@/shared/ui/icons';
import { useWorkspacePreference } from '@/shared/composables/useWorkspacePreference';
import {
  workspaceApi,
  type WorkspaceDashboardResponse,
  type WorkspaceQuickAction,
  type WorkspaceSummaryItem,
} from '@/shared/api/workspaceApi';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { formatDateTime } from '@/shared/formatting/date';
import { formatNumber } from '@/shared/formatting/number';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppSortableList from '@/shared/ui/fields/AppSortableList.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import { coreAdminSessionEpoch } from '@/core/admin/session';
import { useRecentOperations } from './useRecentOperations';
import { useOperationsCenter } from './useOperationsCenter';
import { useWorkspaceAction } from './useWorkspaceAction';
import { operationStatusLabel, operationTitle } from './workspaceLabels';

const { t, te, locale } = useI18n();
const auth = useAdminAuthStore();
const router = useRouter();
const route = useRoute();
const operations = useOperationsCenter();
const { run, confirmation, confirm, dismiss } = useWorkspaceAction(() => {
  void loadDashboard();
});

const loading = ref(true);
const needsOrganization = ref(false);
const error = ref('');
const dashboard = ref<WorkspaceDashboardResponse | null>(null);

const counterRoutes: Record<string, string> = {
  activeOperations: '/workspace?panel=operations',
  trashCount: '/trash',
  unreadNotifications: '/notifications-center',
  unreadChatMessages: '/chat',
  chatRooms: '/chat',
  activeActivities: '/activities',
  mediaAssetsCount: '/drive',
  deviceAlerts: '/devices',
};
function destination(path?: string) {
  return workspaceDestination(router, path, dashboard.value?.organizationId);
}

const summaryCards = computed<WorkspaceSummaryItem[]>(() => {
  const raw = dashboard.value?.summary;
  if (!raw) return [];
  const cards = Array.isArray(raw)
    ? raw
    : Object.entries(raw).map(([key, value]) => ({
        key,
        label: codeLabel(`workspace.counters.${key}`, key, 'workspace.summaryTitle'),
        value,
      }));
  return cards
    .filter(({ value }) => value !== 0 && value !== '0' && String(value).trim() !== '')
    .map((card) => ({
      ...card,
      route: destination(
        'route' in card && typeof card.route === 'string' ? card.route : counterRoutes[card.key],
      ),
    }));
});

const {
  operations: recentOps,
  limit: recentLimit,
  options: recentLimitOptions,
  busy: recentBusy,
  unavailable: recentUnavailable,
  canChoose: showRecentLimit,
  selectLimit,
  load: retryRecentLimit,
} = useRecentOperations(dashboard);

const quickActions = computed(() =>
  (dashboard.value?.quickActions ?? [])
    .filter(
      (action) => !['/search', '/trash', '/notifications-center'].includes(action.route ?? ''),
    )
    .map((action) => ({ ...action, route: destination(action.route) }))
    .filter((action) => action.actionCode || action.route),
);
const recentActivity = computed(() =>
  (dashboard.value?.recentActivity ?? [])
    .filter((entry) => entry.type !== 'operation')
    .map((entry) => ({ ...entry, route: destination(entry.route) })),
);

function dashboardLabel(id: string, fallback: string): string {
  const key = `workspace.dashboardLabels.${id.replaceAll('.', '_')}`;
  return te(key) ? t(key) : fallback;
}

type DashboardBlock =
  | { id: string; title: string; kind: 'summary' | 'actions' | 'activity' | 'operations' }
  | {
      id: string;
      title: string;
      kind: 'widget';
      widget: WorkspaceDashboardResponse['widgets'][number];
    };

const availableBlocks = computed(() => {
  const current = dashboard.value;
  if (!current) return [];
  const blocks: DashboardBlock[] = [];
  if (summaryCards.value.length) {
    blocks.push({ id: 'summary', kind: 'summary', title: t('workspace.summaryTitle') });
  }
  if (quickActions.value.length) {
    blocks.push({ id: 'actions', kind: 'actions', title: t('workspace.quickActionsTitle') });
  }
  for (const widget of current.widgets) {
    // The shell already supplies a live, configurable operation history.
    if (widget.id !== 'workspace.operations' && widget.items?.length) {
      blocks.push({
        id: widget.id,
        kind: 'widget',
        title: dashboardLabel(widget.id, widget.title),
        widget: {
          ...widget,
          route: destination(widget.route),
          items: widget.items.map((item) => ({ ...item, route: destination(item.route) })),
        },
      });
    }
  }
  if (recentActivity.value.length) {
    blocks.push({ id: 'activity', kind: 'activity', title: t('workspace.recentActivityTitle') });
  }
  if (recentOps.value.length) {
    blocks.push({
      id: 'operations',
      kind: 'operations',
      title: t('workspace.recentOperationsTitle'),
    });
  }
  return blocks;
});

function readLayout(raw: unknown): { order: string[]; hidden: string[] } {
  const layout = raw && typeof raw === 'object' ? (raw as Record<string, unknown>) : {};
  const ids = (value: unknown) =>
    Array.isArray(value)
      ? [
          ...new Set(
            value.filter((id): id is string => typeof id === 'string' && id.length <= 128),
          ),
        ].slice(0, 100)
      : [];
  return { order: ids(layout.order), hidden: ids(layout.hidden) };
}

const canCustomize = computed(() => availableBlocks.value.length > 1);
const layoutOpen = ref(false);
const layoutId = useId();
const { value: layout, ready: layoutReady } = useWorkspacePreference(
  () => 'dashboard.layout',
  readLayout,
  undefined,
  () => canCustomize.value,
);
const blocksById = computed(() => new Map(availableBlocks.value.map((block) => [block.id, block])));
const orderedBlocks = computed(() => {
  const ids = new Set([...layout.value.order, ...blocksById.value.keys()]);
  return [...ids].flatMap((id) => {
    const block = blocksById.value.get(id);
    return block ? [block] : [];
  });
});
const visibleBlocks = computed(() =>
  canCustomize.value
    ? orderedBlocks.value.filter(({ id }) => !layout.value.hidden.includes(id))
    : availableBlocks.value,
);
const blockOrder = computed({
  get: () => orderedBlocks.value.map(({ id }) => id),
  set: (order: string[]) => {
    layout.value = {
      ...layout.value,
      order: [...order, ...layout.value.order.filter((id) => !blocksById.value.has(id))],
    };
  },
});

function setBlockVisible(id: string, visible: boolean): void {
  layout.value = {
    ...layout.value,
    hidden: visible
      ? layout.value.hidden.filter((key) => key !== id)
      : [...layout.value.hidden, id],
  };
}

let loadSeq = 0;
let loadAbort: AbortController | undefined;

async function loadDashboard(refresh = false): Promise<void> {
  loadAbort?.abort();
  const { signal } = (loadAbort = new AbortController());
  const seq = ++loadSeq;
  loading.value = true;
  error.value = '';
  try {
    const orgId = await operations.ensureOrganization(refresh);
    if (seq !== loadSeq) return;
    needsOrganization.value = !orgId;
    if (!orgId) {
      dashboard.value = null;
      return;
    }
    const res = await workspaceApi.getDashboard(orgId, signal);
    if (seq !== loadSeq) return;
    dashboard.value = res;
  } catch (caught) {
    if (seq === loadSeq) {
      error.value = resolveErrorMessage(caught);
    }
  } finally {
    if (seq === loadSeq) {
      loading.value = false;
    }
  }
}

function handleOrganizationChange(nextOrgId: string | string[]): void {
  if (
    typeof nextOrgId === 'string' &&
    nextOrgId !== '' &&
    nextOrgId !== operations.organizationId
  ) {
    if (!switchLinkedOrganization(router, nextOrgId)) operations.setOrganizationId(nextOrgId);
  }
}

async function runQuickAction(action: WorkspaceQuickAction): Promise<void> {
  if (action.actionCode) {
    await run({
      payload: {
        actionCode: action.actionCode,
        organizationId: dashboard.value?.organizationId ?? undefined,
      },
      description: action.description,
      danger: action.dangerous,
    });
    return;
  }
  if (action.route) {
    await router.push(action.route);
  }
}

watch([() => operations.organizationId, coreAdminSessionEpoch], () => {
  layoutOpen.value = false;
  dashboard.value = null;
  void loadDashboard();
});

watch(
  () => route.query.panel,
  (panel) => {
    if (panel !== 'operations') return;
    operations.drawerOpen = true;
    const query = { ...route.query };
    delete query.panel;
    void router.replace({ path: route.path, query, hash: route.hash });
  },
  { immediate: true },
);
onMounted(() => {
  void loadDashboard();
});
onBeforeUnmount(() => {
  loadSeq += 1;
  loadAbort?.abort();
});
</script>

<template>
  <AppPage
    class="ws-dashboard"
    width="wide"
    data-testid="workspace-dashboard"
  >
    <template #header>
      <AppPageHeader :title="$t('workspace.title')">
        <template #actions>
          <AppIconButton
            :label="t('common.refresh')"
            :disabled="loading"
            @click="loadDashboard(true)"
          >
            <RotateCw
              size="var(--icon-control)"
              aria-hidden="true"
            />
          </AppIconButton>
        </template>
      </AppPageHeader>
    </template>

    <AppToolbar
      v-if="operations.organizations.length > 1 || canCustomize"
      inline-filters
    >
      <template
        v-if="operations.organizations.length > 1"
        #filters
      >
        <AppDropdown
          id="workspace-org-dropdown"
          data-testid="workspace-org-select"
          :model-value="operations.organizationId ?? ''"
          :label="t('workspace.organizationLabel')"
          :options="operations.organizations.map((o) => ({ value: o.id, label: o.name }))"
          fit="content"
          @update:model-value="handleOrganizationChange"
        />
      </template>
      <template
        v-if="canCustomize"
        #actions
      >
        <AppButton
          leading-icon="settings"
          variant="secondary"
          :disabled="!layoutReady"
          @click="layoutOpen = true"
        >
          {{ t('workspace.dashboardLayout') }}
        </AppButton>
      </template>
    </AppToolbar>

    <AppSkeleton
      v-if="(loading && !dashboard) || (canCustomize && !layoutReady)"
      variant="card"
      :lines="4"
    />

    <AppErrorState
      v-else-if="error"
      :message="error"
    >
      <AppButton
        leading-icon="restart"
        variant="secondary"
        @click="loadDashboard(true)"
      >
        {{ $t('common.retry') }}
      </AppButton>
    </AppErrorState>

    <AppEmptyState
      v-else-if="needsOrganization"
      :title="t('workspace.noOrganization')"
    />

    <template v-else-if="dashboard">
      <p
        v-if="dashboard.unavailableProviders?.length"
        class="ws-dashboard__muted"
        role="status"
      >
        {{ $t('workspace.someWidgetsUnavailable') }}
      </p>

      <div
        v-if="visibleBlocks.length"
        class="ws-dashboard__grid"
      >
        <template
          v-for="block in visibleBlocks"
          :key="block.id"
        >
          <AppMetricGrid
            v-if="block.kind === 'summary'"
            as="section"
            class="ws-dashboard__full"
            :aria-label="block.title"
          >
            <AppMetricCard
              v-for="card in summaryCards"
              :key="card.key"
              :label="card.label"
              :value="
                typeof card.value === 'number' ? formatNumber(card.value, locale) : card.value
              "
            >
              <RouterLink
                v-if="card.route"
                :to="card.route"
                class="app-compact-link"
              >
                {{ $t('workspace.openItem') }}
              </RouterLink>
            </AppMetricCard>
          </AppMetricGrid>

          <section
            v-else-if="block.kind === 'actions'"
            class="ws-dashboard__actions-grid ws-dashboard__full"
            :aria-label="block.title"
          >
            <AppButton
              v-for="action in quickActions"
              :key="action.id"
              :variant="action.dangerous ? 'danger' : 'secondary'"
              @click="runQuickAction(action)"
            >
              {{ dashboardLabel(action.id, action.title) }}
            </AppButton>
          </section>

          <AppPageSection
            v-else-if="block.kind === 'widget'"
            :title="block.title"
            class="ws-widget"
          >
            <template
              v-if="block.widget.route"
              #actions
            >
              <AppButton
                icon="arrow-right"
                variant="ghost"
                size="s"
                :label="t('workspace.openBlock', { name: block.title })"
                :to="block.widget.route"
              />
            </template>
            <p
              v-if="block.widget.description"
              class="app-caption"
            >
              {{ block.widget.description }}
            </p>
            <ul
              class="ws-widget__list"
              role="list"
            >
              <li
                v-for="item in block.widget.items"
                :key="item.id"
                class="ws-widget__item"
              >
                <div class="ws-widget__item-copy">
                  <RouterLink
                    v-if="item.route"
                    :to="item.route"
                    class="ws-widget__item-link"
                  >
                    {{ item.title }}
                  </RouterLink>
                  <strong
                    v-else
                    class="ws-widget__item-title"
                  >
                    {{ item.title }}
                  </strong>
                  <span
                    v-if="item.subtitle"
                    class="ws-widget__item-sub"
                  >
                    {{ item.subtitle }}
                  </span>
                </div>
                <AppBadge
                  v-if="item.badge || item.status"
                  variant="neutral"
                >
                  {{
                    item.badge ??
                    (item.status &&
                      (block.id === 'device_management.alerts'
                        ? codeLabel(`education.device_${item.status.toLowerCase()}`, item.status)
                        : operationStatusLabel(item.status)))
                  }}
                </AppBadge>
              </li>
            </ul>
          </AppPageSection>

          <AppPageSection
            v-else-if="block.kind === 'activity'"
            :title="block.title"
            class="ws-widget"
          >
            <ul
              class="ws-widget__list"
              role="list"
            >
              <li
                v-for="entry in recentActivity"
                :key="entry.id"
                class="ws-widget__item"
              >
                <div class="ws-widget__item-copy">
                  <RouterLink
                    v-if="entry.route"
                    :to="entry.route"
                    class="ws-widget__item-link"
                  >
                    {{ entry.title }}
                  </RouterLink>
                  <strong
                    v-else
                    class="ws-widget__item-title"
                  >
                    {{ entry.title }}
                  </strong>
                  <span class="ws-widget__item-sub">
                    {{ entry.subtitle ? `${entry.subtitle} · ` : ''
                    }}{{
                      formatDateTime(entry.createdAt, locale, auth.identity?.timezone ?? undefined)
                    }}
                  </span>
                </div>
                <AppBadge
                  v-if="entry.category || entry.status"
                  variant="neutral"
                >
                  {{
                    entry.category
                      ? moduleLabel(entry.category)
                      : entry.status && operationStatusLabel(entry.status)
                  }}
                </AppBadge>
              </li>
            </ul>
          </AppPageSection>

          <AppPageSection
            v-else
            :title="block.title"
            class="ws-widget"
          >
            <template #actions>
              <div class="ws-widget__controls">
                <AppIconButton
                  v-if="recentUnavailable"
                  :label="t('common.retry')"
                  :disabled="recentBusy"
                  @click="retryRecentLimit"
                >
                  <RotateCw
                    size="var(--icon-control)"
                    aria-hidden="true"
                  />
                </AppIconButton>
                <AppDropdown
                  v-else-if="showRecentLimit"
                  id="workspace-recent-limit"
                  :model-value="String(recentLimit)"
                  :options="recentLimitOptions"
                  :label="t('workspace.recentOperationsLimit')"
                  :tooltip="t('workspace.recentOperationsLimit')"
                  :disabled="recentBusy"
                  fit="content"
                  @update:model-value="selectLimit"
                />
                <AppIconButton
                  :label="t('workspace.openOperations')"
                  @click="operations.drawerOpen = true"
                >
                  <Layers
                    size="var(--icon-control)"
                    aria-hidden="true"
                  />
                </AppIconButton>
              </div>
            </template>
            <ul
              class="ws-widget__list"
              role="list"
            >
              <li
                v-for="op in recentOps"
                :key="op.id"
                class="ws-widget__item"
              >
                <div class="ws-widget__item-copy">
                  <strong class="ws-widget__item-title">
                    {{ operationTitle(op.actionCode, op.title) }}
                  </strong>
                  <span class="ws-widget__item-sub">
                    {{ formatDateTime(op.updatedAt, locale, auth.identity?.timezone ?? undefined) }}
                  </span>
                </div>
                <AppBadge
                  :variant="
                    op.status === 'failed'
                      ? 'danger'
                      : op.status === 'completed' || op.status === 'committed'
                        ? 'success'
                        : 'primary'
                  "
                >
                  {{ operationStatusLabel(op.status) }}
                </AppBadge>
              </li>
            </ul>
          </AppPageSection>
        </template>
      </div>
      <AppEmptyState
        v-else
        :title="t(canCustomize ? 'workspace.dashboardAllHidden' : 'workspace.noRecentActivity')"
      />
    </template>

    <AppDialog
      v-model="layoutOpen"
      :title="t('workspace.dashboardLayout')"
      :description="t('workspace.dashboardLayoutHint')"
      size="s"
    >
      <AppSortableList
        v-model="blockOrder"
        :item-label="(id) => blocksById.get(id)?.title ?? ''"
      >
        <template #actions="{ item }">
          <AppCheckbox
            :id="`${layoutId}-${item}`"
            :label="t('workspace.showBlock', { name: blocksById.get(item)?.title })"
            :model-value="!layout.hidden.includes(item)"
            hide-label
            @update:model-value="setBlockVisible(item, $event)"
          />
        </template>
      </AppSortableList>
      <template #footer>
        <AppButton
          variant="secondary"
          @click="layout = readLayout(undefined)"
        >
          {{ t('workspace.dashboardLayoutReset') }}
        </AppButton>
      </template>
    </AppDialog>

    <AppConfirmDialog
      v-bind="confirmation"
      @update:model-value="dismiss"
      @confirm="confirm"
    />
  </AppPage>
</template>

<style scoped>
.ws-dashboard__actions-grid {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}

.ws-dashboard__grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 19rem), 1fr));
  align-items: start;
  gap: var(--space-16);
}

.ws-dashboard__full {
  grid-column: 1 / -1;
}

.ws-widget__controls {
  display: flex;
  align-items: center;
  gap: var(--space-8);
}

.ws-widget__list {
  margin: 0;
  padding: 0;
  list-style: none;
}

.ws-widget__item {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-10);
  padding-block: var(--space-8);
}

.ws-widget__item + .ws-widget__item {
  border-block-start: var(--control-stroke) solid var(--border);
  transition: var(--theme-transition);
}

.ws-widget__item-copy {
  flex: 1 1 8rem;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: var(--space-2);
}

.ws-widget__item-title,
.ws-widget__item-link {
  font-size: var(--type-body-medium-size);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  overflow-wrap: anywhere;
}

.ws-widget__item-sub,
.ws-dashboard__muted {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}
</style>
