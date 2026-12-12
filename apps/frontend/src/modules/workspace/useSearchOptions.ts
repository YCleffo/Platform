import { computed, ref, watch } from 'vue';

export function useSearchOptions<Item>(
  items: () => readonly Item[],
  optionId: (index: number) => string,
  activate: (item: Item) => void,
  isEnabled: (item: Item) => boolean = () => true,
) {
  const selected = ref<number>();
  const enabledOptions = computed(() =>
    items().flatMap((item, index) => (isEnabled(item) ? [{ item, index }] : [])),
  );
  const active = computed(
    () =>
      enabledOptions.value.find((option) => option.index === selected.value) ??
      enabledOptions.value[0],
  );
  const activeIndex = computed(() => active.value?.index ?? -1);
  const activeId = computed(() => (active.value ? optionId(active.value.index) : undefined));

  watch(items, () => {
    selected.value = undefined;
  });

  function highlight(index: number): void {
    if (enabledOptions.value.some((option) => option.index === index)) selected.value = index;
  }

  function onKeydown(event: KeyboardEvent): void {
    if (
      event.defaultPrevented ||
      event.isComposing ||
      event.altKey ||
      event.ctrlKey ||
      event.metaKey ||
      event.shiftKey
    )
      return;

    const current = active.value;
    if (!current) return;
    if (event.key === 'Enter') {
      event.preventDefault();
      activate(current.item);
    } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
      const options = enabledOptions.value;
      const step = event.key === 'ArrowDown' ? 1 : -1;
      const position = options.indexOf(current);
      const next = options[(position + step + options.length) % options.length];
      if (!next) return;
      event.preventDefault();
      selected.value = next.index;
      document.getElementById(optionId(next.index))?.scrollIntoView({ block: 'nearest' });
    }
  }

  return { activeIndex, activeId, highlight, onKeydown };
}
