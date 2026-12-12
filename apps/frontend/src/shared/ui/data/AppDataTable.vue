<script setup lang="ts" generic="Row extends object">
import { computed, ref, useId, useSlots, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { ChevronDown, ChevronUp } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import AppContextMenuTrigger from '@/shared/ui/menus/AppContextMenuTrigger.vue';
import {
  CONTEXT_MENU_MODAL_QUERY,
  type ContextMenuItem,
  type MenuItem,
} from '@/shared/ui/menus/types';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import AppScrollArea from '@/shared/ui/surfaces/AppScrollArea.vue';
import AppTableToolbar, {
  type AppTablePagination,
  type AppTableSelection,
  type AppTableSort,
  type AppTableSortOption,
} from './AppTableToolbar.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import { useMediaQuery } from '@/shared/composables/useMediaQuery';
import { formatDate, formatDateTime } from '@/shared/formatting/date';
import { formatFileSize } from '@/shared/formatting/fileSize';
import { formatMoney } from '@/shared/formatting/money';
import { formatNumber } from '@/shared/formatting/number';
import {
  BROWSER_SHORTCUTS,
  isEditingShortcutTarget,
  matchesShortcut,
  shortcutFromEvent,
} from '@/shared/navigation/shortcuts';
import { tableCommandShortcuts } from './tableCommands';
import { matchesTableSearch, tableSearchTerms } from './tableSearch';

export interface AppDataTableColumn<RowType = Record<string, unknown>> {
  key: string;
  label: string;
  value?: (row: RowType) => unknown;
  format?: 'text' | 'date' | 'datetime' | 'number' | 'money' | 'file-size';
  currency?: string | ((row: RowType) => string);
  align?: 'start' | 'center' | 'end';
  width?: string;
  sortable?: boolean;
  mobile?: 'primary' | 'secondary' | 'hidden';
  showMobileLabel?: boolean;
  mono?: boolean;
  cellClass?: string | ((row: RowType) => string | undefined);
  emptyText?: string;
}

export type AppDataTableSort = AppTableSort;

interface AppDataTablePageMotion {
  key: number;
  direction?: 'forward' | 'backward';
}

interface Props {
  columns?: readonly AppDataTableColumn<Row>[];
  rows?: readonly Row[];
  rowKey?: keyof Row | ((row: Row) => string | number);
  label: string;
  loading?: boolean;
  error?: string | null;
  empty?: string | null;
  emptyDescription?: string;
  searchActive?: boolean;
  searchEmpty?: string | null;
  localSearch?: boolean;
  localSort?: boolean;
  localPagination?: boolean;
  pagination?: AppTablePagination;
  sortDescription?: string;
  sortOptions?: readonly AppTableSortOption[];
  searchLabel?: string;
  rowMenu?: (row: Row) => readonly ContextMenuItem[];
  selectable?: boolean;
  animatedSelection?: boolean;
  toolbarSelection?: AppTableSelection;
  externalToolbar?: boolean;
  selected?: readonly (string | number)[];
  rowSelectable?: (row: Row) => boolean;
  rowAttrs?: (row: Row) => Record<string, unknown>;
  rowSelectionLabel?: (row: Row) => string;
  sort?: AppDataTableSort | null;
  rowClass?: string | ((row: Row) => string | undefined);
  stickyHeader?: boolean;
  scrollRows?: boolean;
  routePanel?: boolean;
  animatePageChanges?: boolean;
  stickyFirstColumn?: boolean;
  focusable?: boolean | undefined;
  fixed?: boolean;
  innerRules?: boolean;
  maxHeight?: string;
  tableClass?: string;
  minWidth?: string;
  mobileLayout?: 'table' | 'list' | 'accordion';
  actionsLabel?: string;
}

const props = withDefaults(defineProps<Props>(), {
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
  stickyHeader: false,
  scrollRows: false,
  animatePageChanges: true,
  focusable: undefined,
  tableClass: undefined,
  minWidth: undefined,
  mobileLayout: 'table',
  actionsLabel: undefined,
});

const emit = defineEmits<{
  retry: [];
  'clear-search': [];
  'update:selected': [value: Array<string | number>];
  'exit-selection': [];
  'update:selection': [active: boolean];
  'bulk-action': [action: string];
  'update:sort': [value: AppDataTableSort | null];
  'update:offset': [offset: number];
  'update:pageSize': [size: number];
  'row-command': [item: MenuItem, row: Row];
}>();

const { t, locale } = useI18n();
const uid = useId();
const slots = useSlots();
const narrow = useMediaQuery('(max-width: 42rem)');
const compactToolbar = useMediaQuery(CONTEXT_MENU_MODAL_QUERY);
const accordion = computed(() => props.mobileLayout === 'accordion' && narrow.value);
const headerSort = computed(() => !compactToolbar.value && !props.sortOptions?.length);
const expandedRow = ref<string | number | null>(null);
const query = defineModel<string>('query', { default: '' });
const scrollArea = ref<InstanceType<typeof AppScrollArea> | null>(null);
const toolbar = ref<InstanceType<typeof AppTableToolbar> | null>(null);
const pageSize = ref(25);
const offset = ref(0);
const motion = ref<AppDataTablePageMotion>({ key: 0 });
let renderedOffset = props.pagination?.offset ?? 0;
const terms = computed(() =>
  props.localSearch ? tableSearchTerms(query.value, locale.value) : [],
);
const matchingRows = computed(() =>
  terms.value.length
    ? props.rows.filter((row) =>
        matchesTableSearch(
          terms.value,
          props.columns.map((column) => displayValue(column, row)),
          locale.value,
        ),
      )
    : props.rows,
);
const collator = computed(
  () => new Intl.Collator(locale.value, { numeric: true, sensitivity: 'base' }),
);
const sortedRows = computed(() => {
  const sort = props.sort;
  const column =
    props.localSort && props.columns.find((item) => item.key === sort?.key && item.sortable);
  if (!sort || !column) return matchingRows.value;
  return [...matchingRows.value].sort((left, right) => {
    const a = sortableValue(column, left);
    const b = sortableValue(column, right);
    if (a === null || b === null) return a === b ? 0 : a === null ? 1 : -1;
    const result =
      typeof a === 'number' && typeof b === 'number'
        ? a - b
        : collator.value.compare(String(a), String(b));
    return sort.direction === 'asc' ? result : -result;
  });
});
const visibleRows = computed(() =>
  props.localPagination
    ? sortedRows.value.slice(offset.value, offset.value + pageSize.value)
    : sortedRows.value,
);
const pagination = computed(() =>
  props.localPagination
    ? {
        offset: offset.value,
        limit: pageSize.value,
        total: sortedRows.value.length,
        selectPageSize: true,
        loading: props.loading,
      }
    : props.pagination && {
        ...props.pagination,
        loading: props.loading || props.pagination.loading,
      },
);
const scrollRows = computed(() => props.scrollRows || Boolean(pagination.value));
const maxHeight = computed(
  () =>
    props.maxHeight ?? (pagination.value && !props.routePanel ? 'min(65dvh, 42rem)' : undefined),
);
function turnPage(next: number): void {
  if (!props.localPagination) {
    emit('update:offset', next);
    return;
  }
  if (props.loading || offset.value === next) return;
  updatePage(offset.value, next);
  offset.value = next;
}

function selectPageSize(next: number): void {
  if (!props.localPagination) {
    emit('update:pageSize', next);
    return;
  }
  if (props.loading || pageSize.value === next) return;
  pageSize.value = next;
  resetPagination();
}

function resetPagination(): void {
  if (!props.localPagination) return;
  offset.value = 0;
  clearPageMotion();
  scrollToTop();
}

function clearPageMotion(): void {
  if (motion.value.direction) motion.value = { key: motion.value.key };
}

function scrollToTop(): void {
  const viewport = scrollArea.value?.viewport;
  if (viewport) viewport.scrollTop = 0;
}

function updatePage(from: number, to: number, hasRows = true): void {
  if (from === to) {
    clearPageMotion();
    return;
  }
  if (props.animatePageChanges && hasRows) {
    motion.value = { key: motion.value.key + 1, direction: to > from ? 'forward' : 'backward' };
  } else clearPageMotion();
  scrollToTop();
}

watch(
  () => props.rows,
  (rows, previous) => {
    if (!props.pagination || props.localPagination) return;
    const next = props.pagination.offset;
    updatePage(renderedOffset, next, rows.length > 0 && previous.length > 0);
    renderedOffset = next;
  },
);

watch([query, () => props.sort], resetPagination);
watch(
  () => sortedRows.value.length,
  (count) => {
    if (!props.localPagination) return;
    const lastOffset = Math.floor(Math.max(0, count - 1) / pageSize.value) * pageSize.value;
    if (offset.value > lastOffset) {
      offset.value = lastOffset;
      clearPageMotion();
      scrollToTop();
    }
  },
);
const hasSearch = computed(() => terms.value.length > 0 || props.searchActive);
const rowsByKey = computed(
  () => new Map(visibleRows.value.map((row) => [String(rowKeyOf(row)), row])),
);

const rowKeyOf = (row: Row): string | number =>
  typeof props.rowKey === 'function'
    ? props.rowKey(row)
    : ((row as Record<string, unknown>)[String(props.rowKey ?? 'id')] as string | number);

const selectionByKey = computed(() => new Map(props.selected.map((key) => [String(key), key])));
const rangeAnchor = ref<string>();
let rangeClick: { row: Row; event: MouseEvent } | undefined;
const canSelect = (row: Row) => props.rowSelectable?.(row) ?? true;
const selectableRows = computed(() => visibleRows.value.filter(canSelect));
const hasSelectableRows = computed(() => selectableRows.value.length > 0);
const isSelected = (row: Row): boolean => selectionByKey.value.has(String(rowKeyOf(row)));
const allSelected = computed(
  () => hasSelectableRows.value && selectableRows.value.every((row) => isSelected(row)),
);
const someSelected = computed(() => selectableRows.value.some((row) => isSelected(row)));
const pageSelection = computed(() => ({
  checked: allSelected.value,
  indeterminate: someSelected.value && !allSelected.value,
  disabled: !hasSelectableRows.value,
}));
defineExpose({ pageSelection, toggleAll: () => toggleAll(), resetPagination, scrollToTop });

watch(
  () => props.selectable,
  (selectable) => {
    if (selectable) return;
    rangeAnchor.value = undefined;
    rangeClick = undefined;
  },
);

function toggleRow(
  row: Row,
  event?: MouseEvent | KeyboardEvent,
  only = false,
): boolean | undefined {
  if (!canSelect(row)) return;
  const rowKey = rowKeyOf(row);
  const key = String(rowKey);
  const next = new Map(only ? undefined : selectionByKey.value);
  if (event?.shiftKey && rangeAnchor.value !== undefined) {
    const visibleKeys = selectableRows.value.map(rowKeyOf);
    const anchor = visibleKeys.findIndex((id) => String(id) === rangeAnchor.value);
    if (anchor >= 0) {
      const end = visibleKeys.findIndex((id) => String(id) === key);
      for (const id of visibleKeys.slice(Math.min(anchor, end), Math.max(anchor, end) + 1)) {
        if (!next.has(String(id))) next.set(String(id), id);
      }
      emit('update:selected', [...next.values()]);
      return true;
    }
  }
  rangeAnchor.value = key;
  if (next.has(key)) next.delete(key);
  else next.set(key, rowKey);
  emit('update:selected', [...next.values()]);
  return next.has(key);
}

function checkboxClick(event: MouseEvent, row: Row): void {
  rangeClick = props.animatedSelection && event.shiftKey ? { row, event } : undefined;
}

function checkboxChange(row: Row): void {
  const event = rangeClick?.row === row ? rangeClick.event : undefined;
  rangeClick = undefined;
  const selected = toggleRow(row, event);
  if (event?.target instanceof HTMLInputElement && selected !== undefined) {
    event.target.checked = selected;
  }
}

function selectRowClick(event: MouseEvent): void {
  if (!props.animatedSelection || !props.selectable || event.defaultPrevented) return;
  if (
    !(event.target instanceof Element) ||
    event.target.closest('a, button, label, input, [role="menuitem"]') ||
    isEditingShortcutTarget(event.target) ||
    window.getSelection()?.toString()
  )
    return;
  const row = rowAt(event.target);
  if (row) toggleRow(row, event, !event.shiftKey && !event.ctrlKey && !event.metaKey);
}

function toggleAll(force = false): void {
  const next = new Map(selectionByKey.value);
  const select = force || !allSelected.value;
  for (const row of selectableRows.value) {
    const rowKey = rowKeyOf(row);
    const key = String(rowKey);
    if (!select) next.delete(key);
    else if (!next.has(key)) next.set(key, rowKey);
  }
  emit('update:selected', [...next.values()]);
}

function rowAt(target: EventTarget | null): Row | undefined {
  const node = target instanceof Element ? target.closest<HTMLElement>('[data-row-key]') : null;
  return node?.dataset.rowKey ? rowsByKey.value.get(node.dataset.rowKey) : undefined;
}

function menuAt(target: HTMLElement): readonly ContextMenuItem[] | undefined {
  const row = rowAt(target);
  return row ? props.rowMenu?.(row) : undefined;
}

function menuSourceAt(target: HTMLElement): HTMLElement | null {
  return target.closest<HTMLElement>('[data-row-key]');
}

function selectRowCommand(item: MenuItem, target: HTMLElement | null): void {
  const row = rowAt(target);
  if (row) emit('row-command', item, row);
}

function rowKeydown(event: KeyboardEvent): void {
  if (
    props.animatedSelection &&
    props.selectable &&
    !event.defaultPrevented &&
    !event.isComposing
  ) {
    const checkbox = event.target instanceof HTMLInputElement && event.target.type === 'checkbox';
    if (checkbox || !isEditingShortcutTarget(event.target)) {
      const shortcut = shortcutFromEvent(event);
      if (
        shortcut?.code === BROWSER_SHORTCUTS.selectAll.code &&
        (shortcut.ctrl || shortcut.meta) &&
        !shortcut.alt &&
        !shortcut.shift
      ) {
        event.preventDefault();
        event.stopPropagation();
        toggleAll(true);
        return;
      }
      if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        emit('exit-selection');
        toolbar.value?.focusSelection();
        return;
      }
      if (checkbox && event.shiftKey && event.code === 'Space') {
        const row = rowAt(event.target);
        if (row) {
          event.preventDefault();
          toggleRow(row, event);
          return;
        }
      }
    }
  }
  if (event.repeat || isEditingShortcutTarget(event.target)) return;
  const row = rowAt(event.target);
  if (!row || !props.rowMenu) return;
  const command = tableCommandShortcuts.find(({ shortcut }) => matchesShortcut(event, shortcut));
  if (!command) return;
  const item = props.rowMenu(row).find((entry) => entry.id === command.id && !entry.disabled);
  if (!item) return;
  // Preserve normal text copying when the user manually selected text in a cell.
  if ((item.id === 'copy' || item.id === 'cut') && window.getSelection()?.toString()) return;
  event.preventDefault();
  event.stopPropagation();
  emit('row-command', item, row);
}

