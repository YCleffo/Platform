<script setup lang="ts">
import { labelWithCode } from '@/shared/i18n/codeLabel';
import { directoryPersonLabel } from '@/shared/formatting/person';
import { computed, inject, onBeforeUnmount, ref, useId, useTemplateRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSession } from '@/core/admin/session';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { isOrganizationSortKey, loadOrganizationPage } from '@/shared/api/core/organizationPages';
import { ApiError } from '@/shared/api/errors';
import { useMediaQuery } from '@/shared/composables/useMediaQuery';
import {
  useWorkspacePreference,
  useWorkspacePreferences,
} from '@/shared/composables/useWorkspacePreference';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { Info } from '@/shared/ui/icons';
import AppMenu from '@/shared/ui/menus/AppMenu.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDataTable from '@/shared/ui/data/AppDataTable.vue';
import AppAuditFilters, { type AuditOutcomeFilter } from '@/shared/ui/data/AppAuditFilters.vue';
import AppAuditAction, { auditActionTitle } from '@/shared/ui/data/AppAuditAction.vue';
import { matchesTableSearch, tableSearchTerms } from '@/shared/ui/data/tableSearch';
import {
  readCollectionPagination,
  readCollectionSort,
} from '@/shared/ui/data/collectionPreferences';
import type { AppDataTableColumn, AppDataTableSort } from '@/shared/ui/data/AppDataTable.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import CollectionNotices from '../profile/CollectionNotices.vue';
import OperationDialog from './OperationDialog.vue';
import RecordDetailsDialog from './RecordDetailsDialog.vue';
import { isWorkbenchDate, useWorkbenchPresentation } from './useWorkbenchPresentation';
import { rowsFrom, serialize, type Operation, type Field } from './form';
import EntityPicker from './EntityPicker.vue';
import { coreOperations, type CoreOperation, type Resource } from './catalog';
import { resourceHeaderTotal } from './resourceHeader';
import { useResourceBulkActions } from './useResourceBulkActions';
const props = withDefaults(
  defineProps<{ config: Resource; headingLevel?: 1 | 2; contained?: boolean }>(),
  {
    headingLevel: 1,
  },
);
const auth = useAdminAuthStore();
const canRead = computed(() =>
  props.config.key === 'audit'
    ? auth.roles?.includes('core.superadmin')
    : props.config.permission === ''
      ? auth.isAuthenticated
      : auth.can(props.config.permission),
);
const { t, n, locale } = useI18n();
const { label, display } = useWorkbenchPresentation();
const globalMenuTrigger = ref<InstanceType<typeof AppButton> | null>(null);
const globalMenuId = `resource-actions-${useId()}`;
const globalMenuOpen = ref(false);
const table = useTemplateRef('table');
const items = ref<Record<string, unknown>[]>([]);
const total = ref(0);
const directoryTotal = ref<number | null>(null);
const offset = ref(0);
const pageNavigated = ref(false);
const workspacePreferences = useWorkspacePreferences();
const loadPreferencesSeparately = () => !props.config.serverSortAndSearch;
const { value: savedPagination, ready: preferencesReady } = useWorkspacePreference(
  () =>
    props.config.paginated && canRead.value
      ? `collections.admin.${props.config.key}.pagination`
      : undefined,
  readCollectionPagination,
  undefined,
  loadPreferencesSeparately,
);
const rowsReady = computed(() => props.config.serverSortAndSearch || preferencesReady.value);
const pageSize = computed(() => savedPagination.value.size);
const query = ref('');
const searchText = computed(() => query.value.trim());
const appliedSearch = ref('');
const loadedSearch = ref('');
const localSearch = computed(
  () =>
    !!searchText.value &&
    (!props.config.serverSortAndSearch || searchText.value !== loadedSearch.value),
);
const { value: sort } = useWorkspacePreference(
  () => (canRead.value ? `collections.admin.${props.config.key}.sort` : undefined),
  (value) =>
    readCollectionSort(
      value,
      props.config.columns.filter(
        (column) => !props.config.serverSortAndSearch || isOrganizationSortKey(column),
      ),
    ),
  undefined,
  loadPreferencesSeparately,
);
const tableSort = computed<AppDataTableSort | null>(() =>
  props.config.serverSortAndSearch ? (sort.value ?? { key: 'code', direction: 'asc' }) : sort.value,
);
const sortDescription = computed(() =>
  props.config.paginated && !props.config.serverSortAndSearch
    ? t('dataTable.sortOnPage')
    : undefined,
);
const searchField = ref<InstanceType<typeof AppSearchField> | null>(null);
const searchId = `resource-search-${useId()}`;
const searchScopeId = `${searchId}-scope`;
const showSearchScope = computed(() => props.config.serverSortAndSearch && !!searchText.value);
const compactControls = useMediaQuery('(max-width: 479px)');
const mobileHeader = useMediaQuery('(max-width: 767px)');

