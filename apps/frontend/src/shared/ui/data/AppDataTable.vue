<script setup lang="ts" generic="Row extends object">
import { computed, ref, useId, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { ChevronDown, ChevronUp, MoreHorizontal } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppIconButton from '@/shared/ui/actions/AppIconButton.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppSearchField from '@/shared/ui/fields/AppSearchField.vue';
import AppContextMenu from '@/shared/ui/menus/AppContextMenu.vue';
import type { MenuItem } from '@/shared/ui/menus/types';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppTable from '@/shared/ui/data/AppTable.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import AppDisclosure from '@/shared/ui/surfaces/AppDisclosure.vue';
import { useMediaQuery } from '@/shared/composables/useMediaQuery';
import { formatDate, formatDateTime } from '@/shared/formatting/date';
import { formatFileSize } from '@/shared/formatting/fileSize';
import { formatMoney } from '@/shared/formatting/money';
import { isEditingShortcutTarget, matchesShortcut } from '@/shared/navigation/shortcuts';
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

export interface AppDataTableSort {
  key: string;
  direction: 'asc' | 'desc';
}

interface Props {
  columns: readonly AppDataTableColumn<Row>[];
  rows: readonly Row[];
  rowKey: keyof Row | ((row: Row) => string | number);
  label: string;
  loading?: boolean;
  error?: string | null;
  empty?: string | null;
  searchActive?: boolean;
  searchEmpty?: string | null;
  localSearch?: boolean;
  searchLabel?: string;
  rowMenu?: (row: Row) => readonly MenuItem[];
  selectable?: boolean;
  selected?: readonly (string | number)[];
  rowSelectable?: (row: Row) => boolean;
  rowAttrs?: (row: Row) => Record<string, unknown>;
  rowSelectionLabel?: (row: Row) => string;
  sort?: AppDataTableSort | null;
  rowClass?: string | ((row: Row) => string | undefined);
  stickyHeader?: boolean;
  compact?: boolean;
  framed?: boolean;
  tableClass?: string;
  minWidth?: string;
  mobileLayout?: 'table' | 'list' | 'accordion';
  actionsLabel?: string;
}

const props = withDefaults(defineProps<Props>(), {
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
  compact: false,
  framed: false,
  tableClass: undefined,
  minWidth: undefined,
  mobileLayout: 'table',
  actionsLabel: undefined,
});

const emit = defineEmits<{
  retry: [];
  'clear-search': [];
  'update:selected': [value: Array<string | number>];
  'update:sort': [value: AppDataTableSort | null];
  'row-command': [item: MenuItem, row: Row];
}>();

const { t, locale } = useI18n();
const uid = useId();
const narrow = useMediaQuery('(max-width: 42rem)');
const accordion = computed(() => props.mobileLayout === 'accordion' && narrow.value);
const expandedRow = ref<string | number | null>(null);
const query = defineModel<string>('query', { default: '' });
const terms = computed(() =>
  props.localSearch ? tableSearchTerms(query.value, locale.value) : [],
);
const visibleRows = computed(() =>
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
const hasSearch = computed(() => terms.value.length > 0 || props.searchActive);
const rowsByKey = computed(
  () => new Map(visibleRows.value.map((row) => [String(rowKeyOf(row)), row])),
);

const rowKeyOf = (row: Row): string | number =>
  typeof props.rowKey === 'function'
    ? props.rowKey(row)
    : ((row as Record<string, unknown>)[props.rowKey as string] as string | number);

const selectedKeys = computed(() => new Set(props.selected.map(String)));
const canSelect = (row: Row) => props.rowSelectable?.(row) ?? true;
const selectableRows = computed(() => visibleRows.value.filter(canSelect));
const isSelected = (row: Row): boolean => selectedKeys.value.has(String(rowKeyOf(row)));
const allSelected = computed(
  () => selectableRows.value.length > 0 && selectableRows.value.every((row) => isSelected(row)),
);
const someSelected = computed(() => selectableRows.value.some((row) => isSelected(row)));

function toggleRow(row: Row): void {
  if (!canSelect(row)) return;
  const key = String(rowKeyOf(row));
  const next = new Set(selectedKeys.value);
  if (next.has(key)) next.delete(key);
  else next.add(key);
  emit('update:selected', Array.from(next));
}

function toggleAll(): void {
  const next = new Set(props.selected);
  const currentKeys = new Set(selectableRows.value.map((row) => String(rowKeyOf(row))));
  if (allSelected.value) {
    emit(
      'update:selected',
      [...next].filter((key) => !currentKeys.has(String(key))),
    );
    return;
  }
  const previousKeys = selectedKeys.value;
  emit('update:selected', [
    ...next,
    ...selectableRows.value.map(rowKeyOf).filter((key) => !previousKeys.has(String(key))),
  ]);
}

function rowAt(target: EventTarget | null): Row | undefined {
  const node = target instanceof Element ? target.closest<HTMLElement>('[data-row-key]') : null;
  return node?.dataset.rowKey ? rowsByKey.value.get(node.dataset.rowKey) : undefined;
}

function menuAt(target: HTMLElement): readonly MenuItem[] | undefined {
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
  if (column.format === 'number') return new Intl.NumberFormat(locale.value).format(Number(raw));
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
const showTable = computed(() => !props.loading && !props.error && visibleRows.value.length > 0);
const mobilePrimaryColumn = computed(
  () =>
    props.columns.find((column) => column.mobile === 'primary') ??
    props.columns.find((column) => column.mobile !== 'hidden'),
);
const mobilePrimary = computed(() => mobilePrimaryColumn.value?.key);
const mobileColumns = computed(() => props.columns.filter((column) => column.mobile !== 'hidden'));
const mobileIdentityRow = computed(() => mobileColumns.value.length === 1);
const sortChoices = computed(() =>
  props.columns
    .filter((column) => column.sortable)
    .flatMap((column) =>
      (['asc', 'desc'] as const).map((direction) => ({
        value: `${column.key}:${direction}`,
        label: t(direction === 'asc' ? 'dataTable.sortAsc' : 'dataTable.sortDesc', {
          column: column.label,
        }),
        sort: { key: column.key, direction },
      })),
    ),
);
const mobileSortOptions = computed(() => [
  { value: 'default', label: t('dataTable.sortDefault') },
  ...sortChoices.value,
]);
const mobileSort = computed({
  get: () => (props.sort ? `${props.sort.key}:${props.sort.direction}` : 'default'),
  set: (value: string) =>
    emit('update:sort', sortChoices.value.find((option) => option.value === value)?.sort ?? null),
});
watch(visibleRows, (rows) => {
  if (!rows.some((row) => rowKeyOf(row) === expandedRow.value)) expandedRow.value = null;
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
    class="app-data-table"
    :class="{
      'app-data-table--mobile-list': props.mobileLayout === 'list',
      'app-data-table--mobile-identity':
        props.mobileLayout === 'list' && mobileIdentityRow && $slots.actions,
    }"
  >
    <AppToolbar
      v-if="
        props.localSearch ||
        $slots.filters ||
        (accordion && (sortChoices.length || props.selectable))
      "
      align="start"
      equal-filters
      class="app-data-table__toolbar"
    >
      <template #filters>
        <div
          v-if="props.localSearch"
          class="app-data-table__filter"
        >
          <AppSearchField
            :id="`${uid}-search`"
            v-model="query"
            :label="props.searchLabel ?? t('dataTable.search')"
            show-label
          />
        </div>
        <div
          v-if="$slots.filters"
          class="app-data-table__filter"
        >
          <slot name="filters" />
        </div>
        <div
          v-if="accordion && sortChoices.length"
          class="app-data-table__filter"
        >
          <AppDropdown
            v-model="mobileSort"
            :label="t('dataTable.sort')"
            :options="mobileSortOptions"
            :placeholder="t('dataTable.sortDefault')"
            show-label
          />
        </div>
      </template>
      <template
        v-if="accordion && props.selectable"
        #actions
      >
        <AppCheckbox
          :id="`${uid}-select-all`"
          :label="t('common.selectAll')"
          :disabled="selectableRows.length === 0"
          :model-value="allSelected"
          :indeterminate="someSelected && !allSelected"
          @update:model-value="toggleAll"
        />
      </template>
    </AppToolbar>
    <div
      v-if="props.loading"
      class="app-data-table__state"
      role="status"
      :aria-label="t('common.loading')"
    >
      <AppSkeleton
        :variant="props.mobileLayout === 'list' || accordion ? 'list' : 'table'"
        :rows="5"
        :columns="Math.max(2, props.columns.length)"
      />
    </div>
    <AppErrorState
      v-else-if="props.error"
      :message="props.error"
      retry
      @retry="emit('retry')"
    />
    <AppEmptyState
      v-else-if="emptyTitle"
      :title="emptyTitle"
    >
      <AppButton
        v-if="hasSearch"
        variant="soft"
        @click="clearSearch"
      >
        {{ t('common.clear') }}
      </AppButton>
    </AppEmptyState>
    <div
      v-else-if="showTable && accordion"
      class="app-data-table__accordion app-scroll-surface"
      :class="{ 'app-table-frame': props.framed }"
      role="list"
      :aria-label="props.label"
    >
      <AppDisclosure
        v-for="(row, index) in visibleRows"
        :key="rowKeyOf(row)"
        v-bind="props.rowAttrs?.(row)"
        :class="resolveRowClass(row)"
        :data-row-key="rowKeyOf(row)"
        :label="
          mobilePrimaryColumn ? displayValue(mobilePrimaryColumn, row) : String(rowKeyOf(row))
        "
        :model-value="expandedRow === rowKeyOf(row)"
        role="listitem"
        variant="row"
        @update:model-value="expandedRow = $event ? rowKeyOf(row) : null"
      >
        <template
          v-if="props.rowMenu?.(row).length"
          #actions
        >
          <AppIconButton
            v-bind="triggerAttrs(rowKeyOf(row))"
            :label="
              t('dataTable.rowActions', {
                row: mobilePrimaryColumn ? displayValue(mobilePrimaryColumn, row) : rowKeyOf(row),
              })
            "
            size="s"
          >
            <MoreHorizontal :size="18" />
          </AppIconButton>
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
            v-if="(props.selectable && canSelect(row)) || $slots.actions"
            class="app-data-table__row-actions"
          >
            <AppCheckbox
              v-if="props.selectable && canSelect(row)"
              :id="`${uid}-select-${index}`"
              :label="props.rowSelectionLabel?.(row) || t('common.select')"
              :model-value="isSelected(row)"
              @update:model-value="toggleRow(row)"
            />
            <span
              v-if="$slots.actions && !(props.selectable && canSelect(row))"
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
    <AppTable
      v-else-if="showTable"
      :class="props.tableClass"
      :label="props.label"
      :sticky-header="props.stickyHeader"
      :compact="props.compact"
      :framed="props.framed"
      :min-width="props.minWidth"
      :mobile-list="props.mobileLayout === 'list'"
      :focusable="props.mobileLayout !== 'list' || Boolean(props.minWidth)"
    >
      <thead
        role="rowgroup"
        :class="{
          'app-data-table__head--interactive':
            props.selectable || props.columns.some((column) => column.sortable),
        }"
      >
        <tr role="row">
          <th
            v-if="props.selectable"
            class="app-data-table__select"
            scope="col"
            role="columnheader"
          >
            <AppCheckbox
              :id="`${uid}-select-all`"
              :label="t('common.selectAll')"
              hide-label
              :disabled="selectableRows.length === 0"
              :model-value="allSelected"
              :indeterminate="someSelected && !allSelected"
              @update:model-value="toggleAll"
            />
          </th>
          <th
            v-for="column in props.columns"
            :key="column.key"
            scope="col"
            role="columnheader"
            class="app-data-table__column"
            :style="column.width ? { '--app-data-table-column-width': column.width } : undefined"
            :class="[
              column.align ? `app-data-table__cell--${column.align}` : undefined,
              column.sortable ? 'app-data-table__header--sortable' : undefined,
            ]"
            :aria-sort="ariaSort(column)"
          >
            <AppButton
              v-if="column.sortable"
              variant="ghost"
              size="s"
              class="app-data-table__sort"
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
            v-if="$slots.actions"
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
      <tbody role="rowgroup">
        <tr
          v-for="(row, index) in visibleRows"
          :key="rowKeyOf(row) ?? index"
          v-bind="props.rowAttrs?.(row)"
          :class="resolveRowClass(row)"
          :data-row-key="rowKeyOf(row)"
          role="row"
        >
          <td
            v-if="props.selectable"
            class="app-data-table__select"
            role="cell"
          >
            <AppCheckbox
              v-if="canSelect(row)"
              :id="`${uid}-select-${index}`"
              :label="props.rowSelectionLabel?.(row) || t('common.select')"
              hide-label
              :model-value="isSelected(row)"
              @update:model-value="toggleRow(row)"
            />
          </td>
          <td
            v-for="(column, columnIndex) in props.columns"
            :key="column.key"
            role="cell"
            :class="[
              column.align ? `app-data-table__cell--${column.align}` : undefined,
              column.mono ? 'app-data-table__cell--mono' : undefined,
              column.mobile === 'hidden' ? 'app-data-table__cell--mobile-hidden' : undefined,
              column.key === mobilePrimary ? 'app-data-table__cell--mobile-primary' : undefined,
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
              v-if="props.rowMenu?.(row).length && columnIndex === props.columns.length - 1"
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
              <AppIconButton
                v-bind="triggerAttrs(rowKeyOf(row))"
                :label="
                  t('dataTable.rowActions', {
                    row: mobilePrimaryColumn
                      ? displayValue(mobilePrimaryColumn, row)
                      : rowKeyOf(row),
                  })
                "
                size="xs"
              >
                <MoreHorizontal :size="18" />
              </AppIconButton>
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
            v-if="$slots.actions"
            class="app-data-table__actions-cell"
            role="cell"
          >
            <div class="app-data-table__actions">
              <slot
                name="actions"
                :row="row"
                :index="index"
              />
            </div>
          </td>
        </tr>
      </tbody>
    </AppTable>
  </AppContextMenu>
</template>

<style scoped>
.app-data-table {
  min-width: 0;
  width: 100%;
}

.app-data-table__state {
  min-width: 0;
}

.app-data-table__toolbar {
  margin-block-end: var(--space-12);
}

.app-data-table__filter {
  min-width: 0;
}

.app-data-table__sort {
  margin-inline: calc(-1 * var(--pad-button-s-horizontal) - var(--control-stroke));
}

.app-data-table__accordion {
  min-width: 0;
  overflow: clip;
}

.app-data-table__accordion > :not(:first-child) {
  border-block-start: 1px solid var(--border);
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
    padding: 0;
    border: 0;
    text-align: start;
    white-space: normal;
  }

  .app-data-table--mobile-list tbody .app-data-table__select:not(:empty) {
    grid-column: 1;
  }

  .app-data-table--mobile-list tbody .app-data-table__select:empty {
    display: none;
  }

  .app-data-table--mobile-list
    .app-data-table__select:not(:empty)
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

  .app-data-table--mobile-identity tbody tr:has(> .app-data-table__select:not(:empty)) {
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
