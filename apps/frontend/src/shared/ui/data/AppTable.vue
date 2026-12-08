<script setup lang="ts">
withDefaults(
  defineProps<{
    label?: string;
    stickyHeader?: boolean;
    compact?: boolean;
    fixed?: boolean;
    framed?: boolean;
    minWidth?: string;
  }>(),
  {
    label: undefined,
    stickyHeader: false,
    compact: false,
    fixed: false,
    framed: false,
    minWidth: undefined,
  },
);
</script>

<template>
  <div
    class="app-table-scroll"
    :class="{ 'app-table-scroll--framed': framed }"
    :role="label ? 'region' : undefined"
    :aria-label="label"
    :tabindex="label ? 0 : undefined"
  >
    <table
      class="app-table"
      :style="minWidth ? { minWidth } : undefined"
      :class="{
        'app-table--sticky': stickyHeader,
        'app-table--compact': compact,
        'app-table--fixed': fixed,
      }"
    >
      <slot />
    </table>
  </div>
</template>

<style scoped>
.app-table-scroll {
  width: 100%;
  max-width: 100%;
  min-width: 0;
  overflow-x: auto;
  overscroll-behavior-inline: contain;
}

.app-table-scroll--framed {
  border: 1px solid var(--border);
  border-radius: var(--radius-card-m);
  background: var(--surface);
}

.app-table-scroll:focus-visible {
  outline: 2px solid var(--focus-border);
  outline-offset: 2px;
}

.app-table {
  width: 100%;
  border-collapse: collapse;
  text-align: left;
  color: var(--text-1);
  font-family: var(--type-table-text-family), var(--font-sans);
  font-size: var(--type-table-text-size);
  line-height: var(--type-table-text-line);
  font-weight: var(--type-table-text-weight);
  letter-spacing: var(--type-table-text-tracking);
}

.app-table--fixed {
  table-layout: fixed;
}

.app-table th {
  padding: var(--space-10) var(--space-12);
  border-bottom: 1px solid var(--border);
  background: var(--surface-2);
  color: var(--text-2);
  font-family: var(--type-table-header-family), var(--font-sans);
  font-size: var(--type-table-header-size);
  line-height: var(--type-table-header-line);
  font-weight: var(--type-table-header-weight);
  letter-spacing: var(--type-table-header-tracking);
  text-align: left;
  white-space: nowrap;
  transition: var(--theme-transition);
}

.app-table td {
  padding: var(--space-10) var(--space-12);
  border-bottom: 1px solid var(--border);
  vertical-align: middle;
  overflow-wrap: anywhere;
  transition: var(--theme-transition);
}

.app-table tbody tr:last-child td {
  border-bottom: 0;
}

.app-table tbody tr:hover {
  background: var(--surface-hover);
}

.app-table--compact th,
.app-table--compact td {
  padding: var(--space-6) var(--space-10);
}

.app-table--sticky thead th {
  position: sticky;
  top: 0;
  z-index: 1;
}

.app-table :slotted(th) {
  padding: var(--space-10) var(--space-12);
  border-bottom: 1px solid var(--border);
  background: var(--surface-2);
  color: var(--text-2);
  font-family: var(--type-table-header-family), var(--font-sans);
  font-size: var(--type-table-header-size);
  line-height: var(--type-table-header-line);
  font-weight: var(--type-table-header-weight);
  letter-spacing: var(--type-table-header-tracking);
  text-align: left;
  white-space: nowrap;
  transition: var(--theme-transition);
}

.app-table :slotted(td) {
  padding: var(--space-10) var(--space-12);
  border-bottom: 1px solid var(--border);
  vertical-align: middle;
  overflow-wrap: anywhere;
  transition: var(--theme-transition);
}

.app-table--compact :slotted(th),
.app-table--compact :slotted(td) {
  padding: var(--space-6) var(--space-10);
}

.app-table--sticky :slotted(th) {
  position: sticky;
  top: 0;
  z-index: 1;
}
</style>