function clearSearch(): void {
  if (props.localSearch) query.value = '';
  emit('clear-search');
}

function rawValue(column: AppDataTableColumn<Row>, row: Row): unknown {
  if (column.value) return column.value(row);
  return (row as Record<string, unknown>)[column.key];
}

function sortableValue(column: AppDataTableColumn<Row>, row: Row): number | string | null {
  const value = rawValue(column, row);
  if (value === null || value === undefined || value === '') return null;
  if (typeof value === 'number') return Number.isFinite(value) ? value : null;
  if (column.format === 'date' || column.format === 'datetime') {
    const time = Date.parse(String(value));
    if (Number.isFinite(time)) return time;
  }
  return String(value);
}

function displayValue(column: AppDataTableColumn<Row>, row: Row): string {
  const raw = rawValue(column, row);
  if (raw === null || raw === undefined || raw === '') {
    return column.emptyText ?? '—';
  }
  if (column.format === 'date') return formatDate(String(raw), locale.value);
  if (column.format === 'datetime') return formatDateTime(String(raw), locale.value);
  if (column.format === 'money') {
    const currency =
      typeof column.currency === 'function' ? column.currency(row) : (column.currency ?? '');
    return formatMoney(Number(raw), currency, locale.value);
  }
  if (column.format === 'file-size') return formatFileSize(Number(raw), locale.value);
  if (column.format === 'number') return formatNumber(Number(raw), locale.value);
  return String(raw);
}

