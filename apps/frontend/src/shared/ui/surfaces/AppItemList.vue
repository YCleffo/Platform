<script setup lang="ts">
defineProps<{ ordered?: boolean; flush?: boolean }>();
</script>

<template>
  <component
    :is="ordered ? 'ol' : 'ul'"
    class="app-item-list"
    :class="{ 'app-item-list--flush': flush }"
  >
    <slot />
  </component>
</template>

<style>
.app-item-list {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  container-type: inline-size;
  gap: var(--space-10);
  padding: 0;
  margin: var(--space-12) 0;
  list-style: none;
}
.app-item-list__row {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-10);
  align-items: center;
  justify-content: space-between;
  padding: var(--space-12);
  border: var(--control-stroke) solid var(--border);
  border-radius: var(--radius-card-m);
  color: var(--text-1);
  background: var(--surface-2);
  text-decoration: none;
  overflow-wrap: anywhere;
}
.app-item-list__row > :first-child {
  min-width: 0;
  flex: 1 1 min(100%, 16em);
}
.app-item-list__main {
  display: block;
  flex: 1;
  min-width: 0;
  color: inherit;
  text-decoration: none;
}
.app-item-list__main strong {
  display: block;
  overflow-wrap: anywhere;
}
.app-item-list--flush {
  gap: 0;
  margin: 0;
}
.app-item-list--flush > .app-item-list__row {
  padding: var(--space-12) 0;
  border: 0;
  border-top: var(--control-stroke) solid var(--border);
  border-radius: 0;
  background: transparent;
}
.app-item-list--flush > .app-item-list__row:first-child {
  border-top: 0;
  padding-top: 0;
}
.app-item-list--flush > .app-item-list__row:last-child {
  padding-bottom: 0;
}
.app-item-list--flush > .app-item-list__row > .app-item-list__main {
  flex-basis: min(100%, 9ch);
}
@container (max-width: 30rem) {
  .app-item-list__row .app-inline-actions {
    width: 100%;
  }
}
</style>
