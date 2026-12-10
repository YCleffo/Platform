<script setup lang="ts">
withDefaults(
  defineProps<{
    label?: string;
    stickyHeader?: boolean;
    stickyFirstColumn?: boolean;
    focusable?: boolean;
    compact?: boolean;
    fixed?: boolean;
    framed?: boolean;
    innerRules?: boolean;
    minWidth?: string;
    maxHeight?: string;
    mobileList?: boolean;
  }>(),
  {
    label: undefined,
    stickyHeader: false,
    stickyFirstColumn: false,
    focusable: undefined,
    compact: false,
    fixed: false,
    framed: false,
    innerRules: false,
    minWidth: undefined,
    maxHeight: undefined,
    mobileList: false,
  },
);
</script>

<template>
  <div
    class="app-table-scroll"
    :class="{
      'app-table-frame': framed,
      'app-table-scroll--mobile-list': mobileList,
    }"
    :style="maxHeight ? { maxBlockSize: maxHeight } : undefined"
    :role="label && focusable !== false ? 'region' : undefined"
    :aria-label="focusable === false ? undefined : label"
    :tabindex="(focusable ?? Boolean(label)) ? 0 : undefined"
  >
    <table
      class="app-table"
      role="table"
      :aria-label="label"
      :style="minWidth ? { '--app-table-min-width': minWidth } : undefined"
      :class="{
        'app-table--sticky': stickyHeader,
        'app-table--sticky-column': stickyFirstColumn,
        'app-table--compact': compact,
        'app-table--fixed': fixed,
        'app-table--inner-rules': innerRules,
      }"
    >
      <slot />
    </table>
  </div>
</template>

<style>
.app-table-scroll {
  width: 100%;
  max-width: 100%;
  min-width: 0;
  overflow-x: auto;
  overscroll-behavior-inline: contain;
}

.app-table-frame {
  border: 1px solid var(--border);
  border-radius: var(--radius-card-m);
  background: var(--surface);
}

.app-table-scroll:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--focus-inset);
}

.app-table {
  --app-table-min-width: 0px;
  width: 100%;
  min-width: var(--app-table-min-width);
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

.app-table > :is(thead, tbody, tfoot) > tr > th {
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
  overflow-wrap: anywhere;
  transition: var(--theme-transition);
}

.app-table > :is(thead, tbody, tfoot) > tr > td {
  padding: var(--space-10) var(--space-12);
  border-bottom: 1px solid var(--border);
  vertical-align: middle;
  overflow-wrap: anywhere;
  transition: var(--theme-transition);
}

.app-table > tbody > tr:last-child > :is(th, td) {
  border-bottom: 0;
}

.app-table--inner-rules > :is(thead, tbody, tfoot) > tr > :is(th, td) + :is(th, td) {
  border-inline-start: 1px solid var(--border);
}

.app-table--inner-rules > tbody + :is(tbody, tfoot) > tr:first-child > :is(th, td) {
  border-block-start: 1px solid var(--border);
}

.app-table--inner-rules > tfoot > tr:last-child > :is(th, td) {
  border-block-end: 0;
}

.app-table > tbody > tr:hover {
  background: var(--surface-hover);
}

.app-table--compact > :is(thead, tbody, tfoot) > tr > :is(th, td) {
  padding: var(--space-6) var(--space-10);
}

.app-table--inner-rules > thead > tr > th[scope='col'],
.app-table--inner-rules > tbody > tr > th[scope='rowgroup'] {
  padding-block: var(--space-8);
  color: var(--text-1);
  text-align: center;
}

.app-table--inner-rules > thead > tr > th[scope='col'] {
  background: var(--surface);
  font-size: var(--type-h3-size);
  font-weight: var(--type-h3-weight);
  line-height: var(--type-h3-line);
  letter-spacing: var(--type-h3-tracking);
}

.app-table--inner-rules > tbody > tr > th[scope='rowgroup'] {
  font-size: var(--type-body-medium-emphasis-size);
  font-weight: var(--type-body-medium-emphasis-weight);
  line-height: var(--type-body-medium-emphasis-line);
  letter-spacing: var(--type-body-medium-emphasis-tracking);
}

.app-table--sticky > thead > tr > th {
  position: sticky;
  inset-block-start: 0;
  z-index: 1;
}

.app-table--sticky-column > :is(thead, tbody, tfoot) > tr > :is(th, td):first-child {
  position: sticky;
  inset-inline-start: 0;
  z-index: 1;
  border-inline-end: 1px solid var(--border);
}

.app-table--sticky-column > tbody > tr > :is(th, td):first-child {
  background: var(--surface);
}

.app-table--sticky-column > tbody > tr:hover > :is(th, td):first-child {
  background: var(--surface-hover);
}

.app-table--sticky.app-table--sticky-column > thead > tr > th:first-child {
  z-index: 2;
}

@container data-table (max-width: 42rem) {
  .app-table-scroll--mobile-list > .app-table,
  .app-table-scroll--mobile-list > .app-table > :is(thead, tbody) {
    display: block;
    min-width: 0;
  }

  .app-table-scroll--mobile-list > .app-table--sticky > thead > tr > th {
    position: static;
  }
}
</style>
