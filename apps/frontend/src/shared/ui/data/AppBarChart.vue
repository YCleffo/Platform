<script lang="ts">
export type ChartTone = 'accent' | 'success' | 'warning' | 'danger' | 'info' | 'neutral' | 'muted';
export interface ChartRow {
  key: string;
  label: string;
  value?: number;
  tone?: ChartTone;
}
</script>

<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { vTooltip } from '@/shared/ui/overlays/tooltip';

const props = withDefaults(
  defineProps<{
    label: string;
    rows: readonly ChartRow[];
    basis?: 'maximum' | 'total' | number;
    layout?: 'horizontal' | 'vertical' | 'stacked';
    description?: string;
    emptyText?: string;
    detailsLabel?: string;
    showShare?: boolean;
  }>(),
  { basis: 'maximum', layout: 'horizontal', showShare: false },
);
const { locale, t } = useI18n();
const rows = computed(() => {
  const amounts = props.rows.map((row) =>
    Number.isFinite(row.value) ? Math.max(0, row.value!) : 0,
  );
  const denominator =
    typeof props.basis === 'number'
      ? props.basis
      : props.basis === 'total'
        ? amounts.reduce((sum, amount) => sum + amount, 0)
        : Math.max(0, ...amounts);
  return props.rows.map((row, index) => {
    const ratio =
      Number.isFinite(denominator) && denominator > 0
        ? Math.min(1, amounts[index]! / denominator)
        : 0;
    return {
      ...row,
      fill: ratio * 100 + '%',
      count: formatNumber(row.value, locale.value),
      share: row.value === undefined ? undefined : formatPercent(ratio * 100, locale.value),
    };
  });
});
</script>

<template>
  <div
    class="app-bar-chart"
    role="group"
    :aria-label="label"
    :aria-description="description"
  >
    <AppContentState
      :empty="!rows.length ? (emptyText ?? t('common.empty')) : undefined"
      compact
    >
      <template v-if="rows.length">
        <template v-if="layout === 'stacked'">
          <div
            class="app-bar-chart__stack"
            aria-hidden="true"
          >
            <span
              v-for="row in rows"
              :key="row.key"
              class="app-bar-chart__segment"
              :data-key="row.key"
              :data-tone="row.tone ?? 'neutral'"
              :style="{ '--bar-size': row.fill }"
            />
          </div>
          <ul
            class="app-bar-chart__legend"
            role="list"
          >
            <li
              v-for="row in rows"
              :key="row.key"
              :data-key="row.key"
              class="app-bar-chart__legend-entry"
            >
              <span
                class="app-bar-chart__swatch"
                :data-tone="row.tone ?? 'neutral'"
                aria-hidden="true"
              />
              <span>{{ row.label }}</span>
              <span class="app-bar-chart__count">{{ row.count }}</span>
              <strong
                v-if="showShare"
                class="app-bar-chart__count"
              >
                {{ row.share }}
              </strong>
            </li>
          </ul>
        </template>
        <template v-else-if="layout === 'vertical'">
          <div
            class="app-bar-chart__columns"
            aria-hidden="true"
          >
            <span
              v-for="row in rows"
              :key="row.key"
              class="app-bar-chart__column"
              :data-tone="row.tone ?? 'accent'"
              :style="{ '--bar-size': row.fill }"
              :title="`${row.label}: ${row.count}`"
            />
          </div>
          <div
            class="app-bar-chart__axis"
            aria-hidden="true"
          >
            <span>{{ rows[0]!.label }}</span>
            <span v-if="rows.length > 1">{{ rows[rows.length - 1]!.label }}</span>
          </div>
          <details>
            <summary class="app-bar-chart__details">
              {{ detailsLabel ?? t('common.chartData') }}
            </summary>
            <ul
              class="app-bar-chart__data"
              role="list"
            >
              <li
                v-for="row in rows"
                :key="row.key"
              >
                <span>{{ row.label }}</span>
                <strong>{{ row.count }}</strong>
              </li>
            </ul>
          </details>
        </template>
        <ul
          v-else
          class="app-bar-chart__rows"
          role="list"
        >
          <li
            v-for="row in rows"
            :key="row.key"
            v-tooltip.press.cursor="row.share"
            class="app-bar-chart__row"
            :tabindex="row.share ? 0 : undefined"
            :aria-description="row.share"
          >
            <span class="app-bar-chart__label">{{ row.label }}</span>
            <span
              class="app-bar-chart__track"
              aria-hidden="true"
            >
              <span
                class="app-bar-chart__fill"
                :data-tone="row.tone ?? 'accent'"
                :style="{ '--bar-size': row.fill }"
              />
            </span>
            <span class="app-bar-chart__count">{{ row.count }}</span>
          </li>
        </ul>
      </template>
    </AppContentState>
  </div>
