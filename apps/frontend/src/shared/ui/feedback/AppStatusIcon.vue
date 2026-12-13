<script setup lang="ts">
import type { Component } from 'vue';
import { CircleAlert, CircleCheck, Inbox, LoaderCircle } from '@/shared/ui/icons';

const icons = { empty: Inbox, error: CircleAlert, success: CircleCheck, loading: LoaderCircle };
defineProps<{ state: keyof typeof icons; icon?: Component; compact?: boolean }>();
</script>

<template>
  <span
    class="app-status-icon"
    :class="[`app-status-icon--${state}`, { 'app-status-icon--compact': compact }]"
    aria-hidden="true"
  >
    <component
      :is="icon ?? icons[state]"
      :size="compact ? 'var(--icon-control)' : 'var(--icon-l)'"
    />
  </span>
</template>

<style scoped>
.app-status-icon {
  display: inline-grid;
  place-items: center;
  inline-size: var(--control-size-l);
  block-size: var(--control-size-l);
  border-radius: var(--radius-badge-module-tile);
  background: var(--surface-2);
  color: var(--text-3);
  transition: var(--theme-transition);
}
.app-status-icon--compact {
  inline-size: var(--control-size-s);
  block-size: var(--control-size-s);
}
.app-status-icon--error {
  background: var(--danger-soft);
  color: var(--danger);
}
.app-status-icon--success {
  background: var(--success-soft);
  color: var(--success);
}
.app-status-icon--loading {
  background: var(--accent-soft);
  color: var(--accent-text);
}
</style>
