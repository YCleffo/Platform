<script setup lang="ts">
import { onBeforeUnmount, ref, useId, watch } from 'vue';

const props = defineProps<{ label: string; values: readonly string[] }>();
const value = defineModel<string>({ required: true });
const uid = useId();
const wheel = ref<HTMLElement>();
let timer: ReturnType<typeof setTimeout> | undefined;

function rowHeight() {
  return wheel.value?.querySelector<HTMLElement>('[role="option"]')?.offsetHeight || 0;
}

function center() {
  clearTimeout(timer);
  const row = rowHeight();
  const index = props.values.indexOf(value.value);
  if (wheel.value && row && index >= 0 && Math.abs(wheel.value.scrollTop - row * index) > 1) {
    wheel.value.scrollTop = row * index;
  }
}

function choose(index: number) {
  const option = props.values[Math.max(0, Math.min(index, props.values.length - 1))];
  if (option === undefined) return;
  value.value = option;
  center();
}

function onScroll() {
  clearTimeout(timer);
  timer = setTimeout(() => {
    const row = rowHeight();
    if (wheel.value && row) choose(Math.round(wheel.value.scrollTop / row));
  }, 120);
}

function onWheel(event: WheelEvent) {
  if (event.ctrlKey || Math.abs(event.deltaY) <= Math.abs(event.deltaX)) return;
  event.preventDefault();
  choose(props.values.indexOf(value.value) + Math.sign(event.deltaY));
}

function onKeydown(event: KeyboardEvent) {
  const index = props.values.indexOf(value.value);
  const indexes: Record<string, number> = {
    ArrowUp: index - 1,
    ArrowDown: index + 1,
    PageUp: index - 5,
    PageDown: index + 5,
    Home: 0,
    End: props.values.length - 1,
  };
  const next = indexes[event.key];
  if (next === undefined) return;
  event.preventDefault();
  choose(next);
}

watch([value, () => props.values], center, { flush: 'post' });
watch(
  wheel,
  (element, _old, cleanup) => {
    if (!element) return;
    center();
    if (typeof ResizeObserver === 'undefined') return;
    const observer = new ResizeObserver(center);
    observer.observe(element);
    cleanup(() => observer.disconnect());
  },
  { flush: 'post' },
);
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
  <div class="app-time-wheel">
    <div
      class="app-time-wheel__label"
      aria-hidden="true"
    >
      {{ label }}
    </div>
    <div
      ref="wheel"
      class="app-time-wheel__list"
      role="listbox"
      :aria-label="label"
      :aria-activedescendant="`${uid}-${value}`"
      tabindex="0"
      @scroll.passive="onScroll"
      @wheel="onWheel"
      @keydown="onKeydown"
    >
      <div
        v-for="(option, index) in values"
        :id="`${uid}-${option}`"
        :key="option"
        role="option"
        :aria-selected="option === value"
        class="app-time-wheel__option"
        @click="choose(index)"
      >
        {{ option }}
      </div>
    </div>
  </div>
</template>

<style scoped>
.app-time-wheel {
  --app-time-wheel-row: var(--action-touch-min);
  display: grid;
  gap: var(--space-4);
  min-width: 0;
  text-align: center;
}

.app-time-wheel__label {
  color: var(--text-2);
}

.app-time-wheel__list {
  height: calc(3 * var(--app-time-wheel-row));
  padding-block: var(--app-time-wheel-row);
  overflow-y: auto;
  overscroll-behavior-block: contain;
  scrollbar-width: none;
  scroll-snap-type: y mandatory;
  touch-action: pan-y;
  border: 1px solid var(--border);
  border-radius: var(--radius-control-m);
  background: var(--surface);
}

.app-time-wheel__list:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}

.app-time-wheel__option {
  display: grid;
  place-items: center;
  height: var(--app-time-wheel-row);
  scroll-snap-align: center;
  font-variant-numeric: tabular-nums;
  font-size: var(--type-body-large-size);
  line-height: var(--type-body-large-line);
  font-weight: var(--type-body-large-weight);
  color: var(--text-2);
  cursor: pointer;
  transition: var(--theme-transition);
}

.app-time-wheel__option[aria-selected='true'] {
  background: var(--accent-soft);
  color: var(--accent-text);
  font-weight: var(--type-body-large-emphasis-weight);
}
</style>
