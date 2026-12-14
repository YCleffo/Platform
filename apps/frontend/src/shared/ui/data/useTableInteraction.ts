import { computed, ref, watch, type EmitFn, type Ref } from 'vue';
import type { ContextMenuItem, MenuItem } from '@/shared/ui/menus/types';
import type { DataTableEvents, ResolvedTableProps } from './tableTypes';
import {
  BROWSER_SHORTCUTS,
  isEditingShortcutTarget,
  matchesShortcut,
  shortcutFromEvent,
} from '@/shared/navigation/shortcuts';
import { tableCommandShortcuts } from './tableCommands';

export function useTableInteraction<Row extends object>(
  props: ResolvedTableProps<Row>,
  visibleRows: Readonly<Ref<readonly Row[]>>,
  emit: EmitFn<DataTableEvents<Row>>,
  pageKey: () => number,
  viewport: () => HTMLElement | null | undefined,
  focusSelection: () => void,
) {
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
  // One transition owns the whole column, including the mobile row actions.
  // Remove the controls from keyboard navigation immediately, but keep them
  // painted until the column finishes closing. No animation means no delay.
  const selectionMounted = ref(props.selectable);
  watch(
    () => props.selectable,
    (selectable, _, onCleanup) => {
      const collapse =
        !selectable &&
        props.animatedSelection &&
        viewport()
          ?.closest('.app-data-table')
          ?.getAnimations?.()
          .find(
            (animation) =>
              'transitionProperty' in animation &&
              animation.transitionProperty === '--app-table-selection-reveal',
          );
      if (!collapse) {
        selectionMounted.value = selectable;
        return;
      }
      let cancelled = false;
      onCleanup(() => {
        cancelled = true;
      });
      const finish = () => {
        if (!cancelled) selectionMounted.value = false;
      };
      void collapse.finished.then(finish, finish);
    },
    { flush: 'post' },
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

  function toggleAll(): void {
    const next = new Map(selectionByKey.value);
    const select = !allSelected.value;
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
    const checkbox =
      event.target instanceof HTMLInputElement &&
      event.target.type === 'checkbox' &&
      event.target.hasAttribute('data-table-selection');
    const withinRows = checkbox || !isEditingShortcutTarget(event.target);
    if (
      withinRows &&
      !event.defaultPrevented &&
      !event.isComposing &&
      !props.loading &&
      !props.pagination?.loading &&
      !props.error &&
      !props.toolbarSelection?.disabled &&
      hasSelectableRows.value &&
      (props.selectable || props.toolbarSelection)
    ) {
      const shortcut = shortcutFromEvent(event);
      if (
        shortcut?.code === BROWSER_SHORTCUTS.selectAll.code &&
        (shortcut.ctrl || shortcut.meta) &&
        !shortcut.alt &&
        !shortcut.shift
      ) {
        event.preventDefault();
        event.stopPropagation();
        if (event.repeat) return;
        if (!props.selectable) emit('update:selection', true);
        const pageKeys = new Map(
          selectableRows.value.map((row) => {
            const key = rowKeyOf(row);
            return [String(key), key];
          }),
        );
        const selectedOnPage = [...selectionByKey.value.keys()].filter((key) => pageKeys.has(key));
        const keys = [...new Set([...selectedOnPage, ...pageKeys.keys()])];
        emit(
          'update:selected',
          props.selectable && allSelected.value ? [] : keys.map((key) => pageKeys.get(key)!),
        );
        return;
      }
    }
    if (props.selectable && withinRows && !event.defaultPrevented && !event.isComposing) {
      if (event.key === 'Escape') {
        event.preventDefault();
        event.stopPropagation();
        emit('update:selected', []);
        emit('exit-selection');
        focusSelection();
        return;
      }
      if (props.animatedSelection && checkbox && event.shiftKey && event.code === 'Space') {
        const row = rowAt(event.target);
        if (row) {
          event.preventDefault();
          toggleRow(row, event);
          return;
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
  watch([() => props.selectable, pageKey], () => {
    rangeAnchor.value = undefined;
    rangeClick = undefined;
  });

  return {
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
  };
}
