<script setup lang="ts">
import { useLink, useRouter, type RouteLocationRaw } from 'vue-router';
import { transitionTab } from './tabTransition';

const props = defineProps<{ to: RouteLocationRaw; current: boolean; fade?: boolean }>();
const emit = defineEmits<{ activate: [] }>();
const { href, navigate, route } = useLink(props);
const router = useRouter();

function onClick(event: MouseEvent): void {
  if (event.defaultPrevented) return;
  const navigation = navigate(event);
  // Vue Router prevents the default only when this click navigates in place.
  if (!event.defaultPrevented) return;
  if (props.fade && typeof document.startViewTransition === 'function') {
    // Start after leave guards and async components. Starting at click time
    // freezes the page while the user is trying to answer a discard dialog.
    const destination = route.value.fullPath;
    const remove = router.beforeResolve((to) => {
      if (to.fullPath !== destination) return;
      remove();
      return new Promise<void>((resume) => {
        transitionTab(() => {
          resume();
          return navigation;
        });
      });
    });
    void navigation.finally(remove);
  }
  emit('activate');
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
