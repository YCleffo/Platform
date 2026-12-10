import { shallowRef, type Ref } from 'vue';

/** Local row editing. The owning feature supplies IDs and applies any server mutations itself. */
export function useTableRowClipboard<Row>(options: {
  rows: Ref<Row[]>;
  key: (row: Row) => string | number;
  snapshot: (row: Row) => Row;
  clone: (row: Row) => Row;
}) {
  const buffer = shallowRef<{ kind: 'copy'; row: Row } | { kind: 'cut'; id: string | number }>();

  function source(): Row | undefined {
    const value = buffer.value;
    if (!value) return undefined;
    return value.kind === 'copy'
      ? value.row
      : options.rows.value.find((row) => options.key(row) === value.id);
  }

  function canPaste(anchor: Row): boolean {
    return !!source() && (buffer.value?.kind !== 'cut' || buffer.value.id !== options.key(anchor));
  }

  function insert(anchor: Row, row: Row, move: boolean): boolean {
    const id = options.key(row);
    const next = options.rows.value.filter((entry) => !move || options.key(entry) !== id);
    const at = next.findIndex((entry) => options.key(entry) === options.key(anchor));
    if (at < 0) return false;
    const entry = move ? row : options.clone(row);
    if (next.some((current) => options.key(current) === options.key(entry))) return false;
    next.splice(at + 1, 0, entry);
    options.rows.value = next;
    return true;
  }

  return {
    copy(row: Row): void {
      buffer.value = { kind: 'copy', row: options.snapshot(row) };
    },
    cut(row: Row): void {
      buffer.value = { kind: 'cut', id: options.key(row) };
    },
    duplicate(row: Row): boolean {
      return insert(row, options.snapshot(row), false);
    },
    canPaste,
    paste(anchor: Row): boolean {
      if (!canPaste(anchor)) return false;
      const row = source();
      const move = buffer.value?.kind === 'cut';
      if (!row || !insert(anchor, row, move)) return false;
      if (move) buffer.value = undefined;
      return true;
    },
    clear(): void {
      buffer.value = undefined;
    },
  };
}
