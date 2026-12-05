<script setup lang="ts">
import AppCard from '@/shared/ui/surfaces/AppCard.vue';
import { useEducationI18n } from './i18n';
import type { ActivityProgress } from './activityTypes';
import ActivityTrendChart from './ActivityTrendChart.vue';
import AchievementList from './AchievementList.vue';
defineProps<{ progress: ActivityProgress; showAchievements?: boolean }>();
const { t } = useEducationI18n();
</script>
<template>
  <p
    v-if="progress.historyTruncated"
    class="edu-caption"
  >
    {{ t('education.activityHistoryLimit', { count: progress.historyLimit ?? 500 }) }}
  </p>
  <div class="edu-activity-summary">
    <AppCard>
      <strong>Platform Typing</strong>
      <p>{{ t('education.completedAttempts') }}: {{ progress.typing.attempts }}</p>
      <p>
        {{ t('education.bestTyping') }}: {{ progress.typing.bestWpm ?? '—' }}
        {{ t('education.wpm') }}
      </p>
      <p>{{ t('education.averageAccuracy') }}: {{ progress.typing.averageAccuracy ?? '—' }}%</p>
    </AppCard>
    <AppCard>
      <strong>Platform Logic</strong>
      <p>{{ t('education.completedAttempts') }}: {{ progress.logic.attempts }}</p>
      <p>{{ t('education.bestScore') }}: {{ progress.logic.bestScore ?? '—' }}</p>
    </AppCard>
    <AppCard v-if="progress.assessments">
      <strong>{{ t('education.assessmentStudio') }}</strong>
      <p>{{ t('education.completedAttempts') }}: {{ progress.assessments.attempts }}</p>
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
    <ActivityTrendChart
      :entries="progress.typing.history"
      metric="wpm"
      :label="t('education.wpmTrend')"
      :unit="t('education.wpm')"
    />
    <ActivityTrendChart
      :entries="progress.typing.history"
      metric="accuracy"
      :label="t('education.accuracyTrend')"
      unit="%"
    />
    <ActivityTrendChart
      :entries="progress.logic.history"
      metric="score"
      :label="t('education.logicTrend')"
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
