<script setup lang="ts">
import { ref, useId, watch } from 'vue';
import AppScrollArea from '@/shared/ui/surfaces/AppScrollArea.vue';

const props = defineProps<{ label: string; values: readonly string[] }>();
const value = defineModel<string>({ required: true });
const uid = useId();
const wheel = ref<HTMLElement | null>(null);
function rowHeight() {
  return (
    wheel.value?.querySelector<HTMLElement>('[role="option"]')?.getBoundingClientRect().height || 0
  );
}

function center() {
  const element = wheel.value;
  const row = rowHeight();
  const index = props.values.indexOf(value.value);
  if (element && row && index >= 0 && Math.abs(element.scrollTop - row * index) > 1) {
    element.scrollTop = row * index;
  }
}

function choose(index: number) {
  const option = props.values[Math.max(0, Math.min(index, props.values.length - 1))];
  if (option === undefined) return;
  const element = wheel.value;
  const row = rowHeight();
  if (element && row) element.scrollTop = row * props.values.indexOf(option);
  value.value = option;
}

function onScroll() {
  const element = wheel.value;
  const row = rowHeight();
  if (!element || !row) return;
  const index = Math.max(0, Math.min(Math.round(element.scrollTop / row), props.values.length - 1));
  const option = props.values[index];
  if (option !== undefined && option !== value.value) value.value = option;
}

function onWheel(event: WheelEvent) {
  // Mouse wheel deltas are not row counts. Keep native scrolling for touch,
  // but turn each vertical wheel tick into exactly one step.
  if (
    event.ctrlKey ||
    event.metaKey ||
    !event.deltaY ||
    Math.abs(event.deltaX) >= Math.abs(event.deltaY)
  ) {
    return;
  }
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

watch(() => props.values, center, { flush: 'post' });
watch(
  value,
  (next) => {
    const row = rowHeight();
    // Scroll-originated changes already point at the nearest row. Let native
    // snapping finish the gesture without writing scrollTop while it is in flight.
    if (wheel.value && row && props.values[Math.round(wheel.value.scrollTop / row)] === next)
      return;
    center();
  },
  { flush: 'post' },
);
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
</script>

<template>
  <div class="app-time-wheel">
    <div
      class="app-time-wheel__label"
      aria-hidden="true"
    >
      {{ label }}
    </div>
    <div class="app-time-wheel__viewport">
      <span
        class="app-time-wheel__selection"
        aria-hidden="true"
      />
      <AppScrollArea
        v-model:element="wheel"
        v-slot="{ viewport }"
        :rail="false"
        hide-scrollbar
      >
        <div
          v-bind="viewport"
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
      </AppScrollArea>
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

.app-time-wheel__viewport {
  position: relative;
  border: var(--control-stroke) solid var(--border-strong);
  border-radius: var(--radius-control-m);
  background: var(--surface);
}
.app-time-wheel__selection {
  position: absolute;
  inset: var(--app-time-wheel-row) 0;
  background: var(--accent-soft);
  border-block: var(--control-stroke) solid var(--selected-accent);
  pointer-events: none;
}

.app-time-wheel__list {
  position: relative;
  height: calc(3 * var(--app-time-wheel-row));
  padding-block: var(--app-time-wheel-row);
  scroll-snap-type: y mandatory;
  scroll-behavior: auto;
  touch-action: pan-y;
  border-radius: inherit;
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
  font-size: var(--type-body-medium-size);
  line-height: var(--type-body-medium-line);
  font-weight: var(--type-body-medium-emphasis-weight);
  color: var(--text-2);
  cursor: pointer;
}

.app-time-wheel__option[aria-selected='true'] {
  color: var(--accent-text);
}
</style>
