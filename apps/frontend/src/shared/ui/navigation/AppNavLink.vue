<script setup lang="ts">
import { useLink, type RouteLocationRaw } from 'vue-router';

const props = defineProps<{ to: RouteLocationRaw; current: boolean }>();
const emit = defineEmits<{ activate: [] }>();
const { href, navigate } = useLink(props);

function onClick(event: MouseEvent): void {
  if (event.defaultPrevented) return;
  void navigate(event);
  // Vue Router prevents the default only when this click navigates in place.
  if (event.defaultPrevented) emit('activate');
}
</script>

<template>
  <a
    :href="href"
    :aria-current="current ? 'page' : undefined"
    @click="onClick"
  >
    <slot />
  </a>
</template>