function cellClass(column: AppDataTableColumn<Row>, row: Row): string | undefined {
  return typeof column.cellClass === 'function' ? column.cellClass(row) : column.cellClass;
}

function resolveRowClass(row: Row): string | undefined {
  return typeof props.rowClass === 'function' ? props.rowClass(row) : props.rowClass;
}

function toggleSort(column: AppDataTableColumn<Row>): void {
  if (!column.sortable) return;
  if (props.sort?.key === column.key) {
    emit('update:sort', {
      key: column.key,
      direction: props.sort.direction === 'asc' ? 'desc' : 'asc',
    });
    return;
  }
  emit('update:sort', { key: column.key, direction: 'asc' });
}

function ariaSort(
  column: AppDataTableColumn<Row>,
): 'ascending' | 'descending' | 'none' | undefined {
  if (!column.sortable) return undefined;
  if (props.sort?.key !== column.key) return 'none';
  return props.sort.direction === 'asc' ? 'ascending' : 'descending';
}

const emptyTitle = computed(() =>
  visibleRows.value.length === 0
    ? hasSearch.value
      ? props.searchEmpty || t('menus.noResults')
      : props.empty
    : null,
);
const showTable = computed(
  () =>
    !props.loading && !props.error && (Boolean(slots.structure) || visibleRows.value.length > 0),
);
const focusable = computed(
  () => props.focusable ?? (props.mobileLayout !== 'list' || Boolean(props.minWidth)),
);
const mobilePrimaryColumn = computed(
  () =>
    props.columns.find((column) => column.mobile === 'primary') ??
    props.columns.find((column) => column.mobile !== 'hidden'),
);
const mobilePrimary = computed(() => mobilePrimaryColumn.value?.key);
const mobileColumns = computed(() => props.columns.filter((column) => column.mobile !== 'hidden'));
const mobileIdentityRow = computed(() => mobileColumns.value.length === 1);

