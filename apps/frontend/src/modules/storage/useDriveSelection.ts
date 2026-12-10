import { ref } from 'vue';

export function useDriveSelection() {
  const selectedIds = ref<string[]>([]);

  function toggle(id: string, selected?: boolean): void {
    const shouldSelect = selected ?? !selectedIds.value.includes(id);
    selectedIds.value = shouldSelect
      ? Array.from(new Set([...selectedIds.value, id]))
      : selectedIds.value.filter((value) => value !== id);
  }

  function clear(): void {
    selectedIds.value = [];
  }

  function retain(validIds: ReadonlySet<string>): void {
    selectedIds.value = selectedIds.value.filter((id) => validIds.has(id));
  }

  function remove(ids: ReadonlySet<string>): void {
    selectedIds.value = selectedIds.value.filter((id) => !ids.has(id));
  }

  return {
    selectedIds,
    toggle,
    clear,
    retain,
    remove,
  };
}