</template>

<style scoped>
.app-bar-chart {
  display: grid;
  gap: var(--space-12);
  min-inline-size: 0;
  overflow-wrap: anywhere;
}
.app-bar-chart__rows,
.app-bar-chart__legend,
.app-bar-chart__data {
  display: grid;
  gap: var(--space-8);
  margin: 0;
  padding: 0;
  list-style: none;
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
}
.app-bar-chart__rows {
  grid-template-columns: minmax(0, 1fr) minmax(0, 2fr) max-content;
}
.app-bar-chart__row {
  display: grid;
  grid-column: 1 / -1;
  grid-template-columns: subgrid;
  align-items: center;
  border-radius: var(--radius-control-s);
  transition: var(--theme-transition);
}
.app-bar-chart__row[tabindex]:hover,
.app-bar-chart__row:focus-visible {
  background: var(--table-row-hover);
  box-shadow: 0 0 0 var(--space-4) var(--table-row-hover);
}
.app-bar-chart__row:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--space-2);
}
.app-bar-chart__track,
.app-bar-chart__stack {
  overflow: hidden;
  border-radius: var(--radius-badge-pill);
  background: var(--surface-hover);
}
.app-bar-chart__track {
  block-size: var(--space-12);
}
.app-bar-chart__stack {
  display: flex;
  block-size: var(--space-20);
}
.app-bar-chart__fill,
.app-bar-chart__segment {
  --bar-size: 0%;
  display: block;
  inline-size: var(--bar-size);
  block-size: 100%;
  background: var(--chart-color, var(--accent));
  transition:
    inline-size var(--motion-control-duration) var(--motion-ease),
    var(--theme-transition);
}
.app-bar-chart__fill {
  border-radius: inherit;
}
.app-bar-chart__segment {
  flex: 0 1 auto;
}
@starting-style {
  .app-bar-chart__fill,
  .app-bar-chart__segment {
    inline-size: 0;
  }
}
.app-bar-chart__swatch {
  inline-size: var(--space-8);
  block-size: var(--space-8);
  border-radius: var(--radius-circle);
  background: var(--chart-color, var(--accent));
}
[data-tone='success'] {
  --chart-color: var(--success);
}
[data-tone='danger'] {
  --chart-color: var(--danger);
}
[data-tone='warning'] {
  --chart-color: var(--warning);
}
[data-tone='info'] {
  --chart-color: var(--info);
}
[data-tone='neutral'] {
  --chart-color: var(--text-3);
}
[data-tone='muted'] {
  --chart-color: var(--surface-hover);
}
.app-bar-chart__legend {
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr));
  column-gap: var(--space-16);
}
.app-bar-chart__legend-entry {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto auto;
  align-items: center;
  gap: var(--space-8);
  padding: var(--space-8) var(--space-12);
  border-radius: var(--radius-control-m);
  background: var(--surface-2);
  transition: var(--theme-transition);
}
.app-bar-chart__count {
  text-align: end;
  font-variant-numeric: tabular-nums;
  color: var(--text-1);
}
.app-bar-chart__columns {
  display: flex;
  align-items: flex-end;
  gap: var(--space-2);
  block-size: calc(3 * var(--control-size-l));
  min-inline-size: 0;
}
.app-bar-chart__column {
  --bar-size: 0%;
  flex: 1 1 0;
  min-inline-size: 0;
  block-size: var(--bar-size);
  min-block-size: var(--control-stroke);
  border-radius: var(--radius-control-s) var(--radius-control-s) 0 0;
  background: var(--chart-color, var(--accent));
  transition:
    block-size var(--motion-control-duration) var(--motion-ease),
    var(--theme-transition);
}
.app-bar-chart__axis,
.app-bar-chart__data li {
  display: flex;
  justify-content: space-between;
  gap: var(--space-8);
  font-variant-numeric: tabular-nums;
}
.app-bar-chart__axis {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
}
.app-bar-chart__data li {
  padding-block: var(--space-4);
  border-block-start: var(--control-stroke) solid var(--border);
}
.app-bar-chart__details {
  cursor: pointer;
  color: var(--link);
}
@media (max-width: 575px) {
  .app-bar-chart__rows {
    grid-template-columns: minmax(0, 1fr) max-content;
    row-gap: var(--space-12);
  }
  .app-bar-chart__row {
    row-gap: var(--space-4);
  }
  .app-bar-chart__row .app-bar-chart__count {
    grid-column: 2;
    grid-row: 1;
  }
  .app-bar-chart__track {
    grid-column: 1 / -1;
    grid-row: 2;
  }
}
@media (max-width: 400px) {
  .app-bar-chart__columns {
    gap: var(--control-stroke);
  }
}
</style>
