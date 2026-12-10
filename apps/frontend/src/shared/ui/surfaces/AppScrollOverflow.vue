<script setup lang="ts">
import { watch } from 'vue';

const props = defineProps<{
  viewport: HTMLElement | null;
  content: HTMLElement | null;
}>();
const overflowing = defineModel<boolean>({ default: false });
const emit = defineEmits<{ measure: [viewportHeight: number, scrollHeight: number] }>();

watch(
  () => [props.viewport, props.content] as const,
  ([viewport, content], _, cleanup) => {
    if (!viewport || !content) return;
    let frame = 0;
    const measure = () => {
      frame = 0;
      const { paddingBlockStart, paddingBlockEnd } = getComputedStyle(viewport);
      // The block paddings are equal unless the shell has added clearance
      // for a floating control. That clearance cannot create its own overflow.
      const reserve = Math.max(0, parseFloat(paddingBlockEnd) - parseFloat(paddingBlockStart));
      overflowing.value = viewport.scrollHeight - reserve > viewport.clientHeight + 1;
      emit('measure', viewport.clientHeight, viewport.scrollHeight);
    };
    const schedule = () => {
      if (!frame) frame = requestAnimationFrame(measure);
    };
    const resize = new ResizeObserver(schedule);
    resize.observe(viewport);
    resize.observe(content);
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
