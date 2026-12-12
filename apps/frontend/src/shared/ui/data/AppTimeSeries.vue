<script setup lang="ts">
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatDateTime } from '@/shared/formatting/date';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
const props = defineProps<{
  entries: readonly { id: string; at: string; value: number }[];
  label: string;
  unit?: string;
  ceiling?: number;
  emptyText?: string;
  detailsLabel: string;
}>();
const { locale } = useI18n();
const values = computed(() =>
  props.entries
    .filter((e) => Number.isFinite(e.value) && Number.isFinite(Date.parse(e.at)))
    .sort((a, b) => Date.parse(a.at) - Date.parse(b.at)),
);
const max = computed(() => Math.max(props.ceiling ?? 1, ...values.value.map((e) => e.value)));
const points = computed(() => {
  const dates = values.value.map((e) => Date.parse(e.at)),
    first = dates[0] ?? 0,
    span = (dates[dates.length - 1] ?? 0) - first;
  return values.value.map((entry, index) => ({
    entry,
    x:
      values.value.length === 1
        ? 300
        : span > 0
          ? 24 + (((dates[index] ?? 0) - first) / span) * 552
          : 24 + (index / (values.value.length - 1)) * 552,
    y: 132 - (entry.value / max.value) * 112,
  }));
});
const line = computed(() => points.value.map((p) => `${p.x},${p.y}`).join(' '));
const date = (value: string) => formatDateTime(value, locale.value);
const amount = (value: number) =>
  props.unit === '%' ? formatPercent(value, locale.value) : formatNumber(value, locale.value);
const valueLabel = (value: number) =>
  props.unit && props.unit !== '%' ? `${amount(value)} ${props.unit}` : amount(value);
</script>
<template>
  <AppCard
    class="app-time-series"
    as="figure"
  >
    <figcaption>
      <strong>{{ label }}</strong>
    </figcaption>
    <p
      v-if="!values.length"
      class="app-time-series__empty"
    >
      {{ emptyText }}
    </p>
    <template v-else>
      <div class="app-time-series__plot">
        <div
          class="app-time-series__scale"
          aria-hidden="true"
        >
          <span>{{ amount(max) }}</span>
          <span>{{ amount(0) }}</span>
        </div>
        <svg
          viewBox="20 0 560 152"
          preserveAspectRatio="none"
          role="img"
          :aria-label="label"
          class="app-time-series__svg"
        >
          <title>{{ label }}</title>
          <path
            d="M24 20V132H576"
            fill="none"
            stroke="var(--border-strong)"
            vector-effect="non-scaling-stroke"
          />
          <polyline
            v-if="points.length > 1"
            :points="line"
            fill="none"
            stroke="var(--accent)"
            stroke-width="2"
            stroke-linejoin="round"
            vector-effect="non-scaling-stroke"
          />
          <circle
            v-for="point in points"
            :key="point.entry.id"
            :cx="point.x"
            :cy="point.y"
            r="4"
            fill="var(--accent)"
          >
            <title>{{ date(point.entry.at) }}: {{ valueLabel(point.entry.value) }}</title>
          </circle>
        </svg>
        <div
          class="app-time-series__dates"
          aria-hidden="true"
        >
          <time :datetime="values[0]!.at">{{ date(values[0]!.at) }}</time>
          <time
            v-if="values.length > 1"
            :datetime="values[values.length - 1]!.at"
          >
            {{ date(values[values.length - 1]!.at) }}
          </time>
        </div>
      </div>
      <details>
        <summary class="app-time-series__details">{{ detailsLabel }}</summary>
        <ul class="app-time-series__list">
          <li
            v-for="entry in values"
            :key="entry.id"
            class="app-time-series__row"
          >
            <time :datetime="entry.at">{{ date(entry.at) }}</time>
            <span>{{ valueLabel(entry.value) }}</span>
          </li>
        </ul>
      </details>
    </template>
  </AppCard>
</template>

<style scoped>
.app-time-series {
  margin: 0;
  min-inline-size: 0;
}
.app-time-series__plot {
  display: grid;
  grid-template-columns: minmax(0, auto) minmax(0, 1fr);
  column-gap: var(--gap-s);
  min-inline-size: 0;
}
.app-time-series__svg {
  display: block;
  inline-size: 100%;
  min-block-size: calc(3 * var(--control-size-m));
}
.app-time-series__scale,
.app-time-series__dates {
  color: var(--text-2);
  font-size: var(--type-body-small-size);
  line-height: var(--type-body-small-line);
  font-weight: var(--type-body-small-weight);
  font-variant-numeric: tabular-nums;
}
.app-time-series__scale {
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  padding-block: var(--space-8);
  text-align: end;
}
.app-time-series__dates {
  display: grid;
  grid-column: 2;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--gap-s);
  overflow-wrap: anywhere;
}
.app-time-series__dates > :nth-child(2) {
  text-align: end;
}
.app-time-series__dates > :only-child {
  grid-column: 1 / -1;
  text-align: center;
}
.app-time-series__empty {
  color: var(--text-2);
}
.app-time-series__details {
  cursor: pointer;
  color: var(--link);
}
.app-time-series__list {
  margin-block-end: 0;
  padding: 0;
  list-style: none;
}
.app-time-series__row {
  display: flex;
  justify-content: space-between;
  gap: var(--gap-s);
  padding-block: var(--space-4);
  border-block-start: var(--control-stroke) solid var(--border);
  font-variant-numeric: tabular-nums;
}
</style>
