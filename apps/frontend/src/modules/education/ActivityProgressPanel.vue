<script setup lang="ts">
import { actT } from '@/modules/activity/activityI18n';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { formatNumber, formatPercent } from '@/shared/formatting/number';
import { useEducationI18n } from './i18n';
import type { ActivityHistoryEntry, ActivityProgress } from './activityTypes';
import AppTimeSeries from '@/shared/ui/data/AppTimeSeries.vue';
import AchievementList from './AchievementList.vue';
defineProps<{ progress: ActivityProgress; showAchievements?: boolean }>();
const { t, locale } = useEducationI18n();
function series(entries: ActivityHistoryEntry[], metric: 'wpm' | 'accuracy' | 'score') {
  return entries.flatMap((entry) => {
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
    <div class="edu-activity-summary">
      <AppCard stacked>
        <strong>{{ t('education.platformTyping') }}</strong>
        <p>
          {{ actT('completedAttemptCount') }}: {{ formatNumber(progress.typing.attempts, locale) }}
        </p>
        <p>
          {{ t('education.bestTyping') }}: {{ formatNumber(progress.typing.bestWpm, locale) }}
          {{ actT('typingWpm') }}
        </p>
        <p>
          {{ t('education.averageAccuracy') }}:
          {{ formatPercent(progress.typing.averageAccuracy, locale) }}
        </p>
      </AppCard>
      <AppCard stacked>
        <strong>{{ t('education.platformLogic') }}</strong>
        <p>
          {{ actT('completedAttemptCount') }}: {{ formatNumber(progress.logic.attempts, locale) }}
        </p>
        <p>{{ t('education.bestScore') }}: {{ formatNumber(progress.logic.bestScore, locale) }}</p>
      </AppCard>
      <AppCard
        v-if="progress.assessments"
        stacked
      >
        <strong>{{ t('education.assessmentStudio') }}</strong>
        <p>
          {{ actT('completedAttemptCount') }}:
          {{ formatNumber(progress.assessments.attempts, locale) }}
        </p>
        <p>
          {{ t('education.averageAccuracy') }}:
          {{ formatPercent(progress.assessments.avgScore, locale) }}
        </p>
      </AppCard>
      <AppCard stacked>
        <strong>{{ t('education.completedAssignments') }}</strong>
        <p>{{ formatNumber(progress.completedAssignments, locale) }}</p>
      </AppCard>
    </div>
    <div class="edu-activity-charts">
      <AppTimeSeries
        :entries="series(progress.typing.history, 'wpm')"
        :label="t('education.wpmTrend')"
        :unit="actT('typingWpm')"
        :empty-text="t('education.noTrainingResults')"
        :details-label="t('education.chartData')"
      />
      <AppTimeSeries
        :entries="series(progress.typing.history, 'accuracy')"
        :ceiling="100"
        :label="t('education.accuracyTrend')"
        unit="%"
        :empty-text="t('education.noTrainingResults')"
        :details-label="t('education.chartData')"
      />
      <AppTimeSeries
        :entries="series(progress.logic.history, 'score')"
        :label="t('education.logicTrend')"
        :empty-text="t('education.noTrainingResults')"
        :details-label="t('education.chartData')"
      />
    </div>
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
.edu-activity-summary,
.edu-activity-charts {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 260px), 1fr));
  gap: var(--space-12);
}
</style>
