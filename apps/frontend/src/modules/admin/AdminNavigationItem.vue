<script setup lang="ts">
import type { Component } from 'vue';
import { RouterLink } from 'vue-router';
import { vTooltip } from '@/shared/ui/overlays/tooltip';

defineProps<{
  name: string;
  label: string;
  icon: Component;
  active?: boolean;
  collapsed?: boolean;
  touch?: boolean;
  resizing?: boolean;
}>();

defineEmits<{ select: [] }>();
</script>

<template>
  <RouterLink
    v-tooltip.right="collapsed"
    class="admin-navigation-item"
    :class="{
      'admin-navigation-item--collapsed': collapsed,
      'admin-navigation-item--touch': touch,
      'admin-navigation-item--resizing': resizing,
    }"
    :to="{ name }"
    :aria-current="active ? 'page' : undefined"
    :aria-label="collapsed ? label : undefined"
    active-class=""
    exact-active-class=""
    @click="$emit('select')"
  >
    <component
      :is="icon"
      :size="18"
      aria-hidden="true"
    />
    <span
      class="admin-navigation-item__label"
      :aria-hidden="collapsed ? 'true' : undefined"
    >
      {{ label }}
    </span>
  </RouterLink>
</template>

<style scoped>
.admin-navigation-item {
  display: flex;
  min-width: 0;
  align-items: center;
  gap: var(--space-8);
  min-height: var(--control-h-m);
  padding: var(--space-6) var(--space-8);
  border-radius: var(--radius-control-s);
  color: var(--text-2);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  letter-spacing: var(--type-body-medium-tracking);
  line-height: var(--type-body-medium-line);
  text-decoration: none;
  transition:
    gap var(--motion-control-duration) var(--motion-ease),
    var(--theme-transition);
}

.admin-navigation-item:hover {
  background: var(--surface-hover);
  color: var(--text-1);
}

.admin-navigation-item[aria-current='page'] {
  background: var(--accent-soft);
  color: var(--accent-text);
  font-weight: var(--type-body-medium-emphasis-weight);
}

.admin-navigation-item:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}

.admin-navigation-item > svg {
  flex: none;
}

.admin-navigation-item__label {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.admin-navigation-item--collapsed {
  justify-content: center;
  gap: 0;
  padding-inline: 0;
}

.admin-navigation-item--collapsed .admin-navigation-item__label {
  max-width: 0;
}

.admin-navigation-item--touch {
  min-height: max(var(--control-h-m), var(--action-touch-min));
}

.admin-navigation-item--resizing {
  transition: none;
}
</style>
