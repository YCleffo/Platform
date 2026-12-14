<script setup lang="ts">
interface Props {
  variant?: 'text' | 'card' | 'list' | 'table' | 'line';
  lines?: number;
  rows?: number;
  columns?: number;
  height?: string;
}

withDefaults(defineProps<Props>(), {
  variant: 'text',
  lines: 3,
  rows: 4,
  columns: 4,
  height: undefined,
});
</script>

<template>
  <div
    class="app-skeleton"
    :class="`app-skeleton--${variant}`"
    :style="height ? { minHeight: height } : undefined"
    aria-hidden="true"
  >
    <template v-if="variant === 'line'">
      <span
        v-if="$slots.default"
        class="app-skeleton__measure"
      >
        <slot />
      </span>
      <span class="app-skeleton__line" />
    </template>
    <template v-else-if="variant === 'text'">
      <span
        v-for="i in lines"
        :key="i"
        class="app-skeleton__line"
        :style="{ width: `${95 - (i % 3) * 18}%` }"
      />
    </template>
    <template v-else-if="variant === 'card'">
      <span class="app-skeleton__block app-skeleton__block--tall" />
      <span
        class="app-skeleton__line"
        style="width: 60%"
      />
      <span
        class="app-skeleton__line"
        style="width: 40%"
      />
    </template>
    <template v-else-if="variant === 'table'">
      <div class="app-skeleton__table">
        <div
          class="app-skeleton__table-header"
          :style="{ gridTemplateColumns: `repeat(${columns}, minmax(0, 1fr))` }"
        >
          <span
            v-for="c in columns"
            :key="`th-${c}`"
            class="app-skeleton__table-th"
            :style="{ width: `${Math.max(45, 80 - (c % 3) * 20)}%` }"
          />
        </div>
        <div
          v-for="r in rows"
          :key="`tr-${r}`"
          class="app-skeleton__table-row"
          :style="{ gridTemplateColumns: `repeat(${columns}, minmax(0, 1fr))` }"
        >
          <span
            v-for="c in columns"
            :key="`td-${r}-${c}`"
            class="app-skeleton__table-cell"
            :style="{ width: `${Math.max(35, 90 - ((r * 2 + c) % 5) * 14)}%` }"
          />
        </div>
      </div>
    </template>
    <template v-else>
      <span
        v-for="i in lines"
        :key="i"
        class="app-skeleton__row"
      />
    </template>
  </div>
</template>

<style scoped>
.app-skeleton {
  display: grid;
  align-content: start;
  gap: var(--space-8);
  min-inline-size: 0;
  max-inline-size: 100%;
}

.app-skeleton--line {
  align-content: center;
  block-size: 1lh;
  inline-size: 100%;
}

.app-skeleton--line > .app-skeleton__line {
  block-size: min(1em, 1lh);
}

.app-skeleton--line:has(> .app-skeleton__measure) {
  inline-size: fit-content;
}

.app-skeleton--line > :is(.app-skeleton__measure, .app-skeleton__line) {
  grid-area: 1 / 1;
}

.app-skeleton__measure {
  visibility: hidden;
}

.app-skeleton--text {
  align-items: center;
  grid-auto-rows: 1lh;
  gap: 0;
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  line-height: var(--type-body-medium-line);
  letter-spacing: var(--type-body-medium-tracking);
}

.app-skeleton--card {
  gap: var(--space-12);
}

.app-skeleton--table {
  width: 100%;
}

.app-skeleton__table {
  display: grid;
  inline-size: 100%;
  overflow: clip;
  border: var(--control-stroke) solid var(--border);
  background: var(--surface);
}

.app-skeleton__table-header {
  display: grid;
  align-items: center;
  gap: var(--table-cell-padding-inline);
  min-block-size: var(--table-header-block-size);
  padding: var(--table-cell-padding-block) var(--table-cell-padding-inline);
  background: var(--surface-2);
  border-bottom: var(--control-stroke) solid var(--border);
}

.app-skeleton__table-row {
  display: grid;
  gap: var(--table-cell-padding-inline);
  min-block-size: var(--table-row-block-size);
  padding: var(--table-cell-padding-block) var(--table-cell-padding-inline);
  border-bottom: var(--control-stroke) solid var(--border);
  align-items: center;
}

.app-skeleton__table-row:last-child {
  border-bottom: none;
}

.app-skeleton__table-th,
.app-skeleton__table-cell,
.app-skeleton__line,
.app-skeleton__row,
.app-skeleton__block {
  display: block;
  border-radius: var(--radius-control-s);
  background: var(--surface-hover);
  animation: app-skeleton-pulse var(--motion-skeleton-duration) var(--motion-pulse-ease) infinite;
  transition: var(--theme-transition);
}

.app-skeleton__table-th,
.app-skeleton__table-cell {
  height: var(--type-body-medium-size);
}

.app-skeleton__line {
  height: var(--type-body-small-size);
}

.app-skeleton__row {
  min-block-size: max(var(--control-size-m), 1lh);
  border-radius: var(--radius-control-m);
}

.app-skeleton__block--tall {
  height: calc(2 * var(--control-size-l));
  border-radius: var(--radius-card-s);
}

@keyframes app-skeleton-pulse {
  0%,
  100% {
    opacity: 1;
  }
  50% {
    opacity: 0.5;
  }
}
</style>
