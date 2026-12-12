<script setup lang="ts">
import { computed, ref, useId, watch, type ComponentPublicInstance } from 'vue';
import { useI18n } from 'vue-i18n';
import AppScrollRail from './AppScrollRail.vue';

const props = withDefaults(
  defineProps<{
    rail?: boolean;
    panel?: boolean;
    compact?: boolean;
    railInGutter?: boolean;
    label?: string;
    viewportId?: string;
  }>(),
  { rail: true, panel: false, compact: false, railInGutter: false },
);
const { t } = useI18n();
const id = useId();
const viewportId = computed(
  () => props.viewportId ?? (props.rail ? `scroll-panel-${id}` : undefined),
);
const viewport = ref<HTMLElement | null>(null);
const content = ref<HTMLElement | null>(null);
defineExpose({ viewport });
const setViewport = (element: Element | ComponentPublicInstance | null) => {
  viewport.value = element instanceof HTMLElement ? element : null;
};
const bindings = computed(() => ({
  ref: setViewport,
  id: viewportId.value,
  class: 'app-scroll-area__viewport',
  'data-app-scroll-panel': props.panel ? '' : undefined,
}));

watch(
  [viewport, () => props.rail],
  ([element, rail], _, cleanup) => {
    content.value = null;
    if (!element || !rail) return;
    const sync = () => {
      content.value =
        element.firstElementChild instanceof HTMLElement ? element.firstElementChild : null;
    };
    const observer = new MutationObserver(sync);
    observer.observe(element, { childList: true });
    sync();
    cleanup(() => observer.disconnect());
  },
  { flush: 'post' },
);
</script>

<template>
  <div
    class="app-scroll-area"
    :class="{
      'app-scroll-area--separate app-scroll-fade': rail,
      'app-scroll-area--compact': compact,
      'app-scroll-area--gutter': rail && railInGutter,
    }"
  >
    <slot :viewport="bindings" />
    <AppScrollRail
      v-if="rail && viewportId"
      :class="{ 'app-scroll-area__gutter-rail': railInGutter }"
      :viewport="viewport"
      :content="content"
      :controls="viewportId"
      :label="label || t('common.scrollArea')"
    />
  </div>
</template>

<style scoped>
.app-scroll-area {
  display: contents;
}

.app-scroll-area--separate {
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

.app-scroll-area--separate.app-scroll-area--gutter {
  position: relative;
  grid-template-columns: minmax(0, 1fr);
  column-gap: 0;
}

.app-scroll-area--gutter > .app-scroll-area__gutter-rail {
  position: absolute;
  inset-block: 0;
  inset-inline-start: 100%;
  inline-size: var(--space-12);
}

.app-scroll-area--separate > :slotted(.app-scroll-area__viewport) {
  min-block-size: 0;
  min-inline-size: 0;
  overflow: hidden auto;
  overscroll-behavior-y: contain;
  scrollbar-width: none;
}
</style>
