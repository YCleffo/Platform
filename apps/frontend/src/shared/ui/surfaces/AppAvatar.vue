<script setup lang="ts">
import { User } from '@/shared/ui/icons';

withDefaults(
  defineProps<{ src?: string | null; large?: boolean; initials?: string; label?: string }>(),
  {
    src: null,
    large: false,
  },
);
</script>

<template>
  <span
    class="app-avatar"
    :class="{ 'app-avatar--large': large }"
    :aria-hidden="label ? undefined : true"
  >
    <img
      v-if="src"
      :src="src"
      :alt="label ?? ''"
    />
    <span v-else-if="initials">{{ initials }}</span>
    <User
      v-else
      :size="large ? 32 : 20"
    />
  </span>
</template>

<style scoped>
.app-avatar {
  display: inline-grid;
  place-items: center;
  flex: none;
  inline-size: var(--space-32);
  aspect-ratio: 1;
  border-radius: var(--radius-circle);
  overflow: hidden;
  color: var(--accent-text);
  background: var(--surface-2);
  transition: var(--theme-transition);
}

.app-avatar--large {
  inline-size: var(--space-64);
}

.app-avatar img {
  inline-size: 100%;
  block-size: 100%;
  object-fit: cover;
}
</style>
