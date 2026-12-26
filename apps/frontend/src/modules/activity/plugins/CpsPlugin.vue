<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { formatNumber, formatUnit } from '@/shared/formatting/number';
import AppButton from '@/shared/ui/actions/AppButton.vue';
import AppMetricCard from '@/shared/ui/data/AppMetricCard.vue';
import AppMetricGrid from '@/shared/ui/data/AppMetricGrid.vue';
import AppProgress from '@/shared/ui/feedback/AppProgress.vue';
import AppDropdown from '@/shared/ui/fields/AppDropdown.vue';
import AppTabs from '@/shared/ui/navigation/AppTabs.vue';
import AppToolbar from '@/shared/ui/navigation/AppToolbar.vue';
import AppPageSection from '@/shared/ui/pages/AppPageSection.vue';
import type { ActivityAnalytics, ActivityAttempt, CpsResult } from '../activityApi';
import { actT } from '../activityI18n';
import CpsHistory from './CpsHistory.vue';
import { formatCpsGoal, isCpsResult } from './cps';

const props = defineProps<{
  attempt: ActivityAttempt;
  readonly: boolean;
  submitting: boolean;
  isOnline: boolean;
  history: Array<Record<string, unknown>>;
  summary?: ActivityAnalytics['summary'] | null;
  historyLoading?: boolean;
  historyError?: boolean;
}>();
const emit = defineEmits<{
  submit: [submission: Record<string, unknown>, telemetry: Record<string, unknown>];
  restart: [config: Record<string, unknown>];
  repeat: [];
}>();
const { locale } = useI18n();
const tab = ref('practice');
const mode = ref<CpsResult['mode']>(props.attempt.exercise.mode === 'clicks' ? 'clicks' : 'time');
const target = ref(Number(props.attempt.exercise.target));
const clicks = ref(0);
const elapsedMs = ref(0);
const finished = ref(false);
const running = ref(false);
let startedAt = 0;
let timer: ReturnType<typeof setInterval> | undefined;

const result = computed(() => {
  const metrics = props.attempt.evaluation.metrics;
  return props.readonly && isCpsResult(metrics) ? metrics : null;
});
const targets = computed(() => {
  const values =
    mode.value === 'time'
      ? props.attempt.exercise.timeTargets
      : props.attempt.exercise.clickTargets;
  return Array.isArray(values)
    ? values.filter((value): value is number => Number.isInteger(value))
    : [];
});
const options = computed(() =>
  targets.value.map((value) => ({
    value: String(value),
    label: formatCpsGoal(mode.value, value, locale.value),
  })),
);
const modes = computed(() => [
  { value: 'time', label: actT('cpsByTime') },
  { value: 'clicks', label: actT('cpsByClicks') },
]);
const changed = computed(
  () =>
    mode.value !== props.attempt.exercise.mode || target.value !== props.attempt.exercise.target,
);
const tabs = computed(() => [
  { value: 'practice', label: actT('cpsPractice') },
  { value: 'history', label: actT('cpsRecords'), disabled: running.value || props.submitting },
]);
const progress = computed(() => (mode.value === 'time' ? elapsedMs.value / 1000 : clicks.value));
const timeLabel = computed(() =>
  formatUnit((result.value?.elapsedMs ?? elapsedMs.value) / 1000, 'second', locale.value),
);

function changeMode(value: string | string[]): void {
  if (value !== 'time' && value !== 'clicks') return;
  mode.value = value;
  target.value =
    value === props.attempt.exercise.mode
      ? Number(props.attempt.exercise.target)
      : value === 'time'
        ? 5
        : 10;
}

function stop(): void {
  clearInterval(timer);
  running.value = false;
}

function submit(): void {
  if (!finished.value || !props.isOnline || props.submitting || props.readonly) return;
  emit('submit', { answers: { clicks: clicks.value, elapsedMs: elapsedMs.value } }, {});
}

function finish(): void {
  stop();
  finished.value = true;
  submit();
}

function updateTime(): void {
  if (!running.value) return;
  const elapsed = performance.now() - startedAt;
  elapsedMs.value = Math.round(elapsed);
  if (mode.value === 'time' && elapsed >= target.value * 1000) {
    elapsedMs.value = target.value * 1000;
    finish();
  }
}

