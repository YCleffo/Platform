<script setup lang="ts">
import { watch } from 'vue';

const props = defineProps<{
  viewport: HTMLElement | null;
  content: HTMLElement | null;
  fixedEndControl?: HTMLElement | null;
}>();
const overflowing = defineModel<boolean>({ default: false });
const emit = defineEmits<{ measure: [viewportHeight: number, scrollHeight: number] }>();

watch(
  () => [props.viewport, props.content, props.fixedEndControl] as const,
  ([viewport, content, fixedEndControl], _, cleanup) => {
    if (!viewport || !content) return;
    let frame = 0;
    const measure = () => {
      frame = 0;
      const { paddingBlockStart, paddingBlockEnd } = getComputedStyle(viewport);
      // The block paddings are equal unless the shell has added clearance
      // for a floating control. That clearance cannot create its own overflow.
      const start = parseFloat(paddingBlockStart);
      const reserve = Math.max(0, parseFloat(paddingBlockEnd) - start);
      const contentOverflows = viewport.scrollHeight - reserve > viewport.clientHeight + 1;
      const controlHeight = fixedEndControl?.offsetHeight ?? 0;
      let overlapsControl = false;
      if (fixedEndControl && controlHeight > 0) {
        const bottomInset = parseFloat(getComputedStyle(fixedEndControl).bottom) || 0;
        // Use the resting position so opening the mobile menu does not change
        // the document's scroll range while the navigation is translated away.
        const controlTop = window.innerHeight - controlHeight - bottomInset;
        const contentEnd = content.getBoundingClientRect().bottom + viewport.scrollTop;
        overlapsControl = contentEnd + start > controlTop + 1;
      }
      overflowing.value = contentOverflows || overlapsControl;
      emit('measure', viewport.clientHeight, viewport.scrollHeight);
    };
    const schedule = () => {
      if (!frame) frame = requestAnimationFrame(measure);
    };
    const resize = new ResizeObserver(schedule);
    resize.observe(viewport);
    resize.observe(content);
    if (fixedEndControl) resize.observe(fixedEndControl);
    const mutations = new MutationObserver(schedule);
    mutations.observe(content, { childList: true, subtree: true, characterData: true });
    schedule();
    cleanup(() => {
      cancelAnimationFrame(frame);
      resize.disconnect();
      mutations.disconnect();
    });
  },
  { flush: 'post', immediate: true },
);
</script>

<template>
  <!-- Observes the existing viewport without wrapping or resizing its content. -->
  <slot />
</template>
