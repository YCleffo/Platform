import { computed, ref, watch, type EmitFn, type Ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatDate, formatDateTime } from '@/shared/formatting/date';
import { formatFileSize } from '@/shared/formatting/fileSize';
import { formatMoney } from '@/shared/formatting/money';
import { formatNumber } from '@/shared/formatting/number';
import { matchesTableSearch, tableSearchTerms } from './tableSearch';
import { defaultCollectionPageSize } from './collectionPreferences';

import type { AppDataTableColumn, DataTableEvents, ResolvedTableProps } from './tableTypes';

interface AppDataTablePageMotion {
  key: number;
  direction?: 'forward' | 'backward';
}

export function useTableRows<Row extends object>(
  props: ResolvedTableProps<Row>,
  query: Ref<string>,
  emit: EmitFn<DataTableEvents<Row>>,
  scrollToTop: () => void,
) {
  const { locale } = useI18n();
  const pageSize = ref(defaultCollectionPageSize);
  const offset = ref(0);
  const motion = ref<AppDataTablePageMotion>({ key: 0 });
  let renderedOffset = props.pagination?.offset ?? 0;
  const terms = computed(() =>
    props.localSearch ? tableSearchTerms(query.value, locale.value) : [],
  );
  const hasSearch = computed(() => terms.value.length > 0 || props.searchActive);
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
  const pageRows = computed(() =>
    props.localPagination
      ? sortedRows.value.slice(offset.value, offset.value + pageSize.value)
      : sortedRows.value,
  );
  const rowGroups = computed(() => {
    const groupOf = props.rowGroup;
    if (!groupOf) return [{ key: '', label: '', rows: pageRows.value, start: 0 }];
    const groups = new Map<string, { key: string; label: string; rows: Row[] }>();
    for (const row of pageRows.value) {
      const group = groupOf(row);
      const existing = groups.get(group.key);
      if (existing) existing.rows.push(row);
      else groups.set(group.key, { ...group, rows: [row] });
    }
    let start = 0;
    return Array.from(groups.values(), (group) => {
      const result = { ...group, start };
      start += group.rows.length;
      return result;
    });
  });
  const visibleRows = computed(() =>
    props.rowGroup ? rowGroups.value.flatMap((group) => group.rows) : pageRows.value,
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
  function turnPage(next: number): void {
    if (!props.localPagination) {
      emit('update:offset', next);
      return;
    }
    if (props.loading || offset.value === next) return;
    updatePage(offset.value, next);
    offset.value = next;
    if (props.localPage && !hasSearch.value) emit('update:offset', next);
  }

  function selectPageSize(next: number): void {
    if (!props.localPagination) {
      emit('update:pageSize', next);
      return;
    }
    if (props.loading || pageSize.value === next) return;
    pageSize.value = next;
    resetPagination();
    if (props.localPage) emit('update:pageSize', next);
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
    [() => props.localPage, () => props.localPagination, () => props.loading],
    ([page, localPagination, loading]) => {
      if (!page || !localPagination || loading) return;
      pageSize.value = page.size;
      const lastOffset =
        Math.floor(Math.max(0, sortedRows.value.length - 1) / pageSize.value) * pageSize.value;
      offset.value = hasSearch.value ? 0 : Math.min(page.offset, lastOffset);
    },
    { immediate: true },
  );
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
    if (
      raw === null ||
      raw === undefined ||
      raw === '' ||
      (typeof raw === 'object' && !(raw instanceof Date))
    ) {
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

  return {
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
  };
}