function applySearch(): void {
  if (!props.config.serverSortAndSearch || !localSearch.value || searchingAll.value) return;
  searchField.value?.focus();
  appliedSearch.value = searchText.value;
  goToOffset(0);
}

function clearSearch(): void {
  searchField.value?.focus();
  query.value = '';
}

watch(searchText, (value) => {
  if (value || !appliedSearch.value) return;
  appliedSearch.value = '';
  if (loadedSearch.value) {
    items.value = [];
    total.value = 0;
    loadedSearch.value = '';
  }
  goToOffset(0);
});

function applySort(next: AppDataTableSort | null): void {
  if (props.config.serverSortAndSearch && next && !isOrganizationSortKey(next.key)) return;
  if (props.config.serverSortAndSearch && savedPagination.value.offset)
    savedPagination.value = { size: pageSize.value, offset: 0 };
  sort.value = next;
  if (props.config.serverSortAndSearch) goToOffset(0);
}

function selectPageSize(size: number): void {
  if (size === pageSize.value) return;
  savedPagination.value = { size, offset: 0 };
  goToOffset(0);
}
const auditAction = ref('');
const auditOutcome = ref<AuditOutcomeFilter>('');
const auditActor = ref<string | string[]>('');
const appliedFilters = ref('');
const auditFiltered = computed(() => !!appliedFilters.value);
const filterError = ref('');
const actorField: Field = {
  name: 'actorAccountId',
  kind: 'entity',
  source: 'accounts',
  rule: 'uuid',
  optional: true,
};
const auditFields: Field[] = [
  { name: 'action', optional: true, max: 180 },
  { name: 'success', kind: 'select', options: ['true', 'false'], optional: true, initial: '' },
  actorField,
];
function clearAuditDraft(): void {
  auditAction.value = '';
  auditOutcome.value = '';
  auditActor.value = '';
  filterError.value = '';
}
function resetAuditFilters(): void {
  clearAuditDraft();
  if (auditFiltered.value) applyFilters();
}
function applyFilters(): void {
  try {
    const values = serialize(auditFields, {
      action: auditAction.value,
      success: auditOutcome.value ? String(auditOutcome.value === 'success') : '',
      actorAccountId: auditActor.value,
    });
    appliedFilters.value = new URLSearchParams(
      Object.entries(values).map(([key, value]) => [key, String(value)]),
    ).toString();
    offset.value = 0;
    filterError.value = '';
    void load();
  } catch {
    filterError.value = t('workbench.invalidField');
  }
}
const error = ref('');
const loading = ref(true);
const refreshing = ref(false);
const searchingAll = computed(
  () =>
    localSearch.value &&
    appliedSearch.value === searchText.value &&
    (loading.value || refreshing.value),
);
const selected = ref<Operation | null>(null);
const target = ref<Record<string, unknown>>({});
const open = ref(false);
const detail = ref<Record<string, unknown> | null>(null);
const canIssueNotices = computed(
  () => props.config.key === 'persons' && canRead.value && auth.can('core.privacy.requests.manage'),
);
const detailOpen = ref(false);
const epoch = computed(() => coreAdminSession.epoch());
let generation = 0;
let controller: AbortController | undefined;
const publishDirectoryTotal = inject(resourceHeaderTotal, null);
const visibleDirectoryTotal = computed(() => (canRead.value ? directoryTotal.value : null));
watch(
  () => props.config.key,
  (key, _, cleanup) => {
    if (publishDirectoryTotal) cleanup(publishDirectoryTotal(key, visibleDirectoryTotal));
  },
  { immediate: true },
);
const directoryLabels = computed(() => {
  const labels = new Map<string, string>();
  if (props.config.key !== 'persons') return labels;
  const counts = new Map<string, number>();
  for (const row of items.value) {
    const name = directoryPersonLabel(row);
    counts.set(name, (counts.get(name) ?? 0) + 1);
  }
  for (const row of items.value) {
    const duplicate = (counts.get(directoryPersonLabel(row)) ?? 0) > 1;
    labels.set(String(row.id), directoryPersonLabel(row, duplicate));
  }
  return labels;
});
function primaryLabel(row: Record<string, unknown>): string {
  if (props.config.key === 'roles' && typeof row.name === 'string')
    return labelWithCode(row.name, row.code);
  return (
    directoryLabels.value.get(String(row.id)) ??
    String(row[props.config.columns[0] ?? 'id'] || directoryPersonLabel(row))
  );
}
const shown = computed(() => {
  if (!localSearch.value) return items.value;
  const terms = tableSearchTerms(searchText.value, locale.value);
  const columns = props.config.serverSortAndSearch ? ['name', 'code'] : props.config.columns;
  return items.value.filter((row) =>
    matchesTableSearch(
      terms,
      columns.flatMap((key) => [String(row[key] ?? ''), cell(row[key], key)]),
      locale.value,
    ),
  );
});
function operation(key: string): CoreOperation | undefined {
  const found = coreOperations.find((o) => o.key === key);
  return found && (!found.permission || auth.can(found.permission)) ? found : undefined;
}
const globals = computed(() =>
  (props.config.global ?? []).flatMap((key) => {
    const op = operation(key);
    return op ? [op] : [];
  }),
);
const globalCommands = computed(() =>
  globals.value.map((op) => ({
    id: op.key,
    label: t(op.label),
    icon: op.icon,
    danger: op.danger,
    disabled: Boolean(error.value) || refreshing.value,
  })),
);
watch(globalMenuTrigger, (button) => {
  if (!button) globalMenuOpen.value = false;
});
const create = computed(() => (props.config.create ? operation(props.config.create) : undefined));
function actions(row: Record<string, unknown>): CoreOperation[] {
  return props.config.actions.flatMap((key) => {
    const op = operation(key);
    return op && !op.blocked?.(row) ? [op] : [];
  });
}
function cell(value: unknown, field: string): string {
  if (props.config.key === 'audit' && field === 'action') return auditActionTitle(value);
  return value && typeof value === 'object' ? t('workbench.open') : display(value, field);
}
const tableColumns = computed<AppDataTableColumn<Record<string, unknown>>[]>(() =>
  props.config.columns.map((column, index) => ({
    mobile: index === 0 ? 'primary' : 'secondary',
    key: column,
    label: label(column),
    sortable: !props.config.serverSortAndSearch || isOrganizationSortKey(column),
    format: isWorkbenchDate(column) ? 'datetime' : undefined,
    value: (row) =>
      index === 0 && ['persons', 'roles'].includes(props.config.key)
        ? primaryLabel(row)
        : isWorkbenchDate(column)
          ? row[column]
          : cell(row[column], column),
  })),
);
const rowKey = (row: Record<string, unknown>): string => String(row.id ?? '');
const rowSelectable = (row: Record<string, unknown>): boolean => Boolean(rowKey(row));
function selectionLabel(row: Record<string, unknown>): string {
  return t('dataTable.selectRow', { row: primaryLabel(row) });
}

