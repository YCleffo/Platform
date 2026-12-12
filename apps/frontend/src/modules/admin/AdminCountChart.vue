<script setup lang="ts">
import { computed, useId } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { vTooltip } from '@/shared/ui/overlays/tooltip';

const props = defineProps<{
  title: string;
  rows: readonly { key: string; label: string; value?: number }[];
  basis: 'maximum' | 'total';
  emptyMessage?: string;
  sampleTotal?: number;
}>();
const { t, locale } = useI18n();
const headingId = useId();
const sampleCount = computed(() => props.rows.reduce((sum, row) => sum + (row.value ?? 0), 0));
const rows = computed(() => {
  const values = props.rows.map(({ value }) => value ?? 0);
  const denominator = props.basis === 'total' ? sampleCount.value : Math.max(0, ...values);

  return props.rows.map(({ key, label, value }) => {
    const ratio = denominator > 0 ? (value ?? 0) / denominator : 0;
    return {
      key,
      label,
      fill: `${ratio * 100}%`,
      count: formatNumber(value, locale.value),
      tooltip: value === undefined ? undefined : formatPercent(ratio * 100, locale.value),
    };
  });
});
</script>

<template>
  <AppCard
    as="section"
    class="admin-count-chart"
    :aria-labelledby="headingId"
    :aria-description="
      rows.length
        ? t(basis === 'total' ? 'admin.chartScaleSample' : 'admin.chartScaleMaximum')
        : undefined
    "
  >
    <h2
      :id="headingId"
      class="admin-count-chart__heading"
    >
      {{ title }}
    </h2>
    <p
      v-if="sampleTotal !== undefined && sampleCount > 0 && sampleCount < sampleTotal"
      class="app-caption"
    >
      {{
        t('admin.chartSampleSize', {
          shown: formatNumber(sampleCount, locale),
          total: formatNumber(sampleTotal, locale),
        })
      }}
    </p>
    <ul
      v-if="rows.length"
      class="admin-count-chart__rows"
      :class="{ 'admin-count-chart__rows--share': basis === 'total' }"
      role="list"
    >
      <li
        v-for="row in rows"
        :key="row.key"
        v-tooltip.press.cursor="row.tooltip"
        class="admin-count-chart__row"
        :tabindex="row.tooltip ? 0 : undefined"
        :aria-description="row.tooltip"
      >
        <span class="admin-count-chart__label">{{ row.label }}</span>
        <span
          class="admin-count-chart__track"
          aria-hidden="true"
        >
          <span
            class="admin-count-chart__fill"
            :style="{ inlineSize: row.fill }"
          />
        </span>
        <span class="admin-count-chart__count">{{ row.count }}</span>
      </li>
    </ul>
    <p
      v-else-if="emptyMessage"
      class="admin-count-chart__empty"
    >
      {{ emptyMessage }}
    </p>
  </AppCard>
</template>

<style scoped>
.admin-count-chart {
  min-inline-size: 0;
}
.admin-count-chart__heading {
  margin-block-end: var(--space-12);
  font-size: var(--type-h3-size);
  letter-spacing: var(--type-h3-tracking);
  line-height: var(--type-h3-line);
  font-weight: var(--type-h3-weight);
  color: var(--text-1);
}
.admin-count-chart__rows,
.admin-count-chart__empty {
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
}
.admin-count-chart__rows {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 2fr) max-content;
  gap: var(--space-8);
  margin: 0;
  padding: 0;
  list-style: none;
  color: var(--text-2);
}
.admin-count-chart__row {
  display: grid;
  grid-column: 1 / -1;
  grid-template-columns: subgrid;
  align-items: center;
  border-radius: var(--radius-control-s);
  transition: var(--theme-transition);
}
.admin-count-chart__row[tabindex]:hover,
.admin-count-chart__row:focus-visible {
  background: var(--table-row-hover);
  box-shadow: 0 0 0 var(--space-4) var(--table-row-hover);
}
.admin-count-chart__row:focus-visible {
  outline: var(--focus-outline);
  outline-offset: var(--space-2);
}
.admin-count-chart__label {
  overflow-wrap: anywhere;
}
.admin-count-chart__track {
  block-size: var(--space-8);
  overflow: hidden;
  border-radius: var(--radius-badge-pill);
  background: var(--surface-hover);
}
.admin-count-chart__fill {
  display: block;
  block-size: 100%;
  border-radius: inherit;
  background: var(--accent);
}
.admin-count-chart__rows--share .admin-count-chart__fill {
  background: var(--success);
}
.admin-count-chart__count {
  text-align: end;
  font-variant-numeric: tabular-nums;
  color: var(--text-1);
}
.admin-count-chart__empty {
  color: var(--text-3);
}
@media (max-width: 575px) {
  .admin-count-chart__rows {
    grid-template-columns: minmax(0, 1fr) max-content;
    row-gap: var(--space-12);
  }
  .admin-count-chart__row {
    row-gap: var(--space-4);
  }
  .admin-count-chart__count {
    grid-column: 2;
    grid-row: 1;
  }
  .admin-count-chart__track {
    grid-column: 1 / -1;
    grid-row: 2;
  }
}
</style>
