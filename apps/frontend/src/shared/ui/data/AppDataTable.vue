<script lang="ts">
export type { AppDataTableColumn, AppDataTableSort } from './tableTypes';
</script>

<script setup lang="ts" generic="Row extends object">
import './appTable.css';
import { computed, nextTick, ref, useId, useSlots, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { ChevronDown, ChevronUp } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import AppContextMenuTrigger from '@/shared/ui/menus/AppContextMenuTrigger.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppScrollArea from '@/shared/ui/surfaces/AppScrollArea.vue';
import AppTableToolbar from './AppTableToolbar.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import { useTableLayout } from './useTableLayout';
import type { AppDataTableColumn, DataTableEvents, DataTableProps } from './tableTypes';
import { useTableRows } from './useTableRows';
import { useTableInteraction } from './useTableInteraction';

const props = withDefaults(defineProps<DataTableProps<Row>>(), {
  columns: () => [],
  rows: () => [],
  loading: false,
  error: null,
  empty: null,
  searchActive: false,
  searchEmpty: null,
  localSearch: false,
  searchLabel: undefined,
  rowMenu: undefined,
  selectable: false,
  selected: () => [],
  rowSelectable: undefined,
  rowAttrs: undefined,
  rowSelectionLabel: undefined,
  sort: null,
  rowClass: undefined,
  animatePageChanges: true,
  focusable: undefined,
  tableClass: undefined,
  minWidth: undefined,
  mobileLayout: 'table',
  actionsLabel: undefined,
});

const emit = defineEmits<DataTableEvents<Row>>();
const { t, n } = useI18n();
const uid = useId();
const slots = useSlots();
const { measure, compact: compactToolbar } = useTableLayout(() => props.columns.length);
const accordion = computed(() => props.mobileLayout === 'accordion' && compactToolbar.value);
const stacked = computed(() => props.mobileLayout === 'list' && compactToolbar.value);
const headerSort = computed(() => !compactToolbar.value && !props.sortOptions?.length);
const expandedRow = ref<string | number | null>(null);
const query = defineModel<string>('query', { default: '' });
const scrollArea = ref<InstanceType<typeof AppScrollArea> | null>(null);
const toolbar = ref<InstanceType<typeof AppTableToolbar> | null>(null);
const maxHeight = computed(
  () => props.maxHeight ?? (props.routePanel ? undefined : 'var(--table-max-block-size)'),
);
function scrollToTop(): void {
  const viewport = scrollArea.value?.viewport;
  if (viewport) viewport.scrollTop = 0;
}

const {
  visibleRows,
  rowGroups,
  pagination,
  motion,
  turnPage,
  selectPageSize,
  resetPagination,
  hasSearch,
  clearSearch,
  rawValue,
  displayValue,
  toggleSort,
  ariaSort,
} = useTableRows(props, query, emit, scrollToTop);
const {
  rowKeyOf,
  canSelect,
  isSelected,
  pageSelection,
  selectionMounted,
  toggleAll,
  checkboxClick,
  checkboxChange,
  selectRowClick,
  menuAt,
  menuSourceAt,
  selectRowCommand,
  rowKeydown,
} = useTableInteraction(
  props,
  visibleRows,
  emit,
  () => motion.value.key,
  () => scrollArea.value?.viewport,
  () => toolbar.value?.focusSelection(),
);

function rowCheckbox(row: Row, index: number) {
  return {
    id: `${uid}-select-${index}`,
    label: props.rowSelectionLabel?.(row) || t('common.select'),
    modelValue: isSelected(row),
    'data-table-selection': '',
    onClick: (event: MouseEvent) => checkboxClick(event, row),
    'onUpdate:modelValue': () => checkboxChange(row),
  };
}

defineExpose({ pageSelection, toggleAll: () => toggleAll(), resetPagination, scrollToTop });
function cellClass(column: AppDataTableColumn<Row>, row: Row): string | undefined {
  return typeof column.cellClass === 'function' ? column.cellClass(row) : column.cellClass;
}

function resolveRowClass(row: Row): string | undefined {
  return typeof props.rowClass === 'function' ? props.rowClass(row) : props.rowClass;
}

// A sparse remote page is not an empty collection. The user must still be
// able to go back, change the page size or clear a filter that matched nothing.
const emptyTitle = computed(() => {
  if (visibleRows.value.length || slots.structure) return null;
  return hasSearch.value
    ? props.searchEmpty || t('menus.noResults')
    : props.empty || t('common.empty');
});
const emptyCollection = computed(() => {
  const page = pagination.value;
  return Boolean(
    emptyTitle.value &&
    !props.keepToolbarOnEmpty &&
    !props.loading &&
    !props.error &&
    !hasSearch.value &&
    !page?.offset &&
    !page?.total &&
    !page?.hasMore &&
    page?.nextOffset == null,
  );
});
const refreshAction = computed(() => {
  if (!props.refreshable) return null;
  const state = typeof props.refreshable === 'object' ? props.refreshable : undefined;
  return {
    icon: 'restart',
    variant: 'secondary' as const,
    label: t('common.refresh'),
    loading: state?.loading ?? props.loading,
    disabled: state?.disabled,
    onClick: () => emit('retry'),
  };
});
const showTable = computed(
  () =>
    props.loading || (!props.error && (Boolean(slots.structure) || visibleRows.value.length > 0)),
);
const skeletonRows = computed(() => Math.min(10, Math.max(1, pagination.value?.limit ?? 5)));
const focusable = computed(
  () => props.focusable ?? (props.mobileLayout !== 'list' || Boolean(props.minWidth)),
);
const mobilePrimaryColumn = computed(
  () =>
    props.columns.find((column) => column.mobile === 'primary') ??
    props.columns.find((column) => column.mobile !== 'hidden'),
);
const mobilePrimary = computed(() => mobilePrimaryColumn.value?.key);
const summaryColumn = computed(() => props.columns.find((column) => column.mobile === 'summary'));
// A custom disclosure replaces the desktop detail action as well as the field list.
const hasAccordionActions = () => Boolean(slots.actions && !slots['row-details']);
const mobileColumns = computed(() => props.columns.filter((column) => column.mobile !== 'hidden'));
const mobileIdentityRow = computed(() => mobileColumns.value.length === 1);

// A mobile list can hide the last data column. Keep the menu in a visible cell.
const separateRowMenu = computed(
  () => props.mobileLayout === 'list' && props.rowMenu && props.columns.at(-1)?.mobile === 'hidden',
);
const columnCount = computed(
  () =>
    props.columns.length +
    Number(props.selectable || props.animatedSelection) +
    Number(Boolean(slots.actions || separateRowMenu.value)),
);

function bodyColumnClasses(column: AppDataTableColumn<Row>) {
  return [
    column.align ? `app-data-table__cell--${column.align}` : undefined,
    column.mono ? 'app-data-table__cell--mono' : undefined,
    column.mobile === 'hidden' ? 'app-data-table__cell--mobile-hidden' : undefined,
    column.key === mobilePrimary.value ? 'app-data-table__cell--mobile-primary' : undefined,
  ];
}

function showMobileLabel(column: AppDataTableColumn<Row>): boolean {
  return (
    props.mobileLayout === 'list' &&
    column.mobile !== 'hidden' &&
    column.showMobileLabel !== false &&
    column.key !== mobilePrimary.value
  );
}

function rowActionsLabel(row: Row): string {
  const column = mobilePrimaryColumn.value;
  return t('dataTable.rowActions', {
    row: column ? displayValue(column, row) : rowKeyOf(row),
  });
}
watch(accordion, async () => {
  const active = document.activeElement;
  if (!(active instanceof HTMLElement) || !scrollArea.value?.viewport?.contains(active)) return;
  const key = active.closest<HTMLElement>('[data-row-key]')?.dataset.rowKey;
  const command = active.closest('[data-context-key]');
  await nextTick();
  if (active.isConnected || document.activeElement !== document.body) return;
  const viewport = scrollArea.value?.viewport;
  const row = Array.from(viewport?.querySelectorAll<HTMLElement>('[data-row-key]') ?? []).find(
    (item) => item.dataset.rowKey === key,
  );
  const menu = command && row?.querySelector<HTMLElement>('[data-context-key]');
  (menu ?? row?.querySelector<HTMLElement>('button, a, input') ?? viewport)?.focus();
});
watch(visibleRows, (rows) => {
  if (!rows.some((row) => rowKeyOf(row) === expandedRow.value)) expandedRow.value = null;
});
</script>

<template>
  <AppContextMenu
    :ref="measure"
    v-slot="{ triggerAttrs }"
    as="div"
    :label="t('common.actions')"
    :contextual="Boolean(props.rowMenu)"
    :items-for="props.rowMenu ? menuAt : undefined"
    :source-for="props.rowMenu ? menuSourceAt : undefined"
    @select="selectRowCommand"
    @keydown="rowKeydown"
    @click="selectRowClick"
    class="app-data-table"
    :aria-busy="props.loading || undefined"
    :class="{
      'app-data-table--contained': props.routePanel,
      'app-data-table--animated-selection': props.animatedSelection,
      'app-data-table--selection-active': props.selectable,
      'app-data-table--mobile-list': stacked,
      'app-data-table--mobile-identity':
        stacked && mobileIdentityRow && ($slots.actions || separateRowMenu),
    }"
  >
    <AppTableToolbar
      v-if="
        !props.externalToolbar &&
        !emptyCollection &&
        (props.localSearch ||
          $slots.search ||
          $slots.filters ||
          $slots.advanced ||
          $slots['toolbar-actions'] ||
          refreshAction ||
          pagination ||
          props.toolbarSelection ||
          props.sortOptions?.length ||
          (compactToolbar && (props.columns.some((column) => column.sortable) || props.selectable)))
      "
      ref="toolbar"
      :compact="compactToolbar"
      class="app-data-table__toolbar"
      :class="props.toolbarClass"
      :label="props.toolbarLabel"
      :advanced-active="props.advancedActive"
      :pagination="pagination"
      :selection="props.toolbarSelection"
      :sort-columns="props.columns"
      :sort-options="props.sortOptions"
      :sort="props.sort"
      :sort-description="props.sortDescription"
      :select-all="compactToolbar && props.selectable ? pageSelection : undefined"
      @update:offset="turnPage"
      @update:page-size="selectPageSize"
      @update:selection="emit('update:selection', $event)"
      @update:sort="emit('update:sort', $event)"
      @select-all="toggleAll()"
      @bulk-action="emit('bulk-action', $event)"
    >
      <template
        v-if="props.localSearch || $slots.search"
        #search
      >
        <slot name="search">
          <AppSearchField
            :id="`${uid}-search`"
            v-model="query"
            header-search="local"
            :label="props.searchLabel ?? t('dataTable.search')"
            :placeholder="t('nav.search')"
          />
        </slot>
      </template>
      <template
        v-if="$slots.filters"
        #filters
      >
        <slot name="filters" />
      </template>
      <template
        v-if="$slots.advanced"
        #advanced
      >
        <slot name="advanced" />
      </template>
      <template
        v-if="refreshAction || $slots['toolbar-actions']"
        #actions="actionScope"
      >
        <AppButton
          v-if="refreshAction"
          v-bind="refreshAction"
          :show-label="actionScope.compact"
        />
        <slot
          name="toolbar-actions"
          v-bind="actionScope"
          :empty="false"
        />
      </template>
    </AppTableToolbar>
    <slot
      v-if="!emptyCollection"
      name="toolbar-status"
    />
    <span
      v-if="props.loading && !$slots.structure"
      class="visually-hidden"
      role="status"
      :aria-label="t('common.loading')"
    >
      {{ t('common.loading') }}
    </span>
    <AppContentState
      v-if="props.loading ? $slots.structure : props.error || emptyTitle"
      :state-class="props.loading ? 'app-data-table__state' : undefined"
      :loading="props.loading"
      :loading-variant="props.mobileLayout === 'list' || accordion ? 'list' : 'table'"
      :loading-rows="skeletonRows"
      :loading-columns="Math.max(2, props.columns.length)"
      :error="props.error"
      :empty="hasSearch ? null : emptyTitle"
      :empty-description="props.emptyDescription"
      :search-empty="hasSearch ? emptyTitle : null"
      :allow-global-search="props.localSearch || Boolean($slots.search)"
      retry
      @retry="emit('retry')"
      @clear-search="clearSearch"
    >
      <template
        v-if="
          emptyCollection && (refreshAction || $slots['empty-action'] || $slots['toolbar-actions'])
        "
        #empty-action
      >
        <slot name="empty-action">
          <AppButton
            v-if="refreshAction"
            v-bind="refreshAction"
            show-label
          />
          <slot
            name="toolbar-actions"
            :compact="true"
            :empty="true"
          />
        </slot>
      </template>
    </AppContentState>
    <AppScrollArea
      v-else-if="showTable"
      ref="scrollArea"
      v-slot="{ viewport }"
      class="app-data-table__rows"
      :horizontal="!accordion"
      :panel="props.routePanel"
      :inert="props.loading || undefined"
      rail-in-gutter
      :label="props.label"
    >
      <div
        v-if="accordion"
        v-bind="viewport"
        class="app-data-table__accordion"
        :class="
          props.embedded
            ? 'app-data-table__accordion--embedded'
            : 'app-table-frame app-scroll-surface'
        "
        :style="maxHeight ? { maxBlockSize: maxHeight } : undefined"
        :tabindex="props.loading ? undefined : 0"
        role="list"
        :aria-label="props.label"
      >
        <div
          v-if="props.loading"
          key="loading"
          class="app-data-table__accordion-rows"
          aria-hidden="true"
        >
          <AppDisclosure
            v-for="index in skeletonRows"
            :key="index"
            label=""
            variant="row"
            loading
          >
            <template
              v-if="props.rowMenu || (props.animatedSelection && selectionMounted)"
              #actions
            >
              <div class="app-data-table__accordion-actions">
                <div
                  v-if="props.animatedSelection && selectionMounted"
                  class="app-data-table__selection-cell"
                >
                  <AppSkeleton
                    variant="line"
                    class="app-data-table__placeholder-action"
                  />
                </div>
                <div v-if="props.rowMenu">
                  <AppSkeleton
                    variant="line"
                    class="app-data-table__placeholder-action"
                  />
                </div>
              </div>
            </template>
          </AppDisclosure>
        </div>
        <div
          v-else
          :key="motion?.key ?? 0"
          class="app-data-table__accordion-rows"
          :data-page-motion="motion?.direction"
          role="presentation"
        >
          <template
            v-for="group in rowGroups"
            :key="group.key"
          >
            <div
              v-if="group.label"
              class="app-data-table__group-heading"
              role="presentation"
            >
              {{ group.label }}
              <AppBadge
                variant="neutral"
                size="s"
              >
                {{ n(group.rows.length) }}
              </AppBadge>
            </div>
            <AppDisclosure
              v-for="(row, index) in group.rows"
              :key="rowKeyOf(row)"
              v-bind="props.rowAttrs?.(row)"
              :class="resolveRowClass(row)"
              :data-row-key="rowKeyOf(row)"
              :data-selected="
                props.animatedSelection && props.selectable && isSelected(row) ? '' : undefined
              "
              :label="
                mobilePrimaryColumn ? displayValue(mobilePrimaryColumn, row) : String(rowKeyOf(row))
              "
              :model-value="expandedRow === rowKeyOf(row)"
              role="listitem"
              variant="row"
              :contextual="Boolean(props.rowMenu?.(row).length)"
              @update:model-value="expandedRow = $event ? rowKeyOf(row) : null"
            >
              <template
                v-if="summaryColumn"
                #summary
              >
                <slot
                  :name="`cell-${summaryColumn.key}`"
                  :row="row"
                  :value="rawValue(summaryColumn, row)"
                  :index="group.start + index"
                >
                  {{ displayValue(summaryColumn, row) }}
                </slot>
              </template>
              <template
                v-if="props.rowMenu || (props.animatedSelection && selectionMounted)"
                #actions
              >
                <div class="app-data-table__accordion-actions">
                  <div
                    v-if="props.animatedSelection && selectionMounted"
                    class="app-data-table__selection-cell"
                    :inert="!props.selectable"
                    :aria-hidden="!props.selectable || undefined"
                  >
                    <AppCheckbox
                      v-if="canSelect(row)"
                      v-bind="rowCheckbox(row, group.start + index)"
                      hide-label
                      size="s"
                    />
                  </div>
                  <div v-if="props.rowMenu">
                    <AppContextMenuTrigger
                      v-if="props.rowMenu(row).length"
                      v-bind="triggerAttrs(rowKeyOf(row))"
                      :label="rowActionsLabel(row)"
                      size="s"
                    />
                  </div>
                </div>
              </template>
              <div class="app-data-table__details">
                <slot
                  name="row-description"
                  :row="row"
                />
                <div
                  v-if="$slots['row-details']"
                  class="app-data-table__custom-details"
                >
                  <slot
                    name="row-details"
                    :row="row"
                    :index="group.start + index"
                  />
                </div>
                <dl
                  v-else
                  class="app-data-table__fields"
                >
                  <template
                    v-for="column in mobileColumns"
                    :key="column.key"
                  >
                    <div
                      v-if="
                        column !== summaryColumn &&
                        (column.key !== mobilePrimary || $slots[`cell-${column.key}`])
                      "
                      class="app-data-table__field"
                    >
                      <dt>{{ column.description || column.label }}</dt>
                      <dd
                        :class="[
                          column.mono ? 'app-data-table__cell--mono' : undefined,
                          cellClass(column, row),
                        ]"
                      >
                        <slot
                          :name="`cell-${column.key}`"
                          :row="row"
                          :value="rawValue(column, row)"
                          :index="group.start + index"
                        >
                          {{ displayValue(column, row) }}
                        </slot>
                      </dd>
                    </div>
                  </template>
                </dl>
                <div
                  v-if="
                    (!props.animatedSelection && props.selectable && canSelect(row)) ||
                    hasAccordionActions()
                  "
                  class="app-data-table__row-actions"
                >
                  <AppCheckbox
                    v-if="!props.animatedSelection && props.selectable && canSelect(row)"
                    v-bind="rowCheckbox(row, group.start + index)"
                  />
                  <span
                    v-if="
                      hasAccordionActions() &&
                      (props.animatedSelection || !(props.selectable && canSelect(row)))
                    "
                    class="app-data-table__field-label"
                  >
                    {{ props.actionsLabel ?? t('common.actions') }}
                  </span>
                  <div
                    v-if="hasAccordionActions()"
                    class="app-data-table__actions"
                  >
                    <slot
                      name="actions"
                      :row="row"
                      :index="group.start + index"
                    />
                  </div>
                </div>
              </div>
            </AppDisclosure>
          </template>
        </div>
      </div>
      <div
        v-else
        v-bind="viewport"
        class="app-table-scroll app-table-frame app-scroll-surface"
        :class="[
          props.tableClass,
          {
            'app-table-scroll--mobile-list': stacked,
          },
        ]"
        :style="maxHeight ? { maxBlockSize: maxHeight } : undefined"
        :role="focusable ? 'region' : undefined"
        :aria-label="focusable ? props.label : undefined"
        :tabindex="focusable && !props.loading ? 0 : undefined"
      >
        <table
          class="app-table app-table--sticky"
          role="table"
          :aria-label="props.label"
          :style="props.minWidth ? { '--app-table-min-width': props.minWidth } : undefined"
          :class="{
            'app-table--sticky-column': props.stickyFirstColumn,
            'app-table--fixed': props.fixed,
            'app-table--inner-rules': props.innerRules,
          }"
        >
          <slot
            v-if="$slots.structure"
            name="structure"
          />
          <template v-else>
            <thead
              role="rowgroup"
              :class="{
                'app-data-table__head--interactive':
                  (!compactToolbar && selectionMounted) ||
                  (headerSort && props.columns.some((column) => column.sortable)),
              }"
            >
              <tr role="row">
                <th
                  v-if="props.selectable || props.animatedSelection"
                  class="app-data-table__select"
                  :inert="!props.selectable || compactToolbar"
                  :aria-hidden="props.selectable && !compactToolbar ? undefined : true"
                  scope="col"
                  role="columnheader"
                >
                  <div
                    v-if="selectionMounted && !compactToolbar"
                    class="app-data-table__selection-cell"
                  >
                    <AppCheckbox
                      :id="`${uid}-select-all`"
                      data-table-selection
                      :label="t('common.selectAll')"
                      hide-label
                      size="s"
                      :disabled="pageSelection.disabled"
                      :model-value="pageSelection.checked"
                      :indeterminate="pageSelection.indeterminate"
                      @update:model-value="toggleAll()"
                    />
                  </div>
                </th>
                <th
                  v-for="column in props.columns"
                  :key="column.key"
                  scope="col"
                  role="columnheader"
                  class="app-data-table__column"
                  :style="
                    column.width ? { '--app-data-table-column-width': column.width } : undefined
                  "
                  :class="[
                    column.align ? `app-data-table__cell--${column.align}` : undefined,
                    column.sortable && headerSort ? 'app-data-table__header--sortable' : undefined,
                  ]"
                  :aria-sort="ariaSort(column)"
                  :aria-label="column.description"
                  :title="column.description"
                >
                  <AppButton
                    v-if="column.sortable && headerSort"
                    variant="text"
                    size="s"
                    class="app-data-table__sort"
                    :aria-description="props.sortDescription"
                    @click="toggleSort(column)"
                  >
                    <span>{{ column.label }}</span>
                    <ChevronUp
                      v-if="props.sort?.key === column.key && props.sort.direction === 'asc'"
                      size="var(--icon-xxs)"
                      aria-hidden="true"
                    />
                    <ChevronDown
                      v-else-if="props.sort?.key === column.key"
                      size="var(--icon-xxs)"
                      aria-hidden="true"
                    />
                  </AppButton>
                  <slot
                    v-else
                    :name="`header-${column.key}`"
                    :column="column"
                  >
                    {{ column.label }}
                  </slot>
                </th>
                <th
                  v-if="$slots.actions || separateRowMenu"
                  scope="col"
                  role="columnheader"
                  class="app-data-table__actions-head"
                >
                  <span :class="{ 'visually-hidden': !props.actionsLabel }">
                    {{ props.actionsLabel ?? t('common.actions') }}
                  </span>
                </th>
              </tr>
            </thead>
            <tbody
              v-if="props.loading"
              key="loading"
              aria-hidden="true"
            >
              <tr
                v-for="index in skeletonRows"
                :key="index"
              >
                <td
                  v-if="props.selectable || props.animatedSelection"
                  class="app-data-table__select"
                >
                  <AppSkeleton
                    v-if="selectionMounted"
                    variant="line"
                  />
                </td>
                <td
                  v-for="(column, columnIndex) in props.columns"
                  :key="column.key"
                  :class="bodyColumnClasses(column)"
                >
                  <span
                    v-if="showMobileLabel(column)"
                    class="app-data-table__mobile-label"
                  >
                    {{ column.label }}
                  </span>
                  <div
                    v-if="
                      !$slots.actions &&
                      !separateRowMenu &&
                      props.rowMenu &&
                      columnIndex === props.columns.length - 1
                    "
                    class="app-data-table__cell-menu"
                  >
                    <AppSkeleton
                      variant="line"
                      class="app-data-table__placeholder"
                    />
                    <div class="app-data-table__placeholder-menu">
                      <AppSkeleton
                        variant="line"
                        class="app-data-table__placeholder-action"
                      />
                    </div>
                  </div>
                  <AppSkeleton
                    v-else
                    variant="line"
                    class="app-data-table__placeholder"
                  />
                </td>
                <td
                  v-if="$slots.actions || separateRowMenu"
                  class="app-data-table__actions-cell"
                >
                  <AppSkeleton
                    variant="line"
                    class="app-data-table__placeholder-action"
                  />
                </td>
              </tr>
            </tbody>
            <tbody
              v-for="group in props.loading ? [] : rowGroups"
              :key="`${motion?.key ?? 0}:${group.key}`"
              :data-page-motion="motion?.direction"
              role="rowgroup"
            >
              <tr
                v-if="group.label"
                role="row"
                class="app-data-table__group-row"
              >
                <th
                  :colspan="columnCount"
                  scope="rowgroup"
                  role="rowheader"
                >
                  <span class="app-data-table__group-heading">
                    {{ group.label }}
                    <AppBadge
                      variant="neutral"
                      size="s"
                    >
                      {{ n(group.rows.length) }}
                    </AppBadge>
                  </span>
                </th>
              </tr>
              <tr
                v-for="(row, index) in group.rows"
                :key="rowKeyOf(row) ?? index"
                v-bind="props.rowAttrs?.(row)"
                :class="resolveRowClass(row)"
                :data-row-key="rowKeyOf(row)"
                :data-selected="
                  props.animatedSelection && props.selectable && isSelected(row) ? '' : undefined
                "
                :aria-selected="
                  props.animatedSelection && props.selectable ? isSelected(row) : undefined
                "
                role="row"
              >
                <td
                  v-if="props.selectable || props.animatedSelection"
                  class="app-data-table__select"
                  :inert="!props.selectable"
                  :aria-hidden="props.selectable ? undefined : true"
                  role="cell"
                >
                  <div
                    v-if="selectionMounted && (props.animatedSelection || canSelect(row))"
                    class="app-data-table__selection-cell"
                  >
                    <AppCheckbox
                      v-if="canSelect(row)"
                      v-bind="rowCheckbox(row, group.start + index)"
                      hide-label
                      size="s"
                    />
                  </div>
                </td>
                <td
                  v-for="(column, columnIndex) in props.columns"
                  :key="column.key"
                  role="cell"
                  :class="[bodyColumnClasses(column), cellClass(column, row)]"
                >
                  <span
                    v-if="showMobileLabel(column)"
                    class="app-data-table__mobile-label"
                  >
                    {{ column.label }}
                  </span>
                  <div
                    v-if="
                      !$slots.actions &&
                      !separateRowMenu &&
                      columnIndex === props.columns.length - 1 &&
                      props.rowMenu?.(row).length
                    "
                    class="app-data-table__cell-menu"
                  >
                    <div>
                      <slot
                        :name="`cell-${column.key}`"
                        :row="row"
                        :value="rawValue(column, row)"
                        :index="group.start + index"
                      >
                        {{ displayValue(column, row) }}
                      </slot>
                    </div>
                    <AppContextMenuTrigger
                      v-bind="triggerAttrs(rowKeyOf(row))"
                      :label="rowActionsLabel(row)"
                      size="xs"
                    />
                  </div>
                  <slot
                    v-else
                    :name="`cell-${column.key}`"
                    :row="row"
                    :value="rawValue(column, row)"
                    :index="group.start + index"
                  >
                    {{ displayValue(column, row) }}
                  </slot>
                  <slot
                    v-if="column.key === mobilePrimary"
                    name="row-description"
                    :row="row"
                  />
                </td>
                <td
                  v-if="$slots.actions || separateRowMenu"
                  class="app-data-table__actions-cell"
                  role="cell"
                >
                  <div class="app-data-table__actions">
                    <slot
                      name="actions"
                      :row="row"
                      :index="group.start + index"
                    />
                    <AppContextMenuTrigger
                      v-if="props.rowMenu?.(row).length"
                      v-bind="triggerAttrs(rowKeyOf(row))"
                      :label="rowActionsLabel(row)"
                      size="s"
                    />
                  </div>
                </td>
              </tr>
            </tbody>
          </template>
        </table>
      </div>
    </AppScrollArea>
  </AppContextMenu>
</template>

<style scoped src="./appDataTable.css"></style>
