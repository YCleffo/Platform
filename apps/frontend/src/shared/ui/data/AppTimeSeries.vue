<script setup lang="ts">
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatDateTime } from '@/shared/formatting/date';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
const props = defineProps<{
  entries: readonly {
    id: string;
    at: string | number;
    value: number;
    secondary?: number;
    annotation?: string;
    marked?: boolean;
  }[];
  label: string;
  unit?: string;
  secondaryLabel?: string;
  markedLabel?: string;
  formatAt?: (at: string | number) => string;
  ceiling?: number;
  emptyText?: string;
  detailsLabel?: string;
}>();
const { locale, t } = useI18n();
const hovered = ref<string | null>(null);
const position = (at: string | number) => (typeof at === 'number' ? at : Date.parse(at));
const values = computed(() =>
  props.entries
    .filter((e) => Number.isFinite(e.value) && Number.isFinite(position(e.at)))
    .sort((a, b) => position(a.at) - position(b.at)),
);
const amounts = computed(() =>
  values.value.flatMap((e) => (Number.isFinite(e.secondary) ? [e.value, e.secondary!] : [e.value])),
);
const min = computed(() => Math.min(0, ...amounts.value));
const max = computed(() => Math.max(1, props.ceiling ?? 1, ...amounts.value));
const y = (value: number) => 132 - ((value - min.value) / (max.value - min.value)) * 112;
const points = computed(() => {
  const dates = values.value.map((e) => position(e.at)),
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
    y: y(entry.value),
    secondaryY: Number.isFinite(entry.secondary) ? y(entry.secondary!) : undefined,
  }));
});
const line = computed(() => points.value.map((p) => `${p.x},${p.y}`).join(' '));
const secondaryLine = computed(() =>
  points.value
    .filter((p) => p.secondaryY !== undefined)
    .map((p) => `${p.x},${p.secondaryY}`)
    .join(' '),
);
const date = (value: string | number) =>
  props.formatAt?.(value) ??
  (typeof value === 'string'
    ? formatDateTime(value, locale.value)
    : formatNumber(value, locale.value));
const amount = (value: number) =>
  props.unit === '%' ? formatPercent(value, locale.value) : formatNumber(value, locale.value);
const valueLabel = (value: number) =>
  props.unit && props.unit !== '%' ? `${amount(value)} ${props.unit}` : amount(value);
function entryLabel(entry: (typeof values.value)[number]) {
  return [
    date(entry.at),
    valueLabel(entry.value),
    Number.isFinite(entry.secondary)
      ? `${props.secondaryLabel ?? ''} ${valueLabel(entry.secondary!)}`
      : '',
    entry.annotation,
  ]
    .filter(Boolean)
    .join(' · ');
}
const activeEntry = computed(() =>
  hovered.value === null ? undefined : values.value.find((entry) => entry.id === hovered.value),
);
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
      {{ emptyText ?? t('common.empty') }}
    </p>
    <template v-else>
      <div class="app-time-series__plot">
        <div
          class="app-time-series__scale"
          aria-hidden="true"
        >
          <span>{{ amount(max) }}</span>
          <span>{{ amount(min) }}</span>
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
            v-if="secondaryLine"
            :points="secondaryLine"
            fill="none"
            stroke="var(--text-2)"
            stroke-dasharray="4 3"
            stroke-width="2"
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
            :fill="point.entry.marked ? 'var(--danger)' : 'var(--accent)'"
            @pointerenter="hovered = point.entry.id"
            @pointerleave="hovered = null"
          >
            <title>{{ entryLabel(point.entry) }}</title>
          </circle>
        </svg>
        <div
          class="app-time-series__dates"
          aria-hidden="true"
        >
          <component
            :is="typeof values[0]!.at === 'string' ? 'time' : 'span'"
            :datetime="typeof values[0]!.at === 'string' ? values[0]!.at : undefined"
          >
            {{ date(values[0]!.at) }}
          </component>
          <component
            v-if="values.length > 1"
            :is="typeof values[values.length - 1]!.at === 'string' ? 'time' : 'span'"
            :datetime="
              typeof values[values.length - 1]!.at === 'string'
                ? values[values.length - 1]!.at
                : undefined
            "
          >
            {{ date(values[values.length - 1]!.at) }}
          </component>
        </div>
      </div>
      <ul
        v-if="secondaryLabel || markedLabel"
        class="app-time-series__legend app-secondary-text"
        role="list"
      >
        <li>
          <span
            class="app-time-series__key"
            aria-hidden="true"
          />
          {{ unit || label }}
        </li>
        <li v-if="secondaryLabel">
          <span
            class="app-time-series__key app-time-series__key--secondary"
            aria-hidden="true"
          />
          {{ secondaryLabel }}
        </li>
        <li v-if="markedLabel && values.some((entry) => entry.marked)">
          <span
            class="app-time-series__key app-time-series__key--marked"
            aria-hidden="true"
          />
          {{ markedLabel }}
        </li>
      </ul>
      <p
        v-if="activeEntry"
        class="app-time-series__active"
      >
        {{ entryLabel(activeEntry) }}
      </p>
      <details>
        <summary class="app-time-series__details">
          {{ detailsLabel ?? t('common.chartData') }}
        </summary>
        <ul class="app-time-series__list">
          <li
            v-for="entry in values"
            :key="entry.id"
            class="app-time-series__row"
          >
            <component
              :is="typeof entry.at === 'string' ? 'time' : 'span'"
              :datetime="typeof entry.at === 'string' ? entry.at : undefined"
            >
              {{ date(entry.at) }}
            </component>
            <span>
              {{ valueLabel(entry.value) }}
              <template v-if="Number.isFinite(entry.secondary)">
                · {{ secondaryLabel }} {{ valueLabel(entry.secondary!) }}
              </template>
              <template v-if="entry.annotation">· {{ entry.annotation }}</template>
            </span>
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
  overflow-wrap: anywhere;
}
.app-time-series__row > :is(span, time) {
  min-inline-size: 0;
}
.app-time-series__row > span:last-child {
  text-align: end;
}
.app-time-series__active {
  margin: 0;
  color: var(--text-1);
  overflow-wrap: anywhere;
}
.app-time-series__legend {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-8) var(--space-12);
  margin: 0;
  padding: 0;
  list-style: none;
}
.app-time-series__legend li {
  display: flex;
  align-items: center;
  gap: var(--space-6);
}
.app-time-series__key {
  inline-size: var(--space-16);
  border-block-start: var(--space-2) solid var(--accent);
}
.app-time-series__key--secondary {
  border-block-start: var(--space-2) dashed var(--text-2);
}
.app-time-series__key--marked {
  inline-size: var(--space-8);
  block-size: var(--space-8);
  background: var(--danger);
  border: 0;
  border-radius: var(--radius-circle);
}
</style>
