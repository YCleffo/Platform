<script setup lang="ts" generic="Row extends object">
import { computed, useId } from 'vue';
import { useI18n } from 'vue-i18n';
import { ChevronDown, ChevronUp } from '@/shared/ui/icons';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppCheckbox from '@/shared/ui/fields/AppCheckbox.vue';
import AppEmptyState from '@/shared/ui/feedback/AppEmptyState.vue';
import AppErrorState from '@/shared/ui/feedback/AppErrorState.vue';
import AppSkeleton from '@/shared/ui/feedback/AppSkeleton.vue';
import AppTable from '@/shared/ui/data/AppTable.vue';
import { formatDate, formatDateTime } from '@/shared/formatting/date';
import { formatFileSize } from '@/shared/formatting/fileSize';
import { formatMoney } from '@/shared/formatting/money';

export interface AppDataTableColumn<RowType = Record<string, unknown>> {
  key: string;
  label: string;
  value?: (row: RowType) => unknown;
  format?: 'text' | 'date' | 'datetime' | 'number' | 'money' | 'file-size';
  currency?: string | ((row: RowType) => string);
  align?: 'start' | 'center' | 'end';
  width?: string;
  sortable?: boolean;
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
  selectable?: boolean;
  selected?: readonly (string | number)[];
  sort?: AppDataTableSort | null;
  rowClass?: string | ((row: Row) => string | undefined);
  stickyHeader?: boolean;
  compact?: boolean;
  framed?: boolean;
  tableClass?: string;
  minWidth?: string;
  actionsLabel?: string;
}

const props = withDefaults(defineProps<Props>(), {
  loading: false,
  error: null,
  empty: null,
  searchActive: false,
  searchEmpty: null,
  selectable: false,
  selected: () => [],
  sort: null,
  rowClass: undefined,
  stickyHeader: false,
  compact: false,
  framed: false,
  tableClass: undefined,
  minWidth: undefined,
  actionsLabel: undefined,
});

const emit = defineEmits<{
  retry: [];
  'clear-search': [];
  'update:selected': [value: Array<string | number>];
  'update:sort': [value: AppDataTableSort | null];
}>();

const { t, locale } = useI18n();
const uid = useId();

const rowKeyOf = (row: Row): string | number =>
  typeof props.rowKey === 'function'
    ? props.rowKey(row)
    : ((row as Record<string, unknown>)[props.rowKey as string] as string | number);

const selectedKeys = computed(() => new Set(props.selected.map(String)));
const isSelected = (row: Row): boolean => selectedKeys.value.has(String(rowKeyOf(row)));
const allSelected = computed(
  () => props.rows.length > 0 && props.rows.every((row) => isSelected(row)),
);
const someSelected = computed(() => props.rows.some((row) => isSelected(row)));

function toggleRow(row: Row): void {
  const key = String(rowKeyOf(row));
  const next = new Set(selectedKeys.value);
  if (next.has(key)) next.delete(key);
  else next.add(key);
  emit('update:selected', Array.from(next));
}

function toggleAll(): void {
  if (allSelected.value) {
    emit('update:selected', []);
    return;
  }
  emit(
    'update:selected',
    props.rows.map((row) => rowKeyOf(row)),
  );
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
  props.rows.length === 0
    ? props.searchActive && props.searchEmpty
      ? props.searchEmpty
      : props.empty
    : null,
);
const showTable = computed(() => !props.loading && !props.error && props.rows.length > 0);
</script>

<template>
  <div
    class="app-data-table"
    :class="{ 'app-data-table--framed': props.framed }"
  >
    <div
      v-if="props.loading"
      class="app-data-table__state"
      role="status"
      :aria-label="t('common.loading')"
    >
      <AppSkeleton
        variant="table"
        :rows="5"
        :columns="Math.max(2, props.columns.length)"
      />
    </div>
    <AppErrorState
      v-else-if="props.error"
      :message="props.error"
    >
      <AppButton
        variant="secondary"
        @click="emit('retry')"
      >
        {{ t('common.retry') }}
      </AppButton>
    </AppErrorState>
    <AppEmptyState
      v-else-if="emptyTitle"
      :title="emptyTitle"
    >
      <AppButton
        v-if="props.searchActive"
        variant="soft"
        @click="emit('clear-search')"
      >
        {{ t('common.clear') }}
      </AppButton>
    </AppEmptyState>
    <AppTable
      v-else-if="showTable"
      :class="props.tableClass"
      :label="props.label"
      :sticky-header="props.stickyHeader"
      :compact="props.compact"
      :framed="props.framed"
      :min-width="props.minWidth"
    >
      <thead>
        <tr>
          <th
            v-if="props.selectable"
            class="app-data-table__select"
            scope="col"
          >
            <AppCheckbox
              :id="`${uid}-select-all`"
              :label="t('common.selectAll')"
              hide-label
              :model-value="allSelected"
              :indeterminate="someSelected && !allSelected"
              @update:model-value="toggleAll"
            />
          </th>
          <th
            v-for="column in props.columns"
            :key="column.key"
            scope="col"
            :style="column.width ? { width: column.width } : undefined"
            :class="[
              column.align ? `app-data-table__cell--${column.align}` : undefined,
              column.sortable ? 'app-data-table__header--sortable' : undefined,
            ]"
            :aria-sort="ariaSort(column)"
          >
            <button
              v-if="column.sortable"
              type="button"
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
            </button>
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
            class="app-data-table__actions-head"
          >
            {{ props.actionsLabel ?? t('common.actions') }}
          </th>
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="(row, index) in props.rows"
          :key="rowKeyOf(row) ?? index"
          :class="resolveRowClass(row)"
        >
          <td
            v-if="props.selectable"
            class="app-data-table__select"
          >
            <AppCheckbox
              :id="`${uid}-select-${index}`"
              :label="t('common.select')"
              hide-label
              :model-value="isSelected(row)"
              @update:model-value="toggleRow(row)"
            />
          </td>
          <td
            v-for="column in props.columns"
            :key="column.key"
            :class="[
              column.align ? `app-data-table__cell--${column.align}` : undefined,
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
          </td>
          <td
            v-if="$slots.actions"
            class="app-data-table__actions-cell"
          >
            <slot
              name="actions"
              :row="row"
              :index="index"
            />
          </td>
        </tr>
      </tbody>
    </AppTable>
  </div>
</template>

<style scoped>
.app-data-table {
  min-width: 0;
  width: 100%;
}

.app-data-table__state {
  min-width: 0;
}

.app-data-table__select {
  width: var(--control-h-s);
  padding-inline: var(--space-8);
}

.app-data-table__select :slotted(.app-checkbox) {
  min-height: var(--control-h-s);
}

.app-data-table__sort {
  display: inline-flex;
  align-items: center;
  gap: var(--space-4);
  padding: 0;
  border: 0;
  background: transparent;
  color: inherit;
  font: inherit;
  text-align: inherit;
  cursor: pointer;
}

.app-data-table__sort:focus-visible {
  outline: 2px solid var(--focus-border);
  outline-offset: 2px;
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

.app-data-table__actions-cell :slotted(*) {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: var(--space-4);
}
</style>