// A mobile list can hide the last data column. Keep the menu in a visible cell.
const separateRowMenu = computed(
  () => props.mobileLayout === 'list' && props.rowMenu && props.columns.at(-1)?.mobile === 'hidden',
);

function rowActionsLabel(row: Row): string {
  const column = mobilePrimaryColumn.value;
  return t('dataTable.rowActions', {
    row: column ? displayValue(column, row) : rowKeyOf(row),
  });
}
watch(visibleRows, (rows) => {
  if (!rows.some((row) => rowKeyOf(row) === expandedRow.value)) expandedRow.value = null;
});
watch(selectableRows, (rows) => {
  if (!rows.some((row) => String(rowKeyOf(row)) === rangeAnchor.value)) {
    rangeAnchor.value = undefined;
    rangeClick = undefined;
  }
  if (props.animatedSelection && props.selectable) {
    const visibleKeys = new Set(rows.map((row) => String(rowKeyOf(row))));
    const selected = props.selected.filter((key) => visibleKeys.has(String(key)));
    if (selected.length !== props.selected.length) emit('update:selected', selected);
  }
});
watch([() => props.selectable, () => motion.value.key], () => {
  rangeAnchor.value = undefined;
  rangeClick = undefined;
});
</script>

<template>
  <AppContextMenu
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
    :class="{
      'app-data-table--contained': scrollRows,
      'app-data-table--animated-selection': props.animatedSelection,
      'app-data-table--selection-active': props.selectable,
      'app-data-table--mobile-list': props.mobileLayout === 'list',
      'app-data-table--mobile-identity':
        props.mobileLayout === 'list' && mobileIdentityRow && ($slots.actions || separateRowMenu),
    }"
  >
    <AppTableToolbar
      v-if="
        !props.externalToolbar &&
        (props.localSearch ||
          $slots.search ||
          $slots.filters ||
          $slots['toolbar-actions'] ||
          pagination ||
          props.toolbarSelection ||
          props.sortOptions?.length ||
          (compactToolbar && (props.columns.some((column) => column.sortable) || props.selectable)))
      "
      ref="toolbar"
      class="app-data-table__toolbar"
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
            :placeholder="props.searchLabel ?? t('dataTable.search')"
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
        v-if="$slots['toolbar-actions']"
        #actions="actionScope"
      >
        <slot
          name="toolbar-actions"
          v-bind="actionScope"
        />
      </template>
    </AppTableToolbar>
    <AppContentState
      v-if="props.loading || props.error || emptyTitle"
      :state-class="props.loading ? 'app-data-table__state' : undefined"
      :loading="props.loading"
      :loading-variant="props.mobileLayout === 'list' || accordion ? 'list' : 'table'"
      :loading-rows="5"
      :loading-columns="Math.max(2, props.columns.length)"
      :error="props.error"
      :empty="hasSearch ? null : emptyTitle"
      :empty-description="props.emptyDescription"
      :search-empty="hasSearch ? emptyTitle : null"
      :allow-global-search="props.localSearch || Boolean($slots.search)"
      retry
      @retry="emit('retry')"
      @clear-search="clearSearch"
    />
    <AppScrollArea
      v-else-if="showTable && accordion"
      ref="scrollArea"
      v-slot="{ viewport }"
      :rail="scrollRows"
      :panel="props.routePanel"
      rail-in-gutter
      :label="props.label"
    >
      <div
        v-bind="viewport"
        class="app-data-table__accordion app-table-frame app-scroll-surface"
        :style="maxHeight ? { maxBlockSize: maxHeight } : undefined"
        :tabindex="scrollRows ? 0 : undefined"
        role="list"
        :aria-label="props.label"
      >
        <div
          :key="motion?.key ?? 0"
          class="app-data-table__accordion-rows"
          :data-page-motion="motion?.direction"
          role="presentation"
        >
          <AppDisclosure
            v-for="(row, index) in visibleRows"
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
              v-if="props.rowMenu || (props.animatedSelection && props.selectable)"
              #actions
            >
              <div class="app-data-table__accordion-actions">
                <div v-if="props.animatedSelection && props.selectable">
                  <AppCheckbox
                    v-if="canSelect(row)"
                    :id="`${uid}-select-${index}`"
                    :label="props.rowSelectionLabel?.(row) || t('common.select')"
                    :model-value="isSelected(row)"
                    hide-label
                    size="s"
                    @click="checkboxClick($event, row)"
                    @update:model-value="checkboxChange(row)"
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
              <dl class="app-data-table__fields">
                <template
                  v-for="column in mobileColumns"
                  :key="column.key"
                >
                  <div
                    v-if="column.key !== mobilePrimary || $slots[`cell-${column.key}`]"
                    class="app-data-table__field"
                  >
                    <dt>{{ column.label }}</dt>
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
                        :index="index"
                      >
                        {{ displayValue(column, row) }}
                      </slot>
                    </dd>
                  </div>
                </template>
              </dl>
              <div
                v-if="
                  (!props.animatedSelection && props.selectable && canSelect(row)) || $slots.actions
                "
                class="app-data-table__row-actions"
              >
                <AppCheckbox
                  v-if="!props.animatedSelection && props.selectable && canSelect(row)"
                  :id="`${uid}-select-${index}`"
                  :label="props.rowSelectionLabel?.(row) || t('common.select')"
                  :model-value="isSelected(row)"
                  @update:model-value="toggleRow(row)"
                />
                <span
                  v-if="
                    $slots.actions &&
                    (props.animatedSelection || !(props.selectable && canSelect(row)))
                  "
                  class="app-data-table__field-label"
                >
                  {{ props.actionsLabel ?? t('common.actions') }}
                </span>
                <div
                  v-if="$slots.actions"
                  class="app-data-table__actions"
                >
                  <slot
                    name="actions"
                    :row="row"
                    :index="index"
                  />
                </div>
              </div>
            </div>
          </AppDisclosure>
        </div>
      </div>
    </AppScrollArea>
    <AppScrollArea
      v-else-if="showTable"
      ref="scrollArea"
      v-slot="{ viewport }"
      :rail="scrollRows && !props.minWidth"
      :panel="props.routePanel"
      :label="props.label"
      rail-in-gutter
    >
      <div
        v-bind="viewport"
        class="app-table-scroll app-table-frame app-scroll-surface"
        :class="[
          props.tableClass,
          {
            'app-table-scroll--mobile-list': props.mobileLayout === 'list',
            'app-table-scroll--contained': scrollRows,
          },
        ]"
        :style="maxHeight ? { maxBlockSize: maxHeight } : undefined"
        :role="focusable ? 'region' : undefined"
        :aria-label="focusable ? props.label : undefined"
        :tabindex="focusable ? 0 : undefined"
      >
        <table
          class="app-table"
          role="table"
          :aria-label="props.label"
          :style="props.minWidth ? { '--app-table-min-width': props.minWidth } : undefined"
          :class="{
            'app-table--sticky': props.stickyHeader || scrollRows,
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
                  (!compactToolbar && props.selectable) ||
                  (headerSort && props.columns.some((column) => column.sortable)),
              }"
            >
              <tr role="row">
                <th
                  v-if="props.selectable || props.animatedSelection"
                  class="app-data-table__select"
                  :aria-hidden="props.selectable && !compactToolbar ? undefined : true"
                  scope="col"
                  role="columnheader"
                >
                  <div class="app-data-table__selection-cell">
                    <AppCheckbox
                      v-if="props.selectable && !compactToolbar"
                      :id="`${uid}-select-all`"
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
                      :size="12"
                      aria-hidden="true"
                    />
                    <ChevronDown
                      v-else-if="props.sort?.key === column.key"
                      :size="12"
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
              :key="motion?.key ?? 0"
              :data-page-motion="motion?.direction"
              role="rowgroup"
            >
              <tr
                v-for="(row, index) in visibleRows"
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
                  :aria-hidden="props.selectable ? undefined : true"
                  role="cell"
                >
                  <div
                    v-if="props.animatedSelection || canSelect(row)"
                    class="app-data-table__selection-cell"
                  >
                    <AppCheckbox
                      v-if="props.selectable && canSelect(row)"
                      :id="`${uid}-select-${index}`"
                      :label="props.rowSelectionLabel?.(row) || t('common.select')"
                      hide-label
                      size="s"
                      :model-value="isSelected(row)"
                      @click="checkboxClick($event, row)"
                      @update:model-value="checkboxChange(row)"
                    />
                  </div>
                </td>
                <td
                  v-for="(column, columnIndex) in props.columns"
                  :key="column.key"
                  role="cell"
                  :class="[
                    column.align ? `app-data-table__cell--${column.align}` : undefined,
                    column.mono ? 'app-data-table__cell--mono' : undefined,
                    column.mobile === 'hidden' ? 'app-data-table__cell--mobile-hidden' : undefined,
                    column.key === mobilePrimary
                      ? 'app-data-table__cell--mobile-primary'
                      : undefined,
                    cellClass(column, row),
                  ]"
                >
                  <span
                    v-if="
                      props.mobileLayout === 'list' &&
                      column.mobile !== 'hidden' &&
                      column.showMobileLabel !== false &&
                      column.key !== mobilePrimary
                    "
                    class="app-data-table__mobile-label"
                  >
                    {{ column.label }}
                  </span>
                  <div
                    v-if="
                      !$slots.actions &&
                      !separateRowMenu &&
                      props.rowMenu?.(row).length &&
                      columnIndex === props.columns.length - 1
                    "
                    class="app-data-table__cell-menu"
                  >
                    <div>
                      <slot
                        :name="`cell-${column.key}`"
                        :row="row"
                        :value="rawValue(column, row)"
                        :index="index"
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
                    :index="index"
                  >
                    {{ displayValue(column, row) }}
                  </slot>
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
                      :index="index"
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

