<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { useI18n } from 'vue-i18n';
import { Layers, RotateCw } from '@/shared/ui/icons';
import {
  isConfirmationRequiredError,
  workspaceApi,
  type WorkspaceDashboardResponse,
  type WorkspaceQuickAction,
  type WorkspaceSummaryItem,
} from '@/shared/api/workspaceApi';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import { useToast } from '@/shared/composables/useToast';
import { formatDateTime } from '@/shared/formatting/date';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppPage from '@/shared/ui/pages/AppPage.vue';
import AppPageHeader from '@/shared/ui/pages/AppPageHeader.vue';
import { useOperationsCenter } from './useOperationsCenter';
import WorkspaceNavigation from './WorkspaceNavigation.vue';

const { t, locale } = useI18n();
const router = useRouter();
const toast = useToast();
const operations = useOperationsCenter();

const loading = ref(true);
const needsOrganization = ref(false);
const error = ref('');
const dashboard = ref<WorkspaceDashboardResponse | null>(null);
const confirmOpen = ref(false);
const confirmBusy = ref(false);
const pendingAction = ref<WorkspaceQuickAction | null>(null);

const summaryCards = computed<WorkspaceSummaryItem[]>(() => {
  const raw = dashboard.value?.summary;
  if (!raw) return [];
  if (Array.isArray(raw)) return raw;
  return Object.entries(raw).map(([key, value]) => ({
    key,
    label: t(`workspace.counters.${key}`, t('workspace.summaryTitle')),
    value,
  }));
});

const recentOps = computed(() => operations.operations.slice(0, 5));

const quickActions = computed(() =>
  (dashboard.value?.quickActions ?? []).filter(
    (action) =>
      action.actionCode ||
      (action.route &&
        !['/search', '/trash', '/notifications-center'].includes(action.route) &&
        router.resolve(action.route).matched.length > 0 &&
        router.resolve(action.route).name !== 'not-found'),
  ),
);

function dashboardLabel(id: string, fallback: string): string {
  return t(`workspace.dashboardLabels.${id.replaceAll('.', '_')}`, fallback);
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
    operations.setOrganizationId(nextOrgId);
  }
}

async function runQuickAction(action: WorkspaceQuickAction, confirmed = false): Promise<void> {
  if (action.dangerous && !confirmed) {
    pendingAction.value = action;
    confirmOpen.value = true;
    return;
  }
  if (action.actionCode) {
    try {
      await operations.executeAction({
        actionCode: action.actionCode,
        organizationId: dashboard.value?.organizationId ?? operations.organizationId ?? undefined,
        confirmed,
      });
      toast.success(t('workspace.cmdExecuted'));
      void loadDashboard();
    } catch (caught) {
      if (!confirmed && isConfirmationRequiredError(caught)) {
        pendingAction.value = action;
        confirmOpen.value = true;
        return;
      }
      toast.error(resolveErrorMessage(caught));
    }
    return;
  }
  if (action.route) {
    await router.push(action.route);
  }
}

async function confirmQuickAction(): Promise<void> {
  if (!pendingAction.value) return;
  confirmBusy.value = true;
  try {
    await runQuickAction(pendingAction.value, true);
    confirmOpen.value = false;
    pendingAction.value = null;
  } finally {
    confirmBusy.value = false;
  }
}

