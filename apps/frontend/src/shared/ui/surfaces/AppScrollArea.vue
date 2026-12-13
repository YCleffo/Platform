<script setup lang="ts">
import { computed, ref, useId, type ComponentPublicInstance } from 'vue';
import AppScrollOverflow from './AppScrollOverflow.vue';
import AppScrollRail from './AppScrollRail.vue';

const props = withDefaults(
  defineProps<{
    rail?: boolean;
    panel?: boolean;
    compact?: boolean;
    overlay?: boolean;
    horizontal?: boolean;
    hideScrollbar?: boolean;
    railInGutter?: boolean;
    label?: string;
    viewportId?: string;
  }>(),
  { rail: true, panel: false, compact: false, overlay: false, railInGutter: false },
);
const id = useId();
// Hiding native scrollbars affects both axes. Gutter layouts provide both
// rails on the same viewport. Overlay layouts retain the native pair.
const separateRail = computed(() => props.rail && (!props.horizontal || props.railInGutter));
const viewportId = computed(
  () => props.viewportId ?? (props.rail ? `scroll-panel-${id}` : undefined),
);
const viewport = defineModel<HTMLElement | null>('element', { default: null });
const height = ref(0);
const totalHeight = ref(0);
const width = ref(0);
const totalWidth = ref(0);
function measure(visible: number, total: number): void {
  height.value = visible;
  totalHeight.value = total;
  width.value = viewport.value?.clientWidth ?? 0;
  totalWidth.value = viewport.value?.scrollWidth ?? 0;
}
defineExpose({ viewport });
const setViewport = (element: Element | ComponentPublicInstance | null) => {
  const root = element && '$el' in element ? element.$el : element;
  viewport.value = root instanceof HTMLElement ? root : null;
};
const bindings = computed(() => ({
  ref: setViewport,
  id: viewportId.value,
  class: 'app-scroll-area__viewport',
  'data-app-scroll-panel': props.panel ? '' : undefined,
}));
</script>

<template>
  <div
    class="app-scroll-area"
    :class="{
      'app-scroll-fade': rail,
      'app-scroll-area--separate': separateRail,
      'app-scroll-area--both': rail && horizontal,
      'app-scroll-area--compact': compact,
      'app-scroll-area--gutter': rail && railInGutter,
      'app-scroll-area--overlay': rail && overlay,
      'app-scroll-area--horizontal': horizontal,
      'app-scroll-area--hidden': hideScrollbar,
    }"
  >
    <slot :viewport="bindings" />
    <template v-if="separateRail && viewportId">
      <AppScrollOverflow
        :viewport="viewport"
        :content="viewport"
        @measure="measure"
      />
      <AppScrollRail
        :class="{ 'app-scroll-area__gutter-rail': railInGutter }"
        :viewport="viewport"
        :size="height"
        :total="totalHeight"
        :controls="viewportId"
        :label="label || $t('common.scrollArea')"
      />
      <AppScrollRail
        v-if="horizontal && totalWidth > width + 1"
        horizontal
        class="app-scroll-area__bottom-rail"
        :viewport="viewport"
        :size="width"
        :total="totalWidth"
        :controls="viewportId"
        :label="label || $t('common.scrollArea')"
      />
    </template>
  </div>
</template>

<style scoped>
.app-scroll-area {
  display: contents;
}

.app-scroll-area--separate,
.app-scroll-area--both {
  display: grid;
  grid-template-columns: minmax(0, 1fr) var(--space-16);
  grid-template-rows: minmax(0, 1fr);
  column-gap: var(--space-8);
  min-block-size: 0;
  min-inline-size: 0;
}

.app-scroll-area--separate.app-scroll-area--compact {
  grid-template-columns: minmax(0, 1fr) var(--space-12);
  column-gap: var(--space-4);
}

:where(.app-scroll-area--gutter, .app-scroll-area--overlay) {
  position: relative;
}
.app-scroll-area--separate:is(.app-scroll-area--gutter, .app-scroll-area--overlay),
.app-scroll-area--both {
  grid-template-columns: minmax(0, 1fr);
  column-gap: 0;
}

.app-scroll-area--overlay > [role='scrollbar'] {
  position: absolute;
  inset-block: 0;
  inset-inline-end: 0;
  inline-size: var(--space-10);
}

.app-scroll-area--gutter > .app-scroll-area__gutter-rail {
  position: absolute;
  grid-row: 1;
  inset-block: 0;
  inset-inline-start: 100%;
  inline-size: var(--space-12);
}

.app-scroll-area__bottom-rail {
  grid-row: 2;
  block-size: var(--space-12);
}

.app-scroll-area--separate > :slotted(.app-scroll-area__viewport) {
  min-block-size: 0;
  min-inline-size: 0;
  overflow: hidden auto;
  overscroll-behavior-y: contain;
  scrollbar-width: none;
}

.app-scroll-area--hidden > :slotted(.app-scroll-area__viewport) {
  scrollbar-width: none;
  overflow-y: auto;
  overscroll-behavior-block: contain;
}

.app-scroll-area--horizontal > :slotted(.app-scroll-area__viewport) {
  overflow-x: auto;
  overscroll-behavior-inline: contain;
}
.app-scroll-area--both > :slotted(.app-scroll-area__viewport) {
  min-block-size: 0;
  min-inline-size: 0;
  overflow-y: auto;
  overscroll-behavior-block: contain;
}
.app-scroll-area--horizontal:not(.app-scroll-area--both) > :slotted(.app-scroll-area__viewport) {
  overflow-y: hidden;
}
</style>