<style>
.app-table-scroll {
  width: 100%;
  max-width: 100%;
  min-width: 0;
  overflow-x: auto;
  overscroll-behavior-inline: contain;
}

.app-table-scroll--contained {
  min-block-size: 0;
  overflow: auto;
  scroll-padding-block-start: calc(var(--control-size-s) + 2 * var(--space-10));
}

.app-table-frame {
  border: 1px solid var(--border);
  background: var(--surface);
}

.app-table-scroll:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}

.app-table {
  --app-table-min-width: 0px;
  width: 100%;
  min-width: var(--app-table-min-width);
  border-collapse: collapse;
  text-align: left;
  color: var(--text-1);
  font-family: var(--type-table-text-family), var(--font-sans);
  font-size: var(--type-table-text-size);
  line-height: var(--type-table-text-line);
  font-weight: var(--type-table-text-weight);
  letter-spacing: var(--type-table-text-tracking);
}

.app-table--fixed {
  table-layout: fixed;
}

.app-table > thead > tr > th {
  block-size: calc(var(--control-size-s) + 2 * var(--space-10));
}

.app-table > :is(thead, tbody, tfoot) > tr > th {
  padding: var(--space-10) var(--space-12);
  border-bottom: 1px solid var(--border);
  background: var(--surface-2);
  color: var(--text-2);
  font-family: var(--type-table-header-family), var(--font-sans);
  font-size: var(--type-table-header-size);
  line-height: var(--type-table-header-line);
  font-weight: var(--type-table-header-weight);
  letter-spacing: var(--type-table-header-tracking);
  text-align: left;
  overflow-wrap: anywhere;
  transition: var(--theme-transition);
}

