<script setup lang="ts">
import AppMetricCard from '@/shared/ui/data/AppMetricCard.vue';
import AppMetricGrid from '@/shared/ui/data/AppMetricGrid.vue';

import { computed } from 'vue';
import AppTimeSeries from '@/shared/ui/data/AppTimeSeries.vue';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppBadge from '@/shared/ui/feedback/AppBadge.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import { formatNumber, formatPercent, formatUnit } from '@/shared/formatting/number';
import { i18n } from '@/shared/i18n';
import { actT } from '../activityI18n';
import type { TypingCanonicalResult, WpmSample } from './typingEngine';

const props = defineProps<{
  result: TypingCanonicalResult;
  assigned: boolean;
  chartSamples: readonly WpmSample[];
}>();

const emit = defineEmits<{
  restart: [];
  repeat: [];
}>();
const { locale } = i18n.global;

const chartEntries = computed(() =>
  props.chartSamples.map((sample, index) => ({
    id: String(index),
    at: sample.second,
    value: sample.wpm,
    secondary: sample.rawWpm,
    marked: sample.errors > 0,
    annotation: `${actT('typingErrors')}: ${formatNumber(sample.errors, locale.value)}`,
  })),
);
const timeLabel = (second: string | number) => formatUnit(Number(second), 'second', locale.value);
</script>

<template>
  <AppPageSection
    class="uact-arena__results"
    :title="actT('typingResultTitle')"
    role="status"
  >
    <template #actions>
      <AppBadge :variant="props.result.passed ? 'success' : 'warning'">
        {{ props.result.passed ? actT('typingPassed') : actT('typingNotPassed') }}
      </AppBadge>
    </template>

    <AppMetricGrid density="compact">
      <AppMetricCard
        v-if="result.speedMeasured === false"
        :label="actT('typingSpeedUnconfirmed')"
        :value="
          result.estimatedWpm === null
            ? actT('typingNoSpeed')
            : formatNumber(result.estimatedWpm, locale) + ' ' + actT('typingWpm')
        "
      />
      <AppMetricCard
        v-else
        :label="actT('typingWpm')"
        :value="formatNumber(result.wpm, locale)"
        highlight
      />
      <AppMetricCard
        :label="actT('typingAccuracy')"
        :value="formatPercent(result.accuracy, locale)"
      />
      <AppMetricCard
        v-if="result.speedMeasured !== false"
        :label="actT('typingRaw')"
        :value="formatNumber(result.rawWpm, locale)"
      />
      <AppMetricCard
        v-if="result.speedMeasured !== false"
        :label="actT('typingCpm')"
        :value="formatNumber(result.cpm, locale)"
      />
      <AppMetricCard
        :label="actT('typingConsistency')"
        :value="formatPercent(result.consistency, locale)"
      />
      <AppMetricCard
        :label="actT('typingErrors')"
        :value="formatNumber(result.errorCount, locale)"
      />
      <AppMetricCard
        :label="actT('typingTime')"
        :value="formatUnit(result.elapsedSeconds, 'second', locale)"
      />
      <AppMetricCard
        v-if="result.currency > 0"
        :label="actT('typingCurrency')"
        :value="'+' + formatNumber(result.currency, locale)"
      />
    </AppMetricGrid>
    <AppTimeSeries
      v-if="result.speedMeasured !== false && chartEntries.length > 1"
      :entries="chartEntries"
      :label="actT('typingSpeedGraph')"
      :unit="actT('typingWpm')"
      :secondary-label="actT('typingRaw')"
      :marked-label="actT('typingErrors')"
      :format-at="timeLabel"
      :ceiling="20"
    />

    <p class="uact-arena__note">
      {{
        result.speedMeasured !== false ? actT('telemetryClientNote') : actT('typingEstimateNote')
      }}
    </p>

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
      <AppButton
        variant="secondary"
        @click="emit('repeat')"
      >
        {{ actT('typingRepeatSame') }}
      </AppButton>
    </div>
  </AppPageSection>
</template>

<style scoped>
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
