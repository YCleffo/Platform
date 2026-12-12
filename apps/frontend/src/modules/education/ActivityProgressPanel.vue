<script setup lang="ts">
import { actT } from '@/modules/activity/activityI18n';
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { useEducationI18n } from './i18n';
import type { ActivityHistoryEntry, ActivityProgress } from './activityTypes';
import AppTimeSeries from '@/shared/ui/data/AppTimeSeries.vue';
import AchievementList from './AchievementList.vue';
defineProps<{ progress: ActivityProgress; showAchievements?: boolean }>();
const { t } = useEducationI18n();
function series(entries: ActivityHistoryEntry[], metric: 'wpm' | 'accuracy' | 'score') {
  return entries.flatMap((entry) => {
    const value = entry[metric];
    return typeof value === 'number' ? [{ id: entry.attemptId, at: entry.createdAt, value }] : [];
  });
}
</script>
<template>
  <p
    v-if="progress.historyTruncated"
    class="app-caption"
  >
    {{ t('education.activityHistoryLimit', { count: progress.historyLimit ?? 500 }) }}
  </p>
  <div class="edu-activity-summary">
    <AppCard>
      <strong>Platform Typing</strong>
      <p>{{ actT('completedAttemptCount') }}: {{ progress.typing.attempts }}</p>
      <p>
        {{ t('education.bestTyping') }}: {{ progress.typing.bestWpm ?? '—' }}
        {{ actT('typingWpm') }}
      </p>
      <p>{{ t('education.averageAccuracy') }}: {{ progress.typing.averageAccuracy ?? '—' }}%</p>
    </AppCard>
    <AppCard>
      <strong>Platform Logic</strong>
      <p>{{ actT('completedAttemptCount') }}: {{ progress.logic.attempts }}</p>
      <p>{{ t('education.bestScore') }}: {{ progress.logic.bestScore ?? '—' }}</p>
    </AppCard>
    <AppCard v-if="progress.assessments">
      <strong>{{ t('education.assessmentStudio') }}</strong>
      <p>{{ actT('completedAttemptCount') }}: {{ progress.assessments.attempts }}</p>
      <p>
        {{ t('education.averageAccuracy') }}:
        {{ progress.assessments.avgScore !== null ? `${progress.assessments.avgScore}%` : '—' }}
      </p>
    </AppCard>
    <AppCard>
      <strong>{{ t('education.completedAssignments') }}</strong>
      <p>{{ progress.completedAssignments }}</p>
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
</template>

<style scoped>
.edu-activity-summary,
.edu-activity-charts {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 260px), 1fr));
  gap: var(--space-12);
  margin: var(--space-16) 0;
}
</style>