.app-table > :is(thead, tbody, tfoot) > tr > td {
  block-size: calc(var(--control-h-s) - var(--space-4) + 2 * var(--space-10));
  padding: var(--space-10) var(--space-12);
  border-bottom: 1px solid var(--border);
  vertical-align: middle;
  overflow-wrap: anywhere;
  transition: var(--theme-transition);
}

.app-table > tbody > tr:last-child > :is(th, td) {
  border-bottom: 0;
}

.app-table--inner-rules > :is(thead, tbody, tfoot) > tr > :is(th, td) + :is(th, td) {
  border-inline-start: 1px solid var(--border);
}

.app-table--inner-rules > tbody + :is(tbody, tfoot) > tr:first-child > :is(th, td) {
  border-block-start: 1px solid var(--border);
}

.app-table--inner-rules > tfoot > tr:last-child > :is(th, td) {
  border-block-end: 0;
}

.app-table > tbody > tr:hover {
  background: var(--surface-hover);
}

.app-table--inner-rules > thead > tr > th[scope='col'] {
  color: var(--text-1);
  font-size: var(--type-h3-size);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  letter-spacing: var(--type-h3-tracking);
  text-align: center;
}

.app-table--inner-rules > tbody > tr > th[scope='rowgroup'] {
  padding-block: var(--space-8);
  color: var(--text-1);
  text-align: center;
  font-size: var(--type-body-medium-emphasis-size);
  font-weight: var(--type-body-medium-emphasis-weight);
  line-height: var(--type-body-medium-emphasis-line);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
}