const {
  selecting,
  selectedRowKeys,
  selectedRows,
  bulkOpen,
  bulkResultOpen,
  bulkBusy,
  pendingBulk,
  bulkResult,
  bulkResultCounts,
  bulkOptions,
  setSelectionMode,
  chooseBulk,
  applyBulk,
  resetBulk,
} = useResourceBulkActions({
  config: () => props.config,
  shown,
  rowKey,
  operation,
  epoch,
  canRead,
  blocked: () => loading.value || refreshing.value || Boolean(error.value),
  reload: load,
});

watch([offset, pageSize, searchText, appliedSearch, appliedFilters], () => {
  selectedRowKeys.value = [];
});

async function load(navigatePage = false): Promise<void> {
  controller?.abort();
  const version = ++generation;
  const requestEpoch = epoch.value;
  const requestedOffset = offset.value;
  const request = new AbortController();
  controller = request;
  error.value = '';
  if (!canRead.value) {
    items.value = [];
    loading.value = false;
    return;
  }
  loading.value = items.value.length === 0;
  refreshing.value = !loading.value;
  const timer = setTimeout(() => request.abort(), 10000);
  try {
    const search = appliedSearch.value;
    const activeSort = sort.value;
    const fetchRows = async () => {
      if (props.config.serverSortAndSearch) {
        return loadOrganizationPage(
          props.config.path,
          workspacePreferences.scopes.get(null)?.loaded
            ? {
                limit: pageSize.value,
                offset: requestedOffset,
                search,
                sort:
                  activeSort && isOrganizationSortKey(activeSort.key)
                    ? { key: activeSort.key, direction: activeSort.direction }
                    : undefined,
              }
            : { restorePreferences: true, search },
          request.signal,
        );
      }
      let path =
        props.config.path +
        (props.config.paginated ? `?limit=${pageSize.value}&offset=${requestedOffset}` : '');
      if (props.config.key === 'audit' && appliedFilters.value) path += '&' + appliedFilters.value;
      return {
        ...rowsFrom(await coreAdminHttp.get<unknown>(path, request.signal)),
        offset: requestedOffset,
        workspacePreferences: undefined,
      };
    };
    const result = await fetchRows();
    if (version !== generation || requestEpoch !== coreAdminSession.epoch()) return;
    if (result.workspacePreferences) {
      workspacePreferences.applySnapshot(
        null,
        result.workspacePreferences.items.map(({ key, value }) => [key, value]),
      );
      offset.value = result.offset;
    }
    const loadedOffset = result.offset;
    if (
      props.config.paginated &&
      loadedOffset > 0 &&
      !result.items.length &&
      loadedOffset >= result.total
    ) {
      offset.value = Math.floor(Math.max(0, result.total - 1) / pageSize.value) * pageSize.value;
      if (offset.value !== loadedOffset) {
        void load();
        return;
      }
    }
    pageNavigated.value = navigatePage && !localSearch.value;
    items.value = result.items;
    total.value = result.total;
    if (!search && !appliedFilters.value) directoryTotal.value = result.total;
    loadedSearch.value = search;
  } catch (e) {
    if (version !== generation) return;
    error.value = resolveErrorMessage(e);
    if (e instanceof ApiError && [401, 403].includes(e.status)) {
      items.value = [];
      total.value = 0;
      directoryTotal.value = null;
      offset.value = 0;
      open.value = false;
      detailOpen.value = false;
      detail.value = null;
    }
  } finally {
    clearTimeout(timer);
    if (version === generation) {
      controller = undefined;
      loading.value = false;
      refreshing.value = false;
    }
  }
}
function start(op: Operation, row: Record<string, unknown> = {}): void {
  if (error.value || refreshing.value) return;
  const isOwnPerson =
    op.key === 'person.update' &&
    row.id === auth.identity?.account.personId &&
    !auth.roles.includes('core.superadmin');
  const bindAccount =
    props.config.key === 'accounts' &&
    typeof row.id === 'string' &&
    ['account.roles', 'role.assign', 'role.revoke'].includes(op.key);
  const boundField = bindAccount ? 'accountId' : isOwnPerson ? 'jobTitle' : undefined;
  selected.value = boundField
    ? { ...op, fields: op.fields.filter((field) => field.name !== boundField) }
    : op;
  target.value = bindAccount ? { ...row, accountId: row.id } : row;
  open.value = true;
}
const detailsCommand = 'resource-details';
function rowMenu(row: Record<string, unknown>): ContextMenuItem[] {
  return [
    { id: detailsCommand, label: t('admin.viewRecord'), icon: Info },
    ...actions(row).map((op) => ({
      id: op.key,
      label: t(op.label),
      icon: op.icon,
      danger: op.danger,
      disabled: Boolean(error.value) || refreshing.value,
    })),
  ];
}
function choose(item: MenuItem, row: Record<string, unknown>): void {
  if (item.id === detailsCommand) {
    detail.value = row;
    detailOpen.value = true;
    return;
  }
  const op = actions(row).find((o) => o.key === item.id);
  if (op) start(op, row);
}
function chooseGlobal(item: MenuItem): void {
  const op = globals.value.find((operation) => operation.key === item.id);
  if (op) start(op);
}
function goToPage(next: number): void {
  offset.value = Math.max(0, next);
  if (!searchText.value && !appliedFilters.value)
    savedPagination.value = { size: pageSize.value, offset: offset.value };
  void load(true);
}

