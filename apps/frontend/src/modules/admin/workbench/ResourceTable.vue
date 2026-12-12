<script setup lang="ts">
import { computed, h, inject, onBeforeUnmount, ref, useId, useTemplateRef, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useAdminAuthStore } from '@/core/admin/adminAuthStore';
import { coreAdminSession } from '@/core/admin/session';
import { coreAdminHttp } from '@/shared/api/core/adminHttp';
import { isOrganizationSortKey, loadOrganizationPage } from '@/shared/api/core/organizationPages';
import { ApiError } from '@/shared/api/errors';
import { useMediaQuery } from '@/shared/composables/useMediaQuery';
import { useToast } from '@/shared/composables/useToast';
import { resolveErrorMessage } from '@/shared/errors/humanize';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import { AppIcon, Info } from '@/shared/ui/icons';
import AppMenu from '@/shared/ui/menus/AppMenu.vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppDialog from '@/shared/ui/overlays/AppDialog.vue';
import AppConfirmDialog from '@/shared/ui/overlays/AppConfirmDialog.vue';
import AppDataTable from '@/shared/ui/data/AppDataTable.vue';
import AppTableToolbar from '@/shared/ui/data/AppTableToolbar.vue';
import { matchesTableSearch, tableSearchTerms } from '@/shared/ui/data/tableSearch';
import { useCopyTableValues } from '@/shared/ui/data/useCopyTableValues';
import type { AppDataTableColumn, AppDataTableSort } from '@/shared/ui/data/AppDataTable.vue';
import AppCollectionPage from '@/shared/ui/pages/AppCollectionPage.vue';
import OperationDialog from './OperationDialog.vue';
import RecordView from './RecordView.vue';
import {
  rowsFrom,
  serialize,
  uuidPattern,
  type Operation,
  type FormData,
  type Field,
} from './form';
import TypedFields from './TypedFields.vue';
import { coreOperations, type CoreOperation, type Resource } from './catalog';
import { resourceHeaderTotal } from './resourceHeader';
import {
  availableBulkActions,
  enabledBulkKeys,
  readBulkPolicy,
  runBulkAction,
  type BulkActionPolicy,
  type BulkActionResult,
} from './bulkActions';
const props = withDefaults(
  defineProps<{ config: Resource; headingLevel?: 1 | 2; contained?: boolean }>(),
  {
    headingLevel: 1,
  },
);
const auth = useAdminAuthStore();
const { t, te, n, locale } = useI18n();
const toast = useToast();
const copyTableValues = useCopyTableValues();
const toolbar = ref<InstanceType<typeof AppTableToolbar> | null>(null);
const globalMenuTrigger = ref<InstanceType<typeof AppButton> | null>(null);
const globalMenuId = `resource-actions-${useId()}`;
const globalMenuOpen = ref(false);
const table = useTemplateRef('table');
const selecting = ref(false);
const selectedRowKeys = ref<Array<string | number>>([]);
const bulkPolicy = ref<BulkActionPolicy | null>(null);
const bulkOpen = ref(false);
const bulkResultOpen = ref(false);
const bulkBusy = ref(false);
const pendingBulk = ref<{ operation: CoreOperation; ids: string[] } | null>(null);
const bulkResult = ref<BulkActionResult[]>([]);
let bulkController: AbortController | null = null;
let policyVersion = 0;
const items = ref<Record<string, unknown>[]>([]);
const total = ref(0);
const directoryTotal = ref<number | null>(null);
const offset = ref(0);
const renderedOffset = ref(0);
const pageNavigated = ref(false);
const pageSize = ref(25);
const query = ref('');
const searchText = computed(() => query.value.trim());
const appliedSearch = ref('');
const loadedSearch = ref('');
const localSearch = computed(
  () =>
    !!searchText.value &&
    (!props.config.serverSortAndSearch || searchText.value !== loadedSearch.value),
);
const sort = ref<AppDataTableSort | null>(null);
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
  sort.value = next;
  if (props.config.serverSortAndSearch) goToOffset(0);
}