.app-table--sticky > thead > tr > th {
  position: sticky;
  inset-block-start: 0;
  z-index: 1;
}

.app-table-scroll--contained > .app-table--sticky {
  border-collapse: separate;
  border-spacing: 0;
}

.app-table--sticky-column > :is(thead, tbody, tfoot) > tr > :is(th, td):first-child {
  position: sticky;
  inset-inline-start: 0;
  z-index: 1;
  border-inline-end: 1px solid var(--border);
}

.app-table--sticky-column > tbody > tr > :is(th, td):first-child {
  background: var(--surface);
}

.app-table--sticky-column > tbody > tr:hover > :is(th, td):first-child {
  background: var(--surface-hover);
}

.app-table--sticky.app-table--sticky-column > thead > tr > th:first-child {
  z-index: 2;
}

@container data-table (max-width: 42rem) {
  .app-table-scroll--mobile-list > .app-table,
  .app-table-scroll--mobile-list > .app-table > :is(thead, tbody) {
    display: block;
    min-width: 0;
  }

  .app-table-scroll--mobile-list > .app-table--sticky > thead > tr > th {
    position: static;
  }
}
</style>

<style scoped>
@property --app-table-selection-width {
  syntax: '<length>';
  inherits: true;
  initial-value: 0px;
}

.app-data-table--animated-selection {
  --app-table-selection-width: 0px;
  transition:
    var(--theme-transition),
    --app-table-selection-width var(--motion-control-duration) var(--motion-segment-ease);
}

.app-data-table--animated-selection.app-data-table--selection-active {
  --app-table-selection-width: var(--control-size-m);
}

.app-data-table--animated-selection .app-data-table__select {
  width: var(--app-table-selection-width);
  padding: 0;
}

.app-data-table--animated-selection .app-data-table__selection-cell {
  display: grid;
  place-items: center;
  inline-size: var(--app-table-selection-width);
  overflow: clip;
}

.app-data-table--animated-selection [data-selected] {
  background: var(--surface-hover);
}

.app-data-table {
  min-width: 0;
  width: 100%;
}

.app-data-table--contained {
  display: flex;
  flex: 1 1 0;
  flex-direction: column;
  min-block-size: 0;
}

.app-data-table__state {
  min-width: 0;
}

.app-data-table__toolbar {
  margin-block-end: var(--space-12);
}

.app-data-table__header--sortable {
  padding-inline: var(--space-4);
}

.app-data-table__accordion {
  min-width: 0;
  overflow: clip;
}

.app-data-table__accordion-rows > :not(:first-child) {
  border-block-start: 1px solid var(--border);
}

.app-data-table__accordion-actions {
  display: grid;
  grid-auto-flow: column;
  grid-auto-columns: max(var(--control-size-s), var(--action-touch-min));
  align-items: center;
}

.app-data-table__accordion-actions > div {
  display: grid;
  place-items: center;
}

.app-data-table [data-page-motion] {
  --app-data-table-page-shift: var(--space-20);
  animation: app-data-table-page-in var(--motion-enter-duration) var(--motion-ease);
}

.app-data-table [data-page-motion='backward'] {
  --app-data-table-page-shift: calc(-1 * var(--space-20));
}

@keyframes app-data-table-page-in {
  from {
    translate: var(--app-data-table-page-shift) 0;
    opacity: 0.45;
  }
  to {
    translate: 0 0;
    opacity: 1;
  }
}

.app-data-table__details {
  padding-inline: var(--space-12);
  border-block-start: 1px solid var(--border);
}

