<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { User } from '@/shared/ui/icons';

const props = withDefaults(
  defineProps<{
    src?: string | Blob | null;
    name?: string | null;
    size?: 's' | 'm' | 'l';
    label?: string;
  }>(),
  { size: 'm', src: null },
);

const initials = computed(() =>
  props.name
    ?.trim()
    .split(/\s+/)
    .slice(0, 2)
    .map((word) => Array.from(word)[0]?.toUpperCase())
    .join(''),
);
const image = ref('');
watch(
  () => props.src,
  (source, _previous, onCleanup) => {
    image.value = '';
    if (typeof source === 'string') {
      image.value = source;
    } else if (source?.type.startsWith('image/')) {
      const url = URL.createObjectURL(source);
      image.value = url;
      onCleanup(() => URL.revokeObjectURL(url));
    }
  },
  { immediate: true, flush: 'sync' },
);
</script>

<template>
  <span
    class="app-avatar"
    :class="`app-avatar--${size}`"
    :aria-hidden="label ? undefined : true"
    :role="label ? 'img' : undefined"
    :aria-label="label"
  >
    <img
      v-if="image"
      :key="image"
      :src="image"
      alt=""
      @error="image = ''"
    />
    <span v-else-if="initials">{{ initials }}</span>
    <User
      v-else
      :size="size === 'l' ? 'var(--icon-xl)' : 'var(--icon-m)'"
    />
  </span>
</template>

<style scoped>
.app-avatar {
  display: inline-grid;
  place-items: center;
  flex: none;
  inline-size: var(--control-size-m);
  aspect-ratio: 1;
  border-radius: var(--radius-circle);
  overflow: hidden;
  color: var(--accent-text);
  background: var(--surface-2);
  font-size: var(--type-body-medium-emphasis-size);
  font-weight: var(--type-body-medium-emphasis-weight);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
  line-height: var(--type-body-medium-emphasis-line);
  transition: var(--theme-transition);
}

.app-avatar--s {
  inline-size: var(--space-32);
}

.app-avatar--l {
  inline-size: var(--space-64);
}

.app-avatar img {
  inline-size: 100%;
  block-size: 100%;
  object-fit: cover;
}
</style>