function click(): void {
  if (props.readonly || props.submitting || finished.value || changed.value) return;
  if (!running.value) {
    if (!props.isOnline) return;
    startedAt = performance.now();
    running.value = true;
    timer = setInterval(updateTime, 50);
  } else {
    updateTime();
    if (!running.value) return;
  }
  clicks.value++;
  if (mode.value === 'clicks' && clicks.value === target.value) {
    finish();
  }
}

watch(
  () => props.readonly,
  (readonly) => {
    if (readonly) stop();
  },
);
onBeforeUnmount(stop);
</script>

<template>
  <AppTabs
    v-model="tab"
    :label="actT('cpsPractice')"
    :items="tabs"
    size="s"
  >
    <template #panel="{ value }">
      <CpsHistory
        v-if="value === 'history'"
        :history="history"
        :records="summary?.cpsRecords ?? []"
        :loading="Boolean(historyLoading)"
        :error="Boolean(historyError)"
      />
      <div
        v-else
        class="cps-practice"
      >
        <AppToolbar
          v-if="!attempt.assignmentId && !finished && !readonly"
          equal-filters
        >
          <template #filters>
            <AppDropdown
              :model-value="mode"
              :options="modes"
              :disabled="running"
              :label="actT('cpsMode')"
              show-label
              @update:model-value="changeMode"
            />
            <AppDropdown
              :model-value="String(target)"
              :options="options"
              :disabled="running"
              :label="actT('cpsTarget')"
              show-label
              @update:model-value="target = Number($event)"
            />
          </template>
          <template
            v-if="changed"
            #actions
          >
            <AppButton
              :disabled="!isOnline"
              @click="emit('restart', { mode, target })"
            >
              {{ actT('cpsApply') }}
            </AppButton>
          </template>
        </AppToolbar>
        <AppPageSection
          v-if="result"
          :title="actT('cpsResult')"
          role="status"
        >
          <AppMetricGrid density="compact">
            <AppMetricCard
              :label="actT('cpsRate')"
              :value="formatNumber(result.cps, locale)"
              highlight
            />
            <AppMetricCard
              :label="actT('cpsTarget')"
              :value="formatCpsGoal(result.mode, result.target, locale)"
            />
            <AppMetricCard
              :label="actT('cpsClicks')"
              :value="formatNumber(result.clicks, locale)"
            />
            <AppMetricCard
              :label="actT('cpsTime')"
              :value="timeLabel"
            />
          </AppMetricGrid>
          <p>{{ actT('cpsMeasurement') }}</p>
        </AppPageSection>
        <template v-else-if="!readonly">
          <AppMetricGrid density="compact">
            <AppMetricCard
              v-if="attempt.assignmentId"
              :label="actT('cpsTarget')"
              :value="formatCpsGoal(mode, target, locale)"
            />
            <AppMetricCard
              :label="actT('cpsClicks')"
              :value="formatNumber(clicks, locale)"
            />
            <AppMetricCard
              :label="actT('cpsTime')"
              :value="timeLabel"
            />
          </AppMetricGrid>
          <AppProgress
            :label="actT(mode === 'time' ? 'cpsTime' : 'cpsClicks')"
            :value="progress"
            :max="target"
          />
          <AppButton
            v-if="!finished"
            class="cps-practice__target"
            :disabled="changed || (!isOnline && !running)"
            block
            size="l"
            @click="click"
            @keydown.enter="
              (event: KeyboardEvent) => {
                if (event.repeat) event.preventDefault();
              }
            "
          >
            {{ actT(running ? 'cpsContinue' : 'cpsStart') }}
          </AppButton>
          <AppButton
            v-else-if="!submitting"
            :disabled="!isOnline"
            @click="submit"
          >
            {{ actT('cpsRetry') }}
          </AppButton>
          <p
            v-if="!isOnline"
            role="status"
          >
            {{ actT('cpsOffline') }}
          </p>
        </template>
        <AppButton
          v-if="readonly && !attempt.assignmentId && attempt.state !== 'INVALIDATED'"
          :disabled="!isOnline || submitting"
          @click="emit('repeat')"
        >
          {{ actT('cpsRepeat') }}
        </AppButton>
      </div>
    </template>
  </AppTabs>
</template>

<style scoped>
.cps-practice {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--gap-m);
}
.cps-practice__target {
  min-block-size: clamp(8rem, 28dvh, 16rem);
  touch-action: manipulation;
  user-select: none;
}
.cps-practice p {
  color: var(--text-2);
  margin: 0;
}
</style>
