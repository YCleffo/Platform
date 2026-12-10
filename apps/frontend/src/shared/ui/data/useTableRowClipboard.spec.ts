import { ref } from 'vue';
import { describe, expect, it } from 'vitest';
import { useTableRowClipboard } from './useTableRowClipboard';

function createRows() {
  const rows = ref([
    { id: 1, name: 'First' },
    { id: 2, name: 'Second' },
  ]);
  let id = 2;
  const clipboard = useTableRowClipboard({
    rows,
    key: (row) => row.id,
    snapshot: (row) => ({ ...row }),
    clone: (row) => ({ ...row, id: ++id }),
  });
  return { rows, clipboard };
}

describe('table row clipboard', () => {
  it('keeps the copied snapshot and gives every paste or duplicate a new identity', () => {
    const { rows, clipboard } = createRows();
    clipboard.copy(rows.value[0]!);
    rows.value[0]!.name = 'Renamed';
    clipboard.paste(rows.value[1]!);
    clipboard.duplicate(rows.value[1]!);
    expect(rows.value.map(({ id, name }) => [id, name])).toEqual([
      [1, 'Renamed'],
      [2, 'Second'],
      [4, 'Second'],
      [3, 'First'],
    ]);
  });
  it('does not remove the source on cut and moves it once at paste time', () => {
    const { rows, clipboard } = createRows();
    clipboard.cut(rows.value[0]!);
    expect(rows.value.map(({ id }) => id)).toEqual([1, 2]);
    expect(clipboard.paste(rows.value[0]!)).toBe(false);
    expect(clipboard.paste(rows.value[1]!)).toBe(true);
    expect(rows.value.map(({ id }) => id)).toEqual([2, 1]);
    expect(clipboard.paste(rows.value[0]!)).toBe(false);
  });
  it('does not paste a cut row that was removed in the meantime', () => {
    const { rows, clipboard } = createRows();
    clipboard.cut(rows.value[0]!);
    rows.value.shift();
    expect(clipboard.paste(rows.value[0]!)).toBe(false);
    expect(rows.value.map(({ id }) => id)).toEqual([2]);
  });
});
