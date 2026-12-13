<script setup lang="ts">
defineProps<{ target: string }>();
</script>

<template>
  <a
    class="app-skip-link"
    :href="`#${target}`"
  >
    {{ $t('nav.skipToContent') }}
  </a>
</template>

<style scoped>
.app-skip-link {
  position: fixed;
  top: calc(var(--space-8) + env(safe-area-inset-top));
  inset-inline-start: max(var(--space-8), env(safe-area-inset-left));
  z-index: var(--z-menu);
  padding: var(--space-8) var(--space-12);
  border-radius: var(--radius-control-m);
  background: var(--accent);
  color: var(--on-accent);
  font-size: var(--type-body-medium-emphasis-size);
  font-weight: var(--type-body-medium-emphasis-weight);
  line-height: var(--type-body-medium-emphasis-line);
  text-decoration: none;
  transform: translateY(-200%);
  transition:
    var(--theme-transition),
    transform var(--motion-fast-duration) var(--motion-ease);
}

.app-skip-link:focus {
  transform: translateY(0);
  outline: var(--focus-outline);
  outline-offset: var(--space-2);
}

.app-skip-link:hover {
  color: var(--on-accent);
  background: var(--accent-hover);
}
</style>
