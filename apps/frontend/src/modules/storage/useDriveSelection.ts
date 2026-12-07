import { computed, ref, type ComputedRef } from 'vue';
import type { MediaAsset } from '@/shared/api/mediaApi';

export function useDriveSelection(getVisibleAssets: () => MediaAsset[]) {
  const selectedIds = ref<string[]>([]);

  const allVisibleSelected: ComputedRef<boolean> = computed(() => {
    const visible = getVisibleAssets();
    return visible.length > 0 && visible.every((asset) => selectedIds.value.includes(asset.id));
  });

  function toggle(id: string, selected?: boolean): void {
    const shouldSelect = selected ?? !selectedIds.value.includes(id);
    selectedIds.value = shouldSelect
      ? Array.from(new Set([...selectedIds.value, id]))
      : selectedIds.value.filter((value) => value !== id);
  }

  function toggleAll(selected?: boolean): void {
    const shouldSelect = selected ?? !allVisibleSelected.value;
    if (!shouldSelect) {
      const visibleSet = new Set(getVisibleAssets().map((asset) => asset.id));
      selectedIds.value = selectedIds.value.filter((id) => !visibleSet.has(id));
    } else {
      const next = new Set(selectedIds.value);
      for (const asset of getVisibleAssets()) next.add(asset.id);
      selectedIds.value = Array.from(next);
    }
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
    allVisibleSelected,
    toggle,
    toggleAll,
    clear,
    retain,
    remove,
  };
}