.app-data-table__fields {
  margin: 0;
}

.app-data-table__field {
  display: grid;
  gap: var(--space-2);
  padding-block: var(--space-8);
  overflow-wrap: anywhere;
}

.app-data-table__field + .app-data-table__field {
  border-block-start: 1px solid var(--border);
}

.app-data-table__field dt,
.app-data-table__field-label {
  color: var(--text-2);
  font-size: var(--type-body-small-emphasis-size);
  font-weight: var(--type-body-small-emphasis-weight);
  line-height: var(--type-body-small-emphasis-line);
}

.app-data-table__field dd {
  margin: 0;
}

.app-data-table__row-actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--space-8);
  padding-block: var(--space-2);
}
.app-data-table__fields:has(.app-data-table__field) + .app-data-table__row-actions {
  border-block-start: 1px solid var(--border);
}
.app-data-table__row-actions > .app-data-table__actions {
  margin-inline-start: auto;
}

.app-data-table__column {
  --app-data-table-column-width: auto;
  width: var(--app-data-table-column-width);
}

.app-data-table__select {
  width: var(--control-h-s);
  padding-inline: var(--space-8);
}

.app-data-table__select :slotted(.app-checkbox) {
  min-height: var(--control-h-s);
}

.app-data-table__cell--start {
  text-align: start;
}

.app-data-table__cell--center {
  text-align: center;
}

.app-data-table__cell--end {
  text-align: end;
}

.app-data-table__cell--mono {
  font-family: var(--font-mono);
}

.app-data-table__actions-head,
.app-data-table__actions-cell {
  width: 1%;
  white-space: nowrap;
  text-align: end;
}

.app-data-table__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: var(--space-4);
}
.app-data-table__cell-menu {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: center;
  gap: var(--space-8);
}

.app-data-table__mobile-label {
  display: none;
}

.app-data-table--mobile-list {
  container: data-table / inline-size;
}

@container data-table (max-width: 42rem) {
  .app-data-table--mobile-list thead:not(.app-data-table__head--interactive),
  .app-data-table--mobile-list
    thead
    th:not(.app-data-table__header--sortable, .app-data-table__select),
  .app-data-table--mobile-list .app-data-table__cell--mobile-hidden {
    display: none;
  }

  .app-data-table--mobile-list thead tr {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--space-4);
    padding: var(--space-8) var(--space-12);
    border-bottom: 1px solid var(--border);
    background: var(--surface-2);
  }

  .app-data-table--mobile-list thead th.app-data-table__select,
  .app-data-table--mobile-list thead th.app-data-table__header--sortable {
    width: auto;
    block-size: auto;
    padding: 0;
    border: 0;
    white-space: normal;
    background: transparent;
  }

  .app-data-table--mobile-list tbody tr {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr);
    align-items: center;
    gap: var(--space-6) var(--space-8);
    min-width: 0;
    padding: var(--space-12);
    border-bottom: 1px solid var(--border);
  }

  .app-data-table--mobile-list tbody tr:last-child {
    border-bottom: 0;
  }

  .app-data-table--mobile-list tbody td {
    grid-column: 1 / -1;
    min-width: 0;
    width: auto;
    block-size: auto;
    padding: 0;
    border: 0;
    text-align: start;
    white-space: normal;
  }

  .app-data-table--mobile-list tbody .app-data-table__select:not(:empty):not([aria-hidden='true']) {
    grid-column: 1;
  }

  .app-data-table--mobile-list tbody .app-data-table__select:empty {
    display: none;
  }

  .app-data-table--mobile-list .app-data-table__select[aria-hidden='true'] {
    display: none;
  }

  .app-data-table--mobile-list
    .app-data-table__select:not(:empty):not([aria-hidden='true'])
    + .app-data-table__cell--mobile-primary {
    grid-column: 2;
  }

  .app-data-table--mobile-list .app-data-table__cell--mobile-primary {
    color: var(--text-1);
    font-weight: var(--type-body-medium-emphasis-weight);
  }

  .app-data-table--mobile-list .app-data-table__mobile-label {
    display: block;
    color: var(--text-2);
    font-size: var(--type-body-small-size);
    font-weight: var(--type-body-small-weight);
    line-height: var(--type-body-small-line);
  }

  .app-data-table--mobile-list .app-data-table__actions {
    justify-content: flex-start;
    gap: var(--space-8);
  }

  .app-data-table--mobile-identity tbody tr {
    grid-template-columns: minmax(0, 1fr) fit-content(45%);
  }

  .app-data-table--mobile-identity
    tbody
    tr:has(> .app-data-table__select:not(:empty):not([aria-hidden='true'])) {
    grid-template-columns: auto minmax(0, 1fr) fit-content(40%);
  }

  .app-data-table--mobile-identity tbody .app-data-table__cell--mobile-primary {
    grid-column: 1;
  }

  .app-data-table--mobile-identity tbody .app-data-table__actions-cell {
    grid-column: -2 / -1;
  }

  .app-data-table--mobile-identity .app-data-table__actions {
    justify-content: flex-end;
  }
}
</style>
