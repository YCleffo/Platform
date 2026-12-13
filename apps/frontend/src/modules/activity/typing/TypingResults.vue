<script setup lang="ts">
import { computed, ref } from 'vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import { formatNumber, formatPercent, formatUnit } from '@/shared/formatting/number';
import { i18n } from '@/shared/i18n';
import { actT } from '../activityI18n';
import type { TypingCanonicalResult, WpmChartGeometry } from './typingEngine';

const props = defineProps<{
  result: TypingCanonicalResult;
  assigned: boolean;
  chartPoints: WpmChartGeometry | null;
}>();

const emit = defineEmits<{
  restart: [];
}>();
const { locale } = i18n.global;

const hoverSampleIdx = ref<number | null>(null);
const hoveredSample = computed(() => {
  if (hoverSampleIdx.value === null || !props.chartPoints) return null;
  return props.chartPoints.pts[hoverSampleIdx.value] ?? null;
});
</script>

<template>
  <div
    class="uact-arena__results"
    role="status"
  >
    <div class="uact-arena__results-head">
      <h2>{{ actT('typingResultTitle') }}</h2>
      <AppBadge :variant="props.result.passed ? 'success' : 'warning'">
        {{ props.result.passed ? actT('typingPassed') : actT('typingNotPassed') }}
      </AppBadge>
    </div>

    <div class="uact-arena__result-grid">
      <div class="uact-arena__metric-card uact-arena__metric-card--hero">
        <span class="uact-arena__metric-val">{{ formatNumber(props.result.wpm, locale) }}</span>
        <span class="uact-arena__metric-lbl">{{ actT('typingWpm') }}</span>
      </div>
      <div class="uact-arena__metric-card">
        <span class="uact-arena__metric-val">
          {{ formatPercent(props.result.accuracy, locale) }}
        </span>
        <span class="uact-arena__metric-lbl">{{ actT('typingAccuracy') }}</span>
      </div>
      <div class="uact-arena__metric-card">
        <span class="uact-arena__metric-val">{{ formatNumber(props.result.rawWpm, locale) }}</span>
        <span class="uact-arena__metric-lbl">{{ actT('typingRaw') }}</span>
      </div>
      <div class="uact-arena__metric-card">
        <span class="uact-arena__metric-val">{{ formatNumber(props.result.cpm, locale) }}</span>
        <span class="uact-arena__metric-lbl">{{ actT('typingCpm') }}</span>
      </div>
      <div class="uact-arena__metric-card">
        <span class="uact-arena__metric-val">
          {{ formatPercent(props.result.consistency, locale) }}
        </span>
        <span class="uact-arena__metric-lbl">{{ actT('typingConsistency') }}</span>
      </div>
      <div class="uact-arena__metric-card">
        <span class="uact-arena__metric-val">
          {{ formatNumber(props.result.errorCount, locale) }}
        </span>
        <span class="uact-arena__metric-lbl">{{ actT('typingErrors') }}</span>
      </div>
      <div class="uact-arena__metric-card">
        <span class="uact-arena__metric-val">
          {{ formatUnit(props.result.elapsedSeconds, 'second', locale) }}
        </span>
        <span class="uact-arena__metric-lbl">{{ actT('typingTime') }}</span>
      </div>
      <div
        v-if="props.result.currency > 0"
        class="uact-arena__metric-card"
      >
        <span class="uact-arena__metric-val">
          +{{ formatNumber(props.result.currency, locale) }}
        </span>
        <span class="uact-arena__metric-lbl">{{ actT('typingCurrency') }}</span>
      </div>
    </div>

    <div
      v-if="props.chartPoints"
      class="uact-arena__chart-wrap"
    >
      <div class="uact-arena__chart-head">
        <span>{{ actT('typingSpeedGraph') }}</span>
        <span
          v-if="hoveredSample"
          class="uact-arena__chart-tooltip"
        >
          {{ formatUnit(hoveredSample.second, 'second', locale) }} ·
          {{ formatNumber(hoveredSample.wpm, locale) }} {{ actT('typingWpm') }} ·
          {{ actT('typingRaw') }} {{ formatNumber(hoveredSample.rawWpm, locale) }} ·
          {{ actT('typingErrors') }} {{ formatNumber(hoveredSample.errors, locale) }}
        </span>
      </div>
      <svg
        class="uact-arena__chart"
        role="img"
        :aria-label="actT('typingSpeedGraph')"
        viewBox="0 0 600 160"
        preserveAspectRatio="none"
      >
        <line
          v-for="y in [35, 75, 115]"
          :key="y"
          x1="20"
          :y1="y"
          x2="580"
          :y2="y"
          stroke="var(--border)"
          stroke-dasharray="3 3"
        />
        <polyline
          fill="none"
          stroke="var(--text-2)"
          stroke-width="1.5"
          stroke-dasharray="4 3"
          :points="props.chartPoints?.rawPolyline"
        />
        <polyline
          fill="none"
          stroke="var(--accent)"
          stroke-width="2.5"
          stroke-linecap="round"
          stroke-linejoin="round"
          :points="props.chartPoints?.wpmPolyline"
        />
        <g
          v-for="(pt, idx) in props.chartPoints?.pts ?? []"
          :key="idx"
        >
          <circle
            v-if="pt.errors > 0"
            :cx="pt.x"
            :cy="pt.yWpm"
            r="4"
            fill="var(--danger)"
          />
          <circle
            :cx="pt.x"
            :cy="pt.yWpm"
            r="7"
            fill="transparent"
            style="cursor: pointer"
            @mouseenter="hoverSampleIdx = idx"
            @mouseleave="hoverSampleIdx = null"
          />
        </g>
      </svg>
    </div>

    <p class="uact-arena__note">{{ actT('telemetryClientNote') }}</p>

    <div
      v-if="!props.assigned"
      class="uact-arena__actions"
    >
      <AppButton
        variant="primary"
        @click="emit('restart')"
      >
        {{ actT('typingNewTest') }}
      </AppButton>
    </div>
  </div>
