<script setup lang="ts">
import AppMetricCard from '@/shared/ui/data/AppMetricCard.vue';
import AppMetricGrid from '@/shared/ui/data/AppMetricGrid.vue';
import { actT } from '@/modules/activity/activityI18n';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import { useEducationI18n } from './i18n';
import type { ActivityHistoryEntry, ActivityProgress } from './activityTypes';
import AppTimeSeries from '@/shared/ui/data/AppTimeSeries.vue';
import AchievementList from './AchievementList.vue';
import { useActivityCatalog } from './activityCatalog';
defineProps<{ progress: ActivityProgress; showAchievements?: boolean }>();
const { t, locale } = useEducationI18n();
const catalog = useActivityCatalog();
function series(entries: ActivityHistoryEntry[], metric: 'wpm' | 'accuracy' | 'score') {
  return entries.flatMap((entry) => {
    if (metric === 'wpm' && entry.speedMeasured === false) return [];
    const value = entry[metric];
    return typeof value === 'number' ? [{ id: entry.attemptId, at: entry.createdAt, value }] : [];
  });
}
</script>
<template>
  <div class="edu-activity-progress">
    <p
      v-if="progress.historyTruncated"
      class="app-caption"
    >
      {{ t('education.activityHistoryLimit', { count: progress.historyLimit ?? 500 }) }}
    </p>
    <AppMetricGrid density="wide">
      <AppMetricCard
        v-if="!catalog || catalog.has('platform-typing')"
        :label="t('education.platformTyping')"
        :value="formatNumber(progress.typing.attempts, locale)"
        :description="actT('completedAttemptCount')"
      >
        <p class="app-secondary-text">
          {{ t('education.bestTyping') }}: {{ formatNumber(progress.typing.bestWpm, locale) }}
          {{ actT('typingWpm') }}
        </p>
        <p class="app-secondary-text">
          {{ t('education.averageAccuracy') }}:
          {{ formatPercent(progress.typing.averageAccuracy, locale) }}
        </p>
      </AppMetricCard>
      <AppMetricCard
        v-if="!catalog || catalog.has('platform-logic')"
        :label="t('education.platformLogic')"
        :value="formatNumber(progress.logic.attempts, locale)"
        :description="actT('completedAttemptCount')"
      >
        <p class="app-secondary-text">
          {{ t('education.bestScore') }}: {{ formatNumber(progress.logic.bestScore, locale) }}
        </p>
      </AppMetricCard>
      <AppMetricCard
        v-if="progress.assessments && (!catalog || catalog.has('platform-assessment'))"
        :label="t('education.assessmentStudio')"
        :value="formatNumber(progress.assessments.attempts, locale)"
        :description="actT('completedAttemptCount')"
      >
        <p class="app-secondary-text">
          {{ t('education.averageAccuracy') }}:
          {{ formatPercent(progress.assessments.avgScore, locale) }}
        </p>
      </AppMetricCard>
      <AppMetricCard
        :label="t('education.completedAssignments')"
        :value="formatNumber(progress.completedAssignments, locale)"
      />
    </AppMetricGrid>
    <AppMetricGrid density="wide">
      <AppTimeSeries
        v-if="!catalog || catalog.has('platform-typing')"
        :entries="series(progress.typing.history, 'wpm')"
        :label="t('education.wpmTrend')"
        :unit="actT('typingWpm')"
        :empty-text="t('education.noTrainingResults')"
      />
      <AppTimeSeries
        v-if="!catalog || catalog.has('platform-typing')"
        :entries="series(progress.typing.history, 'accuracy')"
        :ceiling="100"
        :label="t('education.accuracyTrend')"
        unit="%"
        :empty-text="t('education.noTrainingResults')"
      />
      <AppTimeSeries
        v-if="!catalog || catalog.has('platform-logic')"
        :entries="series(progress.logic.history, 'score')"
        :label="t('education.logicTrend')"
        :empty-text="t('education.noTrainingResults')"
      />
    </AppMetricGrid>
    <template v-if="showAchievements">
      <h2>{{ t('education.achievements') }}</h2>
      <AchievementList
        :items="progress.achievements.filter((a) => a.unlockedAt)"
        compact
      />
    </template>
  </div>
</template>

<style scoped>
.edu-activity-progress {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--gap-blocks);
}
</style>