function goToOffset(next: number): void {
  offset.value = Math.max(0, next);
  if (props.contained) table.value?.scrollToTop();
  void load();
}
watch(
  [() => props.config.path, epoch, canRead, rowsReady],
  () => {
    resetBulk();
    items.value = [];
    total.value = 0;
    directoryTotal.value = null;
    offset.value = savedPagination.value.offset;
    pageNavigated.value = false;
    query.value = '';
    appliedSearch.value = '';
    loadedSearch.value = '';
    appliedFilters.value = '';
    clearAuditDraft();
    open.value = false;
    target.value = {};
    detailOpen.value = false;
    detail.value = null;
    if (rowsReady.value) void load();
    else {
      controller?.abort();
      generation++;
      loading.value = true;
      refreshing.value = false;
    }
  },
  { immediate: true },
);
watch(detailOpen, (value) => {
  if (!value) detail.value = null;
});
onBeforeUnmount(() => {
  resetBulk();
  generation++;
  controller?.abort();
  items.value = [];
  detail.value = null;
});
</script>
<template>
  <AppCollectionPage
    class="admin-resource"
    :title="config.title"
    :heading-level="headingLevel"
    :access-denied="!canRead"
    :access-denied-message="t('workbench.noAccess')"
    :show-pagination="false"
    :contained-body="contained"
    width="wide"
  >
    <template
      v-if="mobileHeader && contained && (visibleDirectoryTotal !== null || (canRead && loading))"
      #status
    >
      <span
        v-if="visibleDirectoryTotal !== null"
        role="status"
        data-testid="resource-total"
      >
        {{ t('admin.recordsTotal', { total: n(visibleDirectoryTotal) }) }}
      </span>
      <AppSkeleton
        v-else
        variant="line"
      >
        {{ t('admin.recordsTotal', { total: n(pageSize) }) }}
      </AppSkeleton>
    </template>
    <AppDataTable
      :refreshable="{ loading: refreshing }"
      ref="table"
      animated-selection
      :selectable="selecting"
      :selected="selectedRowKeys"
      :row-selectable="rowSelectable"
      :row-selection-label="selectionLabel"
      mobile-layout="accordion"
      :min-width="config.key === 'audit' ? '48em' : undefined"
      :advanced-active="!!auditActor || !!auditOutcome || auditFiltered"
      :route-panel="contained"
      :local-sort="!config.serverSortAndSearch"
      :sort-description="sortDescription"
      :columns="tableColumns"
      :rows="shown"
      :pagination="
        config.paginated
          ? {
              offset,
              limit: pageSize,
              total,
              selectPageSize: true,
              loading: loading || refreshing,
              showNavigation: !localSearch && !error,
            }
          : undefined
      "
      :toolbar-selection="{
        active: selecting,
        count: selectedRows.length,
        options: bulkOptions,
        disabled: !!error || loading || refreshing || bulkBusy || (!selecting && !shown.length),
      }"
      :animate-page-changes="pageNavigated"
      :row-key="rowKey"
      :label="config.title"
      :row-menu="rowMenu"
      :sort="tableSort"
      @update:sort="applySort"
      @update:selected="selectedRowKeys = $event"
      @exit-selection="setSelectionMode(false)"
      @row-command="choose"
      toolbar-class="admin-resource__controls"
      :toolbar-label="t('admin.actions')"
      :loading="loading"
      :error="error || null"
      :empty="t('workbench.noRecords')"
      :search-active="Boolean(searchText) || auditFiltered"
      :search-empty="t(localSearch ? 'workbench.noMatchesOnPage' : 'workbench.noMatches')"
      @clear-search="config.key === 'audit' ? resetAuditFilters() : clearSearch()"
      @retry="load()"
      @update:selection="setSelectionMode"
      @bulk-action="chooseBulk"
      @update:offset="goToPage"
      @update:page-size="selectPageSize"
    >
      <template #search>
        <AppSearchField
          v-if="config.key === 'audit'"
          id="audit-action"
          v-model="auditAction"
          :maxlength="180"
          :label="t('audit.actionFilter')"
          :placeholder="t(compactControls ? 'audit.actionFilter' : 'audit.searchAction')"
          :submit-label="t('audit.apply')"
          :loading="loading || refreshing"
          @submit="applyFilters"
          @clear="applyFilters"
        />
        <AppSearchField
          v-else
          :id="searchId"
          ref="searchField"
          v-model="query"
          :label="
            t(config.serverSortAndSearch ? 'workbench.searchOrganizations' : 'workbench.searchPage')
          "
          :placeholder="t(compactControls ? 'actions.search' : 'workbench.searchPage')"
          :compact="compactControls"
          :maxlength="config.serverSortAndSearch ? 160 : undefined"
          :aria-describedby="showSearchScope ? searchScopeId : undefined"
          header-search="local"
        />
      </template>
      <template
        v-if="config.key === 'audit'"
        #advanced
      >
        <AppAuditFilters
          v-model:outcome="auditOutcome"
          :can-reset="auditFiltered || !!auditAction || !!auditOutcome || !!auditActor"
          :disabled="loading || refreshing"
          :error="filterError"
          @apply="applyFilters"
          @reset="resetAuditFilters"
        >
          <template #actor>
            <EntityPicker
              v-model="auditActor"
              :field="actorField"
              :disabled="loading || refreshing"
              data-field="actorAccountId"
            />
          </template>
        </AppAuditFilters>
      </template>
      <template
        v-if="localSearch && showSearchScope && shown.length"
        #filters
      >
        <AppButton
          leading-icon="search"
          variant="secondary"
          size="s"
          :loading="searchingAll"
          @click="applySearch"
        >
          {{ t('workbench.searchAllOrganizations') }}
        </AppButton>
      </template>
      <template #toolbar-actions="{ compact, empty }">
        <AppButton
          v-if="create"
          icon="plus"
          :show-label="compact"
          :label="t('admin.create')"
          :disabled="!!error || loading || refreshing"
          @click="start(create)"
        />
        <template v-if="compact && !empty">
          <AppButton
            v-for="item in globalCommands"
            :key="item.id"
            :leading-icon="item.icon"
            :variant="item.danger ? 'danger' : 'secondary'"
            :disabled="item.disabled"
            @click="chooseGlobal(item)"
          >
            {{ item.label }}
          </AppButton>
        </template>
        <template v-else-if="globalCommands.length">
          <AppButton
            ref="globalMenuTrigger"
            icon="more-horizontal"
            variant="secondary"
            :label="t('dataTable.moreControls')"
            aria-haspopup="menu"
            :aria-expanded="globalMenuOpen"
            :aria-controls="globalMenuOpen ? globalMenuId : undefined"
            @click="globalMenuOpen = !globalMenuOpen"
          />
          <AppMenu
            :id="globalMenuId"
            v-model="globalMenuOpen"
            :anchor="globalMenuTrigger?.$el"
            :label="t('admin.actions')"
            :items="globalCommands"
            @select="chooseGlobal"
          />
        </template>
      </template>

      <template
        v-if="config.key === 'audit'"
        #cell-action="{ row, value }"
      >
        <AppAuditAction
          :code="row.action"
          :title="value"
        />
      </template>
      <template #toolbar-status>
        <span
          v-if="showSearchScope"
          :id="searchScopeId"
          class="admin-resource__search-status"
          role="status"
        >
          {{
            t(localSearch ? 'workbench.searchScopePage' : 'workbench.searchScopeAllOrganizations')
          }}
        </span>
      </template>
    </AppDataTable>

    <template #overlays>
      <AppConfirmDialog
        v-if="pendingBulk"
        v-model="bulkOpen"
        :title="t(pendingBulk.operation.label)"
        :description="t('dataTable.confirmBulk', { count: n(pendingBulk.ids.length) })"
        :confirm-label="t('common.confirm')"
        :danger="pendingBulk.operation.danger"
        :busy="bulkBusy"
        @confirm="applyBulk"
      />
      <AppDialog
        v-model="bulkResultOpen"
        :title="t('dataTable.bulkResult')"
        size="s"
      >
        <p role="status">{{ t('dataTable.bulkSummary', bulkResultCounts) }}</p>
        <ul
          v-if="bulkResultCounts.rejected || bulkResultCounts.unknown"
          class="admin-resource__bulk-errors"
        >
          <li
            v-for="result in bulkResult.filter(
              (row) => row.status === 'rejected' || row.status === 'unknown',
            )"
            :key="result.id"
          >
            <strong>{{ result.id }}</strong>
            <span>
              {{
                result.status === 'unknown'
                  ? t('dataTable.bulkUnknown')
                  : resolveErrorMessage(result.error)
              }}
            </span>
          </li>
        </ul>
      </AppDialog>
      <OperationDialog
        v-model="open"
        :operation="selected"
        :row="target"
        :session-key="epoch"
        @done="load()"
        @refresh="load()"
      >
        <template #result-notice="{ result }">
          <CollectionNotices
            v-if="
              canIssueNotices &&
              selected?.key === 'person.detail' &&
              typeof target.id === 'string' &&
              result &&
              typeof result === 'object' &&
              'id' in result &&
              result.id === target.id
            "
            :offline-subject="target.id"
          />
        </template>
      </OperationDialog>
      <RecordDetailsDialog
        v-model="detailOpen"
        :title="t('admin.details')"
        :data="detail"
      >
        <template #notice>
          <CollectionNotices
            v-if="canIssueNotices && typeof detail?.id === 'string'"
            :offline-subject="detail.id"
          />
        </template>
      </RecordDetailsDialog>
    </template>
  </AppCollectionPage>
</template>
<style scoped>
.admin-resource__bulk-errors {
  display: grid;
  gap: var(--space-8);
  padding-inline-start: var(--space-20);
  overflow-wrap: anywhere;
}

.admin-resource__bulk-errors span {
  display: block;
}

.admin-resource__search-status {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
}
</style>