</template>

<style scoped>
.uact-arena__results {
  display: flex;
  flex-direction: column;
  gap: var(--space-16);
  padding: var(--space-16);
  border-radius: var(--radius-control-m);
  background: var(--card);
  border: var(--control-stroke) solid var(--border);
}

.uact-arena__results-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-12);
}

.uact-arena__results-head h2 {
  margin: 0;
}

.uact-arena__result-grid {
  display: grid;
  grid-template-columns: repeat(
    auto-fit,
    minmax(min(100%, calc(5 * var(--type-metric-number-size) + var(--space-24))), 1fr)
  );
  gap: var(--space-10);
}

.uact-arena__metric-card {
  display: flex;
  overflow-wrap: anywhere;
  flex-direction: column;
  gap: var(--space-4);
  padding: var(--space-12);
  border-radius: var(--radius-control-s);
  background: var(--surface);
  border: var(--control-stroke) solid var(--border);
}

.uact-arena__metric-card--hero .uact-arena__metric-val {
  color: var(--accent-text);
}

.uact-arena__metric-val {
  font-size: var(--type-metric-number-size);
  line-height: var(--type-metric-number-line);
  font-weight: var(--type-metric-number-weight);
  font-variant-numeric: tabular-nums;
}

.uact-arena__metric-lbl {
  font-size: var(--type-body-small-size);
  font-weight: var(--type-body-small-weight);
  line-height: var(--type-body-small-line);
  color: var(--text-2);
}

.uact-arena__chart-wrap {
  display: flex;
  flex-direction: column;
  gap: var(--space-6);
  padding: var(--space-12);
  border-radius: var(--radius-control-s);
  background: var(--surface);
  border: var(--control-stroke) solid var(--border);
}

.uact-arena__chart-head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: var(--space-8) var(--space-12);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  line-height: var(--type-body-medium-line);
  color: var(--text-2);
}

.uact-arena__chart-tooltip {
  color: var(--text-1);
  font-weight: var(--type-h3-weight);
  font-variant-numeric: tabular-nums;
}

.uact-arena__chart {
  width: 100%;
  height: calc(3 * var(--control-size-l));
}

.uact-arena__note {
  color: var(--text-2);
  font-size: var(--type-body-medium-size);
  font-weight: var(--type-body-medium-weight);
  line-height: var(--type-body-medium-line);
  margin: 0;
}

.uact-arena__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-10);
}
</style>
