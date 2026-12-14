<script lang="ts">
export interface AdminCountRow {
  key: string;
  label: string;
  value?: number;
}
</script>

<script setup lang="ts">
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import AppDataTable, { type AppDataTableColumn } from '@/shared/ui/data/AppDataTable.vue';
import AppContentState from '@/shared/ui/feedback/AppContentState.vue';
import { vTooltip } from '@/shared/ui/overlays/tooltip';

const props = defineProps<{
  title: string;
  rows: readonly AdminCountRow[];
  basis: 'maximum' | 'total';
  view: 'chart' | 'table';
  loading: boolean;
  emptyMessage?: string;
  error?: string;
}>();
const { t, locale } = useI18n();
const isDistribution = computed(() => props.basis === 'total');

const rows = computed(() => {
  const values = props.rows.map(({ value }) => value ?? 0);
  const denominator = isDistribution.value
    ? values.reduce((sum, value) => sum + value, 0)
    : Math.max(0, ...values);

  return props.rows.map((row) => {
    const ratio = denominator > 0 ? (row.value ?? 0) / denominator : 0;
    return {
      ...row,
      fill: ratio * 100 + '%',
      count: formatNumber(row.value, locale.value),
      percent: row.value === undefined ? undefined : formatPercent(ratio * 100, locale.value),
    };
  });
});

type DisplayRow = (typeof rows.value)[number];

const columns = computed(() => {
  const base: AppDataTableColumn<DisplayRow>[] = [
    { key: 'label', label: t(isDistribution.value ? 'common.status' : 'admin.statisticsMetric') },
    {
      key: 'value',
      label: t('admin.statisticsCount'),
      format: 'number',
      align: 'end',
      width: '29%',
    },
  ];
  if (isDistribution.value) {
    base.push({ key: 'percent', label: t('admin.statisticsShare'), align: 'end', width: '29%' });
  }
  return base;
});
</script>

<template>
  <div
    class="admin-count-chart"
    :aria-busy="loading"
  >
    <AppContentState
      :loading="loading && !rows.length && !error"
      loading-variant="list"
      :loading-rows="3"
      :error="error"
      :empty="!rows.length ? emptyMessage : undefined"
      compact
    >
      <AppDataTable
        v-if="view === 'table'"
        :label="title"
        :columns="columns"
        :rows="rows"
        :focusable="false"
        row-key="key"
        max-height="none"
        fixed
      />
      <div
        v-else-if="isDistribution"
        class="admin-count-chart__distribution"
        role="group"
        :aria-label="title"
        :aria-description="t('admin.chartScaleAccounts')"
      >
        <div
          class="admin-count-chart__stack"
          aria-hidden="true"
        >
          <span
            v-for="row in rows"
            :key="row.key"
            class="admin-count-chart__segment"
            :data-status="row.key"
            :style="{ '--admin-chart-size': row.fill }"
          />
        </div>
        <ul
          class="admin-count-chart__legend"
          role="list"
        >
          <li
            v-for="row in rows"
            :key="row.key"
            class="admin-count-chart__legend-entry"
          >
            <span
              class="admin-count-chart__swatch"
              :data-status="row.key"
              aria-hidden="true"
            />
            <span>{{ row.label }}</span>
            <span class="admin-count-chart__count">{{ row.count }}</span>
            <strong class="admin-count-chart__count">{{ row.percent }}</strong>
          </li>
        </ul>
      </div>
      <ul
        v-else
        class="admin-count-chart__rows"
        role="list"
        :aria-label="title"
        :aria-description="t('admin.chartScaleMaximum')"
      >
        <li
          v-for="row in rows"
          :key="row.key"
          v-tooltip.press.cursor="row.percent"
          class="admin-count-chart__row"
          :tabindex="row.percent ? 0 : undefined"
          :aria-description="row.percent"
        >
          <span class="admin-count-chart__label">{{ row.label }}</span>
          <span
            class="admin-count-chart__track"
            aria-hidden="true"
          >
            <span
              class="admin-count-chart__fill"
              :style="{ '--admin-chart-size': row.fill }"
            />
          </span>
          <span class="admin-count-chart__count">{{ row.count }}</span>
        </li>
      </ul>
    </AppContentState>
  </div>
</template>

<style scoped>
.admin-count-chart,
.admin-count-chart__distribution {
  display: grid;
  gap: var(--space-12);
  min-inline-size: 0;
  overflow-wrap: anywhere;
}

.admin-count-chart__rows,
.admin-count-chart__legend {
  display: grid;
  gap: var(--space-8);
  margin: 0;
  padding: 0;
  list-style: none;
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  letter-spacing: var(--type-body-small-tracking);
  line-height: var(--type-body-small-line);
}

.admin-count-chart__rows {
  grid-template-columns: minmax(0, 1fr) minmax(0, 2fr) max-content;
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

.admin-count-chart__track,
.admin-count-chart__stack {
  overflow: hidden;
  border-radius: var(--radius-badge-pill);
  background: var(--surface-hover);
}

.admin-count-chart__track {
  block-size: var(--space-12);
}

.admin-count-chart__stack {
  display: flex;
  block-size: var(--space-20);
}

.admin-count-chart__fill,
.admin-count-chart__segment {
  --admin-chart-size: 0%;
  display: block;
  inline-size: var(--admin-chart-size);
  block-size: 100%;
  transition:
    inline-size var(--motion-control-duration) var(--motion-ease),
    var(--theme-transition);
}

.admin-count-chart__fill {
  border-radius: inherit;
  background: var(--accent);
}

@starting-style {
  .admin-count-chart__fill,
  .admin-count-chart__segment {
    inline-size: 0;
  }
}

.admin-count-chart__segment,
.admin-count-chart__swatch {
  flex: none;
  background: var(--admin-chart-color, var(--text-3));
}

.admin-count-chart__swatch {
  inline-size: var(--space-8);
  block-size: var(--space-8);
  border-radius: var(--radius-circle);
  transition: var(--theme-transition);
}

[data-status='active'] {
  --admin-chart-color: var(--success);
}

[data-status='disabled'] {
  --admin-chart-color: var(--danger);
}

[data-status='pending_verification'] {
  --admin-chart-color: var(--warning);
}

[data-status='pending_approval'] {
  --admin-chart-color: var(--info);
}

[data-status='archived'] {
  --admin-chart-color: var(--accent);
}

.admin-count-chart__legend {
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 16rem), 1fr));
  column-gap: var(--space-16);
}

.admin-count-chart__legend-entry {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto auto;
  align-items: center;
  gap: var(--space-8);
  padding: var(--space-8) var(--space-12);
  border-radius: var(--radius-control-m);
  background: var(--surface-2);
  transition: var(--theme-transition);
}

.admin-count-chart__count {
  text-align: end;
  font-variant-numeric: tabular-nums;
  color: var(--text-1);
}

@media (max-width: 575px) {
  .admin-count-chart__rows {
    grid-template-columns: minmax(0, 1fr) max-content;
    row-gap: var(--space-12);
  }
  .admin-count-chart__row {
    row-gap: var(--space-4);
  }
  .admin-count-chart__row .admin-count-chart__count {
    grid-column: 2;
    grid-row: 1;
  }
  .admin-count-chart__track {
    grid-column: 1 / -1;
    grid-row: 2;
  }
}
</style>