function selectPageSize(size: number): void {
  if (size === pageSize.value) return;
  pageSize.value = size;
  goToOffset(0);
}
const auditFilters = ref<FormData>({ action: '', success: '', actorAccountId: '' });
const appliedFilters = ref('');
const filterError = ref('');
const auditFields: Field[] = [
  { name: 'action', optional: true, max: 180 },
  { name: 'success', kind: 'select', options: ['true', 'false'], optional: true, initial: '' },
  { name: 'actorAccountId', kind: 'entity', source: 'accounts', rule: 'uuid', optional: true },
];
function applyFilters(): void {
  try {
    const values = serialize(auditFields, auditFilters.value);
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
const detail = ref<unknown>(null);
const detailOpen = ref(false);
const epoch = computed(() => coreAdminSession.epoch());
let generation = 0;
let controller: AbortController | undefined;
const canRead = computed(() =>
  props.config.key === 'audit'
    ? auth.roles?.includes('core.superadmin')
    : props.config.permission === ''
      ? auth.isAuthenticated
      : auth.can(props.config.permission),
);
const publishDirectoryTotal = inject(resourceHeaderTotal, null);
const visibleDirectoryTotal = computed(() => (canRead.value ? directoryTotal.value : null));
watch(
  () => props.config.key,
  (key, _, cleanup) => {
    if (publishDirectoryTotal) cleanup(publishDirectoryTotal(key, visibleDirectoryTotal));
  },
  { immediate: true },
);
const shown = computed(() => {
  if (!localSearch.value) return items.value;
  const terms = tableSearchTerms(searchText.value, locale.value);
  const columns = props.config.serverSortAndSearch ? ['name', 'code'] : props.config.columns;
  return items.value.filter((row) =>
    matchesTableSearch(
      terms,
      columns.map((key) => String(row[key] ?? '')),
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
function label(column: string): string {
  return te('workbench.fields.' + column) ? t('workbench.fields.' + column) : column;
}
function cell(value: unknown): string {
  return value === null || value === undefined
    ? '—'
    : typeof value === 'boolean'
      ? t(value ? 'configuration.yes' : 'configuration.no')
      : typeof value === 'object'
        ? t('workbench.open')
        : String(value);
}
const tableColumns = computed<AppDataTableColumn<Record<string, unknown>>[]>(() =>
  props.config.columns.map((column, index) => ({
    mobile: index === 0 ? 'primary' : 'secondary',
    key: column,
    label: label(column),
    sortable: !props.config.serverSortAndSearch || isOrganizationSortKey(column),
    format: column === 'createdAt' ? 'datetime' : undefined,
    value: (row) => (column === 'createdAt' ? row[column] : cell(row[column])),
  })),
);
const rowKey = (row: Record<string, unknown>): string => String(row.id ?? '');
const rowSelectable = (row: Record<string, unknown>): boolean => Boolean(rowKey(row));
function selectionLabel(row: Record<string, unknown>): string {
  const primary = row[props.config.columns[0] ?? 'id'];
  const fullName = [row.givenName, row.familyName].filter(Boolean).join(' ');
  return t('dataTable.selectRow', { row: primary || fullName || rowKey(row) });
}
const selectedRows = computed(() => {
  const keys = new Set(selectedRowKeys.value.map(String));
  return shown.value.filter((row) => keys.has(rowKey(row)));
});
const bulkResultCounts = computed(() => ({
  applied: bulkResult.value.filter(({ status }) => status === 'applied').length,
  rejected: bulkResult.value.filter(({ status }) => status === 'rejected').length,
  unknown: bulkResult.value.filter(({ status }) => status === 'unknown').length,
  skipped: bulkResult.value.filter(({ status }) => status === 'skipped').length,
}));
const bulkOptions = computed(() => {
  if (!bulkPolicy.value) return [];
  const enabled = enabledBulkKeys(props.config, bulkPolicy.value);
  return availableBulkActions(props.config)
    .filter(({ key }) => enabled.includes(key))
    .flatMap((action) => {
      const field = copyField(action.key);
      const op = field ? undefined : operation(action.key);
      if (!field && !op) return [];
      const disabled = field
        ? selectedRows.value.some((row) => typeof row[field] !== 'string' || !row[field])
        : !selectedRows.value.every((row) => canApplyBulk(op!, row));
      return [
        {
          value: action.key,
          label: t(action.label),
          icon: () => h(AppIcon, { name: action.icon }),
          disabled,
          description: disabled ? t('dataTable.bulkIneligible') : undefined,
        },
      ];
    });
});

function copyField(action: string): 'id' | 'code' | undefined {
  if (action === 'copy.ids') return 'id';
  if (action === 'copy.codes') return 'code';
  return undefined;
}

function canApplyBulk(op: CoreOperation, row: Record<string, unknown>): boolean {
  const id = rowKey(row);
  return (
    uuidPattern.test(id) &&
    !op.blocked?.(row) &&
    (props.config.key !== 'accounts' || id !== auth.identity?.account.id) &&
    (props.config.key !== 'persons' || id !== auth.identity?.account.personId)
  );
}

async function setSelectionMode(active: boolean): Promise<void> {
  selecting.value = active;
  selectedRowKeys.value = [];
  bulkPolicy.value = null;
  const version = ++policyVersion;
  if (!active) return;
  try {
    const policy = await readBulkPolicy();
    if (version === policyVersion) bulkPolicy.value = policy;
  } catch (failure) {
    if (version === policyVersion) toast.error(resolveErrorMessage(failure));
  }
}

function exitSelection(): void {
  void setSelectionMode(false);
  toolbar.value?.focusSelection();
}

async function chooseBulk(action: string): Promise<void> {
  if (
    bulkBusy.value ||
    loading.value ||
    refreshing.value ||
    error.value ||
    !selectedRows.value.length ||
    !bulkOptions.value.some((option) => option.value === action && !option.disabled)
  )
    return;
  const field = copyField(action);
  if (field) {
    await copyTableValues(selectedRows.value.map((row) => row[field]));
    return;
  }
  const op = operation(action);
  if (!op) return;
  pendingBulk.value = { operation: op, ids: selectedRows.value.map(rowKey) };
  bulkOpen.value = true;
}

async function applyBulk(): Promise<void> {
  const plan = pendingBulk.value;
  if (!plan || bulkBusy.value || !canRead.value || !operation(plan.operation.key)) return;
  const capturedEpoch = epoch.value;
  const path = props.config.path;
  const request = new AbortController();
  bulkController = request;
  bulkBusy.value = true;
  const current = () =>
    !request.signal.aborted && epoch.value === capturedEpoch && props.config.path === path;
  try {
    const results = await runBulkAction(
      plan.operation,
      plan.ids,
      request.signal,
      () => current() && canRead.value && Boolean(operation(plan.operation.key)),
    );
    if (!current()) return;
    bulkOpen.value = false;
    pendingBulk.value = null;
    bulkResult.value = results;
    bulkResultOpen.value = true;
    selectedRowKeys.value = [];
    void load();
  } finally {
    if (bulkController === request) {
      bulkController = null;
      bulkBusy.value = false;
    }
  }
}

function resetBulk(): void {
  void setSelectionMode(false);
  bulkController?.abort();
  bulkController = null;
  bulkBusy.value = false;
  bulkOpen.value = false;
  pendingBulk.value = null;
  bulkResultOpen.value = false;
  bulkResult.value = [];
}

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
          {
            limit: pageSize.value,
            offset: requestedOffset,
            search,
            sort:
              activeSort && isOrganizationSortKey(activeSort.key)
                ? { key: activeSort.key, direction: activeSort.direction }
                : undefined,
          },
          request.signal,
        );
      }
      let path =
        props.config.path +
        (props.config.paginated ? `?limit=${pageSize.value}&offset=${requestedOffset}` : '');
      if (props.config.key === 'audit' && appliedFilters.value) path += '&' + appliedFilters.value;
      return rowsFrom(await coreAdminHttp.get<unknown>(path, request.signal));
    };
    const result = await fetchRows();
    if (version !== generation || requestEpoch !== coreAdminSession.epoch()) return;
    if (
      props.config.paginated &&
      requestedOffset > 0 &&
      !result.items.length &&
      requestedOffset >= result.total
    ) {
      offset.value = Math.floor(Math.max(0, result.total - 1) / pageSize.value) * pageSize.value;
      if (offset.value !== requestedOffset) {
        void load();
        return;
      }
    }
    pageNavigated.value = navigatePage && !localSearch.value;
    renderedOffset.value = requestedOffset;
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
  void load(true);
}

function goToOffset(next: number): void {
  offset.value = Math.max(0, next);
  if (props.contained) table.value?.scrollToTop();
  void load();
}
watch(
  [() => props.config.path, epoch, canRead],
  () => {
    resetBulk();
    items.value = [];
    total.value = 0;
    directoryTotal.value = null;
    offset.value = 0;
    renderedOffset.value = 0;
    pageNavigated.value = false;
    query.value = '';
    appliedSearch.value = '';
    loadedSearch.value = '';
    sort.value = null;
    appliedFilters.value = '';
    auditFilters.value = { action: '', success: '', actorAccountId: '' };
    open.value = false;
    target.value = {};
    detailOpen.value = false;
    detail.value = null;
    void load();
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
    :loading="loading"
    :loading-variant="'table'"
    :error="error || null"
    :access-denied="!canRead"
    :access-denied-message="t('workbench.noAccess')"
    :empty="shown.length === 0 ? t('workbench.noRecords') : null"
    :search-active="Boolean(searchText) && shown.length === 0"
    :search-empty="t(localSearch ? 'workbench.noMatchesOnPage' : 'workbench.noMatches')"
    :show-pagination="false"
    :contained-body="contained"
    width="wide"
    @retry="load()"
    @clear-search="clearSearch"
  >
    <template
      v-if="mobileHeader && contained && visibleDirectoryTotal !== null"
      #status
    >
      <span
        role="status"
        data-testid="resource-total"
      >
        {{ t('admin.recordsTotal', { total: n(visibleDirectoryTotal) }) }}
      </span>
    </template>
    <template
      v-if="canRead"
      #toolbar
    >
      <div class="admin-resource__toolbar">
        <AppTableToolbar
          ref="toolbar"
          class="admin-resource__controls"
          :label="t('admin.actions')"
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
          :selection="{
            active: selecting,
            count: selectedRows.length,
            options: bulkOptions,
            disabled: !!error || loading || refreshing || bulkBusy || (!selecting && !shown.length),
          }"
          :select-all="selecting ? table?.pageSelection : undefined"
          :sort-columns="tableColumns"
          :sort="tableSort"
          :sort-description="sortDescription"
          @update:selection="setSelectionMode"
          @select-all="table?.toggleAll()"
          @update:sort="applySort"
          @bulk-action="chooseBulk"
          @update:offset="goToPage"
          @update:page-size="selectPageSize"
        >
          <template
            v-if="config.key !== 'audit'"
            #search
          >
            <AppSearchField
              :id="searchId"
              ref="searchField"
              v-model="query"
              :label="
                t(
                  config.serverSortAndSearch
                    ? 'workbench.searchOrganizations'
                    : 'workbench.searchPage',
                )
              "
              :placeholder="t(compactControls ? 'actions.search' : 'workbench.searchPage')"
              :compact="compactControls"
              :maxlength="config.serverSortAndSearch ? 160 : undefined"
              :aria-describedby="showSearchScope ? searchScopeId : undefined"
              header-search="local"
            />
          </template>
          <template
            v-if="config.key === 'audit' || (localSearch && showSearchScope && shown.length)"
            #filters
          >
            <form
              v-if="config.key === 'audit'"
              class="admin-resource__filters"
              @submit.prevent="applyFilters"
            >
              <TypedFields
                v-model="auditFilters"
                :fields="auditFields"
                :disabled="loading || refreshing"
              />
              <p
                v-if="filterError"
                role="alert"
              >
                {{ filterError }}
              </p>
              <AppButton
                leading-icon="check"
                type="submit"
                :disabled="loading || refreshing"
              >
                {{ t('workbench.applyFilters') }}
              </AppButton>
            </form>
            <AppButton
              v-else
              leading-icon="search"
              variant="secondary"
              size="s"
              :loading="searchingAll"
              @click="applySearch"
            >
              {{ t('workbench.searchAllOrganizations') }}
            </AppButton>
          </template>
          <template #actions="{ compact }">
            <AppButton
              :icon="compact ? undefined : 'restart'"
              :leading-icon="compact ? 'restart' : undefined"
              :label="compact ? undefined : t('configuration.refresh')"
              variant="secondary"
              :loading="refreshing"
              @click="load()"
            >
              <template v-if="compact">{{ t('configuration.refresh') }}</template>
            </AppButton>
            <AppButton
              v-if="create"
              :icon="compact ? undefined : 'plus'"
              :leading-icon="compact ? 'plus' : undefined"
              :label="compact ? undefined : t('admin.create')"
              :disabled="!!error || loading || refreshing"
              @click="start(create)"
            >
              <template v-if="compact">{{ t('admin.create') }}</template>
            </AppButton>
            <template v-if="compact">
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
        </AppTableToolbar>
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
      </div>
    </template>

    <AppDataTable
      ref="table"
      external-toolbar
      animated-selection
      :selectable="selecting"
      :selected="selectedRowKeys"
      :row-selectable="rowSelectable"
      :row-selection-label="selectionLabel"
      mobile-layout="accordion"
      scroll-rows
      :route-panel="contained"
      :max-height="contained ? undefined : 'min(65dvh, 42rem)'"
      :local-sort="!config.serverSortAndSearch"
      :sort-description="sortDescription"
      :columns="tableColumns"
      :rows="shown"
      :pagination="
        config.paginated ? { offset: renderedOffset, limit: pageSize, total } : undefined
      "
      :animate-page-changes="pageNavigated"
      :row-key="rowKey"
      :label="config.title"
      :row-menu="rowMenu"
      :sort="tableSort"
      @update:sort="applySort"
      @update:selected="selectedRowKeys = $event"
      @exit-selection="exitSelection"
      @row-command="choose"
    />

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
      />
      <AppDialog
        v-model="detailOpen"
        :title="t('admin.details')"
        size="full"
      >
        <RecordView :data="detail" />
      </AppDialog>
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

.admin-resource__toolbar {
  display: grid;
  gap: var(--space-8);
}
.admin-resource__search-status {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
}
.admin-resource__filters {
  display: grid;
  gap: var(--space-12);
}
.admin-resource__filters .wb-fields {
  grid-template-columns: repeat(auto-fit, minmax(min(220px, 100%), 1fr));
}
</style>