watch(
  () => operations.organizationId,
  () => {
    dashboard.value = null;
    void loadDashboard();
  },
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
      <AppPageHeader
        :title="$t('workspace.title')"
        title-visually-hidden
      />
    </template>

    <WorkspaceNavigation>
      <template #actions>
        <AppIconButton
          :label="t('common.refresh')"
          :disabled="loading"
          @click="loadDashboard(true)"
        >
          <RotateCw
            :size="18"
            aria-hidden="true"
          />
        </AppIconButton>
      </template>
    </WorkspaceNavigation>

    <AppDropdown
      v-if="operations.organizations.length > 1"
      id="workspace-org-dropdown"
      data-testid="workspace-org-select"
      :model-value="operations.organizationId ?? ''"
      :label="t('workspace.organizationLabel')"
      :options="operations.organizations.map((o) => ({ value: o.id, label: o.name }))"
      @update:model-value="handleOrganizationChange"
    />

    <AppSkeleton
      v-if="loading && !dashboard"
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

      <!-- Summary Counters -->
      <section
        v-if="summaryCards.length > 0"
        class="ws-dashboard__section"
      >
        <div class="ws-dashboard__summary-grid">
          <AppCard
            v-for="card in summaryCards"
            :key="card.key"
            class="ws-summary-card"
          >
            <span class="ws-summary-card__label">{{ card.label }}</span>
            <strong class="ws-summary-card__value">{{ card.value }}</strong>
            <RouterLink
              v-if="card.route"
              :to="card.route"
              class="ws-summary-card__link"
            >
              {{ $t('workspace.openItem') }}
            </RouterLink>
          </AppCard>
        </div>
      </section>

      <!-- Quick Actions -->
      <section
        v-if="quickActions.length"
        :aria-label="t('workspace.quickActionsTitle')"
      >
        <div class="ws-dashboard__actions-grid">
          <AppButton
            v-for="action in quickActions"
            :key="action.id"
            :variant="action.dangerous ? 'danger' : 'secondary'"
            @click="runQuickAction(action)"
          >
            {{ dashboardLabel(action.id, action.title) }}
          </AppButton>
        </div>
      </section>

      <!-- Widgets -->
      <section class="ws-dashboard__section">
        <div
          v-if="dashboard.widgets.length > 0"
          class="ws-dashboard__widgets-grid"
        >
          <AppCard
            v-for="widget in dashboard.widgets"
            :key="widget.id"
            class="ws-widget"
          >
            <header class="ws-widget__head">
              <div>
                <h3 class="ws-widget__title">{{ dashboardLabel(widget.id, widget.title) }}</h3>
                <p
                  v-if="widget.description"
                  class="ws-widget__desc"
                >
                  {{ widget.description }}
                </p>
              </div>
              <RouterLink
                v-if="widget.route"
                :to="widget.route"
                class="ws-widget__more"
              >
                {{ $t('workspace.openItem') }}
              </RouterLink>
            </header>

            <ul
              v-if="widget.items && widget.items.length > 0"
              class="ws-widget__list"
            >
              <li
                v-for="item in widget.items"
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
                  {{ item.badge ?? item.status }}
                </AppBadge>
              </li>
            </ul>
            <p
              v-else
              class="ws-dashboard__muted"
            >
              {{ widget.emptyText ?? $t('workspace.noRecentActivity') }}
            </p>
          </AppCard>
        </div>
        <AppEmptyState
          v-else
          :title="$t('workspace.noWidgets')"
        />
      </section>

      <!-- Recent Activity & Recent Operations -->
      <div class="ws-dashboard__bottom-grid">
        <AppCard class="ws-widget">
          <h2 class="ws-widget__title">{{ $t('workspace.recentActivityTitle') }}</h2>
          <ul
            v-if="dashboard.recentActivity.length > 0"
            class="ws-widget__list"
          >
            <li
              v-for="entry in dashboard.recentActivity"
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
                  }}{{ formatDateTime(entry.createdAt, locale) }}
                </span>
              </div>
              <AppBadge
                v-if="entry.category || entry.status"
                variant="neutral"
              >
                {{ entry.category ?? entry.status }}
              </AppBadge>
            </li>
          </ul>
          <p
            v-else
            class="ws-dashboard__muted"
          >
            {{ $t('workspace.noRecentActivity') }}
          </p>
        </AppCard>

        <AppCard class="ws-widget">
          <header class="ws-widget__head">
            <h2 class="ws-widget__title">{{ $t('workspace.recentOperationsTitle') }}</h2>
            <AppButton
              size="s"
              variant="ghost"
              @click="operations.drawerOpen = true"
            >
              <Layers
                :size="14"
                aria-hidden="true"
              />
              {{ $t('workspace.openOperations') }}
            </AppButton>
          </header>
          <ul
            v-if="recentOps.length > 0"
            class="ws-widget__list"
          >
            <li
              v-for="op in recentOps"
              :key="op.id"
              class="ws-widget__item"
            >
              <div class="ws-widget__item-copy">
                <strong class="ws-widget__item-title">{{ op.title }}</strong>
                <span class="ws-widget__item-sub">
                  {{ formatDateTime(op.updatedAt, locale) }}
                </span>
              </div>
              <AppBadge
                :variant="
                  op.status === 'failed'
                    ? 'danger'
                    : op.status === 'completed'
                      ? 'success'
                      : 'primary'
                "
              >
                {{ t(`workspace.operationStatus.${op.status}`) }}
              </AppBadge>
            </li>
          </ul>
          <p
            v-else
            class="ws-dashboard__muted"
          >
            {{ $t('workspace.operationsEmpty') }}
          </p>
        </AppCard>
      </div>
    </template>

    <AppConfirmDialog
      v-model="confirmOpen"
      :title="$t('workspace.cmdConfirmTitle')"
      :description="pendingAction?.description ?? $t('workspace.cmdConfirmDesc')"
      :confirm-label="$t('common.confirm')"
      :busy="confirmBusy"
      :danger="Boolean(pendingAction?.dangerous)"
      @confirm="confirmQuickAction"
    />
  </AppPage>
</template>

<style scoped>
.ws-dashboard__section {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
}

.ws-dashboard__summary-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 12rem), 1fr));
  gap: var(--space-12);
}

.ws-summary-card {
  display: flex;
  flex-direction: column;
  gap: var(--space-6);
}

.ws-summary-card__label {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  text-transform: capitalize;
}

.ws-summary-card__value {
  font-size: var(--type-metric-number-size);
  line-height: var(--type-metric-number-line);
  font-weight: var(--type-metric-number-weight);
  color: var(--text-1);
}

.ws-summary-card__link {
  font-size: var(--type-link-small-size);
  line-height: var(--type-link-small-line);
  font-weight: var(--type-link-small-weight);
}

.ws-dashboard__actions-grid {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8);
}

.ws-dashboard__widgets-grid,
.ws-dashboard__bottom-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
  gap: var(--space-16);
}

.ws-widget {
  display: flex;
  flex-direction: column;
  gap: var(--space-12);
}

.ws-widget__head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: var(--space-10);
}

.ws-widget__title {
  font-size: var(--type-h3-size);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  color: var(--text-1);
}

.ws-widget__desc {
  margin-top: var(--space-4);
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}

.ws-widget__more {
  flex: 0 0 auto;
  font-size: var(--type-link-small-size);
  line-height: var(--type-link-small-line);
  font-weight: var(--type-link-small-weight);
}

.ws-widget__list {
  display: flex;
  flex-direction: column;
  gap: var(--space-8);
}

.ws-widget__item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-10);
  padding: var(--space-8) var(--space-10);
  border-radius: var(--radius-control-m);
  background: var(--surface);
  border: 1px solid var(--border);
}

.ws-widget__item-copy {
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
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.ws-widget__item-sub,
.ws-dashboard__muted {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}
</style>
